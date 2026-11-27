<?php
/**
 * Bootstrap for integration tests. Loads the WP test suite only when WP_TESTS_DIR is set.
 *
 * Optional env: WC_PLUGIN_FILE, the path to woocommerce.php. When unset, only this plugin is loaded
 * (its requirements gate then keeps it from booting, which the activation tests do not need).
 *
 * @package SmartPaymentRecovery
 */

// Composer autoloader.
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$spr_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( $spr_tests_dir && file_exists( $spr_tests_dir . '/includes/functions.php' ) ) {
	require_once $spr_tests_dir . '/includes/functions.php';

	tests_add_filter(
		'muplugins_loaded',
		static function () {
			$wc_file = getenv( 'WC_PLUGIN_FILE' );

			if ( $wc_file && is_readable( $wc_file ) ) {
				require_once $wc_file;
			}

			require_once dirname( __DIR__, 2 ) . '/plugins/smart-payment-recovery/smart-payment-recovery.php';
		}
	);

	require_once $spr_tests_dir . '/includes/bootstrap.php';

	// With WordPress loaded, integration tests get the real WP_UnitTestCase (factories, rollbacks).
	// Without it the autoloaded skipping base class is used instead.
	if ( class_exists( 'WP_UnitTestCase' ) ) {
		class_alias( 'WP_UnitTestCase', 'SmartPaymentRecovery\Tests\Integration\IntegrationTestCase' );
	}
}
