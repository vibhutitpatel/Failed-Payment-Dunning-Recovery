<?php
/**
 * Plugin boot tests.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Tests install a fake wpdb global.

namespace SmartPaymentRecovery\Tests\Unit\Core;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use SmartPaymentRecovery\Admin\RequirementsNotice;
use SmartPaymentRecovery\Core\Container;
use SmartPaymentRecovery\Core\Plugin;
use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Core\Requirements;
use SmartPaymentRecovery\Database\Migrator;
use SmartPaymentRecovery\Database\SiteInitializer;
use SmartPaymentRecovery\Logging\FallbackLogger;
use SmartPaymentRecovery\Logging\Logger;
use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Tests\Unit\Support\FakeEnvironment;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers idempotent boot and service registration.
 */
class PluginTest extends TestCase {

	/**
	 * Registrable service ids expected today.
	 *
	 * @var string[]
	 */
	private const REGISTRABLE = array( 'requirements.notice', 'migrator', 'site.initializer', 'role.sync', 'retention', 'settings', 'admin.menu' );

	/**
	 * Previous wpdb global.
	 *
	 * @var mixed
	 */
	private $old_wpdb;

	/**
	 * Provide a fake wpdb.
	 */
	protected function set_up() {
		parent::set_up();
		$this->old_wpdb  = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = \Mockery::mock( 'wpdb' );
		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'is_admin' )->justReturn( false );
	}

	/**
	 * Restore wpdb.
	 */
	protected function tear_down() {
		if ( null === $this->old_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->old_wpdb;
		}
		parent::tear_down();
	}

	/**
	 * Two boots register each Registrable once and fire the hook once.
	 */
	public function test_boot_registers_each_registrable_once() {
		$requirements = new Requirements( new FakeEnvironment() );
		$plugin       = new Plugin();

		Actions\expectAdded( 'admin_notices' )->once();
		Actions\expectAdded( 'admin_init' )->twice();
		Actions\expectAdded( 'wp_initialize_site' )->once();
		Actions\expectDone( 'wcspr_booted' )->once()->with( $plugin->container() );

		$plugin->boot( $requirements );
		$plugin->boot( $requirements );

		$this->assertSame( $requirements, $plugin->container()->get( 'requirements' ) );
		$this->assertInstanceOf( RequirementsNotice::class, $plugin->container()->get( 'requirements.notice' ) );
		$this->assertInstanceOf( Migrator::class, $plugin->container()->get( 'migrator' ) );
		$this->assertInstanceOf( SiteInitializer::class, $plugin->container()->get( 'site.initializer' ) );
		$this->assertInstanceOf( Container::class, $plugin->container() );
	}

	/**
	 * The logger minimum level and retention days come from the stored settings.
	 */
	public function test_logger_and_retention_use_stored_settings() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'log_level'      => 'error',
				'retention_days' => 90,
			)
		);
		$plugin = new Plugin();
		$plugin->boot( new Requirements( new FakeEnvironment() ) );

		$level = new \ReflectionProperty( Logger::class, 'min_level' );
		$level->setAccessible( true );
		$days = new \ReflectionProperty( \SmartPaymentRecovery\Logging\RetentionCleanup::class, 'retention_days' );
		$days->setAccessible( true );

		$this->assertSame( 'error', $level->getValue( $plugin->container()->get( 'logger' ) ) );
		$this->assertSame( 90, $days->getValue( $plugin->container()->get( 'retention' ) ) );
		$this->assertInstanceOf( \SmartPaymentRecovery\Admin\Settings::class, $plugin->container()->get( 'settings' ) );
	}

	/**
	 * Registrable services are Registrable; plain services are not treated as such.
	 */
	public function test_only_registrable_services_are_registrable() {
		$plugin = new Plugin();
		$plugin->boot( new Requirements( new FakeEnvironment() ) );

		foreach ( self::REGISTRABLE as $id ) {
			$this->assertInstanceOf( Registrable::class, $plugin->container()->get( $id ), $id );
		}

		foreach ( array( 'requirements', 'logger' ) as $id ) {
			$this->assertNotInstanceOf( Registrable::class, $plugin->container()->get( $id ), $id );
		}

		$this->assertInstanceOf( LoggerInterface::class, $plugin->container()->get( 'logger' ) );
		$this->assertInstanceOf( Logger::class, $plugin->container()->get( 'logger' ) );
		$this->assertInstanceOf( FallbackLogger::class, $plugin->container()->get( 'logger.fallback' ) );
	}

	/**
	 * By the time wcspr_booted fires, every registration hook is already added.
	 */
	public function test_booted_fires_after_registration() {
		$plugin  = new Plugin();
		$seen    = null;
		$checked = false;

		Actions\expectDone( 'wcspr_booted' )->once()->whenHappen(
			function () use ( $plugin, &$seen, &$checked ) {
				$checked = true;
				$seen    = array(
					'notice'   => has_action( 'admin_notices', array( $plugin->container()->get( 'requirements.notice' ), 'render' ) ),
					'migrate'  => has_action( 'admin_init', array( $plugin->container()->get( 'migrator' ), 'handle_admin_init' ) ),
					'new_site' => has_action( 'wp_initialize_site', array( $plugin->container()->get( 'site.initializer' ), 'on_new_site' ) ),
					'wc_roles' => has_action( 'woocommerce_installed', array( $plugin->container()->get( 'role.sync' ), 'on_woocommerce_installed' ) ),
				);
			}
		);

		$plugin->boot( new Requirements( new FakeEnvironment() ) );

		$this->assertTrue( $checked, 'wcspr_booted did not fire.' );
		foreach ( $seen as $name => $priority ) {
			$this->assertNotFalse( $priority, "Hook for $name was not added before wcspr_booted." );
		}
	}

	/**
	 * A service that fails to build leaves the plugin unbooted, and a later boot can succeed.
	 */
	public function test_failed_boot_does_not_mark_booted_and_can_be_retried() {
		$requirements = new Requirements( new FakeEnvironment() );
		$plugin       = new Plugin();

		unset( $GLOBALS['wpdb'] );

		Actions\expectDone( 'wcspr_booted' )->once();
		Actions\expectAdded( 'admin_notices' )->once();
		Actions\expectAdded( 'admin_init' )->twice();
		Actions\expectAdded( 'wp_initialize_site' )->once();

		try {
			$plugin->boot( $requirements );
			$this->fail( 'boot() should have thrown while wpdb is unavailable.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wpdb', $e->getMessage() );
		}

		$GLOBALS['wpdb'] = \Mockery::mock( 'wpdb' );

		$plugin->boot( $requirements );
		$plugin->boot( $requirements );

		$this->assertInstanceOf( Migrator::class, $plugin->container()->get( 'migrator' ) );
	}

	/**
	 * A register() that throws leaves the plugin unbooted. Retry skips services already registered and then fires wcspr_booted once.
	 */
	public function test_register_failure_is_not_booted_and_retry_does_not_reregister() {
		$requirements = new Requirements( new FakeEnvironment() );
		$plugin       = new Plugin();
		$fail         = true;
		$booted_fired = 0;

		// Registration order: requirements.notice, migrator (throws first time), site.initializer.
		Actions\expectAdded( 'admin_notices' )->once();
		Actions\expectAdded( 'wp_initialize_site' )->once();
		Actions\expectAdded( 'admin_init' )->times( 3 )->whenHappen(
			static function () use ( &$fail ) {
				if ( $fail ) {
					throw new \RuntimeException( 'register failed' );
				}
			}
		);
		Actions\expectDone( 'wcspr_booted' )->once()->whenHappen(
			static function () use ( &$booted_fired ) {
				++$booted_fired;
			}
		);

		try {
			$plugin->boot( $requirements );
			$this->fail( 'boot() should have thrown from register().' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'register failed', $e->getMessage() );
		}

		$this->assertSame( 0, $booted_fired, 'wcspr_booted must not fire after a failed boot.' );

		$fail = false;
		$plugin->boot( $requirements );
		$plugin->boot( $requirements );

		$this->assertSame( 1, $booted_fired );
	}

	/**
	 * In the admin, boot registers the menu and asset hooks on the shared menu service.
	 */
	public function test_boot_registers_admin_menu_in_admin() {
		Functions\when( 'is_admin' )->justReturn( true );
		$plugin = new Plugin();

		$plugin->boot( new Requirements( new FakeEnvironment() ) );

		$menu = $plugin->container()->get( 'admin.menu' );
		$this->assertInstanceOf( \SmartPaymentRecovery\Admin\Menu::class, $menu );
		$this->assertNotFalse( has_action( 'admin_menu', array( $menu, 'add_menu' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $menu, 'enqueue_assets' ) ) );
	}

	/**
	 * Outside the admin, the menu service adds no hooks.
	 */
	public function test_boot_adds_no_menu_hooks_outside_admin() {
		$plugin = new Plugin();

		$plugin->boot( new Requirements( new FakeEnvironment() ) );

		$menu = $plugin->container()->get( 'admin.menu' );
		$this->assertFalse( has_action( 'admin_menu', array( $menu, 'add_menu' ) ) );
	}

	/**
	 * The shared instance is stable.
	 */
	public function test_instance_is_shared() {
		$this->assertSame( Plugin::instance(), Plugin::instance() );
	}
}
