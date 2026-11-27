<?php
/**
 * Base class for integration tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Integration;

use Yoast\PHPUnitPolyfills\TestCases\TestCase as PolyfillTestCase;

/**
 * Skips every test when the WordPress test suite is not loaded.
 */
abstract class IntegrationTestCase extends PolyfillTestCase {

	/**
	 * Skip when WordPress is not available.
	 */
	protected function set_up() {
		parent::set_up();
		if ( ! function_exists( 'add_action' ) || ! defined( 'ABSPATH' ) ) {
			$this->markTestSkipped( 'WP_TESTS_DIR not set' );
		}
	}
}
