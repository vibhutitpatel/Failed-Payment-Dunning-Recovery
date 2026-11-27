<?php
/**
 * Multisite site iteration.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * Runs a callback in each site of the network, in batches, always restoring the blog.
 */
final class SiteIterator {

	/**
	 * Sites handled per get_sites() page.
	 */
	private const BATCH = 100;

	/**
	 * Run a callback once per site id.
	 *
	 * @param callable $callback Receives the blog id (int); runs with that blog switched in.
	 * @return void
	 */
	public static function each_site( callable $callback ): void {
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
				self::in_site( (int) $blog_id, $callback );
			}

			$fetched = count( $ids );
			$offset += self::BATCH;
		} while ( self::BATCH === $fetched );
	}

	/**
	 * Run a callback inside one site, restoring the previous blog even when it throws.
	 *
	 * @param int      $blog_id  Blog id.
	 * @param callable $callback Receives the blog id.
	 * @return void
	 */
	public static function in_site( int $blog_id, callable $callback ): void {
		switch_to_blog( $blog_id );

		try {
			$callback( $blog_id );
		} finally {
			restore_current_blog();
		}
	}
}
