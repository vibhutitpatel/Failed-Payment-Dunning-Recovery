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
		$this->assertFalse( class_exists( 'WP_Query', false ) );
		$this->assertSame( 'Hello', __( 'Hello', 'smart-payment-recovery' ) );
	}
}
