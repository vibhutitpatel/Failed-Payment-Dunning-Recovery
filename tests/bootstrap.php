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
} else {
	// Unit tests run without WordPress or the plugin main file, so provide the constants they would define.
	// ABSPATH points at vendor/, where no wp-admin files exist, so an unstubbed wp-admin require fails loudly.
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/../vendor/' );
	}
	if ( ! defined( 'WCSPR_PATH' ) ) {
		define( 'WCSPR_PATH', dirname( __DIR__ ) . '/plugins/smart-payment-recovery/' );
	}
	if ( ! defined( 'WCSPR_URL' ) ) {
		define( 'WCSPR_URL', 'https://example.test/wp-content/plugins/smart-payment-recovery/' );
	}
	if ( ! defined( 'WCSPR_VERSION' ) ) {
		define( 'WCSPR_VERSION', '0.0.0-test' );
	}
}
