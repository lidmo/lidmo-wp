<?php

declare(strict_types=1);

namespace Lidmo\Admin;

use Lidmo\Api\ApiException;
use Lidmo\Api\ConnectionApi;
use Lidmo\Messaging\CachedTemplateProvider;
use Lidmo\Settings\Credentials;

/**
 * Admin screen: API key, connection test, default sender and webhook.
 *
 * Every handler requires manage_options AND a valid nonce before touching
 * any option. The API key is only ever rendered masked.
 */
final class ConnectionPage
{
    public const SLUG = 'lidmo';

    public const OPT_STATE            = 'lidmo_connection_state';
    public const OPT_WEBHOOK_STATE    = 'lidmo_webhook_state';
    public const OPT_WEBHOOK_ENDPOINT = 'lidmo_webhook_endpoint_id';
    public const OPT_DEFAULT_SENDER   = 'lidmo_default_sender';

    public const STATE_CONNECTED   = 'connected';
    public const STATE_INVALID_KEY = 'invalid_key';
    public const STATE_BILLING     = 'billing';
    public const STATE_ERROR       = 'error';

    public const WEBHOOK_REGISTERED = 'registered';
    public const WEBHOOK_ERROR      = 'error';

    private const TEMPLATES_TTL = 900;
    private const CAP           = 'manage_options';

    /** @var Credentials */
    private $credentials;

    /** @var ConnectionApi */
    private $api;

    public function __construct(Credentials $credentials, ConnectionApi $api)
    {
        $this->credentials = $credentials;
        $this->api         = $api;
    }

