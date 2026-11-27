<?php
/**
 * Settings tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Admin;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use SmartPaymentRecovery\Admin\Settings;
use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Validation, defaults, hooks and field rendering.
 */
class SettingsTest extends TestCase {

	/**
	 * Stored option value.
	 *
	 * @var mixed
	 */
	private $stored = false;

	/**
	 * Settings errors raised, as code strings.
	 *
	 * @var string[]
	 */
	private $errors = array();

	/**
	 * Number of times the cap re-grant callback ran.
	 *
	 * @var int
	 */
	private $grants = 0;

	/**
	 * Whether the current user has manage_options.
	 *
	 * @var bool
	 */
	private $is_admin = true;

	/**
	 * Stub WordPress functions against in-memory state.
	 */
	protected function set_up() {
		parent::set_up();
		$this->stored   = false;
		$this->errors   = array();
		$this->grants   = 0;
		$this->is_admin = true;

		Functions\when( 'current_user_can' )->alias(
			function ( $cap ) {
				return 'manage_options' === $cap && $this->is_admin;
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return false === $this->stored ? $fallback : $this->stored;
			}
		);
		Functions\when( 'wp_parse_url' )->alias(
			static function ( $url, $component = -1 ) {
				return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			}
		);
		Functions\when( 'add_settings_error' )->alias(
			function ( $setting, $code, $message, $type = 'error' ) {
				$this->errors[] = $code;
				unset( $setting, $message, $type );
			}
		);
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				unset( $hook );
				return $value;
			}
		);
	}

	/**
	 * Build the subject with a counting re-grant callback.
	 *
	 * @return Settings
	 */
	private function settings(): Settings {
		return new Settings(
			function () {
				++$this->grants;
			}
		);
	}

	/**
	 * Test: defaults.
	 */
	public function test_defaults() {
		$this->assertSame(
			array(
				'log_level'                => 'warning',
				'retention_days'           => 30,
				'reminder_days'            => 3,
				'final_notice_days'        => 7,
				'recovery_window_days'     => 14,
				'delete_data_on_uninstall' => false,
				'logs_for_shop_manager'    => false,
			),
			$this->settings()->defaults()
		);
		$this->assertSame( 'warning', $this->settings()->get( 'log_level' ) );
		$this->assertSame( Capabilities::SETTINGS_OPTION, Settings::OPTION );
	}

	/**
	 * Test: get works before admin init and unknown key is null.
	 */
	public function test_get_works_before_admin_init_and_unknown_key_is_null() {
		$this->stored = 'garbage';
		$this->assertSame( 30, $this->settings()->get( 'retention_days' ) );
		$this->assertNull( $this->settings()->get( 'nope' ) );
		$this->assertSame( array_keys( $this->settings()->defaults() ), array_keys( $this->settings()->all() ) );
	}

	/**
	 * Data-driven case.
	 *
	 * @dataProvider retention_provider
	 *
	 * @param mixed $input    Submitted value.
	 * @param int   $expected Stored value.
	 * @param int   $errors   Settings errors expected.
	 */
	public function test_retention_clamped( $input, int $expected, int $errors ) {
		$result = $this->settings()->sanitize( array( 'retention_days' => $input ) );

		$this->assertSame( $expected, $result['retention_days'] );
		$this->assertCount( $errors, $this->errors );
	}

	/**
	 * Cases for test_retention_clamped.
	 *
	 * @return array<string, array<mixed>>
	 */
	public function retention_provider(): array {
		return array(
			'zero'      => array( '0', 1, 1 ),
			'negative'  => array( '-5', 1, 1 ),
			'too large' => array( '99999', 3650, 1 ),
			'valid'     => array( '45', 45, 0 ),
			'upper'     => array( '3650', 3650, 0 ),
			'text'      => array( 'abc', 30, 1 ),
			'array'     => array( array( '1' ), 30, 1 ),
		);
	}

	/**
	 * Delay defaults are 3, 7 and 14 days.
	 */
	public function test_delay_defaults() {
		$this->assertSame( 3, $this->settings()->get( 'reminder_days' ) );
		$this->assertSame( 7, $this->settings()->get( 'final_notice_days' ) );
		$this->assertSame( 14, $this->settings()->get( 'recovery_window_days' ) );
	}

	/**
	 * Review: reminder < final < window is enforced; a violation keeps all three previous values.
	 */
	public function test_settings_delays_ordering_enforced() {
		$this->stored = array(
			'reminder_days'        => 2,
			'final_notice_days'    => 5,
			'recovery_window_days' => 10,
		);

		$result = $this->settings()->sanitize(
			array(
				'reminder_days'        => '8',
				'final_notice_days'    => '6',
				'recovery_window_days' => '30',
			)
		);

		$this->assertSame( 2, $result['reminder_days'] );
		$this->assertSame( 5, $result['final_notice_days'] );
		$this->assertSame( 10, $result['recovery_window_days'] );
		$this->assertSame( array( 'wcspr_delay_order' ), $this->errors );
	}

	/**
	 * Equal values also violate the strict ordering, and a partial submission is checked against stored values.
	 */
	public function test_settings_delays_equal_and_partial_violations() {
		$result = $this->settings()->sanitize(
			array(
				'reminder_days'        => '7',
				'final_notice_days'    => '7',
				'recovery_window_days' => '14',
			)
		);
		$this->assertSame( 3, $result['reminder_days'] );
		$this->assertSame( array( 'wcspr_delay_order' ), $this->errors );

		$this->errors = array();
		$result       = $this->settings()->sanitize( array( 'recovery_window_days' => '5' ) );
		$this->assertSame( 14, $result['recovery_window_days'] );
		$this->assertSame( array( 'wcspr_delay_order' ), $this->errors );
	}

	/**
	 * Out-of-range values are clamped to 1-90 with one range error, then ordering is checked.
	 */
	public function test_settings_delays_clamped() {
		$result = $this->settings()->sanitize(
			array(
				'reminder_days'        => '0',
				'final_notice_days'    => '7',
				'recovery_window_days' => '500',
			)
		);

		$this->assertSame( 1, $result['reminder_days'] );
		$this->assertSame( 7, $result['final_notice_days'] );
		$this->assertSame( 90, $result['recovery_window_days'] );
		$this->assertSame( array( 'wcspr_delay_range' ), $this->errors );
	}

	/**
	 * A non-numeric delay keeps the previous value and raises the range error.
	 */
	public function test_settings_delay_non_numeric_keeps_previous() {
		$result = $this->settings()->sanitize( array( 'reminder_days' => 'abc' ) );

		$this->assertSame( 3, $result['reminder_days'] );
		$this->assertSame( array( 'wcspr_delay_range' ), $this->errors );
	}

	/**
	 * A second sanitize pass changes nothing and raises no further errors, for clamped and rejected input.
	 */
	public function test_settings_delays_idempotent_across_two_passes() {
		foreach (
			array(
				array(
					'reminder_days'        => '0',
					'final_notice_days'    => '7',
					'recovery_window_days' => '500',
				),
				array(
					'reminder_days'        => '9',
					'final_notice_days'    => '5',
					'recovery_window_days' => '14',
				),
				array(
					'reminder_days'        => '2',
					'final_notice_days'    => '4',
					'recovery_window_days' => '30',
				),
			) as $input
		) {
			$this->errors = array();
			$once         = $this->settings()->sanitize( $input );
			$this->errors = array();
			$twice        = $this->settings()->sanitize( $once );

			$this->assertSame( $once, $twice );
			$this->assertSame( array(), $this->errors );
		}
	}

	/**
	 * Delay inputs are number fields with min 1 and max 90, and escape every dynamic value.
	 */
	public function test_delay_fields_render_and_escape() {
		$this->stored = array( 'reminder_days' => 4 );
		$calls        = $this->spy_escapes();

		ob_start();
		$this->settings()->render_reminder_days();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'min="1"', $html );
		$this->assertStringContainsString( 'max="90"', $html );
		$this->assertStringContainsString( 'type="number"', $html );

		foreach ( array( '1', '90', 'wcspr_settings[reminder_days]', 'wcspr-reminder_days', '4' ) as $value ) {
			$this->assertContains( $value, $calls['esc_attr'], $value );
		}
	}

	/**
	 * Test: non numeric retention keeps previous value.
	 */
	public function test_non_numeric_retention_keeps_previous_value() {
		$this->stored = array( 'retention_days' => 90 );

		$result = $this->settings()->sanitize( array( 'retention_days' => 'abc' ) );

		$this->assertSame( 90, $result['retention_days'] );
		$this->assertSame( array( 'wcspr_retention_days' ), $this->errors );
	}

	/**
	 * Test: invalid log level keeps previous.
	 */
	public function test_invalid_log_level_keeps_previous() {
		$this->stored = array( 'log_level' => 'error' );

		$result = $this->settings()->sanitize( array( 'log_level' => 'verbose' ) );

		$this->assertSame( 'error', $result['log_level'] );
		$this->assertSame( array( 'wcspr_log_level' ), $this->errors );
	}

	/**
	 * Test: valid log level saved.
	 */
	public function test_valid_log_level_saved() {
		$result = $this->settings()->sanitize( array( 'log_level' => 'debug' ) );

		$this->assertSame( 'debug', $result['log_level'] );
		$this->assertSame( array(), $this->errors );
	}

	/**
	 * Test: missing non checkbox keys keep previous value.
	 */
	public function test_missing_non_checkbox_keys_keep_previous_value() {
		$this->stored = array(
			'log_level'      => 'info',
			'retention_days' => 12,
		);

		$result = $this->settings()->sanitize( array() );

		$this->assertSame( 'info', $result['log_level'] );
		$this->assertSame( 12, $result['retention_days'] );
		$this->assertSame( array(), $this->errors );
	}

	/**
	 * Test: unknown keys dropped.
	 */
	public function test_unknown_keys_dropped() {
		$result = $this->settings()->sanitize(
			array(
				'evil'      => 'x',
				'log_level' => 'info',
			)
		);

		$this->assertArrayNotHasKey( 'evil', $result );
		$this->assertSame( array_keys( $this->settings()->defaults() ), array_keys( $result ) );
	}

	/**
	 * Test: non array input returns previous or defaults.
	 */
	public function test_non_array_input_returns_previous_or_defaults() {
		$this->assertSame( $this->settings()->defaults(), $this->settings()->sanitize( 'junk' ) );

		$this->stored = array( 'retention_days' => 77 );
		$result       = $this->settings()->sanitize( null );
		$this->assertSame( 77, $result['retention_days'] );
		$this->assertSame( array_keys( $this->settings()->defaults() ), array_keys( $result ) );
	}

	/**
	 * A stale upgrade_url left by an older version is dropped on the next save, and input for it is ignored.
	 */
	public function test_stale_stored_upgrade_url_is_dropped_on_save() {
		$this->stored = array(
			'log_level'   => 'info',
			'upgrade_url' => 'https://YOUR-DOMAIN.com/payment-recovery/',
		);

		$result = $this->settings()->sanitize( array( 'upgrade_url' => 'https://evil.example.com/' ) );

		$this->assertArrayNotHasKey( 'upgrade_url', $result );
		$this->assertSame( 'info', $result['log_level'] );
		$this->assertNull( $this->settings()->get( 'upgrade_url' ) );
		$this->assertSame( array(), $this->errors );
	}

	/**
	 * Test: checkboxes true only for one.
	 */
	public function test_checkboxes_true_only_for_one() {
		$result = $this->settings()->sanitize(
			array(
				'delete_data_on_uninstall' => '1',
				'logs_for_shop_manager'    => '1',
			)
		);

		$this->assertTrue( $result['delete_data_on_uninstall'] );
		$this->assertTrue( $result['logs_for_shop_manager'] );

		$result = $this->settings()->sanitize( array() );
		$this->assertFalse( $result['delete_data_on_uninstall'] );
		$this->assertFalse( $result['logs_for_shop_manager'] );
	}

	/**
	 * Test: missing checkbox unchecks previously enabled.
	 */
	public function test_missing_checkbox_unchecks_previously_enabled() {
		$this->stored = array(
			'delete_data_on_uninstall' => true,
			'logs_for_shop_manager'    => true,
		);

		$result = $this->settings()->sanitize( array( 'log_level' => 'info' ) );

		$this->assertFalse( $result['delete_data_on_uninstall'] );
		$this->assertFalse( $result['logs_for_shop_manager'] );
	}

	/**
	 * Test: boolean strings never stored truthy.
	 */
	public function test_boolean_strings_never_stored_truthy() {
		foreach ( array( 'no', 'yes', 'false', '0', '', array( '1' ), 1 ) as $value ) {
			$result = $this->settings()->sanitize(
				array(
					'delete_data_on_uninstall' => $value,
					'logs_for_shop_manager'    => $value,
				)
			);

			$this->assertFalse( $result['delete_data_on_uninstall'], var_export( $value, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			$this->assertFalse( $result['logs_for_shop_manager'], var_export( $value, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		}

		$result = $this->settings()->sanitize(
			array(
				'delete_data_on_uninstall' => true,
				'logs_for_shop_manager'    => true,
			)
		);
		$this->assertTrue( $result['delete_data_on_uninstall'] );
		$this->assertTrue( $result['logs_for_shop_manager'] );
	}

	/**
	 * WordPress sanitizes twice on a first save; the second pass must not change the result.
	 */
	public function test_sanitize_is_idempotent() {
		$inputs = array(
			'first save, both ticked' => array(
				'log_level'                => 'info',
				'retention_days'           => '45',
				'delete_data_on_uninstall' => '1',
				'logs_for_shop_manager'    => '1',
				'upgrade_url'              => 'https://example.com/pro/',
			),
			'nothing ticked'          => array( 'log_level' => 'debug' ),
			'bad values'              => array(
				'log_level'      => 'verbose',
				'retention_days' => '99999',
				'upgrade_url'    => 'http://example.com/',
			),
			'empty'                   => array(),
			'not an array'            => 'junk',
		);

		foreach ( $inputs as $name => $input ) {
			$once  = $this->settings()->sanitize( $input );
			$twice = $this->settings()->sanitize( $once );

			$this->assertSame( $once, $twice, $name );
		}

		$both = $this->settings()->sanitize( $inputs['first save, both ticked'] );
		$this->assertTrue( $this->settings()->sanitize( $both )['logs_for_shop_manager'] );
		$this->assertTrue( $this->settings()->sanitize( $both )['delete_data_on_uninstall'] );
	}

	/**
	 * The second pass over an already-corrected value raises no further errors.
	 */
	public function test_double_pass_raises_no_duplicate_errors() {
		$once = $this->settings()->sanitize(
			array(
				'log_level'      => 'verbose',
				'retention_days' => '99999',
				'upgrade_url'    => 'http://example.com/',
			)
		);
		$this->assertSame( array( 'wcspr_log_level', 'wcspr_retention_days' ), $this->errors );

		$this->errors = array();
		$this->settings()->sanitize( $once );
		$this->assertSame( array(), $this->errors );
	}

	/**
	 * The upgrade URL is a code constant, never read from the stored option.
	 */
	public function test_upgrade_url_is_the_constant_not_a_stored_value() {
		$this->stored = array( 'upgrade_url' => 'https://stored.example.com/' );

		$this->assertSame( 'https://YOUR-DOMAIN.com/payment-recovery/', Settings::UPGRADE_URL );
		$this->assertSame( Settings::UPGRADE_URL, $this->settings()->upgrade_url() );
		$this->assertArrayNotHasKey( 'upgrade_url', $this->settings()->all() );
	}

	/**
	 * The wcspr_upgrade_base_url filter applies only when it returns an https URL with a host.
	 *
	 * @dataProvider upgrade_filter_results
	 *
	 * @param mixed  $filtered Filter result.
	 * @param string $expected Expected URL.
	 */
	public function test_upgrade_url_filter_requires_https( $filtered, string $expected ) {
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $filtered ) {
				return 'wcspr_upgrade_base_url' === $hook ? $filtered : $value;
			}
		);

		$this->assertSame( $expected, $this->settings()->upgrade_url() );
	}

	/**
	 * Filter results for test_upgrade_url_filter_requires_https.
	 *
	 * @return array<string, array<mixed>>
	 */
	public function upgrade_filter_results(): array {
		return array(
			'https'      => array( 'https://filtered.example.com/', 'https://filtered.example.com/' ),
			'http'       => array( 'http://insecure.example.com/', 'https://YOUR-DOMAIN.com/payment-recovery/' ),
			'javascript' => array( 'javascript:alert(1)', 'https://YOUR-DOMAIN.com/payment-recovery/' ),
			'no host'    => array( 'https://', 'https://YOUR-DOMAIN.com/payment-recovery/' ),
			'array'      => array( array( 'x' ), 'https://YOUR-DOMAIN.com/payment-recovery/' ),
		);
	}

	/**
	 * A user without manage_options (a shop manager) cannot change either admin-only flag.
	 */
	public function test_shop_manager_cannot_change_admin_only_flags() {
		$this->is_admin = false;

		$this->stored = array(
			'delete_data_on_uninstall' => true,
			'logs_for_shop_manager'    => true,
		);
		$result       = $this->settings()->sanitize( array( 'log_level' => 'info' ) );
		$this->assertTrue( $result['delete_data_on_uninstall'] );
		$this->assertTrue( $result['logs_for_shop_manager'] );
		$this->assertSame( 'info', $result['log_level'] );

		$this->stored = array();
		$result       = $this->settings()->sanitize(
			array(
				'delete_data_on_uninstall' => '1',
				'logs_for_shop_manager'    => '1',
			)
		);
		$this->assertFalse( $result['delete_data_on_uninstall'] );
		$this->assertFalse( $result['logs_for_shop_manager'] );
	}

	/**
	 * An administrator can change both admin-only flags, on and off.
	 */
	public function test_administrator_can_change_admin_only_flags() {
		$result = $this->settings()->sanitize(
			array(
				'delete_data_on_uninstall' => '1',
				'logs_for_shop_manager'    => '1',
			)
		);
		$this->assertTrue( $result['delete_data_on_uninstall'] );
		$this->assertTrue( $result['logs_for_shop_manager'] );

		$this->stored = $result;
		$result       = $this->settings()->sanitize( array() );
		$this->assertFalse( $result['delete_data_on_uninstall'] );
		$this->assertFalse( $result['logs_for_shop_manager'] );
	}

	/**
	 * For non-administrators the admin-only fields render disabled with a note; for administrators they do not.
	 */
	public function test_admin_only_fields_render_disabled_for_non_admins() {
		foreach ( array( 'render_delete_data_on_uninstall', 'render_logs_for_shop_manager' ) as $method ) {
			$this->is_admin = false;
			ob_start();
			$this->settings()->$method();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( ' disabled', $html, $method );
			$this->assertStringContainsString( 'Only administrators can change this setting.', $html, $method );

			$this->is_admin = true;
			ob_start();
			$this->settings()->$method();
			$html = (string) ob_get_clean();
			$this->assertStringNotContainsString( ' disabled', $html, $method );
			$this->assertStringNotContainsString( 'Only administrators', $html, $method );
		}
	}

	/**
	 * Test: toggle logs for shop manager regrants caps.
	 */
	public function test_toggle_logs_for_shop_manager_regrants_caps() {
		$settings = $this->settings();

		$settings->on_update(
			array( 'logs_for_shop_manager' => false ),
			array( 'logs_for_shop_manager' => true )
		);
		$this->assertSame( 1, $this->grants );

		$settings->on_update(
			array( 'logs_for_shop_manager' => true ),
			array( 'logs_for_shop_manager' => false )
		);
		$this->assertSame( 2, $this->grants );
	}

	/**
	 * Test: unchanged logs flag does not regrant.
	 */
	public function test_unchanged_logs_flag_does_not_regrant() {
		$this->settings()->on_update(
			array(
				'logs_for_shop_manager' => true,
				'log_level'             => 'info',
			),
			array(
				'logs_for_shop_manager' => true,
				'log_level'             => 'debug',
			)
		);

		$this->assertSame( 0, $this->grants );
	}

	/**
	 * Test: first save regrants when flag enabled.
	 */
	public function test_first_save_regrants_when_flag_enabled() {
		$settings = $this->settings();

		$settings->on_add( Settings::OPTION, array( 'logs_for_shop_manager' => true ) );
		$this->assertSame( 1, $this->grants );

		$settings->on_add( Settings::OPTION, array( 'logs_for_shop_manager' => false ) );
		$this->assertSame( 1, $this->grants );
	}

	/**
	 * A first save with the flag ticked, after two sanitize passes, re-grants on add.
	 */
	public function test_first_save_flag_survives_double_pass_and_regrants() {
		$settings = $this->settings();
		$value    = $settings->sanitize( $settings->sanitize( array( 'logs_for_shop_manager' => '1' ) ) );

		$this->assertTrue( $value['logs_for_shop_manager'] );
		$settings->on_add( Settings::OPTION, $value );
		$this->assertSame( 1, $this->grants );
	}

	/**
	 * Test: regrant runs after option is saved not inside sanitize.
	 */
	public function test_regrant_runs_after_option_is_saved_not_inside_sanitize() {
		$this->settings()->sanitize( array( 'logs_for_shop_manager' => '1' ) );

		$this->assertSame( 0, $this->grants, 'Capabilities::grant() reads the stored option, so it must run after the save.' );
	}

	/**
	 * Test: save capability is manage settings.
	 */
	public function test_save_capability_is_manage_settings() {
		$this->assertSame( 'wcspr_manage_settings', Capabilities::SETTINGS );

		$settings = $this->settings();
		$settings->register();

		$this->assertSame( Capabilities::SETTINGS, $settings->save_capability( 'manage_options' ) );
	}

	/**
	 * Test: register hooks.
	 */
	public function test_register_hooks() {
		$settings = $this->settings();

		Actions\expectAdded( 'admin_init' )->once()->with( array( $settings, 'register_fields' ) );
		Actions\expectAdded( 'update_option_wcspr_settings' )->once()->with( array( $settings, 'on_update' ), 10, 2 );
		Actions\expectAdded( 'add_option_wcspr_settings' )->once()->with( array( $settings, 'on_add' ), 10, 2 );
		Filters\expectAdded( 'option_page_capability_wcspr_settings_group' )->once();

		$settings->register();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Test: register fields registers setting sections and fields.
	 */
	public function test_register_fields_registers_setting_sections_and_fields() {
		$settings = $this->settings();
		$fields   = array();

		Functions\expect( 'register_setting' )->once()->with(
			'wcspr_settings_group',
			'wcspr_settings',
			\Mockery::on(
				static function ( $args ) use ( $settings ) {
					return array( $settings, 'sanitize' ) === $args['sanitize_callback']
						&& 'array' === $args['type']
						&& false === $args['show_in_rest']
						&& $settings->defaults() === $args['default'];
				}
			)
		);
		Functions\expect( 'add_settings_section' )->atLeast()->once();
		Functions\when( 'add_settings_field' )->alias(
			function ( $id, $title, $callback, $page ) use ( &$fields ) {
				$fields[ $id ] = array( $callback, $page );
				unset( $title );
			}
		);

		$settings->register_fields();

		$this->assertSame(
			array( 'log_level', 'retention_days', 'reminder_days', 'final_notice_days', 'recovery_window_days', 'delete_data_on_uninstall', 'logs_for_shop_manager' ),
			array_keys( $fields )
		);
		foreach ( $fields as $field ) {
			$this->assertSame( 'wcspr_settings', $field[1] );
			$this->assertIsCallable( $field[0] );
		}
	}

	/**
	 * Test: render callbacks output names and attributes.
	 */
	public function test_render_callbacks_output_names_and_attributes() {
		$this->stored = array(
			'log_level'                => 'error',
			'retention_days'           => 45,
			'delete_data_on_uninstall' => true,
			'logs_for_shop_manager'    => false,
		);
		$settings     = $this->settings();

		ob_start();
		$settings->render_log_level();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="wcspr_settings[log_level]"', $html );
		$this->assertStringContainsString( '<option value="error" selected', $html );
		$this->assertSame( 5, substr_count( $html, '<option ' ) );

		ob_start();
		$settings->render_retention_days();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'type="number"', $html );
		$this->assertStringContainsString( 'min="1"', $html );
		$this->assertStringContainsString( 'max="3650"', $html );
		$this->assertStringContainsString( 'value="45"', $html );

		ob_start();
		$settings->render_delete_data_on_uninstall();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="wcspr_settings[delete_data_on_uninstall]"', $html );
		$this->assertStringContainsString( 'value="1"', $html );
		$this->assertStringContainsString( 'checked', $html );

		ob_start();
		$settings->render_logs_for_shop_manager();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="wcspr_settings[logs_for_shop_manager]"', $html );
		$this->assertStringNotContainsString( 'checked', $html );
	}

	/**
	 * Record every value passed to the escaping functions, escaping like WordPress would.
	 *
	 * @return \ArrayObject<string, string[]>
	 */
	private function spy_escapes(): \ArrayObject {
		$calls = new \ArrayObject(
			array(
				'esc_attr' => array(),
				'esc_html' => array(),
				'esc_url'  => array(),
			)
		);

		foreach ( array( 'esc_attr', 'esc_html', 'esc_url' ) as $fn ) {
			Functions\when( $fn )->alias(
				static function ( $value ) use ( $calls, $fn ) {
					$list         = $calls[ $fn ];
					$list[]       = $value;
					$calls[ $fn ] = $list;
					return htmlspecialchars( (string) $value, ENT_QUOTES );
				}
			);
		}

		return $calls;
	}

	/**
	 * Every dynamic value in the select is passed through an escaping function.
	 */
	public function test_log_level_field_escapes_every_dynamic_value() {
		$this->stored = array( 'log_level' => 'error' );
		$calls        = $this->spy_escapes();

		ob_start();
		$this->settings()->render_log_level();
		ob_end_clean();

		$this->assertContains( 'wcspr_settings[log_level]', $calls['esc_attr'] );
		foreach ( array( 'debug', 'info', 'warning', 'error', 'critical' ) as $level ) {
			$this->assertContains( $level, $calls['esc_attr'], 'option value ' . $level );
			$this->assertContains( $level, $calls['esc_html'], 'option label ' . $level );
		}
	}

	/**
	 * Every dynamic value in the number input is passed through esc_attr.
	 */
	public function test_retention_field_escapes_every_dynamic_value() {
		$this->stored = array( 'retention_days' => 45 );
		$calls        = $this->spy_escapes();

		ob_start();
		$this->settings()->render_retention_days();
		ob_end_clean();

		foreach ( array( '1', '3650', 'wcspr_settings[retention_days]', '45' ) as $value ) {
			$this->assertContains( $value, $calls['esc_attr'], $value );
		}
	}

	/**
	 * Both checkboxes escape their name and label.
	 */
	public function test_checkbox_fields_escape_every_dynamic_value() {
		foreach ( array( 'delete_data_on_uninstall', 'logs_for_shop_manager' ) as $key ) {
			$calls  = $this->spy_escapes();
			$method = 'render_' . $key;

			ob_start();
			$this->settings()->$method();
			ob_end_clean();

			$this->assertContains( 'wcspr_settings[' . $key . ']', $calls['esc_attr'], $key );
			$this->assertContains( 'wcspr-' . $key, $calls['esc_attr'], $key . ' id' );
			$this->assertCount( 1, $calls['esc_html'], $key . ' label' );
		}
	}

	/**
	 * Data-driven case.
	 *
	 * @dataProvider render_methods
	 *
	 * @param string $method Render method.
	 */
	public function test_render_callbacks_escape_stored_values( string $method ) {
		$evil         = '"><script>alert(1)</script>';
		$this->stored = array(
			'log_level'                => $evil,
			'retention_days'           => $evil,
			'delete_data_on_uninstall' => $evil,
			'logs_for_shop_manager'    => $evil,
		);

		ob_start();
		$this->settings()->$method();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '"><script', $html );
	}

	/**
	 * Render callbacks.
	 *
	 * @return array<string, array<string>>
	 */
	public function render_methods(): array {
		return array(
			'log_level'      => array( 'render_log_level' ),
			'retention_days' => array( 'render_retention_days' ),
			'reminder_days'  => array( 'render_reminder_days' ),
			'final_notice'   => array( 'render_final_notice_days' ),
			'window'         => array( 'render_recovery_window_days' ),
			'delete_data'    => array( 'render_delete_data_on_uninstall' ),
			'logs_shop_mgr'  => array( 'render_logs_for_shop_manager' ),
		);
	}
}
