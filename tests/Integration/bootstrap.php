<?php
/**
 * Bootstrap for integration tests. Loads the WP test suite only when WP_TESTS_DIR is set.
 *
 * @package SmartPaymentRecovery
 */

// Composer autoloader.
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$spr_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( $spr_tests_dir && file_exists( $spr_tests_dir . '/includes/functions.php' ) ) {
	require_once $spr_tests_dir . '/includes/functions.php';
	require_once $spr_tests_dir . '/includes/bootstrap.php';
}
