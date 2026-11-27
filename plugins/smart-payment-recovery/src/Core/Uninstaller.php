<?php
/**
 * Uninstall routines.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

use SmartPaymentRecovery\Database\Schema;

/**
 * Runs from uninstall.php. Always revokes capabilities; removes data only when the site opted in.
 */
final class Uninstaller {

	/**
	 * Uninstall for the current site, or every site on multisite.
	 *
	 * @return void
	 */
	public static function run(): void {
		if ( is_multisite() ) {
			SiteIterator::each_site(
				static function () {
					self::run_site();
				}
			);
			return;
		}

		self::run_site();
	}

	/**
	 * Uninstall one site. Capabilities go first, then the per-site data decision.
	 *
	 * @return void
	 */
	private static function run_site(): void {
		Capabilities::revoke();

		if ( ! Capabilities::setting_enabled( 'delete_data_on_uninstall' ) ) {
			return;
		}

		self::drop_tables();
		self::delete_options();
	}

	/**
	 * Drop the plugin tables.
	 *
	 * @return void
	 */
	private static function drop_tables(): void {
		global $wpdb;

		foreach ( Schema::TABLES as $short ) {
			$table = Schema::table( $short );
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Identifier cannot be prepared; it comes only from the Schema::TABLES allow-list.
		}
	}

	/**
	 * Delete plugin options and transients.
	 *
	 * @return void
	 */
	private static function delete_options(): void {
		global $wpdb;

		delete_option( Capabilities::SETTINGS_OPTION );
		delete_option( Schema::OPTION );

		$patterns = array(
			$wpdb->esc_like( 'wcspr_' ) . '%',
			$wpdb->esc_like( '_transient_wcspr_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_wcspr_' ) . '%',
		);

		foreach ( $patterns as $like ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off uninstall cleanup; the options table name is core's.
		}
	}
}
