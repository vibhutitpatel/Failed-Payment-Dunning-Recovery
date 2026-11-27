<?php
/**
 * Admin tabs tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Admin\Tabs;
use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers the tab map, the filter safety rules and the current-tab fallback.
 */
class TabsTest extends TestCase {

	/**
	 * Temp files created by a test.
	 *
	 * @var string[]
	 */
	private $temp_files = array();

	/**
	 * Stub the sanitizers and a pass-through filter.
	 */
	protected function set_up() {
		parent::set_up();
		Functions\when( 'wp_unslash' )->alias(
			static function ( $value ) {
				return is_string( $value ) ? stripslashes( $value ) : $value;
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'current_user_can' )->justReturn( true );
	}

	/**
	 * Remove temp files.
	 */
	protected function tear_down() {
		foreach ( $this->temp_files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		parent::tear_down();
	}

	/**
	 * Make the filter return an extra tab list.
	 *
	 * @param array $extra Entries merged after the built-ins.
	 */
	private function filter_adds( array $extra ): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $extra ) {
				return 'wcspr_admin_tabs' === $hook ? array_merge( $value, $extra ) : $value;
			}
		);
	}

	/**
	 * A valid template path inside the plugin.
	 *
	 * @return string
	 */
	private function inside_template(): string {
		return WCSPR_PATH . 'templates/admin/tab-dashboard.php';
	}

	/**
	 * Built-in tabs, order and capabilities.
	 */
	public function test_built_in_tabs_in_order_with_capabilities() {
		$tabs = Tabs::all();

		$this->assertSame( array( 'dashboard', 'settings', 'logs' ), array_keys( $tabs ) );
		$this->assertSame( Capabilities::VIEW, $tabs['dashboard']['cap'] );
		$this->assertSame( Capabilities::SETTINGS, $tabs['settings']['cap'] );
		$this->assertSame( Capabilities::LOGS, $tabs['logs']['cap'] );
	}

	/**
	 * A forbidden tab falls back to the first tab the user may view.
	 */
	public function test_current_tab_falls_back_when_forbidden() {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return Capabilities::VIEW === $cap;
			}
		);

		$this->assertSame( 'dashboard', Tabs::current( array( 'tab' => 'settings' ) ) );
		$this->assertSame( 'dashboard', Tabs::current( array( 'tab' => 'logs' ) ) );
	}

	/**
	 * A permitted tab is returned as requested.
	 */
	public function test_current_tab_returns_permitted_request() {
		$this->assertSame( 'logs', Tabs::current( array( 'tab' => 'logs' ) ) );
	}

	/**
	 * The first permitted tab is used when the requested one is forbidden and the dashboard is too.
	 */
	public function test_fallback_is_first_permitted_tab() {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return Capabilities::LOGS === $cap;
			}
		);

		$this->assertSame( 'logs', Tabs::current( array( 'tab' => 'settings' ) ) );
	}

	/**
	 * A hostile or unknown tab parameter is sanitized and then ignored.
	 */
	public function test_unknown_tab_param_sanitized() {
		$this->assertSame( 'dashboard', Tabs::current( array( 'tab' => '<script>alert(1)</script>' ) ) );
		$this->assertSame( 'dashboard', Tabs::current( array( 'tab' => array( 'logs' ) ) ) );
		$this->assertSame( 'dashboard', Tabs::current( array() ) );
		$this->assertSame( 'logs', Tabs::current( array( 'tab' => 'LOGS\\' ) ) );
	}

	/**
	 * A filtered tab whose template lies outside the plugin templates folder is dropped.
	 */
	public function test_filtered_tab_with_template_outside_plugin_is_dropped() {
		$outside            = tempnam( sys_get_temp_dir(), 'wcspr' );
		$this->temp_files[] = $outside;

		$this->filter_adds(
			array(
				'evil'      => array(
					'label'    => 'Evil',
					'cap'      => Capabilities::VIEW,
					'template' => $outside,
				),
				'traversal' => array(
					'label'    => 'Traversal',
					'cap'      => Capabilities::VIEW,
					'template' => WCSPR_PATH . 'templates/../smart-payment-recovery.php',
				),
				'missing'   => array(
					'label'    => 'Missing',
					'cap'      => Capabilities::VIEW,
					'template' => WCSPR_PATH . 'templates/admin/does-not-exist.php',
				),
				'sibling'   => array(
					'label'    => 'Sibling',
					'cap'      => Capabilities::VIEW,
					'template' => WCSPR_PATH . 'templates',
				),
			)
		);

		$this->assertSame( array( 'dashboard', 'settings', 'logs' ), array_keys( Tabs::all() ) );
	}

	/**
	 * Malformed entries are dropped; a valid entry is appended after the built-ins.
	 */
	public function test_malformed_entries_dropped_and_valid_one_appended() {
		$template = $this->inside_template();

		$this->filter_adds(
			array(
				'Bad Slug' => array(
					'label'    => 'x',
					'cap'      => Capabilities::VIEW,
					'template' => $template,
				),
				'nocap'    => array(
					'label'    => 'x',
					'template' => $template,
				),
				'emptycap' => array(
					'label'    => 'x',
					'cap'      => '',
					'template' => $template,
				),
				'arraycap' => array(
					'label'    => 'x',
					'cap'      => array( 'a' ),
					'template' => $template,
				),
				'nolabel'  => array(
					'label'    => array( 'x' ),
					'cap'      => Capabilities::VIEW,
					'template' => $template,
				),
				'notarray' => 'string',
				'extra'    => array(
					'label'    => 'Extra',
					'cap'      => Capabilities::VIEW,
					'template' => $template,
					'unknown'  => 'dropped',
				),
			)
		);

		$tabs = Tabs::all();

		$this->assertSame( array( 'dashboard', 'settings', 'logs', 'extra' ), array_keys( $tabs ) );
		$this->assertSame( array( 'label', 'cap', 'template' ), array_keys( $tabs['extra'] ) );
	}

	/**
	 * A filter cannot replace a built-in tab or break the built-in order.
	 */
	public function test_filter_cannot_override_built_in_tab() {
		$this->filter_adds(
			array(
				'settings' => array(
					'label'    => 'Hijacked',
					'cap'      => 'read',
					'template' => $this->inside_template(),
				),
			)
		);

		$tabs = Tabs::all();

		$this->assertSame( Capabilities::SETTINGS, $tabs['settings']['cap'] );
		$this->assertNotSame( 'Hijacked', $tabs['settings']['label'] );
	}

	/**
	 * A filter returning a non-array leaves the built-ins untouched.
	 */
	public function test_non_array_filter_result_is_ignored() {
		Functions\when( 'apply_filters' )->justReturn( 'nope' );

		$this->assertSame( array( 'dashboard', 'settings', 'logs' ), array_keys( Tabs::all() ) );
	}

	/**
	 * A template path containing a NUL byte is dropped before realpath() sees it.
	 */
	public function test_template_with_nul_byte_is_dropped() {
		$this->filter_adds(
			array(
				'extra' => array(
					'label'    => 'Extra',
					'cap'      => 'wcspr_view_recovery',
					'template' => $this->inside_template() . "\0.txt",
				),
			)
		);

		$this->assertArrayNotHasKey( 'extra', Tabs::all() );
	}
}
