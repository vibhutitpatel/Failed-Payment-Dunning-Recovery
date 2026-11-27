<?php
/**
 * WordPress-backed environment.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * Reads the real runtime. Not unit tested: it only wraps WordPress and WooCommerce calls.
 */
final class WpEnvironment implements Environment {

	/**
	 * PHP version string.
	 *
	 * @return string
	 */
	public function php_version(): string {
		return PHP_VERSION;
	}

	/**
	 * WordPress version string.
	 *
	 * @return string
	 */
	public function wp_version(): string {
		return (string) get_bloginfo( 'version' );
	}

	/**
	 * Whether WooCommerce is loaded.
	 *
	 * @return bool
	 */
	public function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * WooCommerce version, or null when it is not loaded.
	 *
	 * @return string|null
	 */
	public function woocommerce_version(): ?string {
		if ( ! $this->is_woocommerce_active() || ! function_exists( 'WC' ) ) {
			return null;
		}

		return (string) WC()->version;
	}

	/**
	 * Whether WooCommerce Subscriptions (or its core library) is loaded.
	 *
	 * @return bool
	 */
	public function is_subscriptions_active(): bool {
		return function_exists( 'wcs_get_subscription' );
	}
}
