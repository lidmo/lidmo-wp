<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Persistence\RulesRepository;
use Lidmo\Persistence\SendLogRepository;
use Lidmo\Plugin;
use WP_UnitTestCase;

final class DispatchWiringTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        delete_option('lidmo_schema_version');
        Plugin::activate();
        set_transient('lidmo_templates', ['welcome' => [
            'name' => 'welcome',
            'language' => 'pt_BR',
            'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}!']],
        ]]);
    }

    public function test_user_register_hook_logs_pending_row_with_payload_and_schedules_job(): void
    {
        (new RulesRepository())->save([
            'trigger_id' => 'user_register',
            'template_name' => 'welcome',
            'template_language' => 'pt_BR',
            'recipient_source' => ['source' => 'fixed', 'config' => ['number' => '(11) 91234-4321']],
            'bindings' => ['body.1' => ['kind' => 'var', 'value' => 'user.login']],
            'sender_external_id' => 'sender-1',
            'active' => true,
        ]);
        (new Plugin())->register();
        $this->assertNotFalse(has_action('lidmo_send'));
        $this->assertNotFalse(has_action('user_register'));

        $userId = self::factory()->user->create(['user_login' => 'maria']);

        global $wpdb;
        $table = $wpdb->prefix . 'lidmo_send_log';
        $rows  = $wpdb->get_results("SELECT * FROM {$table}", ARRAY_A);
        $this->assertCount(1, $rows);
        $this->assertSame('pending', $rows[0]['state']);
        $this->assertSame('••••4321', $rows[0]['recipient_masked']);
        $payload = json_decode($rows[0]['payload'], true);
        $this->assertSame('5511912344321', $payload['to']);
        $this->assertSame('maria', $payload['template']['components'][0]['parameters'][0]['text']);
        $this->assertGreaterThan(0, $userId);

        $repo = new SendLogRepository();
        $this->assertSame('pending', $repo->findByClientReference($rows[0]['client_reference'])['state']);
        $this->assertNotFalse(wp_next_scheduled('lidmo_send', [$rows[0]['client_reference']]));
    }
}
