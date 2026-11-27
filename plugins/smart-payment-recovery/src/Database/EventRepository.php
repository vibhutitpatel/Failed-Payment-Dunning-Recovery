<?php
/**
 * Recovery event table access.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnsupportedPlaceholder, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Table names come only from Schema::table(); every fragment joined into a query is a fixed string or a list of placeholders, and values go through prepare(). Exception messages are not output.

namespace SmartPaymentRecovery\Database;

use SmartPaymentRecovery\Recovery\EventStatus;

/**
 * Reads and writes recovery events.
 */
final class EventRepository extends AbstractRepository {

	/**
	 * Maximum rows per admin page.
	 */
	const MAX_PER_PAGE = 100;

	/**
	 * Maximum rows per stream page.
	 */
	const MAX_STREAM = 1000;

	/**
	 * Columns that insert() accepts, with their placeholders.
	 */
	const INSERT_FORMATS = array(
		'subscription_id'  => '%d',
		'renewal_order_id' => '%d',
		'customer_id'      => '%d',
		'gateway_id'       => '%s',
		'amount'           => '%s',
		'currency'         => '%s',
		'failure_code'     => '%s',
		'failure_message'  => '%s',
		'status'           => '%s',
		'detected_at'      => '%s',
		'recovered_at'     => '%s',
		'updated_at'       => '%s',
	);

	/**
	 * Maximum events one retention pass deletes.
	 */
	const MAX_DELETE = 1000;

	/**
	 * Fields breakdown() may group by.
	 */
	const BREAKDOWN_FIELDS = array( 'gateway_id', 'failure_code', 'status' );

