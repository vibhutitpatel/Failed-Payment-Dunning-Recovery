<?php
/**
 * Per-event, per-template send lock.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The table name is $wpdb->options; values go through prepare(). Exception messages are not output.

namespace SmartPaymentRecovery\Email;

use SmartPaymentRecovery\Logging\LoggerInterface;

/**
 * Stops two overlapping runs of the same (event, template) job from both sending.
 *
 * The lock is an option row created with an atomic INSERT IGNORE: option_name is a unique key, so only one request
 * gets an affected-row count of 1. This is the technique of WP_Upgrader::create_lock() in WordPress core
 * (wp-admin/includes/class-wp-upgrader.php). A lock older than STALE_AFTER seconds belongs to a run that died and is
 * taken over with a conditional UPDATE, so only one taker wins. Release goes through delete_option().
 *
 * It is best effort in one respect: a send that runs longer than STALE_AFTER could be overlapped. A mail send is far
 * shorter than that.
 */
final class SendLock {

	/**
	 * Seconds after which a held lock counts as abandoned.
	 */
	const STALE_AFTER = 600;

	/**
	 * Database handle.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Logger.
	 *
	 * @var LoggerInterface
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param \wpdb           $wpdb   Database handle.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct( \wpdb $wpdb, LoggerInterface $logger ) {
		$this->wpdb   = $wpdb;
		$this->logger = $logger;
	}

	/**
	 * Option name for a pair.
	 *
	 * @param int    $event_id Event id.
	 * @param string $template Template key.
	 * @return string
	 */
	public static function name( int $event_id, string $template ): string {
		return 'wcspr_lock_mail_' . $event_id . '_' . $template;
	}

	/**
	 * Try to take the lock.
	 *
	 * @param int    $event_id Event id.
	 * @param string $template Template key.
	 * @return bool True when this call now holds the lock; false when another run holds it.
	 *
	 * @throws \RuntimeException When a query fails, so a database problem is never read as "free".
	 */
	public function acquire( int $event_id, string $template ): bool {
		$options = $this->wpdb->options;
		$name    = self::name( $event_id, $template );
		$now     = time();

		$inserted = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT IGNORE INTO {$options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name,
				(string) $now
			)
		);

		if ( false === $inserted ) {
			throw new \RuntimeException( 'The send lock could not be created.' );
		}

		if ( (int) $inserted > 0 ) {
			return true;
		}

		$held = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT option_value FROM {$options} WHERE option_name = %s", $name ) );

		if ( '' !== (string) $this->wpdb->last_error ) {
			throw new \RuntimeException( 'The send lock could not be read.' );
		}

		if ( ! is_string( $held ) || 1 !== preg_match( '/^\d+$/', $held ) || $now - (int) $held <= self::STALE_AFTER ) {
			return false;
		}

		$taken = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				(string) $now,
				$name,
				$held
			)
		);

		if ( false === $taken ) {
			throw new \RuntimeException( 'The send lock could not be taken over.' );
		}

		if ( (int) $taken > 0 ) {
			$this->logger->warning(
				'A stale email send lock was taken over.',
				array(
					'event_id' => $event_id,
					'template' => $template,
				)
			);
		}

		return (int) $taken > 0;
	}

	/**
	 * Release the lock.
	 *
	 * @param int    $event_id Event id.
	 * @param string $template Template key.
	 * @return void
	 */
	public function release( int $event_id, string $template ): void {
		if ( ! delete_option( self::name( $event_id, $template ) ) ) {
			$this->logger->warning(
				'An email send lock could not be released.',
				array(
					'event_id' => $event_id,
					'template' => $template,
				)
			);
		}
	}
}
