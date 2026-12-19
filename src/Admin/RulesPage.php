<?php

declare(strict_types=1);

namespace Lidmo\Admin;

use Lidmo\Api\ApiException;
use Lidmo\Api\ConnectionApi;
use Lidmo\Persistence\RulesRepository;
use Lidmo\Triggers\TriggerInterface;
use Lidmo\Triggers\TriggerRegistry;
use RuntimeException;

/**
 * Admin screen: list and create/edit the rules "when trigger X fires, send
 * approved template T to recipient R, filling T's variables from X's data".
 *
 * Persisted shape (consumed by Dispatch\Dispatcher, keep in sync):
 *   trigger_id, template_name, template_language, sender_external_id, active,
 *   recipient_source = ['source' => id, 'config' => ['number'|'meta_key'|'field'|'index' => ...]],
 *   bindings = [ slot => ['kind' => 'var'|'literal', 'value' => string] ]
 * Slots: body.N (N = the {{N}} index, ascending), header (text placeholder or
 * media link), button.I (0-based position in the template's buttons array,
 * dynamic buttons only).
 *
 * Every handler requires manage_options AND a valid nonce before any write.
 */
final class RulesPage
{
    public const SLUG = 'lidmo-rules';

    public const ACTION_SAVE   = 'lidmo_save_rule';
    public const ACTION_DELETE = 'lidmo_delete_rule';
    public const ACTION_TOGGLE = 'lidmo_toggle_rule';

    private const CAP = 'manage_options';

    /** @var TriggerRegistry */
    private $registry;

    /** @var RulesRepository */
    private $rules;

    /** @var ConnectionApi */
    private $api;

    /** @var string[] Validation errors of the last handleSave() call. */
    private $errors = [];

    public function __construct(TriggerRegistry $registry, RulesRepository $rules, ConnectionApi $api)
    {
        $this->registry = $registry;
        $this->rules    = $rules;
        $this->api      = $api;
    }

    /** Hooks the submenu and the admin-post actions (each redirects back). */
    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenu']);
        $actions = [
            self::ACTION_SAVE   => 'handleSave',
            self::ACTION_DELETE => 'handleDelete',
            self::ACTION_TOGGLE => 'handleToggleActive',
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
        add_submenu_page(
            ConnectionPage::SLUG,
            'Lídmo - ' . __('Rules', 'lidmo'),
            __('Rules', 'lidmo'),
            self::CAP,
            self::SLUG,
            [$this, 'render']
        );
    }

    /** @return string[] */
    public function errors(): array
    {
        return $this->errors;
    }

    // ------------------------------------------------------------------ view

    public function render(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to access this page.', 'lidmo'), 403);
        }

