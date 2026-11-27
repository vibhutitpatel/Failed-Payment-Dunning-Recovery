<?php
/**
 * Base class for integration tests when WordPress is not loaded.
 *
 * With the WP test suite loaded, tests/Integration/bootstrap.php aliases this name to WP_UnitTestCase
 * before the autoloader gets here, so this file is only used to skip.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Integration;

use Yoast\PHPUnitPolyfills\TestCases\TestCase as PolyfillTestCase;

/**
 * Skips every test because the WordPress test suite is not loaded.
 */
abstract class IntegrationTestCase extends PolyfillTestCase {

	/**
	 * Skip when WordPress is not available.
	 */
	protected function set_up() {
		parent::set_up();
		$this->markTestSkipped( 'WP_TESTS_DIR not set or the WordPress test suite did not load.' );
	}
}
