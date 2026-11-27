<?php
/**
 * Environment contract.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * Describes the runtime the plugin is loaded into, so requirements can be tested without WordPress.
 */
interface Environment {

	/**
	 * PHP version string.
	 *
	 * @return string
	 */
	public function php_version(): string;

	/**
	 * WordPress version string.
	 *
	 * @return string
	 */
	public function wp_version(): string;

	/**
	 * Whether WooCommerce is loaded.
	 *
	 * @return bool
	 */
	public function is_woocommerce_active(): bool;

	/**
	 * WooCommerce version, or null when it is not loaded.
	 *
	 * @return string|null
	 */
	public function woocommerce_version(): ?string;

	/**
	 * Whether WooCommerce Subscriptions (or its core library) is loaded.
	 *
	 * @return bool
	 */
	public function is_subscriptions_active(): bool;
}
