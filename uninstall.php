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

require_once __DIR__ . '/vendor/autoload.php';

\Lidmo\Support\Uninstaller::run();