	/**
	 * One event.
	 *
	 * @param int $id Event id.
	 * @return array<string, mixed>|null
	 *
	 * @throws \RuntimeException When the query fails.
	 */
	public function find( int $id ): ?array {
		$table = $this->table( 'events' );
		$row   = $this->wpdb->get_row( $this->wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), 'ARRAY_A' );
		$this->throw_on_query_error( $table );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The event for a renewal order.
	 *
	 * @param int $order_id Renewal order id.
	 * @return array<string, mixed>|null
	 *
	 * @throws \RuntimeException When the query fails.
	 */
	public function find_by_renewal_order( int $order_id ): ?array {
		$table = $this->table( 'events' );
		$row   = $this->wpdb->get_row( $this->wpdb->prepare( "SELECT * FROM {$table} WHERE renewal_order_id = %d", $order_id ), 'ARRAY_A' );
		$this->throw_on_query_error( $table );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The most recent event, by id.
	 *
	 * @return array<string, mixed>|null Null when there are no events.
	 *
	 * @throws \RuntimeException When the query fails.
	 */
	public function latest(): ?array {
		$table = $this->table( 'events' );
		$row   = $this->wpdb->get_row( $this->wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", 1 ), 'ARRAY_A' );
		$this->throw_on_query_error( $table );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Insert an event, ignoring a duplicate renewal order.
	 *
	 * Required keys: subscription_id and renewal_order_id. Unknown keys are dropped.
	 *
	 * @param array<string, mixed> $row Column values.
	 * @return array{id: int, created: bool} created is true only for a new row. On a duplicate renewal order the id
	 *                                       is the existing row's and created is false. On DB failure id is 0 (logged).
	 *
	 * @throws \InvalidArgumentException When a required key is missing or the status is unknown.
	 */
	public function insert_or_get( array $row ): array {
		$now = gmdate( 'Y-m-d H:i:s' );
		$row = array_merge(
			array(
				'customer_id'     => 0,
				'gateway_id'      => '',
				'amount'          => '0.0000',
				'currency'        => '',
				'failure_code'    => '',
				'failure_message' => '',
				'status'          => EventStatus::PENDING,
				'detected_at'     => $now,
				'updated_at'      => $now,
			),
			$row
		);

		$renewal_order_id = (int) ( $row['renewal_order_id'] ?? 0 );

		if ( (int) ( $row['subscription_id'] ?? 0 ) <= 0 || $renewal_order_id <= 0 ) {
			throw new \InvalidArgumentException( 'An event needs a subscription id and a renewal order id.' );
		}

		if ( ! in_array( (string) $row['status'], EventStatus::all(), true ) ) {
			throw new \InvalidArgumentException( 'Unknown event status.' );
		}

		$row['gateway_id']      = mb_substr( (string) $row['gateway_id'], 0, 100, 'UTF-8' );
		$row['failure_code']    = mb_substr( (string) $row['failure_code'], 0, 100, 'UTF-8' );
		$row['failure_message'] = mb_substr( (string) $row['failure_message'], 0, 255, 'UTF-8' );
		$row['currency']        = strtoupper( substr( (string) $row['currency'], 0, 3 ) );

		$columns = array();
		$formats = array();
		$values  = array();

		foreach ( self::INSERT_FORMATS as $column => $format ) {
			if ( ! array_key_exists( $column, $row ) || null === $row[ $column ] ) {
				continue;
			}

			$columns[] = $column;
			$formats[] = $format;
			$values[]  = '%d' === $format ? (int) $row[ $column ] : (string) $row[ $column ];
		}

		$table  = $this->table( 'events' );
		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT IGNORE INTO {$table} (" . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $formats ) . ')',
				$values
			)
		);

		if ( false === $result ) {
			$this->log_failure( 'Could not insert a recovery event.', $table, array( 'renewal_order_id' => $renewal_order_id ) );

			return array(
				'id'      => 0,
				'created' => false,
			);
		}

		$id = (int) $this->wpdb->insert_id;

		if ( $id > 0 ) {
			return array(
				'id'      => $id,
				'created' => true,
			);
		}

		// INSERT IGNORE skipped a duplicate renewal order: hand back the row that is already there.
		try {
			$existing = $this->find_by_renewal_order( $renewal_order_id );
		} catch ( \RuntimeException $e ) {
			$this->log_failure( 'Could not read back an existing recovery event.', $table, array( 'renewal_order_id' => $renewal_order_id ) );

			return array(
				'id'      => 0,
				'created' => false,
			);
		}

		if ( null === $existing ) {
			$this->logger->error(
				'Event insert was ignored but no row exists for the renewal order.',
				array(
					'table'            => $table,
					'renewal_order_id' => $renewal_order_id,
				)
			);

			return array(
				'id'      => 0,
				'created' => false,
			);
		}

		return array(
			'id'      => (int) $existing['id'],
			'created' => false,
		);
	}

	/**
	 * Insert an event, ignoring a duplicate renewal order. Wrapper over insert_or_get() for callers that only need the id.
	 *
	 * @param array<string, mixed> $row Column values.
	 * @return int Id of the inserted or existing row; 0 on DB failure (logged).
	 *
	 * @throws \InvalidArgumentException When a required key is missing or the status is unknown.
	 */
	public function insert( array $row ): int {
		return $this->insert_or_get( $row )['id'];
	}

	/**
	 * Change status only if the row is still in one of the expected statuses (the race guard).
	 *
	 * @param int         $id            Event id.
	 * @param string[]    $from_statuses Statuses the row may currently have.
	 * @param string      $to            New status.
	 * @param string|null $recovered_at  UTC datetime to store in recovered_at. Null leaves the column alone, except when
	 *                                  $to is recovered, where it defaults to now.
	 * @return bool True when a row changed; false when none matched or the query failed (logged).
	 *
	 * @throws \InvalidArgumentException For an unknown status or an empty $from_statuses.
	 */
	public function update_status( int $id, array $from_statuses, string $to, ?string $recovered_at = null ): bool {
		if ( ! in_array( $to, EventStatus::all(), true ) || array() === $from_statuses ) {
			throw new \InvalidArgumentException( 'Unknown event status.' );
		}

		foreach ( $from_statuses as $from ) {
			if ( ! in_array( $from, EventStatus::all(), true ) ) {
				throw new \InvalidArgumentException( 'Unknown event status.' );
			}
		}

		$from_statuses = array_values( $from_statuses );

		if ( EventStatus::RECOVERED === $to && null === $recovered_at ) {
			$recovered_at = gmdate( 'Y-m-d H:i:s' );
		}

		$table = $this->table( 'events' );
		$set   = 'status = %s, updated_at = %s';
		$args  = array( $to, gmdate( 'Y-m-d H:i:s' ) );

		if ( null !== $recovered_at ) {
			$set   .= ', recovered_at = %s';
			$args[] = $recovered_at;
		}

		$args[] = $id;
		$args   = array_merge( $args, $from_statuses );
		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$table} SET {$set} WHERE id = %d AND status IN (" . $this->placeholders( count( $from_statuses ), '%s' ) . ')',
				$args
			)
		);

		if ( false === $result ) {
			$this->log_failure( 'Could not update an event status.', $table, array( 'event_id' => $id ) );

			return false;
		}

		return (int) $result > 0;
	}

