<?php
/**
 * Activation routines.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

use SmartPaymentRecovery\Database\Migrator;
use SmartPaymentRecovery\Logging\FallbackLogger;

/**
 * Static entry points for register_activation_hook and new-site provisioning.
 */
final class Activator {

	/**
	 * Sites handled per get_sites() page.
	 */
	private const BATCH = 100;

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

		$offset = 0;

		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => self::BATCH,
					'offset'  => $offset,
					'orderby' => 'id',
					'order'   => 'ASC',
				)
			);

			foreach ( $ids as $blog_id ) {
				self::activate_site( (int) $blog_id );
			}

			$fetched = count( $ids );
			$offset += self::BATCH;
		} while ( self::BATCH === $fetched );
	}

	/**
	 * Provision one site.
	 *
	 * @param int $blog_id Blog id.
	 * @return void
	 */
	public static function activate_site( int $blog_id ): void {
		switch_to_blog( $blog_id );

		try {
			self::provision_current_site();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Migrate the schema for the current site.
	 *
	 * @return void
	 */
	private static function provision_current_site(): void {
		global $wpdb;

		( new Migrator( $wpdb, new FallbackLogger() ) )->maybe_migrate();
		// Task 5: grant capabilities here.
	}
}
