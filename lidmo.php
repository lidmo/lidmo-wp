<?php
/**
 * Plugin Name:       Lidmo
 * Plugin URI:        https://github.com/lidmo/lidmo-wp
 * Description:       Connects your WordPress site to Lídmo to send WhatsApp messages.
 * Version:           0.1.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            Lídmo
 * Author URI:        https://lidmo.com.br
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lidmo
 * Domain Path:       /languages
 *
 * @package Lidmo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/vendor/autoload.php';

\Lidmo\Plugin::boot( __FILE__ );
