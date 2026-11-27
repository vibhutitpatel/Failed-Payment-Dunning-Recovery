<?php
/**
 * Log table access.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Database;

use SmartPaymentRecovery\Logging\LogLevel;

/**
 * Reads and writes the log table. Every query is prepared; the table name comes from Schema only.
 */
class LogRepository {

	/**
	 * Maximum rows per page.
	 */
	const MAX_PER_PAGE = 100;

	/**
	 * Database handle.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb Database handle.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Last database error text.
	 *
	 * @return string
	 */
	public function last_error(): string {
		return (string) $this->wpdb->last_error;
	}

	/**
	 * Insert one row.
	 *
	 * @param string   $level        Level.
	 * @param string   $channel      Channel.
	 * @param string   $message      Message (already redacted).
	 * @param string   $context_json Context JSON (already redacted); empty string stores NULL.
	 * @param int|null $event_id     Related event id.
	 * @return bool True when the row was written.
	 */
	public function insert( string $level, string $channel, string $message, string $context_json, ?int $event_id ): bool {
		$row     = array(
			'level'      => $level,
			'channel'    => $channel,
			'message'    => $message,
			'context'    => '' === $context_json ? null : $context_json,
			'event_id'   => $event_id,
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		$formats = array( '%s', '%s', '%s', '%s', null === $event_id ? '%s' : '%d', '%s' );

		return false !== $this->wpdb->insert( Schema::table( 'log', $this->wpdb->prefix ), $row, $formats );
	}

	/**
	 * One page of rows, newest first.
	 *
	 * @param array<string, mixed> $filters  Optional level, search, event_id.
	 * @param int                  $page     Page number, from 1.
	 * @param int                  $per_page Rows per page, clamped to 1-100.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 *
	 * @throws \RuntimeException When a query fails.
	 */
	public function paginate( array $filters, int $page, int $per_page ): array {
		$table    = Schema::table( 'log', $this->wpdb->prefix );
		$page     = max( 1, $page );
		$per_page = min( self::MAX_PER_PAGE, max( 1, $per_page ) );
		$where    = array( '1 = %d' );
		$args     = array( 1 );

		if ( isset( $filters['level'] ) && is_string( $filters['level'] ) && LogLevel::is_valid( $filters['level'] ) ) {
			$where[] = 'level = %s';
			$args[]  = $filters['level'];
		}

		if ( isset( $filters['search'] ) && is_string( $filters['search'] ) && '' !== $filters['search'] ) {
			$where[] = 'message LIKE %s';
			$args[]  = '%' . $this->wpdb->esc_like( $filters['search'] ) . '%';
		}

		if ( isset( $filters['event_id'] ) && is_numeric( $filters['event_id'] ) && (int) $filters['event_id'] > 0 ) {
			$where[] = 'event_id = %d';
			$args[]  = (int) $filters['event_id'];
		}

		$clause = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table from Schema::table(); $clause is built only from fixed fragments with placeholders.
		$total = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$clause}", $args )
		);
		$this->throw_on_query_error( $table );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, level, channel, message, context, event_id, created_at FROM {$table} WHERE {$clause} ORDER BY id DESC LIMIT %d OFFSET %d",
				array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) )
			),
			'ARRAY_A'
		);
		// phpcs:enable
		$this->throw_on_query_error( $table );

		return array(
			'items' => is_array( $rows ) ? $rows : array(),
			'total' => (int) $total,
		);
	}

	/**
	 * Throw when the last query failed, so a failure never looks like an empty log.
	 *
	 * The wpdb::flush() method resets last_error before every query. On failure get_var() returns null and
	 * get_results( ARRAY_A ) returns an empty array, so last_error is the reliable signal.
	 * The message names the table only: the query and the database error text can quote user input.
	 *
	 * @param string $table Table name.
	 * @return void
	 *
	 * @throws \RuntimeException When the last query reported an error.
	 */
	private function throw_on_query_error( string $table ): void {
		if ( '' !== $this->last_error() ) {
			throw new \RuntimeException( sprintf( 'Log query failed on table %s.', $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the template shows a fixed translated message.
		}
	}

	/**
	 * Delete up to $limit rows created before a UTC datetime.
	 *
	 * @param string $utc_datetime Cutoff, "Y-m-d H:i:s" in UTC.
	 * @param int    $limit        Maximum rows to delete (at least 1).
	 * @return int Rows deleted.
	 *
	 * @throws \RuntimeException When the query fails.
	 */
	public function delete_older_than( string $utc_datetime, int $limit ): int {
		$table = Schema::table( 'log', $this->wpdb->prefix );
		$limit = max( 1, $limit );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table from Schema::table(); retention cleanup must bypass caches.
		$deleted = $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s ORDER BY id LIMIT %d", $utc_datetime, $limit ) );

		if ( false === $deleted ) {
			throw new \RuntimeException( 'Log cleanup query failed: ' . $this->last_error() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; logged after redaction.
		}

		return (int) $deleted;
	}
}
