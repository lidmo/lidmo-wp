<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Admin\RulesPage;
use Lidmo\Api\ConnectionApi;
use Lidmo\Persistence\RulesRepository;
use Lidmo\Triggers\Cf7MailSentTrigger;
use Lidmo\Triggers\CustomHookTrigger;
use Lidmo\Triggers\TriggerInterface;
use Lidmo\Triggers\TriggerRegistry;
use WP_UnitTestCase;

final class RulesPageFakeApi implements ConnectionApi
{
    /** @var array<int, mixed> */
    public $templates = [];
    /** @var array<int, mixed> */
    public $assets = [];

    public function listTemplates(): array { return $this->templates; }
    public function listAssets(): array { return $this->assets; }
    public function registerWebhook(string $url, string $secret, array $eventTypes): array { return []; }
}

final class RulesPageFakeTrigger implements TriggerInterface
{
    public function id(): string { return 'fake.signup'; }
    public function label(): string { return 'Fake signup'; }
    public function hook(): string { return 'fake_signup'; }
    public function argCount(): int { return 1; }
    public function isAvailable(): bool { return true; }
    public function variables(): array { return ['user.name' => 'Name', 'user.email' => 'Email']; }
    public function phoneSources(): array
    {
        return [
            'fixed'     => ['label' => 'Fixed', 'needs' => 'number'],
            'user_meta' => ['label' => 'Meta', 'needs' => 'meta_key'],
        ];
    }
    public function extract(array $hookArgs): array { return ['variables' => [], 'context' => []]; }
    public function resolvePhone(string $sourceId, array $sourceConfig, array $context): ?string { return null; }
}

