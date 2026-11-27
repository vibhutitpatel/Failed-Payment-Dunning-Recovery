<?php
/**
 * Deactivation routines.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * Stops scheduled work. Keeps data and capabilities so reactivation loses nothing.
 */
final class Deactivator {

	/**
	 * Action Scheduler group used by every job of this plugin.
	 */
	const AS_GROUP = 'wcspr';

	/**
	 * WP-Cron fallback hook.
	 */
	const CRON_HOOK = 'wcspr_cleanup';

	/**
	 * Deactivation hook callback.
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 * @return void
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			SiteIterator::each_site(
				static function () {
					self::deactivate_current_site();
				}
			);
			return;
		}

		self::deactivate_current_site();
	}

	/**
	 * Unschedule jobs for the current site.
	 *
	 * @return void
	 */
	private static function deactivate_current_site(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::AS_GROUP );
		}

		wp_clear_scheduled_hook( self::CRON_HOOK );
	}
}
