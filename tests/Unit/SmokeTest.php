<?php
/**
 * Harness smoke test.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit;

/**
 * Verifies the unit harness runs without WordPress loaded.
 */
class SmokeTest extends TestCase {

	/**
	 * The harness runs and WordPress is not loaded.
	 */
	public function test_harness_runs() {
		$this->assertTrue( true );
		$this->assertFalse( function_exists( 'get_option' ) );
		$this->assertSame( 'Hello', __( 'Hello', 'smart-payment-recovery' ) );
	}
}
