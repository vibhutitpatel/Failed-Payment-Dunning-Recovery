<?php
/**
 * Registrable service contract.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * A service that hooks itself into WordPress when the plugin boots.
 */
interface Registrable {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void;
}
