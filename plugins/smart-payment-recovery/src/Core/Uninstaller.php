<?php
/**
 * Uninstall routines.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

use SmartPaymentRecovery\Database\Schema;
use SmartPaymentRecovery\Logging\FallbackLogger;
use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Security\Redactor;

/**
 * Runs from uninstall.php. Always revokes capabilities; removes data only when the site opted in.
 *
 * Boundary rule: Pro is a separate add-on with its own uninstall, so Free never deletes or revokes
 * anything under the wcspr_pro_ prefix (options, transients or capabilities).
 */
final class Uninstaller {

	/**
	 * Uninstall for the current site, or every site on multisite.
	 *
	 * @param LoggerInterface|null $logger Logger for failures. Defaults to the fallback logger.
	 * @return void
	 */
	public static function run( ?LoggerInterface $logger = null ): void {
		$logger = $logger ?? new FallbackLogger( null, new Redactor() );

		if ( is_multisite() ) {
			SiteIterator::each_site(
				static function () use ( $logger ) {
					self::run_site( $logger );
				}
			);
			return;
		}

		self::run_site( $logger );
	}

	/**
	 * Uninstall one site. Capabilities go first, then the per-site data decision.
	 *
	 * @param LoggerInterface $logger Logger.
	 * @return void
	 */
	private static function run_site( LoggerInterface $logger ): void {
		Capabilities::revoke();

		if ( ! Capabilities::setting_enabled( 'delete_data_on_uninstall' ) ) {
			return;
		}

		self::drop_tables( $logger );
		self::delete_options( $logger );
	}

	/**
	 * Drop the plugin tables.
	 *
	 * @param LoggerInterface $logger Logger.
	 * @return void
	 */
	private static function drop_tables( LoggerInterface $logger ): void {
		global $wpdb;

		foreach ( Schema::TABLES as $short ) {
			$table  = Schema::table( $short );
			$result = $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Identifier cannot be prepared; it comes only from the Schema::TABLES allow-list.

			if ( false === $result ) {
				$logger->log(
					'error',
					'Uninstall could not drop a table.',
					array(
						'table' => $table,
						'error' => (string) $wpdb->last_error,
					)
				);
			}
		}
	}

	/**
	 * Delete plugin options and transients.
	 *
	 * @param LoggerInterface $logger Logger.
	 * @return void
	 */
	private static function delete_options( LoggerInterface $logger ): void {
		global $wpdb;

		delete_option( Capabilities::SETTINGS_OPTION );
		delete_option( Schema::OPTION );

		$pro = $wpdb->esc_like( 'wcspr_pro_' );

		// Each entry: LIKE pattern to delete, LIKE pattern to keep (Pro data).
		$patterns = array(
			array( $wpdb->esc_like( 'wcspr_' ) . '%', $pro . '%' ),
			array( $wpdb->esc_like( '_transient_wcspr_' ) . '%', $wpdb->esc_like( '_transient_' ) . $pro . '%' ),
			array( $wpdb->esc_like( '_transient_timeout_wcspr_' ) . '%', $wpdb->esc_like( '_transient_timeout_' ) . $pro . '%' ),
		);

		foreach ( $patterns as list( $like, $keep ) ) {
			$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $like, $keep ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off uninstall cleanup; the options table name is core's.

			if ( false === $result ) {
				$logger->log(
					'error',
					'Uninstall could not delete options.',
					array(
						'pattern' => $like,
						'error'   => (string) $wpdb->last_error,
					)
				);
			}
		}
	}
}
