<?php
/**
 * Plugin Name:       Smart Payment Recovery for WooCommerce
 * Plugin URI:        https://github.com/vibhuti-crescentek/Failed-Payment-Dunning-Recovery
 * Description:       Detects failed WooCommerce subscription renewal payments, retries them safely and runs customer recovery communication.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Smart Payment Recovery contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       smart-payment-recovery
 *
 * @package SmartPaymentRecovery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Guard against loading the plugin twice.
if ( defined( 'WCSPR_VERSION' ) ) {
	return;
}

define( 'WCSPR_VERSION', '0.1.0' );
define( 'WCSPR_FILE', __FILE__ );
define( 'WCSPR_PATH', plugin_dir_path( __FILE__ ) );
define( 'WCSPR_URL', plugin_dir_url( __FILE__ ) );

require_once WCSPR_PATH . 'autoload.php';

// Minimum versions live on the class so the requirements gate is testable without WordPress.
// Public constants for Pro and add-ons; nothing in this plugin reads them (spec-mandated).
define( 'WCSPR_MIN_PHP', \SmartPaymentRecovery\Core\Requirements::MIN_PHP );
define( 'WCSPR_MIN_WP', \SmartPaymentRecovery\Core\Requirements::MIN_WP );

// Activation must run before plugins_loaded, so it is hooked here. Network-wide activation iterates every site.
register_activation_hook( __FILE__, array( \SmartPaymentRecovery\Core\Activator::class, 'activate' ) );

// Deactivation only stops scheduled work. Data and capabilities are kept until uninstall.
register_deactivation_hook( __FILE__, array( \SmartPaymentRecovery\Core\Deactivator::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		$requirements = new \SmartPaymentRecovery\Core\Requirements( new \SmartPaymentRecovery\Core\WpEnvironment() );

		if ( ! $requirements->can_boot() ) {
			// Still explain why the plugin did not start. Plugin is not booted on this path.
			( new \SmartPaymentRecovery\Admin\RequirementsNotice( $requirements ) )->register();
			return;
		}

		// Boot registers the notice as a service, so soft warnings such as missing Subscriptions still show.
		// A failure is logged and shown as an admin notice instead of fataling every request.
		( new \SmartPaymentRecovery\Core\BootGuard( new \SmartPaymentRecovery\Logging\FallbackLogger( null, new \SmartPaymentRecovery\Security\Redactor() ) ) )->run(
			static function () use ( $requirements ) {
				\SmartPaymentRecovery\Core\Plugin::instance()->boot( $requirements );
			}
		);
	},
	20
);
