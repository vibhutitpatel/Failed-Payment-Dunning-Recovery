<?php
/**
 * Requirements gate.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * Decides whether the plugin may boot. Hard failures block boot; soft failures only warn.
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
	 * Constructor.
	 *
	 * @param Environment $env Runtime environment.
	 */
	public function __construct( Environment $env ) {
		$this->env = $env;
	}

	/**
	 * Failures that prevent the plugin from booting.
	 *
	 * @return string[]
	 */
	public function hard_failures(): array {
		$failures = array();

		if ( version_compare( $this->numeric( $this->env->php_version() ), self::MIN_PHP, '<' ) ) {
			$failures[] = sprintf(
				/* translators: 1: required PHP version, 2: current PHP version. */
				__( 'Smart Payment Recovery for WooCommerce requires PHP %1$s or higher. You are running PHP %2$s.', 'smart-payment-recovery' ),
				self::MIN_PHP,
				$this->env->php_version()
			);
		}

		if ( version_compare( $this->numeric( $this->env->wp_version() ), self::MIN_WP, '<' ) ) {
			$failures[] = sprintf(
				/* translators: 1: required WordPress version, 2: current WordPress version. */
				__( 'Smart Payment Recovery for WooCommerce requires WordPress %1$s or higher. You are running WordPress %2$s.', 'smart-payment-recovery' ),
				self::MIN_WP,
				$this->env->wp_version()
			);
		}

		if ( ! $this->env->is_woocommerce_active() ) {
			$failures[] = __( 'Smart Payment Recovery for WooCommerce requires WooCommerce to be installed and active.', 'smart-payment-recovery' );
		}

		return $failures;
	}

	/**
	 * Failures that only reduce functionality.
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
	 * Whether the plugin may boot.
	 *
	 * @return bool
	 */
	public function can_boot(): bool {
		return array() === $this->hard_failures();
	}

	/**
	 * Strip pre-release suffixes, keeping the leading numeric version (6.5-RC1 becomes 6.5).
	 *
	 * @param string $version Version string.
	 * @return string
	 */
	private function numeric( string $version ): string {
		return (string) preg_replace( '/^(\d+(?:\.\d+)*).*$/', '$1', $version );
	}
}
