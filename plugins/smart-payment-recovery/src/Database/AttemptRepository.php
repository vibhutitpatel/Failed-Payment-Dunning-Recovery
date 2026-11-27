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
	 * Record an attempt. The number is MAX(attempt_no) + 1 for the event, computed in the INSERT itself.
	 *
	 * The unique key (event_id, attempt_no) rejects two concurrent writers picking the same number; the loser retries once.
	 *
	 * @param int    $event_id Event id.
	 * @param string $source   What produced the attempt (for example wcs_hook).
	 * @param int    $order_id Order the attempt belongs to.
	 * @param string $result   Result code.
	 * @return int The new attempt number; 0 on failure (logged).
	 */
	public function record( int $event_id, string $source, int $order_id, string $result ): int {
		$table = $this->table( 'attempts' );
		$sql   = "INSERT INTO {$table} (event_id, attempt_no, source, order_id, result, created_at) SELECT %d, COALESCE(MAX(attempt_no), 0) + 1, %s, %d, %s, %s FROM {$table} WHERE event_id = %d";

		for ( $try = 1; $try <= 2; $try++ ) {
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

			if ( false !== $inserted ) {
				break;
			}

			if ( false === stripos( $this->last_error(), 'Duplicate' ) ) {
				break;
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
