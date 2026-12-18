<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Plugin;
use Lidmo\Support\Uninstaller;
use WP_UnitTestCase;

/**
 * Tests Uninstaller::run() (what uninstall.php calls). DDL (DROP TABLE)
 * auto-commits, so the tables are re-created afterwards for later tests.
 */
final class UninstallTest extends WP_UnitTestCase
{
    public function tear_down(): void
    {
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);
        parent::tear_down();
    }

    private function tableExists(string $name): bool
    {
        global $wpdb;

        return $wpdb->prefix . $name === $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . $name))
        );
    }

    public function test_uninstall_removes_options_transients_and_tables(): void
    {
        global $wpdb;
        // Force real (non-temporary) tables so SHOW TABLES sees them.
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);
        Plugin::activate();
        $this->assertTrue($this->tableExists('lidmo_rules'));
        $this->assertTrue($this->tableExists('lidmo_send_log'));

        foreach (Uninstaller::options() as $option) {
            update_option($option, 'x');
        }
        set_transient('lidmo_templates', ['a' => 1], 900);
        set_transient('lidmo_wh_evt_abc', 1, 900);
        set_transient('lidmo_rules_notice_7', ['e'], 120);
        update_option('unrelated_option', 'keep');

        Uninstaller::run();
        // The wildcard sweep is raw SQL; uninstall ends the request, so
        // emulate a fresh one by dropping the in-memory object cache.
        wp_cache_flush();

        foreach (Uninstaller::options() as $option) {
            $this->assertFalse(get_option($option), $option);
        }
        $this->assertFalse(get_transient('lidmo_templates'));
        $this->assertFalse(get_transient('lidmo_wh_evt_abc'));
        $this->assertFalse(get_transient('lidmo_rules_notice_7'));
        $this->assertSame(0, (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%lidmo\\_wh\\_evt\\_%'"
        ));
        $this->assertSame('keep', get_option('unrelated_option'));
        $this->assertFalse($this->tableExists('lidmo_rules'));
        $this->assertFalse($this->tableExists('lidmo_send_log'));

        // Restore schema for the rest of the suite.
        delete_option('lidmo_schema_version');
        Plugin::activate();
    }

    public function test_uninstall_php_exits_without_constant_guard(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/uninstall.php');
        $this->assertMatchesRegularExpression('/if \( ! defined\( \'WP_UNINSTALL_PLUGIN\' \) \) \{\s*exit;/', $src);
    }
}
