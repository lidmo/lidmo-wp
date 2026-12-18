<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Admin\ConnectionPage;
use Lidmo\Api\ApiException;
use Lidmo\Api\ConnectionApi;
use Lidmo\Messaging\CachedTemplateProvider;
use Lidmo\Settings\Credentials;
use WP_UnitTestCase;

final class FakeConnectionApi implements ConnectionApi
{
    /** @var array<int, mixed> */
    public $templates = [];
    /** @var array<int, mixed> */
    public $assets = [];
    /** @var \Throwable|null */
    public $throw;
    /** @var int */
    public $webhookCalls = 0;
    /** @var array<int, mixed> */
    public $webhookArgs = [];

    public function listTemplates(): array
    {
        if ($this->throw) {
            throw $this->throw;
        }

        return $this->templates;
    }

    public function listAssets(): array
    {
        return $this->assets;
    }

    public function registerWebhook(string $url, string $secret, array $eventTypes): array
    {
        $this->webhookCalls++;
        $this->webhookArgs = [$url, $secret, $eventTypes];

        return ['id' => 'we_123', 'url' => $url];
    }
}

final class ConnectionPageTest extends WP_UnitTestCase
{
    private const FULL_KEY = 'lidmo_live_SYNTHETICKEY9f3a';

    /** @var FakeConnectionApi */
    private $api;
    /** @var Credentials */
    private $creds;
    /** @var ConnectionPage */
    private $page;

    public function set_up(): void
    {
        parent::set_up();
        $this->api   = new FakeConnectionApi();
        $this->creds = new Credentials();
        $this->page  = new ConnectionPage($this->creds, $this->api);
        foreach ([ConnectionPage::OPT_STATE, ConnectionPage::OPT_WEBHOOK_STATE, ConnectionPage::OPT_WEBHOOK_ENDPOINT, ConnectionPage::OPT_DEFAULT_SENDER, 'lidmo_api_key'] as $o) {
            delete_option($o);
        }
        delete_transient(CachedTemplateProvider::TRANSIENT);
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $_POST = [];
        $_REQUEST = [];
    }

    public function tear_down(): void
    {
        $_POST = [];
        $_REQUEST = [];
        remove_all_filters('rest_url');
        parent::tear_down();
    }

    /** @param array<string, string> $data */
    private function post(string $action, array $data = [], bool $validNonce = true): void
    {
        $_POST = $data + ['_wpnonce' => $validNonce ? wp_create_nonce($action) : 'badnonce'];
        $_REQUEST = $_POST;
    }

    private function asSubscriber(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
    }

