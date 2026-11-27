<?php
/**
 * Payment attempt table access.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Table names come only from Schema::table(); values go through prepare(). Exception messages are not output.

namespace SmartPaymentRecovery\Database;

/**
 * Records and lists payment attempts for an event.
 */
final class AttemptRepository extends AbstractRepository {

	/**
	 * MySQL error numbers worth retrying: duplicate key, deadlock, lock wait timeout.
	 */
	const RETRY_ERRNOS = array( 1062, 1213, 1205 );

	/**
	 * Attempts to run the INSERT before giving up.
	 */
	const MAX_TRIES = 3;

	/**
	 * Record an attempt. The number is MAX(attempt_no) + 1 for the event, computed in the INSERT itself.
	 *
	 * The unique key (event_id, attempt_no) rejects two writers that pick the same number, and InnoDB can kill one of
	 * two concurrent INSERT ... SELECT statements with a deadlock. Both cases (and a lock wait timeout) are retried,
	 * up to three tries in all.
	 *
	 * @param int    $event_id Event id.
	 * @param string $source   What produced the attempt (for example wcs_hook).
	 * @param int    $order_id Order the attempt belongs to.
	 * @param string $result   Result code.
	 * @return int The new attempt number; 0 on failure (logged).
	 */
	public function record( int $event_id, string $source, int $order_id, string $result ): int {
		$table    = $this->table( 'attempts' );
		$sql      = "INSERT INTO {$table} (event_id, attempt_no, source, order_id, result, created_at) SELECT %d, COALESCE(MAX(attempt_no), 0) + 1, %s, %d, %s, %s FROM {$table} WHERE event_id = %d";
		$inserted = false;

		for ( $try = 1; $try <= self::MAX_TRIES; $try++ ) {
			$inserted = $this->wpdb->query(
				$this->wpdb->prepare(
					$sql,
					$event_id,
					substr( $source, 0, 32 ),
					$order_id,
					substr( $result, 0, 32 ),
					gmdate( 'Y-m-d H:i:s' ),
					$event_id
				)
			);

			if ( false !== $inserted || ! $this->is_retryable_error() ) {
				break;
			}

			if ( $try < self::MAX_TRIES ) {
				$this->logger->debug(
					'Retrying a payment attempt insert after a lock conflict.',
					array(
						'event_id' => $event_id,
						'try'      => $try,
						'error'    => $this->last_error(),
					)
				);
			}
		}

		if ( false === $inserted || (int) $this->wpdb->insert_id <= 0 ) {
			$this->log_failure( 'Could not record a payment attempt.', $table, array( 'event_id' => $event_id ) );

			return 0;
		}

		$number = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT attempt_no FROM {$table} WHERE id = %d", (int) $this->wpdb->insert_id ) );

		return (int) $number;
	}

	/**
	 * Delete the attempts of events that no longer exist.
	 *
	 * @param int[] $ids Event ids.
	 * @return int Rows deleted; 0 on failure (logged).
	 */
	public function delete_attempts_for_events( array $ids ): int {
		$ids = array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static function ( $id ) {
					return $id > 0;
				}
			)
		);

		if ( array() === $ids ) {
			return 0;
		}

		$table  = $this->table( 'attempts' );
		$result = $this->wpdb->query(
			$this->wpdb->prepare( "DELETE FROM {$table} WHERE event_id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids )
		);

		if ( false === $result ) {
			$this->log_failure( 'Could not delete attempts of removed events.', $table );

			return 0;
		}

		return (int) $result;
	}

	/**
	 * Whether the last failed query was a duplicate key, deadlock or lock wait timeout.
	 *
	 * Uses the MySQL error number when the mysqli handle is available. Only without an error number does it fall
	 * back to the error text.
	 *
	 * @return bool
	 */
	private function is_retryable_error(): bool {
		// wpdb::$dbh is protected (read through __get() in WordPress); bind to the object's own class to read it.
		$dbh   = \Closure::bind(
			function () {
				return $this->dbh ?? null;
			},
			$this->wpdb,
			get_class( $this->wpdb )
		)();
		$errno = $dbh instanceof \mysqli ? (int) $dbh->errno : 0;

		if ( $errno > 0 ) {
			return in_array( $errno, self::RETRY_ERRNOS, true );
		}

		$error = $this->last_error();

		return false !== stripos( $error, 'Duplicate' ) || false !== stripos( $error, 'Deadlock' ) || false !== stripos( $error, 'Lock wait timeout' );
	}

	/**
	 * Attempts for an event, oldest first.
	 *
	 * @param int $event_id Event id.
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws \RuntimeException When the query fails.
	 */
	public function for_event( int $event_id ): array {
		$table = $this->table( 'attempts' );
		$rows  = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %d ORDER BY attempt_no ASC", $event_id ), 'ARRAY_A' );
		$this->throw_on_query_error( $table );

		return is_array( $rows ) ? $rows : array();
	}
}