    /** Hooks the menu and the admin-post actions (each redirects back). */
    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenu']);
        $actions = [
            'lidmo_save_key'           => 'handleSaveKey',
            'lidmo_test_connection'    => 'handleTestConnection',
            'lidmo_register_webhook'   => 'handleRegisterWebhook',
            'lidmo_set_default_sender' => 'handleSetDefaultSender',
        ];
        foreach ($actions as $action => $method) {
            add_action('admin_post_' . $action, function () use ($method): void {
                $this->{$method}();
                $this->redirectBack();
            });
        }
    }

    public function addMenu(): void
    {
        add_menu_page(
            'Lídmo',
            'Lídmo',
            self::CAP,
            self::SLUG,
            [$this, 'render'],
            'dashicons-format-chat'
        );
    }

    public function render(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to access this page.', 'lidmo'), 403);
        }

        $key        = $this->credentials->getApiKey();
        $state      = (string) get_option(self::OPT_STATE, '');
        $webhook    = (string) get_option(self::OPT_WEBHOOK_STATE, '');
        $endpointId = (string) get_option(self::OPT_WEBHOOK_ENDPOINT, '');
        $default    = (string) get_option(self::OPT_DEFAULT_SENDER, '');
        $post       = admin_url('admin-post.php');

        echo '<div class="wrap"><h1>' . esc_html__('Lídmo', 'lidmo') . '</h1>';

        // 1. API key (masked).
        echo '<h2>' . esc_html__('API key', 'lidmo') . '</h2>';
        if (null !== $key) {
            echo '<p>' . esc_html__('Current key:', 'lidmo') . ' <code>'
                . esc_html($this->credentials->mask($key)) . '</code></p>';
        }
        echo '<form method="post" action="' . esc_url($post) . '">';
        echo '<input type="hidden" name="action" value="lidmo_save_key" />';
        wp_nonce_field('lidmo_save_key');
        echo '<input type="password" name="api_key" value="" autocomplete="off" class="regular-text" /> ';
        echo '<button type="submit" class="button button-primary">' . esc_html__('Save key', 'lidmo') . '</button>';
        echo '</form>';

        // 2. Connection test.
        echo '<h2>' . esc_html__('Connection', 'lidmo') . '</h2>';
        echo '<p>' . esc_html($this->stateLabel($state)) . '</p>';
        echo '<form method="post" action="' . esc_url($post) . '">';
        echo '<input type="hidden" name="action" value="lidmo_test_connection" />';
        wp_nonce_field('lidmo_test_connection');
        echo '<button type="submit" class="button">' . esc_html__('Test connection', 'lidmo') . '</button>';
        echo '</form>';

        // 3. Default sender.
        echo '<h2>' . esc_html__('Default sender', 'lidmo') . '</h2>';
        $assets = null !== $key ? $this->activeWhatsappAssets() : [];
        if ([] === $assets) {
            echo '<p>' . esc_html__('No active WhatsApp sender available.', 'lidmo') . '</p>';
        } else {
            echo '<form method="post" action="' . esc_url($post) . '">';
            echo '<input type="hidden" name="action" value="lidmo_set_default_sender" />';
            wp_nonce_field('lidmo_set_default_sender');
            echo '<select name="external_id">';
            foreach ($assets as $asset) {
                $id    = (string) $asset['external_id'];
                $label = (string) ($asset['display_name'] ?? $asset['name'] ?? $id);
                echo '<option value="' . esc_attr($id) . '"' . selected($default, $id, false) . '>'
                    . esc_html($label) . '</option>';
            }
            echo '</select> ';
            echo '<button type="submit" class="button">' . esc_html__('Save sender', 'lidmo') . '</button>';
            echo '</form>';
        }

        // 4. Webhook.
        echo '<h2>' . esc_html__('Delivery webhook', 'lidmo') . '</h2>';
        echo '<p>' . esc_html($this->webhookLabel($webhook)) . '</p>';
        if ('' !== $endpointId) {
            echo '<p>' . esc_html__('Endpoint:', 'lidmo') . ' <code>' . esc_html($endpointId) . '</code></p>';
        }
        echo '<form method="post" action="' . esc_url($post) . '">';
        echo '<input type="hidden" name="action" value="lidmo_register_webhook" />';
        wp_nonce_field('lidmo_register_webhook');
        echo '<button type="submit" class="button">' . esc_html__('Register webhook', 'lidmo') . '</button>';
        echo '</form></div>';
    }

    public function handleSaveKey(): void
    {
        $this->authorize('lidmo_save_key');

        $raw = isset($_POST['api_key']) ? wp_unslash($_POST['api_key']) : '';
        $key = is_string($raw) ? trim(sanitize_text_field($raw)) : '';
        if ('' === $key) {
            return;
        }

        $this->credentials->setApiKey($key);
        // A new key invalidates what we knew about the old one.
        delete_option(self::OPT_STATE);
        delete_option(self::OPT_DEFAULT_SENDER);
        delete_option(self::OPT_WEBHOOK_ENDPOINT);
        delete_option(self::OPT_WEBHOOK_STATE);
        delete_transient(CachedTemplateProvider::TRANSIENT);
    }

    public function handleTestConnection(): void
    {
        $this->authorize('lidmo_test_connection');

        try {
            $templates = $this->api->listTemplates();
        } catch (ApiException $e) {
            $this->setOption(self::OPT_STATE, $this->stateForException($e));

            return;
        }

        $this->setOption(self::OPT_STATE, self::STATE_CONNECTED);
        set_transient(CachedTemplateProvider::TRANSIENT, $this->approvedByName($templates), self::TEMPLATES_TTL);
    }

    public function handleRegisterWebhook(): void
    {
        $this->authorize('lidmo_register_webhook');

        $url    = (string) rest_url('lidmo/v1/webhook');
        $scheme = wp_parse_url($url, PHP_URL_SCHEME);
        if ('https' !== $scheme) {
            // Never send a plaintext webhook URL (leaks the scheme and statuses).
            $this->setOption(self::OPT_WEBHOOK_STATE, self::WEBHOOK_ERROR);

            return;
        }

        try {
            $result = $this->api->registerWebhook($url, $this->credentials->getWebhookSecret(), ['message.status']);
        } catch (ApiException $e) {
            $this->setOption(self::OPT_WEBHOOK_STATE, self::WEBHOOK_ERROR);

            return;
        }

        $id = isset($result['id']) && is_scalar($result['id']) ? (string) $result['id'] : '';
        if ('' === $id) {
            $this->setOption(self::OPT_WEBHOOK_STATE, self::WEBHOOK_ERROR);

            return;
        }

        $this->setOption(self::OPT_WEBHOOK_ENDPOINT, $id);
        $this->setOption(self::OPT_WEBHOOK_STATE, self::WEBHOOK_REGISTERED);
    }

    public function handleSetDefaultSender(): void
    {
        $this->authorize('lidmo_set_default_sender');

        $raw    = isset($_POST['external_id']) ? wp_unslash($_POST['external_id']) : '';
        $chosen = is_string($raw) ? sanitize_text_field($raw) : '';
        if ('' === $chosen) {
            return;
        }

        foreach ($this->activeWhatsappAssets() as $asset) {
            if ((string) $asset['external_id'] === $chosen) {
                $this->setOption(self::OPT_DEFAULT_SENDER, $chosen);

                return;
            }
        }
        // Not in the account's asset set: reject, write nothing.
    }

    /**
     * Capability + nonce gate. Dies (403) before any state change.
     */
    private function authorize(string $action): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to do this.', 'lidmo'), 403);
        }
        check_admin_referer($action);
    }

    private function redirectBack(): void
    {
        wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
        exit;
    }

    /** @param mixed $value */
    private function setOption(string $name, $value): void
    {
        update_option($name, $value, false);
    }

    private function stateForException(ApiException $e): string
    {
        switch ($e->getKind()) {
            case ApiException::KIND_AUTH:
                return self::STATE_INVALID_KEY;
            case ApiException::KIND_BILLING:
                return self::STATE_BILLING;
            default:
                return self::STATE_ERROR;
        }
    }

    /**
     * @param array<int, mixed> $templates
     * @return array<string, array<string, mixed>>
     */
    private function approvedByName(array $templates): array
    {
        $map = [];
        foreach ($templates as $tpl) {
            if (!is_array($tpl) || 'APPROVED' !== ($tpl['status'] ?? null)) {
                continue;
            }
            $name = $tpl['name'] ?? null;
            if (!is_string($name) || '' === $name) {
                continue;
            }
            $map[$name] = $tpl;
        }

        return $map;
    }

    /** @return array<int, array<string, mixed>> */
    private function activeWhatsappAssets(): array
    {
        try {
            $assets = $this->api->listAssets();
        } catch (ApiException $e) {
            return [];
        }

        $out = [];
        foreach ($assets as $asset) {
            if (
                is_array($asset)
                && 'whatsapp' === ($asset['channel'] ?? null)
                && 'active' === ($asset['status'] ?? null)
                && isset($asset['external_id'])
                && is_string($asset['external_id'])
                && '' !== $asset['external_id']
            ) {
                $out[] = $asset;
            }
        }

        return $out;
    }

    private function stateLabel(string $state): string
    {
        switch ($state) {
            case self::STATE_CONNECTED:
                return __('Connected.', 'lidmo');
            case self::STATE_INVALID_KEY:
                return __('Invalid API key.', 'lidmo');
            case self::STATE_BILLING:
                return __('Billing issue: check your Lídmo account.', 'lidmo');
            case self::STATE_ERROR:
                return __('Could not reach Lídmo. Try again.', 'lidmo');
            default:
                return __('Not tested yet.', 'lidmo');
        }
    }

    private function webhookLabel(string $state): string
    {
        switch ($state) {
            case self::WEBHOOK_REGISTERED:
                return __('Registered.', 'lidmo');
            case self::WEBHOOK_ERROR:
                return __('Registration failed (the site must be served over HTTPS).', 'lidmo');
            default:
                return __('Not registered.', 'lidmo');
        }
    }
}
