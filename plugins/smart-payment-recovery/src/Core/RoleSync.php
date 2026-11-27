<?php
/**
 * Re-grants capabilities after WooCommerce creates its roles.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * Hooks woocommerce_installed so roles WooCommerce creates later still get the plugin capabilities.
 *
 * On a site created after network activation, wp_initialize_site runs before WooCommerce has installed
 * there, so shop_manager does not exist yet and Capabilities::grant() skips it. WooCommerce creates the
 * role in WC_Install::install() (install_core() calls create_roles()) on that site's first `init` with an
 * outdated or missing woocommerce_version, then fires woocommerce_installed. It also fires after every
 * WooCommerce update; grant() is idempotent.
 */
final class RoleSync implements Registrable {

	/**
	 * Grant callback.
	 *
	 * @var callable
	 */
	private $grant;

	/**
	 * Constructor.
	 *
	 * @param callable|null $grant Grant callback. Defaults to Capabilities::grant().
	 */
	public function __construct( ?callable $grant = null ) {
		$this->grant = $grant ?? array( Capabilities::class, 'grant' );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_installed', array( $this, 'on_woocommerce_installed' ), 10, 0 );
	}

	/**
	 * Re-apply the capability matrix now that WooCommerce roles exist.
	 *
	 * @return void
	 */
	public function on_woocommerce_installed(): void {
		call_user_func( $this->grant );
	}
}
