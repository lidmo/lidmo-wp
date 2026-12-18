<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Plugin;
use Lidmo\Support\MigrationRegistry;
use WP_UnitTestCase;

final class SchemaTest extends WP_UnitTestCase
{
    public function test_registry_includes_migration_one(): void
    {
        $this->assertContains(1, MigrationRegistry::versions());
    }

    public function test_activation_creates_both_tables_and_unique_index(): void
    {
        global $wpdb;
        delete_option('lidmo_schema_version');

        Plugin::activate();

        $rules = $wpdb->prefix . 'lidmo_rules';
        $log   = $wpdb->prefix . 'lidmo_send_log';
        $this->assertSame(1, (int) get_option('lidmo_schema_version'));
        $this->assertNotEmpty($wpdb->get_results("SHOW COLUMNS FROM {$rules}"));
        $this->assertNotEmpty($wpdb->get_results("SHOW COLUMNS FROM {$log}"));

        $idx = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM ' . $log . ' WHERE Column_name = %s', 'client_reference'));
        $this->assertNotEmpty($idx);
        $this->assertSame(0, (int) $idx[0]->Non_unique);
    }

    public function test_migrate_is_idempotent(): void
    {
        Plugin::activate();
        Plugin::activate();
        $this->assertSame(1, (int) get_option('lidmo_schema_version'));
    }
}
