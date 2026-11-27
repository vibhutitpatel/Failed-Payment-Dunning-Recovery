<?php
/**
 * Requirements gate tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Core;

use SmartPaymentRecovery\Core\Requirements;
use SmartPaymentRecovery\Tests\Unit\Support\FakeEnvironment;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers hard and soft requirement failures.
 */
class RequirementsTest extends TestCase {

	/**
	 * Everything met.
	 */
	public function test_boots_when_all_met() {
		$requirements = new Requirements( new FakeEnvironment() );

		$this->assertTrue( $requirements->can_boot() );
		$this->assertSame( array(), $requirements->hard_failures() );
		$this->assertSame( array(), $requirements->soft_failures() );
	}

	/**
	 * Old PHP blocks boot.
	 */
	public function test_php_too_old_is_hard_failure() {
		$requirements = new Requirements( new FakeEnvironment( array( 'php' => '7.3.33' ) ) );

		$this->assertFalse( $requirements->can_boot() );
		$this->assertCount( 1, $requirements->hard_failures() );
	}

	/**
	 * Old WordPress blocks boot.
	 */
	public function test_wp_too_old_is_hard_failure() {
		$requirements = new Requirements( new FakeEnvironment( array( 'wp' => '6.4.5' ) ) );

		$this->assertFalse( $requirements->can_boot() );
		$this->assertCount( 1, $requirements->hard_failures() );
	}

	/**
	 * Missing WooCommerce blocks boot.
	 */
	public function test_woocommerce_inactive_is_hard_failure() {
		$requirements = new Requirements( new FakeEnvironment( array( 'wc' => null ) ) );

		$this->assertFalse( $requirements->can_boot() );
		$this->assertCount( 1, $requirements->hard_failures() );
	}

	/**
	 * Missing Subscriptions only warns.
	 */
	public function test_subscriptions_inactive_is_soft_failure() {
		$requirements = new Requirements( new FakeEnvironment( array( 'wcs' => false ) ) );

		$this->assertTrue( $requirements->can_boot() );
		$this->assertSame( array(), $requirements->hard_failures() );
		$this->assertCount( 1, $requirements->soft_failures() );
	}

	/**
	 * Pre-release suffixes do not break the comparison.
	 */
	public function test_wp_prerelease_version_compares_correctly() {
		$requirements = new Requirements( new FakeEnvironment( array( 'wp' => '6.5-RC1' ) ) );

		$this->assertTrue( $requirements->can_boot() );
		$this->assertSame( array(), $requirements->hard_failures() );
	}

	/**
	 * Pre-release of an older version is still too old.
	 */
	public function test_wp_older_prerelease_is_hard_failure() {
		$requirements = new Requirements( new FakeEnvironment( array( 'wp' => '6.4-beta2' ) ) );

		$this->assertFalse( $requirements->can_boot() );
	}
}