        echo '<div class="wrap"><h1>' . esc_html__('Lídmo rules', 'lidmo') . '</h1>';
        $this->renderNotice();
        $this->renderList();
        $this->renderForm();
        echo '</div>';
    }

    private function renderNotice(): void
    {
        $key    = $this->noticeKey();
        $errors = get_transient($key);
        if (!is_array($errors) || [] === $errors) {
            return;
        }
        delete_transient($key);
        echo '<div class="notice notice-error"><ul>';
        foreach ($errors as $error) {
            echo '<li>' . esc_html((string) $error) . '</li>';
        }
        echo '</ul></div>';
    }

    private function renderList(): void
    {
        $post = admin_url('admin-post.php');
        echo '<h2>' . esc_html__('Existing rules', 'lidmo') . '</h2>';
        $all = $this->rules->all();
        if ([] === $all) {
            echo '<p>' . esc_html__('No rules yet.', 'lidmo') . '</p>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        foreach ([__('Trigger', 'lidmo'), __('Template', 'lidmo'), __('Active', 'lidmo'), __('Actions', 'lidmo')] as $h) {
            echo '<th>' . esc_html($h) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($all as $rule) {
            $id      = (int) $rule['id'];
            $trigger = $this->registry->get((string) $rule['trigger_id']);
            $label   = null !== $trigger ? $trigger->label() : (string) $rule['trigger_id'];
            $edit    = add_query_arg(['page' => self::SLUG, 'edit' => $id], admin_url('admin.php'));

            echo '<tr><td>' . esc_html($label) . '</td>';
            echo '<td>' . esc_html((string) $rule['template_name'] . ' (' . (string) $rule['template_language'] . ')') . '</td>';
            echo '<td>' . esc_html(!empty($rule['active']) ? __('Yes', 'lidmo') : __('No', 'lidmo')) . '</td><td>';
            echo '<a href="' . esc_url($edit) . '">' . esc_html__('Edit', 'lidmo') . '</a> ';
            foreach ([self::ACTION_TOGGLE => __('Toggle active', 'lidmo'), self::ACTION_DELETE => __('Delete', 'lidmo')] as $action => $text) {
                echo '<form method="post" action="' . esc_url($post) . '" style="display:inline">';
                echo '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
                echo '<input type="hidden" name="rule_id" value="' . esc_attr((string) $id) . '" />';
                wp_nonce_field($action);
                echo '<button type="submit" class="button button-small">' . esc_html($text) . '</button></form> ';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private function renderForm(): void
    {
        $editId = isset($_GET['edit']) ? absint(wp_unslash($_GET['edit'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification
        $rule   = $editId > 0 ? $this->rules->find($editId) : null;

        $triggerId = $this->queryString('trigger', null !== $rule ? (string) $rule['trigger_id'] : '');
        $tplName   = $this->queryString('template', null !== $rule ? (string) $rule['template_name'] : '');
        $tplLang   = $this->queryString('language', null !== $rule ? (string) $rule['template_language'] : '');

        echo '<h2>' . esc_html(null !== $rule ? __('Edit rule', 'lidmo') : __('New rule', 'lidmo')) . '</h2>';

        $templates = $this->approvedTemplates();
        $triggers  = $this->registry->available();

        // Step 1 (GET): choose trigger + approved template; step 2 shows the bindings.
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '" />';
        if (null !== $rule) {
            echo '<input type="hidden" name="edit" value="' . esc_attr((string) $editId) . '" />';
        }
        echo '<select name="trigger">';
        foreach ($triggers as $t) {
            echo '<option value="' . esc_attr($t->id()) . '"' . selected($triggerId, $t->id(), false) . '>'
                . esc_html($t->label()) . '</option>';
        }
        echo '</select> <select name="template">';
        foreach ($templates as $tpl) {
            $n = (string) $tpl['name'];
            echo '<option value="' . esc_attr($n) . '"' . selected($tplName, $n, false) . '>'
                . esc_html($n . ' (' . (string) $tpl['language'] . ')') . '</option>';
        }
        echo '</select> <button type="submit" class="button">' . esc_html__('Continue', 'lidmo') . '</button></form>';

        $trigger = $this->registry->get($triggerId);
        $def     = $this->findTemplate($templates, $tplName, $tplLang);
        if (null === $trigger || !$trigger->isAvailable() || null === $def) {
            return;
        }

        try {
            $slots = $this->slotsFor($def);
        } catch (RuntimeException $e) {
            echo '<p>' . esc_html($e->getMessage()) . '</p>';

            return;
        }

        $existing = null !== $rule && $rule['trigger_id'] === $triggerId && $rule['template_name'] === $tplName
            ? $rule
            : null;
        $this->renderBindingsForm($rule, $existing, $trigger, $def, $slots);
    }

    /**
     * @param array<string, mixed>|null $rule     Rule being edited (for id).
     * @param array<string, mixed>|null $existing Rule values to prefill (same trigger/template).
     * @param array<string, mixed>      $def
     * @param array<int, array<string, mixed>> $slots
     */
    private function renderBindingsForm(?array $rule, ?array $existing, TriggerInterface $trigger, array $def, array $slots): void
    {
        $bindings = null !== $existing ? (array) $existing['bindings'] : [];
        $source   = null !== $existing ? (array) $existing['recipient_source'] : [];
        $config   = (array) ($source['config'] ?? []);
        $sender   = null !== $existing ? (string) $existing['sender_external_id'] : '';
        $active   = null === $rule || !empty($rule['active']);

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_SAVE) . '" />';
        wp_nonce_field(self::ACTION_SAVE);
        echo '<input type="hidden" name="rule_id" value="' . esc_attr((string) (null !== $rule ? $rule['id'] : 0)) . '" />';
        echo '<input type="hidden" name="trigger_id" value="' . esc_attr($trigger->id()) . '" />';
        echo '<input type="hidden" name="template_name" value="' . esc_attr((string) $def['name']) . '" />';
        echo '<input type="hidden" name="template_language" value="' . esc_attr((string) $def['language']) . '" />';

        echo '<h3>' . esc_html__('Recipient', 'lidmo') . '</h3><select name="recipient_source">';
        foreach ($trigger->phoneSources() as $id => $desc) {
            echo '<option value="' . esc_attr((string) $id) . '"' . selected((string) ($source['source'] ?? ''), (string) $id, false) . '>'
                . esc_html((string) ($desc['label'] ?? $id)) . '</option>';
        }
        echo '</select> ';
        echo '<input type="text" name="recipient_number" placeholder="' . esc_attr__('Phone number', 'lidmo') . '" value="'
            . esc_attr((string) ($config['number'] ?? '')) . '" /> ';
        echo '<input type="text" name="recipient_meta_key" placeholder="' . esc_attr__('Meta key', 'lidmo') . '" value="'
            . esc_attr((string) ($config['meta_key'] ?? '')) . '" /> ';
        echo '<input type="text" name="recipient_field" placeholder="' . esc_attr__('Form field key (e.g. your-tel)', 'lidmo') . '" value="'
            . esc_attr((string) ($config['field'] ?? '')) . '" /> ';
        echo '<input type="number" min="0" name="recipient_index" placeholder="' . esc_attr__('Hook argument index', 'lidmo') . '" value="'
            . esc_attr(isset($config['index']) ? (string) (int) $config['index'] : '') . '" />';

        echo '<h3>' . esc_html__('Template variables', 'lidmo') . '</h3>';
        if ([] === $slots) {
            echo '<p>' . esc_html__('This template has no variables.', 'lidmo') . '</p>';
        }
        foreach ($slots as $slot) {
            $key  = (string) $slot['key'];
            $cur  = isset($bindings[$key]) && is_array($bindings[$key]) ? $bindings[$key] : [];
            $kind = (string) ($cur['kind'] ?? 'var');
            $val  = (string) ($cur['value'] ?? '');
            $name = 'bindings[' . $key . ']';

            echo '<p><strong>' . esc_html((string) $slot['label']) . '</strong> ';
            echo '<select name="' . esc_attr($name) . '[kind]">';
            echo '<option value="var"' . selected($kind, 'var', false) . '>' . esc_html__('Trigger data', 'lidmo') . '</option>';
            echo '<option value="literal"' . selected($kind, 'literal', false) . '>' . esc_html__('Fixed text', 'lidmo') . '</option></select> ';
            echo '<select name="' . esc_attr($name) . '[var]">';
            foreach ($trigger->variables() as $vk => $vl) {
                echo '<option value="' . esc_attr((string) $vk) . '"' . selected('var' === $kind ? $val : '', (string) $vk, false) . '>'
                    . esc_html((string) $vl) . '</option>';
            }
            echo '</select> ';
            echo '<input type="text" name="' . esc_attr($name) . '[literal]" value="' . esc_attr('literal' === $kind ? $val : '') . '" /></p>';
        }

        echo '<h3>' . esc_html__('Sender', 'lidmo') . '</h3><select name="sender_external_id">';
        echo '<option value="">' . esc_html__('Account default', 'lidmo') . '</option>';
        foreach ($this->activeWhatsappAssets() as $asset) {
            $id    = (string) $asset['external_id'];
            $label = (string) ($asset['display_name'] ?? $asset['name'] ?? $id);
            echo '<option value="' . esc_attr($id) . '"' . selected($sender, $id, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';

        echo '<p><label><input type="checkbox" name="active" value="1"' . checked($active, true, false) . ' /> '
            . esc_html__('Active', 'lidmo') . '</label></p>';
        echo '<button type="submit" class="button button-primary">' . esc_html__('Save rule', 'lidmo') . '</button></form>';
    }

    // -------------------------------------------------------------- handlers

    public function handleSave(): void
    {
        $this->errors = [];
        $this->authorize(self::ACTION_SAVE);

        $ruleId = $this->postInt('rule_id');
        if ($ruleId > 0 && null === $this->rules->find($ruleId)) {
            $this->fail(__('Rule not found.', 'lidmo'));

            return;
        }

        $triggerId = $this->postString('trigger_id');
        $trigger   = $this->registry->get($triggerId);
        if (null === $trigger || !$trigger->isAvailable()) {
            $this->fail(__('Unknown or unavailable trigger.', 'lidmo'));

            return;
        }

        $tplName = $this->postString('template_name');
        $tplLang = $this->postString('template_language');
        try {
            $templates = $this->api->listTemplates();
            $assets    = $this->activeWhatsappAssets(true);
        } catch (ApiException $e) {
            $this->fail(__('Could not load templates or senders from Lídmo. Try again.', 'lidmo'));

            return;
        }
        $def = $this->findTemplate($templates, $tplName, $tplLang, false);
        if (null === $def) {
            $this->fail(__('Template not found.', 'lidmo'));

            return;
        }
        if ('APPROVED' !== ($def['status'] ?? null)) {
            $this->fail(__('Only approved templates can be used.', 'lidmo'));

            return;
        }

        $recipient = $this->parseRecipient($trigger);
        if (null === $recipient) {
            return;
        }

        $sender = $this->postString('sender_external_id');
        if ('' !== $sender) {
            $known = false;
            foreach ($assets as $asset) {
                if ((string) $asset['external_id'] === $sender) {
                    $known = true;
                    break;
                }
            }
            if (!$known) {
                $this->fail(__('The chosen sender is not an active WhatsApp sender.', 'lidmo'));

                return;
            }
        }

        try {
            $slots = $this->slotsFor($def);
        } catch (RuntimeException $e) {
            $this->fail($e->getMessage());

            return;
        }
        $bindings = $this->parseBindings($trigger, $slots);
        if (null === $bindings) {
            return;
        }

        try {
            $this->rules->save([
                'id'                 => $ruleId,
                'trigger_id'         => $triggerId,
                'template_name'      => $tplName,
                'template_language'  => $tplLang,
                'recipient_source'   => $recipient,
                'bindings'           => $bindings,
                'sender_external_id' => $sender,
                'active'             => isset($_POST['active']) && '' !== (string) $_POST['active'], // phpcs:ignore WordPress.Security.NonceVerification
            ]);
        } catch (RuntimeException $e) {
            $this->fail(__('Could not save the rule.', 'lidmo'));
        }
    }

    public function handleDelete(): void
    {
        $this->authorize(self::ACTION_DELETE);

        $id = $this->postInt('rule_id');
        if ($id > 0) {
            $this->rules->delete($id);
        }
    }

    public function handleToggleActive(): void
    {
        $this->authorize(self::ACTION_TOGGLE);

        $id   = $this->postInt('rule_id');
        $rule = $id > 0 ? $this->rules->find($id) : null;
        if (null === $rule) {
            return;
        }
        $rule['active'] = empty($rule['active']);
        try {
            $this->rules->save($rule);
        } catch (RuntimeException $e) {
            $this->fail(__('Could not update the rule.', 'lidmo'));
        }
    }

    // ------------------------------------------------------------ validation

    /**
     * @return array{source: string, config: array<string, string|int>}|null
     */
    private function parseRecipient(TriggerInterface $trigger): ?array
    {
        $source  = $this->postString('recipient_source');
        $sources = $trigger->phoneSources();
        if ('' === $source || !isset($sources[$source])) {
            $this->fail(__('Choose a valid recipient source.', 'lidmo'));

            return null;
        }

        $needs  = (string) ($sources[$source]['needs'] ?? '');
        $config = [];
        if ('number' === $needs) {
            $number = $this->postString('recipient_number');
            if (1 !== preg_match('/^\+?[0-9\s().\-]{8,20}$/', $number)) {
                $this->fail(__('Enter a valid phone number.', 'lidmo'));

                return null;
            }
            $config['number'] = $number;
        } elseif ('meta_key' === $needs) {
            $metaKey = $this->postString('recipient_meta_key');
            if (1 !== preg_match('/^[A-Za-z0-9_\-]{1,191}$/', $metaKey)) {
                $this->fail(__('Enter a valid meta key.', 'lidmo'));

                return null;
            }
            $config['meta_key'] = $metaKey;
        } elseif ('field' === $needs) {
            $field = $this->postString('recipient_field');
            if (1 !== preg_match('/^[A-Za-z0-9_\-.]{1,100}$/', $field)) {
                $this->fail(__('Enter a valid form field key.', 'lidmo'));

                return null;
            }
            $config['field'] = $field;
        } elseif ('index' === $needs) {
            $raw = $this->postString('recipient_index');
            if (1 !== preg_match('/^[0-9]{1,3}$/', $raw)) {
                $this->fail(__('Enter a valid hook argument index.', 'lidmo'));

                return null;
            }
            $config['index'] = (int) $raw;
        }

        return ['source' => $source, 'config' => $config];
    }

    /**
     * @param array<int, array<string, mixed>> $slots
     * @return array<string, array{kind: string, value: string}>|null
     */
    private function parseBindings(TriggerInterface $trigger, array $slots): ?array
    {
        $raw = isset($_POST['bindings']) ? wp_unslash($_POST['bindings']) : []; // phpcs:ignore WordPress.Security.NonceVerification
        $raw = is_array($raw) ? $raw : [];
        $vars = $trigger->variables();

        $out = [];
        foreach ($slots as $slot) {
            $key   = (string) $slot['key'];
            $label = (string) $slot['label'];
            $in    = isset($raw[$key]) && is_array($raw[$key]) ? $raw[$key] : [];
            $kind  = isset($in['kind']) && is_string($in['kind']) ? $in['kind'] : '';

            if ('var' === $kind) {
                $value = isset($in['var']) && is_string($in['var']) ? sanitize_text_field($in['var']) : '';
                if ('' !== $value && !array_key_exists($value, $vars)) {
                    $this->errors[] = sprintf(/* translators: %s: template variable label */ __('%s: unknown trigger variable.', 'lidmo'), $label);
                    continue;
                }
            } elseif ('literal' === $kind) {
                $value = isset($in['literal']) && is_string($in['literal']) ? trim(sanitize_text_field($in['literal'])) : '';
            } else {
                $value = '';
                $kind  = '';
            }

            if ('' === $kind || '' === $value) {
                if (!empty($slot['required'])) {
                    $this->errors[] = sprintf(/* translators: %s: template variable label */ __('%s: a value is required.', 'lidmo'), $label);
                }
                continue; // optional (quick-reply) button left empty
            }
            $out[$key] = ['kind' => $kind, 'value' => $value];
        }

        if ([] !== $this->errors) {
            $this->storeNotice();

            return null;
        }

        return $out;
    }

    /**
     * The slots the Dispatcher/TemplateMessageBuilder expect values for.
     *
     * @param array<string, mixed> $def
     * @return array<int, array{key: string, label: string, required: bool}>
     * @throws RuntimeException for shapes the builder cannot fill.
     */
    private function slotsFor(array $def): array
    {
        $slots = [];
        foreach ((array) ($def['components'] ?? []) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $type = strtoupper((string) ($c['type'] ?? ''));

            if ('BODY' === $type) {
                $idx = $this->placeholders((string) ($c['text'] ?? ''));
                foreach ($idx as $n) {
                    $slots[] = ['key' => 'body.' . $n, 'label' => sprintf(/* translators: %d: placeholder number in the template body */ __('Body {{%d}}', 'lidmo'), $n), 'required' => true];
                }
            } elseif ('HEADER' === $type) {
                $format = strtoupper((string) ($c['format'] ?? 'TEXT'));
                if ('TEXT' === $format) {
                    $n = $this->placeholders((string) ($c['text'] ?? ''));
                    if (count($n) > 1) {
                        throw new RuntimeException(__('Text headers with more than one variable are not supported.', 'lidmo')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static translated string; escaped via esc_html() at the notice render site.
                    }
                    if (1 === count($n)) {
                        $slots[] = ['key' => 'header', 'label' => __('Header variable', 'lidmo'), 'required' => true];
                    }
                } elseif (in_array($format, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
                    $slots[] = ['key' => 'header', 'label' => __('Header media link', 'lidmo'), 'required' => true];
                } else {
                    throw new RuntimeException(__('Unsupported header format.', 'lidmo')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static translated string; escaped via esc_html() at the notice render site.
                }
            } elseif ('BUTTONS' === $type) {
                foreach (array_values((array) ($c['buttons'] ?? [])) as $i => $b) {
                    $bt = is_array($b) ? strtoupper((string) ($b['type'] ?? '')) : '';
                    if ('URL' === $bt && [] !== $this->placeholders((string) ($b['url'] ?? ''))) {
                        $slots[] = ['key' => 'button.' . $i, 'label' => sprintf(/* translators: %d: button position (1-based) */ __('Button %d URL variable', 'lidmo'), $i + 1), 'required' => true];
                    } elseif ('QUICK_REPLY' === $bt) {
                        $slots[] = ['key' => 'button.' . $i, 'label' => sprintf(/* translators: %d: button position (1-based) */ __('Button %d payload (optional)', 'lidmo'), $i + 1), 'required' => false];
                    }
                }
            }
        }

        return $slots;
    }

    /** @return int[] distinct {{n}} indices, ascending */
    private function placeholders(string $text): array
    {
        if (0 === preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $text, $m)) {
            return [];
        }
        $idx = array_values(array_unique(array_map('intval', $m[1])));
        sort($idx);

        return $idx;
    }

    // --------------------------------------------------------------- helpers

    /** Capability + nonce gate. Dies before any state change. */
    private function authorize(string $action): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to do this.', 'lidmo'), 403);
        }
        check_admin_referer($action);
    }

    private function fail(string $message): void
    {
        $this->errors[] = $message;
        $this->storeNotice();
    }

    private function storeNotice(): void
    {
        set_transient($this->noticeKey(), $this->errors, 120);
    }

    private function noticeKey(): string
    {
        return 'lidmo_rules_notice_' . get_current_user_id();
    }

    private function redirectBack(): void
    {
        wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
        exit;
    }

    private function postString(string $key): string
    {
        $raw = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : ''; // phpcs:ignore WordPress.Security.NonceVerification

        return is_string($raw) ? trim(sanitize_text_field($raw)) : '';
    }

    private function postInt(string $key): int
    {
        $raw = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : 0; // phpcs:ignore WordPress.Security.NonceVerification

        return is_scalar($raw) ? absint($raw) : 0;
    }

    private function queryString(string $key, string $default): string
    {
        $raw = isset($_GET[$key]) ? wp_unslash($_GET[$key]) : null; // phpcs:ignore WordPress.Security.NonceVerification

        return is_string($raw) ? sanitize_text_field($raw) : $default;
    }

    /** @return array<int, array<string, mixed>> */
    private function approvedTemplates(): array
    {
        try {
            $all = $this->api->listTemplates();
        } catch (ApiException $e) {
            return [];
        }

        $out = [];
        foreach ($all as $tpl) {
            if (is_array($tpl) && 'APPROVED' === ($tpl['status'] ?? null) && isset($tpl['name'], $tpl['language'])) {
                $out[] = $tpl;
            }
        }

        return $out;
    }

    /**
     * @param array<int, mixed> $templates
     * @return array<string, mixed>|null
     */
    private function findTemplate(array $templates, string $name, string $language, bool $languageOptional = true): ?array
    {
        foreach ($templates as $tpl) {
            if (!is_array($tpl) || ($tpl['name'] ?? null) !== $name || '' === $name) {
                continue;
            }
            if ('' === $language && $languageOptional || ($tpl['language'] ?? null) === $language) {
                return $tpl;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     * @throws ApiException when $propagate is set.
     */
    private function activeWhatsappAssets(bool $propagate = false): array
    {
        try {
            $assets = $this->api->listAssets();
        } catch (ApiException $e) {
            if ($propagate) {
                throw $e;
            }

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
}
