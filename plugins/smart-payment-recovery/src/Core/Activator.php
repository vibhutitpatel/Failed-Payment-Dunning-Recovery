<?php
/**
 * Activation routines.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

use SmartPaymentRecovery\Database\Migrator;
use SmartPaymentRecovery\Logging\FallbackLogger;
use SmartPaymentRecovery\Security\Redactor;

/**
 * Static entry points for register_activation_hook and new-site provisioning.
 */
final class Activator {

	/**
	 * Activation hook callback.
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 * @return void
	 */
	public static function activate( bool $network_wide ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			self::provision_current_site();
			return;
		}

		SiteIterator::each_site(
			static function () {
				self::provision_current_site();
			}
		);
	}

	/**
	 * Provision one site.
	 *
	 * @param int $blog_id Blog id.
	 * @return void
	 */
	public static function activate_site( int $blog_id ): void {
		SiteIterator::in_site(
			$blog_id,
			static function () {
				self::provision_current_site();
			}
		);
	}

	/**
	 * Migrate the schema and grant capabilities for the current site.
	 *
	 * A migration that does not finish is logged and recorded in an option, which the admin notice reads.
	 *
	 * @return void
	 */
	private static function provision_current_site(): void {
		global $wpdb;

		$logger = new FallbackLogger( null, new Redactor() );

		// Activation forces the run: a backoff from an earlier failure must not hide a fix.
		if ( ! ( new Migrator( $wpdb, $logger ) )->maybe_migrate( true ) ) {
			$logger->error( 'Database migration did not finish during activation.', array( 'blog_id' => get_current_blog_id() ) );
			update_option( Migrator::ACTIVATION_FAILED, time(), false );
		}

		Capabilities::grant();
	}
}
