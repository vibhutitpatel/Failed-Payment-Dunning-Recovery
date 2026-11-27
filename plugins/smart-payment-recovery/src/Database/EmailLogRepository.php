<?php
/**
 * Email log table access.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Table names come only from Schema::table(); values go through prepare(). Exception messages are not output.

namespace SmartPaymentRecovery\Database;

/**
 * Records what happened to each recovery email job. A row holds ids, the template key, a status and a short code.
 * It never holds a recipient address, a name or any part of the message.
 *
 * Test sends (the admin "send test email" action) are recorded with the code "test". has_sent() ignores those rows,
 * so a test never blocks, or stands in for, a real send.
 */
final class EmailLogRepository extends AbstractRepository {

	const STATUS_SENT    = 'sent';
	const STATUS_FAILED  = 'failed';
	const STATUS_SKIPPED = 'skipped';
	const STATUSES       = array( self::STATUS_SENT, self::STATUS_FAILED, self::STATUS_SKIPPED );

	/**
	 * Code that marks a row written by the test email action.
	 */
	const CODE_TEST = 'test';

	/**
	 * Maximum rows for_event() returns.
	 */
	const MAX_ROWS = 200;

	/**
	 * Record one outcome.
	 *
	 * @param int    $event_id Event id.
	 * @param string $template Template key.
	 * @param string $status   sent, failed or skipped.
	 * @param string $code     Short reason code, or an empty string.
	 * @return bool True when the row was written; false on failure (logged).
	 *
	 * @throws \InvalidArgumentException For a status outside the allow-list.
	 */
	public function record( int $event_id, string $template, string $status, string $code ): bool {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown email log status.' );
		}

		$table = $this->table( 'emails' );
		$row   = array(
			'event_id'   => $event_id,
			'template'   => substr( $template, 0, 64 ),
			'status'     => $status,
			'error_code' => substr( $code, 0, 64 ),
			'sent_at'    => gmdate( 'Y-m-d H:i:s' ),
		);

		if ( false === $this->wpdb->insert( $table, $row, array( '%d', '%s', '%s', '%s', '%s' ) ) ) {
			$this->log_failure(
				'Could not write an email log entry.',
				$table,
				array(
					'event_id' => $event_id,
					'template' => $template,
					'status'   => $status,
				)
			);

			return false;
		}

		return true;
	}

	/**
	 * Whether a real (non-test) send of this template is already recorded for the event.
	 *
	 * @param int    $event_id Event id.
	 * @param string $template Template key.
	 * @return bool
	 *
	 * @throws \RuntimeException When the query fails, so a failure is never read as "not sent".
	 *
	 * @phpstan-impure Another request can write a sent row between two calls.
	 */
	public function has_sent( int $event_id, string $template ): bool {
		$table = $this->table( 'emails' );
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND template = %s AND status = %s AND error_code <> %s",
				$event_id,
				$template,
				self::STATUS_SENT,
				self::CODE_TEST
			)
		);
		$this->throw_on_query_error( $table );

		return (int) $count > 0;
	}

	/**
	 * Log rows for one event, oldest first.
	 *
	 * @param int $event_id Event id.
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws \RuntimeException When the query fails.
	 */
	public function for_event( int $event_id ): array {
		$table = $this->table( 'emails' );
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %d ORDER BY id ASC LIMIT %d", $event_id, self::MAX_ROWS ),
			'ARRAY_A'
		);
		$this->throw_on_query_error( $table );

		return is_array( $rows ) ? $rows : array();
	}
}
