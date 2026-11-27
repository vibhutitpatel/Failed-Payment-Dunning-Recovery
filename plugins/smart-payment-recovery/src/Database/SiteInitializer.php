<?php
/**
 * Provisions tables for sites created after network activation.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Database;

use SmartPaymentRecovery\Core\Registrable;

/**
 * Hooks wp_initialize_site so new multisite sites get the plugin tables.
 */
final class SiteInitializer implements Registrable {

	/**
	 * Callback receiving the new blog id.
	 *
	 * @var callable
	 */
	private $provision;

	/**
	 * Constructor.
	 *
	 * @param callable $provision Callback taking an int blog id (production: Activator::activate_site).
	 */
	public function __construct( callable $provision ) {
		$this->provision = $provision;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_initialize_site', array( $this, 'on_new_site' ), 10, 1 );
	}

	/**
	 * Handle a newly created site. Does nothing unless the plugin is network-active.
	 *
	 * @param \WP_Site $site New site.
	 * @return void
	 */
	public function on_new_site( $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! is_plugin_active_for_network( plugin_basename( WCSPR_FILE ) ) ) {
			return;
		}

		( $this->provision )( (int) $site->blog_id );
	}
}
