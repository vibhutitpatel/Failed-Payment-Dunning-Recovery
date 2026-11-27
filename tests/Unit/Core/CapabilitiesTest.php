<?php
/**
 * Capabilities tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Core;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Tests\Unit\Support\FakeRole;
use SmartPaymentRecovery\Tests\Unit\Support\FakeRoleNames;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Matrix, grant and revoke behaviour.
 */
class CapabilitiesTest extends TestCase {

	/**
	 * Roles by name.
	 *
	 * @var array<string, FakeRole>
	 */
	private $roles = array();

	/**
	 * Roles created through add_role.
	 *
	 * @var string[]
	 */
	private $added = array();

	/**
	 * Removed roles.
	 *
	 * @var string[]
	 */
	private $removed = array();

	/**
	 * Settings option value.
	 *
	 * @var mixed
	 */
	private $settings = array();

	/**
	 * Stub the role API against in-memory roles.
	 */
	protected function set_up() {
		parent::set_up();
		$this->roles    = array(
			'administrator' => new FakeRole( array( 'manage_options' => true ) ),
			'shop_manager'  => new FakeRole( array( 'edit_posts' => true ) ),
		);
		$this->added    = array();
		$this->removed  = array();
		$this->settings = array();

		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return 'wcspr_settings' === $name ? $this->settings : $fallback;
			}
		);
		Functions\when( 'get_role' )->alias(
			function ( $name ) {
				return $this->roles[ $name ] ?? null;
			}
		);
		Functions\when( 'add_role' )->alias(
			function ( $name, $display, $caps ) {
				$this->added[]        = $display;
				$this->roles[ $name ] = new FakeRole( $caps );
				return $this->roles[ $name ];
			}
		);
		Functions\when( 'remove_role' )->alias(
			function ( $name ) {
				$this->removed[] = $name;
				unset( $this->roles[ $name ] );
			}
		);
		Functions\when( 'wp_roles' )->alias(
			function () {
				return new FakeRoleNames( $this->role_names() );
			}
		);
	}

	/**
	 * Role names for the wp_roles() stub.
	 *
	 * @return array<string, string>
	 */
	public function role_names(): array {
		return array_combine( array_keys( $this->roles ), array_keys( $this->roles ) );
	}

	/**
	 * Wcspr capabilities held by a role, sorted.
	 *
	 * @param string $role Role name.
	 * @return string[]
	 */
	private function caps( string $role ): array {
		$caps = array_filter(
			array_keys( $this->roles[ $role ]->capabilities ),
			static function ( $c ) {
				return 0 === strpos( $c, 'wcspr_' );
			}
		);
		sort( $caps );
		return array_values( $caps );
	}

	/**
	 * Exact matrix.
	 */
	public function test_matrix_matches_spec() {
		$this->assertSame(
			array(
				'administrator' => array( 'wcspr_view_recovery', 'wcspr_manage_recovery', 'wcspr_manage_settings', 'wcspr_export_reports', 'wcspr_view_logs' ),
				'shop_manager'  => array( 'wcspr_view_recovery', 'wcspr_manage_recovery', 'wcspr_manage_settings', 'wcspr_export_reports' ),
				'wcspr_support' => array( 'wcspr_view_recovery' ),
			),
			Capabilities::matrix()
		);
	}

	/**
	 * Logs for shop managers only when enabled.
	 */
	public function test_shop_manager_gets_logs_only_when_enabled() {
		$this->assertNotContains( Capabilities::LOGS, Capabilities::matrix()['shop_manager'] );

		$this->settings = array( 'logs_for_shop_manager' => true );
		$this->assertContains( Capabilities::LOGS, Capabilities::matrix()['shop_manager'] );

		$this->settings = array( 'logs_for_shop_manager' => '' );
		$this->assertNotContains( Capabilities::LOGS, Capabilities::matrix()['shop_manager'] );
	}

	/**
	 * Only a real true or the string "1" counts as on; stray strings never do.
	 */
	public function test_stray_strings_are_not_enabled() {
		foreach ( array( 'no', 'yes', 'false', '0', '', 1, array( '1' ) ) as $value ) {
			$this->settings = array( 'logs_for_shop_manager' => $value );
			$this->assertFalse( Capabilities::setting_enabled( 'logs_for_shop_manager' ), var_export( $value, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		}

		foreach ( array( true, '1' ) as $value ) {
			$this->settings = array( 'logs_for_shop_manager' => $value );
			$this->assertTrue( Capabilities::setting_enabled( 'logs_for_shop_manager' ) );
		}
	}

	/**
	 * A non-array option falls back to defaults.
	 */
	public function test_non_array_settings_use_defaults() {
		$this->settings = 'garbage';
		$this->assertNotContains( Capabilities::LOGS, Capabilities::matrix()['shop_manager'] );
	}

	/**
	 * Filter output is sanitized.
	 */
	public function test_matrix_filter_cannot_add_unknown_caps() {
		Filters\expectApplied( 'wcspr_capability_matrix' )->once()->andReturn(
			array(
				'administrator' => array( 'manage_options', 'wcspr_made_up', 'wcspr_view_recovery', 5 ),
				'editor'        => array( 'wcspr_view_recovery' ),
				7               => array( 'wcspr_view_recovery' ),
				'bad'           => 'wcspr_view_recovery',
			)
		);

		$this->assertSame(
			array(
				'administrator' => array( 'wcspr_view_recovery' ),
				'editor'        => array( 'wcspr_view_recovery' ),
			),
			Capabilities::matrix()
		);
	}

	/**
	 * A non-array filter result falls back to the default matrix.
	 */
	public function test_matrix_filter_non_array_falls_back() {
		Filters\expectApplied( 'wcspr_capability_matrix' )->once()->andReturn( 'nope' );

		$this->assertArrayHasKey( 'administrator', Capabilities::matrix() );
	}

	/**
	 * Missing WooCommerce roles do not fatal.
	 */
	public function test_grant_skips_missing_roles() {
		unset( $this->roles['shop_manager'] );

		Capabilities::grant();

		$this->assertCount( 5, $this->caps( 'administrator' ) );
		$this->assertArrayNotHasKey( 'shop_manager', $this->roles );
	}

	/**
	 * Support role is created with read + view, translated name.
	 */
	public function test_grant_creates_support_role_once() {
		Capabilities::grant();
		Capabilities::grant();

		$this->assertSame( array( 'Payment Recovery Support' ), $this->added );
		$this->assertTrue( $this->roles['wcspr_support']->capabilities['read'] );
		$this->assertSame( array( 'wcspr_view_recovery' ), $this->caps( 'wcspr_support' ) );
	}

	/**
	 * Turning the logs setting off removes the capability again.
	 */
	public function test_grant_removes_logs_cap_when_setting_turned_off() {
		$this->settings = array( 'logs_for_shop_manager' => true );
		Capabilities::grant();
		$this->assertContains( Capabilities::LOGS, $this->caps( 'shop_manager' ) );

		$this->settings = array( 'logs_for_shop_manager' => false );
		Capabilities::grant();
		$this->assertNotContains( Capabilities::LOGS, $this->caps( 'shop_manager' ) );
		$this->assertContains( Capabilities::MANAGE, $this->caps( 'shop_manager' ) );
	}

	/**
	 * Revoke only removes wcspr_ capabilities and the support role.
	 */
	public function test_revoke_removes_only_wcspr_caps() {
		Capabilities::grant();

		Capabilities::revoke();

		$this->assertSame( array( 'manage_options' => true ), $this->roles['administrator']->capabilities );
		$this->assertSame( array( 'edit_posts' => true ), $this->roles['shop_manager']->capabilities );
		$this->assertSame( array( 'wcspr_support' ), $this->removed );
	}

	/**
	 * Pro-owned capabilities survive a Free revoke.
	 */
	public function test_revoke_keeps_pro_caps() {
		$this->roles['administrator']->add_cap( 'wcspr_pro_manage_license' );
		Capabilities::grant();

		Capabilities::revoke();

		$this->assertSame(
			array(
				'manage_options'           => true,
				'wcspr_pro_manage_license' => true,
			),
			$this->roles['administrator']->capabilities
		);
	}

	/**
	 * WooCommerce's WC_Admin::prevent_admin_access() redirects users without edit_posts, manage_woocommerce or
	 * view_admin_dashboard, so the support role gets view_admin_dashboard. No other role is touched.
	 */
	public function test_support_role_gets_admin_dashboard_access_only() {
		Capabilities::grant();
		Capabilities::grant();

		$this->assertTrue( $this->roles['wcspr_support']->capabilities['view_admin_dashboard'] );
		$this->assertArrayNotHasKey( 'view_admin_dashboard', $this->roles['administrator']->capabilities );
		$this->assertArrayNotHasKey( 'view_admin_dashboard', $this->roles['shop_manager']->capabilities );
	}

	/**
	 * The support role also gets the cap when it already existed before this version.
	 */
	public function test_existing_support_role_gets_admin_dashboard_access() {
		$this->roles['wcspr_support'] = new FakeRole(
			array(
				'read'                => true,
				'wcspr_view_recovery' => true,
			)
		);

		Capabilities::grant();

		$this->assertSame( array(), $this->added );
		$this->assertTrue( $this->roles['wcspr_support']->capabilities['view_admin_dashboard'] );
	}

	/**
	 * Revoke removes view_admin_dashboard from the support role only; another role that holds it keeps it.
	 */
	public function test_revoke_removes_admin_dashboard_access_from_support_role_only() {
		$this->roles['editor'] = new FakeRole( array( 'view_admin_dashboard' => true ) );
		Capabilities::grant();
		$support = $this->roles['wcspr_support'];

		Capabilities::revoke();

		$this->assertArrayNotHasKey( 'view_admin_dashboard', $support->capabilities );
		$this->assertSame( array( 'view_admin_dashboard' => true ), $this->roles['editor']->capabilities );
		$this->assertSame( array( 'wcspr_support' ), $this->removed );
	}
}
