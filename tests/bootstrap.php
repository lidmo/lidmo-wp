<?php
/**
 * Test bootstrap. Integration suite loads the WordPress test library;
 * the unit suite only needs the Composer autoloader (Brain Monkey).
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

$lidmo_args        = isset( $_SERVER['argv'] ) ? implode( ' ', $_SERVER['argv'] ) : '';
$lidmo_integration = false !== strpos( $lidmo_args, 'integration' );

if ( $lidmo_integration ) {
	$lidmo_tests_dir = getenv( 'WP_TESTS_DIR' );
	if ( ! $lidmo_tests_dir ) {
		$lidmo_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
	}

	if ( ! file_exists( $lidmo_tests_dir . '/includes/functions.php' ) ) {
		fwrite( STDERR, "WordPress test library not found in {$lidmo_tests_dir}. Run via `composer test:integration` (wp-env).\n" );
		exit( 1 );
	}

	require_once $lidmo_tests_dir . '/includes/functions.php';

	tests_add_filter(
		'muplugins_loaded',
		static function () {
			require dirname( __DIR__ ) . '/lidmo.php';
		}
	);

	require $lidmo_tests_dir . '/includes/bootstrap.php';
}
