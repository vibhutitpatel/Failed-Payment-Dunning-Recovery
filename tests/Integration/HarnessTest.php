<?php
/**
 * Integration harness test.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Integration;

/**
 * Runs only when the WordPress test suite is loaded.
 */
class HarnessTest extends IntegrationTestCase {

	/**
	 * WordPress is loaded.
	 */
	public function test_wordpress_is_loaded() {
		$this->assertTrue( function_exists( 'get_option' ) );
	}
}
