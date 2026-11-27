<?php
/**
 * SiteInitializer tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Database;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Database\SiteInitializer;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers provisioning of sites created while the plugin is network-active.
 */
class SiteInitializerTest extends TestCase {

	/**
	 * Blog ids passed to the provisioner.
	 *
	 * @var int[]
	 */
	private $provisioned = array();

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->provisioned = array();
		if ( ! defined( 'WCSPR_FILE' ) ) {
			define( 'WCSPR_FILE', '/plugins/smart-payment-recovery/smart-payment-recovery.php' );
		}
		Functions\when( 'plugin_basename' )->justReturn( 'smart-payment-recovery/smart-payment-recovery.php' );
	}

	/**
	 * Build the subject.
	 *
	 * @return SiteInitializer
	 */
	private function subject(): SiteInitializer {
		return new SiteInitializer(
			function ( int $blog_id ) {
				$this->provisioned[] = $blog_id;
			}
		);
	}

	/**
	 * Hooks wp_initialize_site.
	 */
	public function test_hooks_wp_initialize_site() {
		$subject = $this->subject();
		$this->assertInstanceOf( Registrable::class, $subject );

		Actions\expectAdded( 'wp_initialize_site' )->once()->with( array( $subject, 'on_new_site' ), 10, 1 );
		$subject->register();
	}

	/**
	 * Network-active plugin provisions the new site.
	 */
	public function test_provisions_new_site_when_network_active() {
		Functions\expect( 'is_plugin_active_for_network' )
			->once()
			->with( 'smart-payment-recovery/smart-payment-recovery.php' )
			->andReturn( true );

		$this->subject()->on_new_site( (object) array( 'blog_id' => '7' ) );

		$this->assertSame( array( 7 ), $this->provisioned );
	}

	/**
	 * Not network-active: nothing happens.
	 */
	public function test_ignores_new_site_when_not_network_active() {
		Functions\expect( 'is_plugin_active_for_network' )->once()->andReturn( false );

		$this->subject()->on_new_site( (object) array( 'blog_id' => 7 ) );

		$this->assertSame( array(), $this->provisioned );
	}
}
