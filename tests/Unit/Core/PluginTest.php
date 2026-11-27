<?php
/**
 * Plugin boot tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Core;

use Brain\Monkey\Actions;
use SmartPaymentRecovery\Admin\RequirementsNotice;
use SmartPaymentRecovery\Core\Container;
use SmartPaymentRecovery\Core\Plugin;
use SmartPaymentRecovery\Core\Requirements;
use SmartPaymentRecovery\Tests\Unit\Support\FakeEnvironment;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers idempotent boot and service registration.
 */
class PluginTest extends TestCase {

	/**
	 * Two boots register each Registrable once and fire the hook once.
	 */
	public function test_boot_registers_each_registrable_once() {
		$requirements = new Requirements( new FakeEnvironment() );
		$plugin       = new Plugin();

		Actions\expectAdded( 'admin_notices' )->once();
		Actions\expectDone( 'wcspr_booted' )->once()->with( $plugin->container() );

		$plugin->boot( $requirements );
		$plugin->boot( $requirements );

		$this->assertSame( $requirements, $plugin->container()->get( 'requirements' ) );
		$this->assertInstanceOf( RequirementsNotice::class, $plugin->container()->get( 'requirements.notice' ) );
		$this->assertInstanceOf( Container::class, $plugin->container() );
	}

	/**
	 * The shared instance is stable.
	 */
	public function test_instance_is_shared() {
		$this->assertSame( Plugin::instance(), Plugin::instance() );
	}
}
