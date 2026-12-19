<?php
/**
 * Fired when the plugin is deleted from the WordPress admin.
 *
 * Single-site cleanup (see Lidmo\Support\Uninstaller).
 *
 * @package Lidmo
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$lidmo_autoload = __DIR__ . '/vendor/autoload.php';

if ( file_exists( $lidmo_autoload ) ) {
	require_once $lidmo_autoload;

	\Lidmo\Support\Uninstaller::run();
	return;
}

// Autoloader missing (vendor/ stripped): minimal inline cleanup.
global $wpdb;

foreach ( array(
	'lidmo_api_key',
	'lidmo_webhook_secret',
	'lidmo_api_base_url',
	'lidmo_connection_state',
	'lidmo_webhook_state',
	'lidmo_webhook_endpoint_id',
	'lidmo_default_sender',
	'lidmo_custom_hooks',
	'lidmo_schema_version',
) as $lidmo_option ) {
	delete_option( $lidmo_option );
}
delete_transient( 'lidmo_templates' );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}lidmo_rules" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}lidmo_send_log" );
