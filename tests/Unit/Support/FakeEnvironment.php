<?php
/**
 * Fake runtime environment for tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Support;

use SmartPaymentRecovery\Core\Environment;

/**
 * Environment with configurable values; all requirements are met by default.
 */
final class FakeEnvironment implements Environment {

	/**
	 * Values.
	 *
	 * @var array
	 */
	private $values;

	/**
	 * Constructor.
	 *
	 * @param array $overrides Values overriding the all-met defaults (php, wp, wc, wcs).
	 */
	public function __construct( array $overrides = array() ) {
		$this->values = array_merge(
			array(
				'php' => '8.1.0',
				'wp'  => '6.7',
				'wc'  => '9.0.0',
				'wcs' => true,
			),
			$overrides
		);
	}

	/**
	 * PHP version.
	 *
	 * @return string
	 */
	public function php_version(): string {
		return $this->values['php'];
	}

	/**
	 * WordPress version.
	 *
	 * @return string
	 */
	public function wp_version(): string {
		return $this->values['wp'];
	}

	/**
	 * WooCommerce active.
	 *
	 * @return bool
	 */
	public function is_woocommerce_active(): bool {
		return null !== $this->values['wc'];
	}

	/**
	 * WooCommerce version.
	 *
	 * @return string|null
	 */
	public function woocommerce_version(): ?string {
		return $this->values['wc'];
	}

	/**
	 * Subscriptions active.
	 *
	 * @return bool
	 */
	public function is_subscriptions_active(): bool {
		return $this->values['wcs'];
	}
}
