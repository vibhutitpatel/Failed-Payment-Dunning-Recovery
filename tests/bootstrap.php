<?php
/**
 * PHPUnit bootstrap for unit tests (no WordPress loaded).
 *
 * @package SmartPaymentRecovery
 */

// Composer autoloader.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Integration tests load the WordPress test suite only when WP_TESTS_DIR is set.
if ( getenv( 'WP_TESTS_DIR' ) ) {
	require_once __DIR__ . '/Integration/bootstrap.php';
}