	/**
	 * One page of events, newest first, each with its attempt count.
	 *
	 * @param array<string, mixed> $filters  Optional status, date_from, date_to, customer_id, subscription_id, order_id.
	 * @param int                  $page     Page number, from 1.
	 * @param int                  $per_page Rows per page, clamped to 1-100.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 *
	 * @throws \RuntimeException When a query fails.
	 */
	public function paginate( array $filters, int $page, int $per_page ): array {
		$table                 = $this->table( 'events' );
		$page                  = max( 1, $page );
		$per_page              = min( self::MAX_PER_PAGE, max( 1, $per_page ) );
		list( $clause, $args ) = $this->where( $filters );
		$columns               = $this->columns();

		$total = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$clause}", $args ) );
		$this->throw_on_query_error( $table );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT {$columns} FROM {$table} WHERE {$clause} ORDER BY detected_at DESC, id DESC LIMIT %d OFFSET %d",
				array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) )
			),
			'ARRAY_A'
		);
		$this->throw_on_query_error( $table );

		return array(
			'items' => $this->with_integer_attempts( $rows ),
			'total' => (int) $total,
		);
	}

	/**
	 * Event counts per status, plus recovered revenue per currency. Currencies are never added together.
	 *
	 * Counts use events detected in the range. Revenue uses events recovered in the range. Both ends are inclusive.
	 *
	 * @param string $from_utc Range start, "Y-m-d H:i:s" UTC.
	 * @param string $to_utc   Range end, "Y-m-d H:i:s" UTC.
	 * @return array{total: int, by_status: array<string, int>, recovered_revenue: array<string, string>}
	 *
	 * @throws \RuntimeException When a query fails.
	 */
	public function metrics( string $from_utc, string $to_utc ): array {
		$table = $this->table( 'events' );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT status, COUNT(*) AS c FROM {$table} WHERE detected_at >= %s AND detected_at <= %s GROUP BY status",
				$from_utc,
				$to_utc
			),
			'ARRAY_A'
		);
		$this->throw_on_query_error( $table );

		$by_status = array_fill_keys( EventStatus::all(), 0 );
		$total     = 0;

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$count  = (int) $row['c'];
			$total += $count;

			if ( isset( $by_status[ $row['status'] ] ) ) {
				$by_status[ $row['status'] ] = $count;
			}
		}

		$revenue_rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT currency, SUM(amount) AS revenue FROM {$table} WHERE status = %s AND recovered_at >= %s AND recovered_at <= %s GROUP BY currency ORDER BY currency ASC",
				EventStatus::RECOVERED,
				$from_utc,
				$to_utc
			),
			'ARRAY_A'
		);
		$this->throw_on_query_error( $table );

		$revenue = array();

		foreach ( is_array( $revenue_rows ) ? $revenue_rows : array() as $row ) {
			$revenue[ (string) $row['currency'] ] = (string) $row['revenue'];
		}

		return array(
			'total'             => $total,
			'by_status'         => $by_status,
			'recovered_revenue' => $revenue,
		);
	}

	/**
	 * Event counts grouped by one allow-listed field, for events detected in the range.
	 *
	 * A failed query throws a RuntimeException that names the table only.
	 *
	 * @param string $field    One of gateway_id, failure_code, status.
	 * @param string $from_utc Range start, "Y-m-d H:i:s" UTC.
	 * @param string $to_utc   Range end, "Y-m-d H:i:s" UTC.
	 * @return array<string, int> Count per value, largest first.
	 *
	 * @throws \InvalidArgumentException For a field outside the allow-list.
	 */
	public function breakdown( string $field, string $from_utc, string $to_utc ): array {
		if ( ! in_array( $field, self::BREAKDOWN_FIELDS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown breakdown field.' );
		}

		$table = $this->table( 'events' );
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT {$field} AS k, COUNT(*) AS c FROM {$table} WHERE detected_at >= %s AND detected_at <= %s GROUP BY {$field} ORDER BY c DESC, k ASC",
				$from_utc,
				$to_utc
			),
			'ARRAY_A'
		);
		$this->throw_on_query_error( $table );

		$out = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['k'] ] = (int) $row['c'];
		}

		return $out;
	}

	/**
	 * One keyset page of events in id order, for CSV export.
	 *
	 * @param array<string, mixed> $filters  Same filters as paginate().
	 * @param int                  $after_id Return rows with an id greater than this (0 for the first page).
	 * @param int                  $limit    Rows to return, clamped to 1-1000.
	 * @return array<int, array<string, mixed>> Rows with an integer attempts count.
	 *
	 * @throws \RuntimeException When the query fails.
	 */
	public function stream( array $filters, int $after_id, int $limit ): array {
		$table                 = $this->table( 'events' );
		$limit                 = min( self::MAX_STREAM, max( 1, $limit ) );
		list( $clause, $args ) = $this->where( $filters );
		$columns               = $this->columns();

		$args[] = max( 0, $after_id );
		$args[] = $limit;

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT {$columns} FROM {$table} WHERE {$clause} AND id > %d ORDER BY id ASC LIMIT %d",
				$args
			),
			'ARRAY_A'
		);
		$this->throw_on_query_error( $table );

		return $this->with_integer_attempts( $rows );
	}

	/**
	 * Detach events from a customer and clear the free-text failure message (privacy eraser).
	 *
	 * @param int $customer_id Customer id.
	 * @return int Rows changed; 0 on failure (logged).
	 */
	public function anonymize_customer( int $customer_id ): int {
		if ( $customer_id <= 0 ) {
			return 0;
		}

		$table  = $this->table( 'events' );
		$result = $this->wpdb->query(
			$this->wpdb->prepare( "UPDATE {$table} SET customer_id = 0, failure_message = '' WHERE customer_id = %d", $customer_id )
		);

		if ( false === $result ) {
			$this->log_failure( 'Could not anonymize events.', $table, array( 'customer_id' => $customer_id ) );

			return 0;
		}

		return (int) $result;
	}

	/**
	 * Delete closed events detected before a UTC datetime. Open events are kept.
	 *
	 * Attempts are not touched here: the caller removes them for the returned ids with
	 * AttemptRepository::delete_attempts_for_events(), after the events are gone, so a failed events DELETE never
	 * leaves events without their attempts.
	 *
	 * @param string $utc   Cutoff, "Y-m-d H:i:s" UTC.
	 * @param int    $limit Maximum events to delete, from 1 to 1000.
	 * @return int[] Ids of the events actually deleted; empty on failure (logged).
	 *
	 * @throws \RuntimeException When an id lookup fails.
	 */
	public function delete_older_than( string $utc, int $limit ): array {
		$table = $this->table( 'events' );
		$open  = EventStatus::open();
		$guard = $this->placeholders( count( $open ), '%s' );
		$limit = min( self::MAX_DELETE, max( 1, $limit ) );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id FROM {$table} WHERE detected_at < %s AND status NOT IN ({$guard}) ORDER BY id ASC LIMIT %d",
				array_merge( array( $utc ), $open, array( $limit ) )
			),
			'ARRAY_A'
		);
		$this->throw_on_query_error( $table );

		$ids = $this->ids_from( $rows );

		if ( array() === $ids ) {
			return array();
		}

		$in = $this->placeholders( count( $ids ), '%d' );

		// The closed-status guard is repeated: a row may have been reopened since the SELECT.
		if ( false === $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$in}) AND status NOT IN ({$guard})", array_merge( $ids, $open ) ) ) ) {
			$this->log_failure( 'Could not delete expired events.', $table );

			return array();
		}

		// Report only ids that are really gone.
		$left = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT id FROM {$table} WHERE id IN ({$in})", $ids ), 'ARRAY_A' );
		$this->throw_on_query_error( $table );

		return array_values( array_diff( $ids, $this->ids_from( $left ) ) );
	}

	/**
	 * Integer ids from a result set with an id column.
	 *
	 * @param mixed $rows Query result.
	 * @return int[]
	 */
	private function ids_from( $rows ): array {
		$ids = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$ids[] = (int) $row['id'];
		}

		return $ids;
	}

	/**
	 * SELECT list: every event column plus the attempt count from a correlated subquery.
	 *
	 * @return string
	 */
	private function columns(): string {
		$table    = $this->table( 'events' );
		$attempts = $this->table( 'attempts' );

		return "{$table}.*, (SELECT COUNT(*) FROM {$attempts} a WHERE a.event_id = {$table}.id) AS attempts";
	}

	/**
	 * WHERE clause and arguments for the list filters. Invalid values are dropped.
	 *
	 * @param array<string, mixed> $filters Filters.
	 * @return array{0: string, 1: array<int, int|string>}
	 */
	private function where( array $filters ): array {
		$where = array( '1 = %d' );
		$args  = array( 1 );

		if ( isset( $filters['status'] ) && is_string( $filters['status'] ) && in_array( $filters['status'], EventStatus::all(), true ) ) {
			$where[] = 'status = %s';
			$args[]  = $filters['status'];
		}

		$ids = array(
			'customer_id'     => 'customer_id',
			'subscription_id' => 'subscription_id',
			'order_id'        => 'renewal_order_id',
		);

		foreach ( $ids as $key => $column ) {
			if ( isset( $filters[ $key ] ) && is_numeric( $filters[ $key ] ) && (int) $filters[ $key ] > 0 ) {
				$where[] = $column . ' = %d';
				$args[]  = (int) $filters[ $key ];
			}
		}

		$from = $this->valid_date( $filters['date_from'] ?? null );
		$to   = $this->valid_date( $filters['date_to'] ?? null );

		if ( null !== $from ) {
			$where[] = 'detected_at >= %s';
			$args[]  = $from . ' 00:00:00';
		}

		if ( null !== $to ) {
			$where[] = 'detected_at <= %s';
			$args[]  = $to . ' 23:59:59';
		}

		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * A real calendar date in Y-m-d form, or null.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private function valid_date( $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return null;
		}

		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : null;
	}

	/**
	 * Comma-separated placeholders.
	 *
	 * @param int    $count  How many.
	 * @param string $format Placeholder.
	 * @return string
	 */
	private function placeholders( int $count, string $format ): string {
		return implode( ', ', array_fill( 0, max( 1, $count ), $format ) );
	}

	/**
	 * Cast the attempts column to int.
	 *
	 * @param mixed $rows Query result.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_integer_attempts( $rows ): array {
		$out = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['attempts'] = (int) ( $row['attempts'] ?? 0 );
			$out[]           = $row;
		}

		return $out;
	}
}
