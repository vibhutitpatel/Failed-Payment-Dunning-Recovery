<?php
/**
 * Requirements gate.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * Decides whether the plugin may boot. Hard failures block boot; soft failures only warn.
 *
 * Boot decisions use untranslated failure codes, so nothing here calls a translation function
 * on plugins_loaded. Messages are built only when asked for, at admin_notices time.
 */
final class Requirements {

	/**
	 * Minimum supported PHP version.
	 */
	public const MIN_PHP = '7.4';

	/**
	 * Minimum supported WordPress version.
	 */
	public const MIN_WP = '6.5';

	/**
	 * Runtime environment.
	 *
	 * @var Environment
	 */
	private $env;

	/**
	 * Hard failure codes, computed once.
	 *
	 * @var string[]|null
	 */
	private $hard_codes;

	/**
	 * Constructor.
	 *
	 * @param Environment $env Runtime environment.
	 */
	public function __construct( Environment $env ) {
		$this->env = $env;
	}

	/**
	 * Translated messages for failures that prevent the plugin from booting.
	 *
	 * Call at render time (admin_notices or later), never on plugins_loaded.
	 *
	 * @return string[]
	 */
	public function hard_failures(): array {
		$messages = array();

		foreach ( $this->hard_failure_codes() as $code ) {
			if ( 'php' === $code ) {
				$messages[] = sprintf(
					/* translators: 1: required PHP version, 2: current PHP version. */
					__( 'Smart Payment Recovery for WooCommerce requires PHP %1$s or higher. You are running PHP %2$s.', 'smart-payment-recovery' ),
					self::MIN_PHP,
					$this->env->php_version()
				);
			} elseif ( 'wp' === $code ) {
				$messages[] = sprintf(
					/* translators: 1: required WordPress version, 2: current WordPress version. */
					__( 'Smart Payment Recovery for WooCommerce requires WordPress %1$s or higher. You are running WordPress %2$s.', 'smart-payment-recovery' ),
					self::MIN_WP,
					$this->env->wp_version()
				);
			} else {
				$messages[] = __( 'Smart Payment Recovery for WooCommerce requires WooCommerce to be installed and active.', 'smart-payment-recovery' );
			}
		}

		return $messages;
	}

	/**
	 * Translated messages for failures that only reduce functionality.
	 *
	 * Evaluated when called, not at boot: WooCommerce Subscriptions may define its functions
	 * after plugins_loaded priority 20, so call this at render time (admin_notices or later).
	 *
	 * @return string[]
	 */
	public function soft_failures(): array {
		$failures = array();

		if ( ! $this->env->is_subscriptions_active() ) {
			$failures[] = __( 'WooCommerce Subscriptions was not detected. Failed renewal payments cannot be recovered until it is active.', 'smart-payment-recovery' );
		}

		return $failures;
	}

	/**
	 * Whether the plugin may boot. Does not translate anything.
	 *
	 * @return bool
	 */
	public function can_boot(): bool {
		return array() === $this->hard_failure_codes();
	}

	/**
	 * Untranslated hard failure codes (php, wp, woocommerce), computed once.
	 *
	 * @return string[]
	 */
	private function hard_failure_codes(): array {
		if ( null === $this->hard_codes ) {
			$codes = array();

			if ( version_compare( $this->numeric( $this->env->php_version() ), self::MIN_PHP, '<' ) ) {
				$codes[] = 'php';
			}

			if ( version_compare( $this->numeric( $this->env->wp_version() ), self::MIN_WP, '<' ) ) {
				$codes[] = 'wp';
			}

			if ( ! $this->env->is_woocommerce_active() ) {
				$codes[] = 'woocommerce';
			}

			$this->hard_codes = $codes;
		}

		return $this->hard_codes;
	}

	/**
	 * Strip pre-release suffixes, keeping the leading numeric version (6.5-RC1 becomes 6.5).
	 *
	 * @param string $version Version string.
	 * @return string
	 */
	private function numeric( string $version ): string {
		return (string) preg_replace( '/^(\d+(?:\.\d+)*).*$/s', '$1', $version );
	}
}
