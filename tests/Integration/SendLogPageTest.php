<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Admin\SendLogPage;
use Lidmo\Persistence\SendLogRepository;
use WP_UnitTestCase;

final class SendLogPageTest extends WP_UnitTestCase
{
    /** @var SendLogRepository */
    private $repo;
    /** @var SendLogPage */
    private $page;

    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'lidmo_send_log');
        $this->repo = new SendLogRepository();
        $this->page = new SendLogPage($this->repo);
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        unset($_GET['paged']);
    }

    public function tear_down(): void
    {
        unset($_GET['paged']);
        parent::tear_down();
    }

    private function seed(string $ref, array $over = []): void
    {
        $this->repo->insertPending($over + [
            'client_reference'   => $ref,
            'rule_id'            => 1,
            'trigger_id'         => 'user.register',
            'recipient_masked'   => '+55 11 *****-4321',
            'sender_external_id' => 'ext_sender',
            'template_name'      => 'welcome',
        ]);
    }

    private function capture(): string
    {
        ob_start();
        $this->page->render();

        return (string) ob_get_clean();
    }

    public function test_renders_masked_recipient_state_and_never_full_number(): void
    {
        $this->seed('ref-1', ['payload' => '{"to":"5511987654321"}']);
        $this->repo->advanceState('ref-1', 'delivered');

        $html = $this->capture();

        $this->assertStringContainsString('+55 11 *****-4321', $html);
        $this->assertStringContainsString('delivered', $html);
        $this->assertStringContainsString('welcome', $html);
        $this->assertStringContainsString('user.register', $html);
        $this->assertStringNotContainsString('5511987654321', $html);
    }

    public function test_empty_state(): void
    {
        $this->assertStringContainsString('No messages sent yet.', $this->capture());
    }

    public function test_paginates_and_page_two_shows_next_slice(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->seed(sprintf('ref-%02d', $i), ['template_name' => sprintf('tpl_%02d', $i)]);
        }
        global $wpdb;
        // deterministic ordering: created_at DESC, id DESC => ref-25 first.
        $p1 = $this->capture();
        $this->assertStringContainsString('tpl_25', $p1);
        $this->assertStringContainsString('tpl_06', $p1);
        $this->assertStringNotContainsString('tpl_05', $p1);
        $this->assertStringContainsString('paged=2', $p1);
        $this->assertStringContainsString('25', $p1);

        $_GET['paged'] = '2';
        $p2 = $this->capture();
        $this->assertStringContainsString('tpl_05', $p2);
        $this->assertStringContainsString('tpl_01', $p2);
        $this->assertStringNotContainsString('tpl_06', $p2);
    }

    public function test_invalid_paged_falls_back_to_first_page(): void
    {
        $this->seed('ref-1');
        $_GET['paged'] = '-7abc';
        $this->assertStringContainsString('+55 11 *****-4321', $this->capture());
        $_GET['paged'] = ['x'];
        $this->assertStringContainsString('+55 11 *****-4321', $this->capture());
    }

    public function test_output_is_escaped(): void
    {
        $this->seed('ref-x', ['template_name' => '<script>alert(1)</script>']);
        $this->seed('ref-y', ['recipient_masked' => '+55 *<b>x</b>']);
        $this->repo->advanceState('ref-x', 'failed', ['error_title' => '<img src=x onerror=1>']);

        $html = $this->capture();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=1&gt;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    public function test_denied_without_manage_options_and_leaks_no_rows(): void
    {
        $this->seed('ref-1');
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));

        $out = '';
        try {
            ob_start();
            $this->page->render();
            $this->fail('Expected wp_die');
        } catch (\WPDieException $e) {
            $this->addToAssertionCount(1);
        } finally {
            $out = (string) ob_get_clean();
        }
        $this->assertStringNotContainsString('*****-4321', $out);
    }
}
