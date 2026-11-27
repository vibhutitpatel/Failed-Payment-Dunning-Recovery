<?php
/**
 * RoleSync tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Core;

use Brain\Monkey\Actions;
use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Core\RoleSync;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers re-granting capabilities after WooCommerce installs its roles.
 */
class RoleSyncTest extends TestCase {

	/**
	 * Hooks woocommerce_installed, which WC_Install::install() fires after create_roles().
	 */
	public function test_hooks_woocommerce_installed() {
		$subject = new RoleSync(
			static function () {}
		);
		$this->assertInstanceOf( Registrable::class, $subject );

		Actions\expectAdded( 'woocommerce_installed' )->once()->with( array( $subject, 'on_woocommerce_installed' ), 10, 0 );

		$subject->register();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * The handler re-runs the grant callback each time WooCommerce installs or updates.
	 */
	public function test_handler_runs_grant() {
		$calls   = 0;
		$subject = new RoleSync(
			static function () use ( &$calls ) {
				++$calls;
			}
		);

		$subject->on_woocommerce_installed();
		$subject->on_woocommerce_installed();

		$this->assertSame( 2, $calls );
	}

	/**
	 * Without a callback the production grant is Capabilities::grant().
	 */
	public function test_defaults_to_capabilities_grant() {
		$grant = new \ReflectionProperty( RoleSync::class, 'grant' );
		$grant->setAccessible( true );

		$this->assertSame( array( \SmartPaymentRecovery\Core\Capabilities::class, 'grant' ), $grant->getValue( new RoleSync() ) );
	}
}
