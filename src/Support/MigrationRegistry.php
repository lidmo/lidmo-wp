<?php

declare(strict_types=1);

namespace Lidmo\Support;

/**
 * Single source of truth for the schema migration set.
 */
final class MigrationRegistry
{
    /**
     * Builds a Migrator with every migration registered.
     */
    public static function build(): Migrator
    {
        $migrator = new Migrator();
        foreach (self::all() as $version => $migration) {
            $migrator->add($version, $migration);
        }

        return $migrator;
    }

    /**
     * @return int[] registered migration versions, ascending
     */
    public static function versions(): array
    {
        $versions = array_keys(self::all());
        sort($versions);

        return $versions;
    }

    /**
     * @return array<int, callable>
     */
    private static function all(): array
    {
        return [
            1 => [self::class, 'createRulesAndLogTables'],
            2 => [self::class, 'addSendLogPayload'],
        ];
    }

    /**
     * Migration 1: rules and send-log tables. dbDelta keeps it idempotent.
     */
    public static function createRulesAndLogTables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $rules   = $wpdb->prefix . 'lidmo_rules';
        $log     = $wpdb->prefix . 'lidmo_send_log';

        dbDelta(
            "CREATE TABLE {$rules} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  trigger_id varchar(100) NOT NULL,
  template_name varchar(255) NOT NULL,
  template_language varchar(20) NOT NULL,
  recipient_source longtext NOT NULL,
  bindings longtext NOT NULL,
  sender_external_id varchar(191) NOT NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY trigger_active (trigger_id,active)
) {$charset};"
        );

        dbDelta(
            "CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_reference varchar(191) NOT NULL,
  rule_id bigint(20) unsigned NOT NULL DEFAULT 0,
  trigger_id varchar(100) NOT NULL,
  recipient_masked varchar(100) NOT NULL,
  sender_external_id varchar(191) NOT NULL,
  template_name varchar(255) NOT NULL,
  state varchar(20) NOT NULL DEFAULT 'pending',
  provider_message_id varchar(191) NULL,
  error_code varchar(100) NULL,
  error_title varchar(255) NULL,
  attempts int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY client_reference (client_reference),
  KEY created_at (created_at)
) {$charset};"
        );
    }

    /**
     * Migration 2: persists the resolved payload so the background job can
     * send it in a later request. dbDelta adds the missing column.
     */
    public static function addSendLogPayload(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $log     = $wpdb->prefix . 'lidmo_send_log';

        dbDelta(
            "CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_reference varchar(191) NOT NULL,
  rule_id bigint(20) unsigned NOT NULL DEFAULT 0,
  trigger_id varchar(100) NOT NULL,
  recipient_masked varchar(100) NOT NULL,
  sender_external_id varchar(191) NOT NULL,
  template_name varchar(255) NOT NULL,
  state varchar(20) NOT NULL DEFAULT 'pending',
  provider_message_id varchar(191) NULL,
  error_code varchar(100) NULL,
  error_title varchar(255) NULL,
  payload longtext NULL,
  attempts int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY client_reference (client_reference),
  KEY created_at (created_at)
) {$charset};"
        );
    }
}
