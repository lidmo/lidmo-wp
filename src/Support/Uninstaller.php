<?php

declare(strict_types=1);

namespace Lidmo\Support;

use Lidmo\Admin\ConnectionPage;
use Lidmo\Dispatch\Queue\QueueInterface;
use Lidmo\Messaging\CachedTemplateProvider;

/**
 * Removes everything the plugin stored. Called from uninstall.php.
 *
 * Scope: the current site only (single-site install). On multisite, the
 * plugin's data lives per site, so each site must be cleaned individually.
 */
final class Uninstaller
{
    /**
     * Every option the plugin writes. Keep in sync with Credentials,
     * ConnectionPage, Migrator and Plugin (custom hooks config).
     *
     * @return string[]
     */
    public static function options(): array
    {
        return [
            'lidmo_api_key',
            'lidmo_webhook_secret',
            'lidmo_api_base_url',
            ConnectionPage::OPT_STATE,
            ConnectionPage::OPT_WEBHOOK_STATE,
            ConnectionPage::OPT_WEBHOOK_ENDPOINT,
            ConnectionPage::OPT_DEFAULT_SENDER,
            'lidmo_custom_hooks',
            Migrator::OPTION,
        ];
    }

    public static function run(): void
    {
        global $wpdb;

        foreach (self::options() as $option) {
            delete_option($option);
        }

        // Known transient (also clears an external object cache entry).
        delete_transient(CachedTemplateProvider::TRANSIENT);

        // Wildcard transients: webhook dedup and per-user rule notices.
        foreach (['lidmo_wh_evt_', 'lidmo_rules_notice_'] as $prefix) {
            $like = $wpdb->esc_like($prefix) . '%';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup of wildcard transients; the object cache is torn down with the site and caching a delete is meaningless.
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                    $wpdb->esc_like('_transient_') . $like,
                    $wpdb->esc_like('_transient_timeout_') . $like
                )
            );
        }

        // Pending background sends.
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(QueueInterface::HOOK);
        }
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(QueueInterface::HOOK);
        }

        // Table names come from $wpdb->prefix plus fixed literals (no user input).
        foreach (['lidmo_rules', 'lidmo_send_log'] as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB -- DROP TABLE cannot be prepared; the identifier is a hardcoded literal from the list above plus $wpdb->prefix, and schema teardown at uninstall is intentional.
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$table}");
        }
    }
}