    private function expectDeath(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected wp_die');
        } catch (\WPDieException $e) {
            $this->addToAssertionCount(1);
        }
    }

    // ---- state mapping ----

    public function test_successful_test_marks_connected_and_caches_approved_templates_by_name(): void
    {
        $approved = ['name' => 'welcome', 'language' => 'pt_BR', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}']]];
        $this->api->templates = [
            $approved,
            ['name' => 'pending_one', 'language' => 'pt_BR', 'status' => 'PENDING', 'components' => []],
            ['name' => 'rejected_one', 'language' => 'pt_BR', 'status' => 'REJECTED', 'components' => []],
        ];
        $this->post('lidmo_test_connection');

        $this->page->handleTestConnection();

        $this->assertSame('connected', get_option(ConnectionPage::OPT_STATE));
        $cached = get_transient('lidmo_templates');
        $this->assertSame(['welcome'], array_keys($cached));
        $this->assertSame($approved, $cached['welcome']);
        $this->assertSame($approved, (new CachedTemplateProvider())->find('welcome'));
        $this->assertNull((new CachedTemplateProvider())->find('pending_one'));
    }

    public function test_auth_error_maps_to_invalid_key_and_does_not_cache(): void
    {
        $this->api->throw = new ApiException(ApiException::KIND_AUTH, 'no', null, 401);
        $this->post('lidmo_test_connection');

        $this->page->handleTestConnection();

        $this->assertSame('invalid_key', get_option(ConnectionPage::OPT_STATE));
        $this->assertFalse(get_transient('lidmo_templates'));
    }

    public function test_billing_error_maps_to_billing(): void
    {
        $this->api->throw = new ApiException(ApiException::KIND_BILLING, 'pay', null, 402);
        $this->post('lidmo_test_connection');

        $this->page->handleTestConnection();

        $this->assertSame('billing', get_option(ConnectionPage::OPT_STATE));
    }

    public function test_other_error_maps_to_error(): void
    {
        $this->api->throw = new ApiException(ApiException::KIND_TRANSIENT, 'boom', null, 503);
        $this->post('lidmo_test_connection');

        $this->page->handleTestConnection();

        $this->assertSame('error', get_option(ConnectionPage::OPT_STATE));
    }

    // ---- default sender ----

    private function seedAssets(): void
    {
        $this->api->assets = [
            ['external_id' => 'ph_1', 'channel' => 'whatsapp', 'status' => 'active', 'display_name' => 'Loja <b>X</b>'],
            ['external_id' => 'ph_off', 'channel' => 'whatsapp', 'status' => 'disabled', 'name' => 'Off'],
            ['external_id' => 'sms_1', 'channel' => 'sms', 'status' => 'active', 'name' => 'Sms'],
        ];
    }

    public function test_default_sender_persists_valid_external_id(): void
    {
        $this->seedAssets();
        $this->post('lidmo_set_default_sender', ['external_id' => 'ph_1']);

        $this->page->handleSetDefaultSender();

        $this->assertSame('ph_1', get_option(ConnectionPage::OPT_DEFAULT_SENDER));
    }

    public function test_default_sender_rejects_unknown_inactive_or_non_whatsapp(): void
    {
        $this->seedAssets();
        foreach (['ph_unknown', 'ph_off', 'sms_1'] as $bad) {
            $this->post('lidmo_set_default_sender', ['external_id' => $bad]);
            $this->page->handleSetDefaultSender();
            $this->assertFalse(get_option(ConnectionPage::OPT_DEFAULT_SENDER), $bad);
        }
    }

    // ---- webhook ----

    public function test_register_webhook_over_https_persists_endpoint_and_marks_registered(): void
    {
        add_filter('rest_url', static function (string $url): string {
            return preg_replace('#^http:#', 'https:', $url);
        });
        $this->post('lidmo_register_webhook');

        $this->page->handleRegisterWebhook();

        $this->assertSame(1, $this->api->webhookCalls);
        $this->assertStringStartsWith('https://', $this->api->webhookArgs[0]);
        $this->assertStringContainsString('lidmo/v1/webhook', $this->api->webhookArgs[0]);
        $this->assertSame($this->creds->getWebhookSecret(), $this->api->webhookArgs[1]);
        $this->assertSame(['message.status'], $this->api->webhookArgs[2]);
        $this->assertSame('we_123', get_option(ConnectionPage::OPT_WEBHOOK_ENDPOINT));
        $this->assertSame('registered', get_option(ConnectionPage::OPT_WEBHOOK_STATE));
    }

    public function test_register_webhook_over_http_sets_error_and_skips_api(): void
    {
        add_filter('rest_url', static function (string $url): string {
            return preg_replace('#^https:#', 'http:', $url);
        });
        $this->post('lidmo_register_webhook');

        $this->page->handleRegisterWebhook();

        $this->assertSame(0, $this->api->webhookCalls);
        $this->assertSame('error', get_option(ConnectionPage::OPT_WEBHOOK_STATE));
        $this->assertFalse(get_option(ConnectionPage::OPT_WEBHOOK_ENDPOINT));
    }

    // ---- save key ----

    public function test_save_key_stores_sanitized_key(): void
    {
        $this->post('lidmo_save_key', ['api_key' => '  ' . self::FULL_KEY . "\n"]);

        $this->page->handleSaveKey();

        $this->assertSame(self::FULL_KEY, get_option('lidmo_api_key'));
    }

    public function test_save_key_clears_stale_account_state(): void
    {
        update_option('lidmo_default_sender', 'ext_old');
        update_option('lidmo_webhook_endpoint_id', 'ep_old');
        update_option('lidmo_webhook_state', 'registered');
        $this->post('lidmo_save_key', ['api_key' => self::FULL_KEY]);

        $this->page->handleSaveKey();

        $this->assertFalse(get_option('lidmo_default_sender'));
        $this->assertFalse(get_option('lidmo_webhook_endpoint_id'));
        $this->assertFalse(get_option('lidmo_webhook_state'));
    }

    public function test_save_key_ignores_empty_input(): void
    {
        $this->creds->setApiKey('old-key-1234');
        $this->post('lidmo_save_key', ['api_key' => '  ']);

        $this->page->handleSaveKey();

        $this->assertSame('old-key-1234', get_option('lidmo_api_key'));
    }

    // ---- security ----

    /** @return array<string, array{0: string, 1: string, 2: array<string,string>}> */
    public static function handlers(): array
    {
        return [
            'save key'   => ['handleSaveKey', 'lidmo_save_key', ['api_key' => 'attacker-key-0000']],
            'test'       => ['handleTestConnection', 'lidmo_test_connection', []],
            'webhook'    => ['handleRegisterWebhook', 'lidmo_register_webhook', []],
            'sender'     => ['handleSetDefaultSender', 'lidmo_set_default_sender', ['external_id' => 'ph_1']],
        ];
    }

    /** @param array<string,string> $data */
    #[\PHPUnit\Framework\Attributes\DataProvider('handlers')]
    public function test_without_capability_nothing_is_mutated(string $method, string $action, array $data): void
    {
        $this->seedAssets();
        $this->api->templates = [['name' => 'x', 'status' => 'APPROVED']];
        $this->creds->setApiKey('original-key-1111');
        add_filter('rest_url', static function (string $u): string {
            return preg_replace('#^http:#', 'https:', $u);
        });
        $this->asSubscriber();
        $this->post($action, $data); // valid nonce for this user, still no cap

        $this->expectDeath(function () use ($method) {
            $this->page->{$method}();
        });

        $this->assertNothingMutated();
    }

    /** @param array<string,string> $data */
    #[\PHPUnit\Framework\Attributes\DataProvider('handlers')]
    public function test_invalid_nonce_nothing_is_mutated(string $method, string $action, array $data): void
    {
        $this->seedAssets();
        $this->api->templates = [['name' => 'x', 'status' => 'APPROVED']];
        $this->creds->setApiKey('original-key-1111');
        add_filter('rest_url', static function (string $u): string {
            return preg_replace('#^http:#', 'https:', $u);
        });
        $this->post($action, $data, false);

        $this->expectDeath(function () use ($method) {
            $this->page->{$method}();
        });

        $this->assertNothingMutated();
    }

    private function assertNothingMutated(): void
    {
        $this->assertSame('original-key-1111', get_option('lidmo_api_key'));
        $this->assertFalse(get_option(ConnectionPage::OPT_STATE));
        $this->assertFalse(get_option(ConnectionPage::OPT_WEBHOOK_STATE));
        $this->assertFalse(get_option(ConnectionPage::OPT_WEBHOOK_ENDPOINT));
        $this->assertFalse(get_option(ConnectionPage::OPT_DEFAULT_SENDER));
        $this->assertFalse(get_transient('lidmo_templates'));
        $this->assertSame(0, $this->api->webhookCalls);
    }

    // ---- render ----

    public function test_render_shows_masked_key_only_and_escapes_output(): void
    {
        $this->creds->setApiKey(self::FULL_KEY);
        $this->seedAssets();
        update_option(ConnectionPage::OPT_WEBHOOK_ENDPOINT, '<script>alert(1)</script>', false);

        ob_start();
        $this->page->render();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString($this->creds->mask(self::FULL_KEY), $html);
        $this->assertStringNotContainsString(self::FULL_KEY, $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<b>X</b>', $html);
        $this->assertStringContainsString('Loja &lt;b&gt;X&lt;/b&gt;', $html);
        $this->assertStringContainsString('value="ph_1"', $html);
        $this->assertStringNotContainsString('ph_off', $html);
        $this->assertStringNotContainsString('sms_1', $html);
        $this->assertStringContainsString('name="_wpnonce"', $html);
    }

    public function test_render_denied_without_capability(): void
    {
        $this->asSubscriber();
        $this->expectDeath(function () {
            ob_start();
            try {
                $this->page->render();
            } finally {
                ob_end_clean();
            }
        });
    }
}
