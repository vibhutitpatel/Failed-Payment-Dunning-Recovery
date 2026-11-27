<?php
/**
 * Plugin settings.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Admin;

use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Core\Flag;
use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Logging\LogLevel;

/**
 * Validated settings stored in one option through the Settings API.
 *
 * The get() method works before admin_init because the logger is built at boot. The constructor and get() never
 * call translation functions; labels are only produced inside register_fields().
 */
final class Settings implements Registrable {

	const OPTION = Capabilities::SETTINGS_OPTION;
	const GROUP  = 'wcspr_settings_group';
	const PAGE   = 'wcspr_settings';

	const MIN_RETENTION = 1;
	const MAX_RETENTION = 3650;

	const MIN_DELAY_DAYS = 1;
	const MAX_DELAY_DAYS = 90;

	/**
	 * Follow-up delay keys, in the order their values must increase: reminder < final notice < recovery window.
	 */
	const DELAY_KEYS = array( 'reminder_days', 'final_notice_days', 'recovery_window_days' );

	/**
	 * Upgrade landing page. A code constant, not a stored setting, so an update can change it.
	 */
	const UPGRADE_URL = 'https://YOUR-DOMAIN.com/payment-recovery/';

	/**
	 * Capability required to change the admin-only flags.
	 */
	const ADMIN_CAP = 'manage_options';

	/**
	 * Flags only users with ADMIN_CAP may change: one widens log access, the other arms data deletion.
	 */
	const ADMIN_ONLY_FLAGS = array( 'delete_data_on_uninstall', 'logs_for_shop_manager' );

	/**
	 * Callback that re-applies role capabilities.
	 *
	 * @var callable
	 */
	private $regrant;