final class RulesPageTest extends WP_UnitTestCase
{
    /** @var RulesPageFakeApi */
    private $api;
    /** @var RulesRepository */
    private $repo;
    /** @var RulesPage */
    private $page;

    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'lidmo_rules');

        $this->api = new RulesPageFakeApi();
        $this->api->assets = [
            ['external_id' => 'ext_1', 'channel' => 'whatsapp', 'status' => 'active', 'name' => 'Main'],
            ['external_id' => 'ext_off', 'channel' => 'whatsapp', 'status' => 'inactive', 'name' => 'Off'],
        ];
        $this->api->templates = [
            [
                'name' => 'welcome', 'language' => 'pt_BR', 'status' => 'APPROVED',
                'components' => [
                    ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Oi {{1}}'],
                    ['type' => 'BODY', 'text' => 'Ola {{1}}, seu email {{2}} e {{1}}'],
                    ['type' => 'FOOTER', 'text' => 'x'],
                    ['type' => 'BUTTONS', 'buttons' => [
                        ['type' => 'PHONE_NUMBER', 'text' => 'Call', 'phone_number' => '+5500000000000'],
                        ['type' => 'URL', 'text' => 'Go', 'url' => 'https://example.com/{{1}}'],
                    ]],
                ],
            ],
            ['name' => 'pending_tpl', 'language' => 'pt_BR', 'status' => 'PENDING', 'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}']]],
            ['name' => 'plain', 'language' => 'pt_BR', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Oi']]],
        ];

        $registry = new TriggerRegistry();
        $registry->register(new RulesPageFakeTrigger());
        $registry->register(new Cf7MailSentTrigger(static function () { return true; }));
        $registry->register(new CustomHookTrigger(['id' => 'custom.hook', 'hook' => 'my_hook', 'arg_count' => 3]));
        $this->repo = new RulesRepository();
        $this->page = new RulesPage($registry, $this->repo, $this->api);

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $_POST = [];
        $_REQUEST = [];
    }

    public function tear_down(): void
    {
        $_POST = [];
        $_REQUEST = [];
        parent::tear_down();
    }

    /** @param array<string, mixed> $data */
    private function post(string $action, array $data = [], bool $validNonce = true): void
    {
        $_POST = $data + ['_wpnonce' => $validNonce ? wp_create_nonce($action) : 'badnonce'];
        $_REQUEST = $_POST;
    }

    /** @return array<string, mixed> */
    private function validSave(): array
    {
        return [
            'rule_id' => 0,
            'trigger_id' => 'fake.signup',
            'template_name' => 'welcome',
            'template_language' => 'pt_BR',
            'recipient_source' => 'user_meta',
            'recipient_number' => '',
            'recipient_meta_key' => 'billing_phone',
            'sender_external_id' => 'ext_1',
            'active' => '1',
            'bindings' => [
                'header' => ['kind' => 'var', 'var' => 'user.name', 'literal' => ''],
                'body.1' => ['kind' => 'var', 'var' => 'user.name', 'literal' => ''],
                'body.2' => ['kind' => 'literal', 'var' => 'user.name', 'literal' => 'a@b.test'],
                'button.1' => ['kind' => 'literal', 'var' => 'user.name', 'literal' => 'promo'],
            ],
        ];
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

    public function test_save_persists_exact_contract_shape(): void
    {
        $this->post(RulesPage::ACTION_SAVE, $this->validSave());
        $this->page->handleSave();

        $this->assertSame([], $this->page->errors());
        $all = $this->repo->all();
        $this->assertCount(1, $all);
        $rule = $this->repo->activeForTrigger('fake.signup')[0];
        $this->assertSame($all[0]['id'], $rule['id']);
        $this->assertSame('welcome', $rule['template_name']);
        $this->assertSame('pt_BR', $rule['template_language']);
        $this->assertSame('ext_1', $rule['sender_external_id']);
        $this->assertTrue($rule['active']);
        $this->assertSame(['source' => 'user_meta', 'config' => ['meta_key' => 'billing_phone']], $rule['recipient_source']);
        $this->assertSame([
            'header'   => ['kind' => 'var', 'value' => 'user.name'],
            'body.1'   => ['kind' => 'var', 'value' => 'user.name'],
            'body.2'   => ['kind' => 'literal', 'value' => 'a@b.test'],
            'button.1' => ['kind' => 'literal', 'value' => 'promo'],
        ], $rule['bindings']);
    }

    public function test_save_with_number_source_and_template_without_variables(): void
    {
        $this->post(RulesPage::ACTION_SAVE, [
            'rule_id' => 0, 'trigger_id' => 'fake.signup', 'template_name' => 'plain', 'template_language' => 'pt_BR',
            'recipient_source' => 'fixed', 'recipient_number' => '+55 11 91234-5678', 'sender_external_id' => '',
        ]);
        $this->page->handleSave();

        $rule = $this->repo->all()[0];
        $this->assertSame(['source' => 'fixed', 'config' => ['number' => '+55 11 91234-5678']], $rule['recipient_source']);
        $this->assertSame([], $rule['bindings']);
        $this->assertFalse($rule['active']);
        $this->assertSame('', $rule['sender_external_id']);
    }

    public function test_edit_updates_existing_rule(): void
    {
        $this->post(RulesPage::ACTION_SAVE, $this->validSave());
        $this->page->handleSave();
        $id = $this->repo->all()[0]['id'];

        $data = $this->validSave();
        $data['rule_id'] = $id;
        $data['bindings']['body.2'] = ['kind' => 'var', 'var' => 'user.email', 'literal' => ''];
        $this->post(RulesPage::ACTION_SAVE, $data);
        $this->page->handleSave();

        $this->assertCount(1, $this->repo->all());
        $this->assertSame(['kind' => 'var', 'value' => 'user.email'], $this->repo->find($id)['bindings']['body.2']);
    }

    public function test_missing_binding_is_rejected_and_not_persisted(): void
    {
        $data = $this->validSave();
        unset($data['bindings']['body.2']);
        $this->post(RulesPage::ACTION_SAVE, $data);
        $this->page->handleSave();

        $this->assertNotEmpty($this->page->errors());
        $this->assertSame([], $this->repo->all());
    }

    public function test_missing_dynamic_url_button_binding_is_rejected(): void
    {
        $data = $this->validSave();
        unset($data['bindings']['button.1']);
        $this->post(RulesPage::ACTION_SAVE, $data);
        $this->page->handleSave();

        $this->assertNotEmpty($this->page->errors());
        $this->assertSame([], $this->repo->all());
    }

    public function test_non_approved_template_is_rejected(): void
    {
        $data = $this->validSave();
        $data['template_name'] = 'pending_tpl';
        $data['bindings'] = ['body.1' => ['kind' => 'literal', 'literal' => 'x']];
        $this->post(RulesPage::ACTION_SAVE, $data);
        $this->page->handleSave();

        $this->assertNotEmpty($this->page->errors());
        $this->assertSame([], $this->repo->all());
    }

    public function test_unknown_variable_binding_is_rejected(): void
    {
        $data = $this->validSave();
        $data['bindings']['body.1'] = ['kind' => 'var', 'var' => 'user.password', 'literal' => ''];
        $this->post(RulesPage::ACTION_SAVE, $data);
        $this->page->handleSave();

        $this->assertNotEmpty($this->page->errors());
        $this->assertSame([], $this->repo->all());
    }

    public function test_inactive_or_unknown_sender_is_rejected(): void
    {
        foreach (['ext_off', 'nope'] as $sender) {
            $data = $this->validSave();
            $data['sender_external_id'] = $sender;
            $this->post(RulesPage::ACTION_SAVE, $data);
            $this->page->handleSave();
            $this->assertNotEmpty($this->page->errors());
        }
        $this->assertSame([], $this->repo->all());
    }

    public function test_unknown_recipient_source_and_bad_meta_key_rejected(): void
    {
        $data = $this->validSave();
        $data['recipient_source'] = 'carrier_pigeon';
        $this->post(RulesPage::ACTION_SAVE, $data);
        $this->page->handleSave();
        $this->assertNotEmpty($this->page->errors());

        $data = $this->validSave();
        $data['recipient_meta_key'] = 'bad key; DROP';
        $this->post(RulesPage::ACTION_SAVE, $data);
        $this->page->handleSave();
        $this->assertNotEmpty($this->page->errors());
        $this->assertSame([], $this->repo->all());
    }

    /** @return array<string, mixed> */
    private function saveFor(string $triggerId, string $source, array $recipient): array
    {
        $data = ['trigger_id' => $triggerId, 'recipient_source' => $source, 'template_name' => 'plain', 'bindings' => []] + $recipient + $this->validSave();
        $data['recipient_number'] = $data['recipient_number'] ?? '';
        $data['template_name'] = 'plain';
        $data['bindings'] = [];

        return $data;
    }

    public function test_cf7_form_field_source_persists_field_key(): void
    {
        $this->post(RulesPage::ACTION_SAVE, $this->saveFor('cf7_mail_sent', 'form_field', ['recipient_field' => 'your-tel']));
        $this->page->handleSave();

        $this->assertSame([], $this->page->errors());
        $rule = $this->repo->activeForTrigger('cf7_mail_sent')[0];
        $this->assertSame(['source' => 'form_field', 'config' => ['field' => 'your-tel']], $rule['recipient_source']);
    }

    public function test_cf7_form_field_source_with_empty_field_is_rejected(): void
    {
        $this->post(RulesPage::ACTION_SAVE, $this->saveFor('cf7_mail_sent', 'form_field', ['recipient_field' => '']));
        $this->page->handleSave();

        $this->assertNotEmpty($this->page->errors());
        $this->assertSame([], $this->repo->all());
    }

    public function test_custom_hook_arg_source_persists_index(): void
    {
        $this->post(RulesPage::ACTION_SAVE, $this->saveFor('custom.hook', 'arg', ['recipient_index' => '2']));
        $this->page->handleSave();

        $this->assertSame([], $this->page->errors());
        $rule = $this->repo->activeForTrigger('custom.hook')[0];
        $this->assertSame(['source' => 'arg', 'config' => ['index' => 2]], $rule['recipient_source']);
    }

    public function test_custom_hook_arg_source_rejects_missing_or_negative_index(): void
    {
        foreach (['', '-1', 'x'] as $bad) {
            $this->post(RulesPage::ACTION_SAVE, $this->saveFor('custom.hook', 'arg', ['recipient_index' => $bad]));
            $this->page->handleSave();
            $this->assertNotEmpty($this->page->errors());
        }
        $this->assertSame([], $this->repo->all());
    }

    public function test_toggle_flips_active_and_delete_removes(): void
    {
        $this->post(RulesPage::ACTION_SAVE, $this->validSave());
        $this->page->handleSave();
        $id = $this->repo->all()[0]['id'];

        $this->post(RulesPage::ACTION_TOGGLE, ['rule_id' => $id]);
        $this->page->handleToggleActive();
        $this->assertFalse($this->repo->find($id)['active']);
        $this->assertSame([], $this->repo->activeForTrigger('fake.signup'));
        $this->assertSame('welcome', $this->repo->find($id)['template_name']);

        $this->post(RulesPage::ACTION_TOGGLE, ['rule_id' => $id]);
        $this->page->handleToggleActive();
        $this->assertTrue($this->repo->find($id)['active']);

        $this->post(RulesPage::ACTION_DELETE, ['rule_id' => $id]);
        $this->page->handleDelete();
        $this->assertSame([], $this->repo->all());
    }

    public function test_save_denied_without_capability_or_nonce(): void
    {
        $this->post(RulesPage::ACTION_SAVE, $this->validSave(), false);
        $this->expectDeath(function (): void { $this->page->handleSave(); });
        $this->assertSame([], $this->repo->all());

        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->post(RulesPage::ACTION_SAVE, $this->validSave());
        $this->expectDeath(function (): void { $this->page->handleSave(); });
        $this->assertSame([], $this->repo->all());
    }

    public function test_toggle_and_delete_denied_leave_rule_unchanged(): void
    {
        $this->post(RulesPage::ACTION_SAVE, $this->validSave());
        $this->page->handleSave();
        $before = $this->repo->all();
        $id = $before[0]['id'];

        // bad nonce
        $this->post(RulesPage::ACTION_TOGGLE, ['rule_id' => $id], false);
        $this->expectDeath(function (): void { $this->page->handleToggleActive(); });
        $this->post(RulesPage::ACTION_DELETE, ['rule_id' => $id], false);
        $this->expectDeath(function (): void { $this->page->handleDelete(); });

        // no capability (valid nonce for that user)
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->post(RulesPage::ACTION_TOGGLE, ['rule_id' => $id]);
        $this->expectDeath(function (): void { $this->page->handleToggleActive(); });
        $this->post(RulesPage::ACTION_DELETE, ['rule_id' => $id]);
        $this->expectDeath(function (): void { $this->page->handleDelete(); });

        $this->assertSame($before, $this->repo->all());
    }

    public function test_render_lists_rules_escaped_and_shows_binding_form(): void
    {
        $this->post(RulesPage::ACTION_SAVE, $this->validSave());
        $this->page->handleSave();

        $_GET = ['trigger' => 'fake.signup', 'template' => 'welcome', 'language' => 'pt_BR'];
        ob_start();
        $this->page->render();
        $html = (string) ob_get_clean();
        $_GET = [];

        $this->assertStringContainsString('Fake signup', $html);
        $this->assertStringContainsString('bindings[body.2][kind]', $html);
        $this->assertStringContainsString('bindings[button.1][kind]', $html);
        $this->assertStringNotContainsString('bindings[button.0]', $html);
        $this->assertStringNotContainsString('pending_tpl', $html);
    }
}