	/**
	 * Constructor.
	 *
	 * @param callable|null $regrant Re-grant callback. Defaults to Capabilities::grant().
	 */
	public function __construct( $regrant = null ) {
		$this->regrant = is_callable( $regrant ) ? $regrant : array( Capabilities::class, 'grant' );
	}

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_fields' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( $this, 'save_capability' ) );
		add_action( 'update_option_' . self::OPTION, array( $this, 'on_update' ), 10, 2 );
		add_action( 'add_option_' . self::OPTION, array( $this, 'on_add' ), 10, 2 );
	}

	/**
	 * Capability required to save the settings page.
	 *
	 * @param mixed $capability Default capability (ignored).
	 * @return string
	 */
	public function save_capability( $capability = '' ): string {
		unset( $capability );

		return Capabilities::SETTINGS;
	}

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		return array(
			'log_level'                => LogLevel::WARNING,
			'retention_days'           => 30,
			'reminder_days'            => 3,
			'final_notice_days'        => 7,
			'recovery_window_days'     => 14,
			'delete_data_on_uninstall' => false,
			'logs_for_shop_manager'    => false,
		);
	}

	/**
	 * One setting value, normalized. Null for an unknown key.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( string $key ) {
		$all = $this->stored();

		if ( ! array_key_exists( $key, $all ) ) {
			return null;
		}

		return $all[ $key ];
	}

	/**
	 * Upgrade base URL: the UPGRADE_URL constant, filtered. A filter result that is not https with a host is ignored.
	 *
	 * @return string
	 */
	public function upgrade_url(): string {
		/**
		 * Filters the upgrade base URL. The result must be https with a host, otherwise the built-in URL is used.
		 *
		 * @since 0.1.0
		 *
		 * @param string $url Built-in upgrade URL.
		 */
		$filtered = apply_filters( 'wcspr_upgrade_base_url', self::UPGRADE_URL );

		return $this->is_https_url( $filtered ) ? $filtered : self::UPGRADE_URL;
	}

	/**
	 * Every setting.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$out = array();

		foreach ( array_keys( $this->defaults() ) as $key ) {
			$out[ $key ] = $this->get( $key );
		}

		return $out;
	}

	/**
	 * Stored settings normalized over the defaults. Unknown stored keys are not returned.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		$defaults = $this->defaults();
		$raw      = get_option( self::OPTION, $defaults );
		$raw      = is_array( $raw ) ? $raw : array();
		$out      = $defaults;

		if ( isset( $raw['log_level'] ) && is_string( $raw['log_level'] ) && LogLevel::is_valid( $raw['log_level'] ) ) {
			$out['log_level'] = $raw['log_level'];
		}

		if ( isset( $raw['retention_days'] ) && is_numeric( $raw['retention_days'] ) ) {
			$out['retention_days'] = max( self::MIN_RETENTION, min( self::MAX_RETENTION, (int) $raw['retention_days'] ) );
		}

		foreach ( self::DELAY_KEYS as $key ) {
			if ( isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ) {
				$out[ $key ] = max( self::MIN_DELAY_DAYS, min( self::MAX_DELAY_DAYS, (int) $raw[ $key ] ) );
			}
		}

		// Same truthiness the Capabilities and Uninstaller readers apply.
		$out['delete_data_on_uninstall'] = Flag::is_on( $raw['delete_data_on_uninstall'] ?? null );
		$out['logs_for_shop_manager']    = Flag::is_on( $raw['logs_for_shop_manager'] ?? null );

		return $out;
	}

	/**
	 * Validate submitted settings. Input is untrusted.
	 *
	 * @param mixed $input Submitted value.
	 * @return array<string, mixed>
	 */
	public function sanitize( $input ): array {
		$previous = $this->stored();

		if ( ! is_array( $input ) ) {
			return $previous;
		}

		$result = $previous;

		if ( array_key_exists( 'log_level', $input ) ) {
			if ( is_string( $input['log_level'] ) && LogLevel::is_valid( $input['log_level'] ) ) {
				$result['log_level'] = $input['log_level'];
			} else {
				$this->error( 'wcspr_log_level', __( 'The log level was not valid, so the previous value was kept.', 'smart-payment-recovery' ) );
			}
		}

		if ( array_key_exists( 'retention_days', $input ) ) {
			$days = $input['retention_days'];

			if ( ( is_string( $days ) || is_int( $days ) || is_float( $days ) ) && is_numeric( $days ) ) {
				$days                     = (int) $days;
				$clamped                  = max( self::MIN_RETENTION, min( self::MAX_RETENTION, $days ) );
				$result['retention_days'] = $clamped;

				if ( $clamped !== $days ) {
					$this->error( 'wcspr_retention_days', __( 'The retention period was outside the allowed range and was adjusted.', 'smart-payment-recovery' ) );
				}
			} else {
				$this->error( 'wcspr_retention_days', __( 'The retention period must be a number, so the previous value was kept.', 'smart-payment-recovery' ) );
			}
		}

		$result = $this->sanitize_delays( $input, $result );

		// Both flags are admin-only. Anyone else (a shop manager holds the save capability) keeps the stored values.
		if ( $this->can_change_admin_flags() ) {
			// A checkbox is on for the string "1" or boolean true (a second sanitize pass sees true); missing means unchecked.
			foreach ( self::ADMIN_ONLY_FLAGS as $flag ) {
				$result[ $flag ] = Flag::is_on( $input[ $flag ] ?? null );
			}
		}

		return $result;
	}

	/**
	 * Validate the three follow-up delays together.
	 *
	 * Each submitted value is clamped to 1-90 days (one wcspr_delay_range error if any was adjusted or not numeric).
	 * Then reminder < final notice < recovery window must hold. If it does not, all three previous values are kept and
	 * one wcspr_delay_order error is raised. The result is stable across a second pass.
	 *
	 * @param array<mixed>         $input  Submitted value.
	 * @param array<string, mixed> $result Result so far; holds the previous delays.
	 * @return array<string, mixed>
	 */
	private function sanitize_delays( array $input, array $result ): array {
		$candidate = array();
		$adjusted  = false;
		$submitted = false;

		foreach ( self::DELAY_KEYS as $key ) {
			$candidate[ $key ] = $result[ $key ];

			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}

			$submitted = true;
			$days      = $input[ $key ];

			if ( ( is_string( $days ) || is_int( $days ) || is_float( $days ) ) && is_numeric( $days ) ) {
				$days              = (int) $days;
				$candidate[ $key ] = max( self::MIN_DELAY_DAYS, min( self::MAX_DELAY_DAYS, $days ) );
				$adjusted          = $adjusted || $candidate[ $key ] !== $days;
			} else {
				$adjusted = true;
			}
		}

		if ( ! $submitted ) {
			return $result;
		}

		if ( ! ( $candidate['reminder_days'] < $candidate['final_notice_days'] && $candidate['final_notice_days'] < $candidate['recovery_window_days'] ) ) {
			$this->error( 'wcspr_delay_order', __( 'The reminder must come before the final notice, and the final notice before the end of the recovery window, so the previous schedule was kept.', 'smart-payment-recovery' ) );

			return $result;
		}

		if ( $adjusted ) {
			$this->error( 'wcspr_delay_range', __( 'A recovery schedule value was missing, not a number or outside 1 to 90 days, and was adjusted or kept.', 'smart-payment-recovery' ) );
		}

		return array_merge( $result, $candidate );
	}

	/**
	 * Re-apply role capabilities when the logs-for-shop-manager setting changed.
	 *
	 * Runs on update_option_{option}, after the new value is stored. Capabilities::grant() reads the stored
	 * option, so running it inside sanitize() would apply the previous value.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value.
	 * @return void
	 */
	public function on_update( $old_value, $value ): void {
		$old = is_array( $old_value ) && Flag::is_on( $old_value['logs_for_shop_manager'] ?? null );
		$new = is_array( $value ) && Flag::is_on( $value['logs_for_shop_manager'] ?? null );

		if ( $old !== $new ) {
			call_user_func( $this->regrant );
		}
	}

	/**
	 * First save: the default for the flag is off, so only an enabled flag is a change.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New value.
	 * @return void
	 */
	public function on_add( $option, $value ): void {
		unset( $option );

		if ( is_array( $value ) && Flag::is_on( $value['logs_for_shop_manager'] ?? null ) ) {
			call_user_func( $this->regrant );
		}
	}

	/**
	 * Register the setting, section and fields.
	 *
	 * @return void
	 */
	public function register_fields(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => $this->defaults(),
				'show_in_rest'      => false,
			)
		);

		add_settings_section( 'wcspr_general', __( 'General', 'smart-payment-recovery' ), '__return_false', self::PAGE );

		add_settings_section( 'wcspr_schedule', __( 'Recovery schedule', 'smart-payment-recovery' ), '__return_false', self::PAGE );

		$fields = array(
			'log_level'                => array( __( 'Minimum log level', 'smart-payment-recovery' ), 'render_log_level', 'wcspr_general' ),
			'retention_days'           => array( __( 'Log retention (days)', 'smart-payment-recovery' ), 'render_retention_days', 'wcspr_general' ),
			'reminder_days'            => array( __( 'Reminder email (days after failure)', 'smart-payment-recovery' ), 'render_reminder_days', 'wcspr_schedule' ),
			'final_notice_days'        => array( __( 'Final notice email (days after failure)', 'smart-payment-recovery' ), 'render_final_notice_days', 'wcspr_schedule' ),
			'recovery_window_days'     => array( __( 'Recovery window (days after failure)', 'smart-payment-recovery' ), 'render_recovery_window_days', 'wcspr_schedule' ),
			'logs_for_shop_manager'    => array( __( 'Logs for shop managers', 'smart-payment-recovery' ), 'render_logs_for_shop_manager', 'wcspr_general' ),
			'delete_data_on_uninstall' => array( __( 'Delete data on uninstall', 'smart-payment-recovery' ), 'render_delete_data_on_uninstall', 'wcspr_general' ),
		);

		foreach ( array_keys( $this->defaults() ) as $key ) {
			add_settings_field( $key, $fields[ $key ][0], array( $this, $fields[ $key ][1] ), self::PAGE, $fields[ $key ][2], array( 'label_for' => 'wcspr-' . $key ) );
		}
	}

	/**
	 * Render the log level select.
	 *
	 * @return void
	 */
	public function render_log_level(): void {
		$current = $this->get( 'log_level' );

		echo '<select id="wcspr-log_level" name="' . esc_attr( self::OPTION . '[log_level]' ) . '">';
		foreach ( LogLevel::all() as $level ) {
			echo '<option value="' . esc_attr( $level ) . '"' . ( $level === $current ? ' selected' : '' ) . '>' . esc_html( $level ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Render the retention days input.
	 *
	 * @return void
	 */
	public function render_retention_days(): void {
		echo '<input type="number" id="wcspr-retention_days" min="' . esc_attr( (string) self::MIN_RETENTION ) . '" max="' . esc_attr( (string) self::MAX_RETENTION ) . '" name="' . esc_attr( self::OPTION . '[retention_days]' ) . '" value="' . esc_attr( (string) $this->get( 'retention_days' ) ) . '" class="small-text" />';
	}

	/**
	 * Render the reminder delay input.
	 *
	 * @return void
	 */
	public function render_reminder_days(): void {
		$this->render_delay( 'reminder_days' );
	}

	/**
	 * Render the final notice delay input.
	 *
	 * @return void
	 */
	public function render_final_notice_days(): void {
		$this->render_delay( 'final_notice_days' );
	}

	/**
	 * Render the recovery window input.
	 *
	 * @return void
	 */
	public function render_recovery_window_days(): void {
		$this->render_delay( 'recovery_window_days' );
	}

	/**
	 * Output one delay input.
	 *
	 * @param string $key Setting key.
	 * @return void
	 */
	private function render_delay( string $key ): void {
		echo '<input type="number" id="' . esc_attr( 'wcspr-' . $key ) . '" min="' . esc_attr( (string) self::MIN_DELAY_DAYS ) . '" max="' . esc_attr( (string) self::MAX_DELAY_DAYS ) . '" name="' . esc_attr( self::OPTION . '[' . $key . ']' ) . '" value="' . esc_attr( (string) $this->get( $key ) ) . '" class="small-text" />';
	}

	/**
	 * Render the delete-on-uninstall checkbox.
	 *
	 * @return void
	 */
	public function render_delete_data_on_uninstall(): void {
		$this->render_checkbox( 'delete_data_on_uninstall', __( 'Delete all plugin data when the plugin is deleted.', 'smart-payment-recovery' ) );
	}

	/**
	 * Render the logs-for-shop-manager checkbox.
	 *
	 * @return void
	 */
	public function render_logs_for_shop_manager(): void {
		$this->render_checkbox( 'logs_for_shop_manager', __( 'Let shop managers view the logs.', 'smart-payment-recovery' ) );
	}

	/**
	 * Output one checkbox field.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Translated label.
	 * @return void
	 */
	private function render_checkbox( string $key, string $label ): void {
		$locked = in_array( $key, self::ADMIN_ONLY_FLAGS, true ) && ! $this->can_change_admin_flags();

		echo '<label><input type="checkbox" id="' . esc_attr( 'wcspr-' . $key ) . '" name="' . esc_attr( self::OPTION . '[' . $key . ']' ) . '" value="1"' . ( $this->get( $key ) ? ' checked' : '' ) . ( $locked ? ' disabled' : '' ) . ' /> ' . esc_html( $label ) . '</label>';

		if ( $locked ) {
			echo '<p class="description">' . esc_html__( 'Only administrators can change this setting.', 'smart-payment-recovery' ) . '</p>';
		}
	}

	/**
	 * Whether the current user may change the admin-only flags. Checked server-side on save and on render.
	 *
	 * @return bool
	 */
	private function can_change_admin_flags(): bool {
		return current_user_can( self::ADMIN_CAP );
	}

	/**
	 * Whether a URL is https with a host.
	 *
	 * @param mixed $url URL.
	 * @return bool
	 */
	private function is_https_url( $url ): bool {
		if ( ! is_string( $url ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );

		return is_array( $parts )
			&& isset( $parts['scheme'], $parts['host'] )
			&& 'https' === $parts['scheme']
			&& '' !== $parts['host'];
	}

	/**
	 * Raise one settings error. Never includes user input.
	 *
	 * @param string $code    Field-specific code.
	 * @param string $message Translated message.
	 * @return void
	 */
	private function error( string $code, string $message ): void {
		add_settings_error( self::PAGE, $code, esc_html( $message ), 'error' );
	}
}
