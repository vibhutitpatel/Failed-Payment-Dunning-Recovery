<?php
/**
 * In-memory events, attempts and audit tables behind a RecordingWpdb.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Support;

/**
 * Understands only the SQL shapes that EventRepository, AttemptRepository and AuditRepository emit:
 * INSERT IGNORE with a unique renewal_order_id, the MAX+1 attempt insert, a conditional status UPDATE that
 * returns changed rows (0 when nothing changed, as MySQL does), and the single-row reads.
 */
final class InMemoryRecoveryDb {

	/**
	 * Event rows by id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public $events = array();

	/**
	 * Attempt rows by id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public $attempts = array();

	/**
	 * Audit rows.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public $audit = array();

	/**
	 * Email log rows by id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public $emails = array();

	/**
	 * Options table rows (name => value), used by the send lock.
	 *
	 * @var array<string, string>
	 */
	public $options = array();

	/**
	 * Called with the SQL before every statement runs. May throw or mutate the store to simulate races.
	 *
	 * @var callable|null
	 */
	public $before = null;

	/**
	 * Underlying recorder.
	 *
	 * @var RecordingWpdb
	 */
	public $recorder;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->recorder = new RecordingWpdb();
		$this->recorder->on( 'query', array( $this, 'query' ) );
		$this->recorder->on( 'get_var', array( $this, 'get_var' ) );
		$this->recorder->on( 'get_row', array( $this, 'get_row' ) );
		$this->recorder->on( 'get_results', array( $this, 'get_results' ) );
		$this->recorder->on(
			'insert',
			function ( $table, $data ) {
				if ( false !== strpos( $table, '_wcspr_emails' ) ) {
					$id                              = count( $this->emails ) + 1;
					$this->emails[ $id ]             = array_merge( array( 'id' => $id ), $data );
					$this->recorder->db()->insert_id = $id;

					return 1;
				}

				$this->audit[]                   = $data;
				$this->recorder->db()->insert_id = count( $this->audit );

				return 1;
			}
		);
	}

	/**
	 * The wpdb double.
	 *
	 * @return \Mockery\MockInterface
	 */
	public function db() {
		return $this->recorder->db();
	}

	/**
	 * Attempt rows for an event, in order.
	 *
	 * @param int $event_id Event id.
	 * @return array<int, array<string, mixed>>
	 */
	public function attempts_for( int $event_id ): array {
		return array_values(
			array_filter(
				$this->attempts,
				static function ( $row ) use ( $event_id ) {
					return $row['event_id'] === $event_id;
				}
			)
		);
	}

	/**
	 * Handle query().
	 *
	 * @param string $sql SQL.
	 * @return int|false
	 *
	 * @throws \LogicException For SQL this double does not model.
	 */
	public function query( string $sql ) {
		$this->hook( $sql );

		if ( 1 === preg_match( "/^INSERT IGNORE INTO \S+_options \(option_name, option_value, autoload\) VALUES \('([^']*)', '([^']*)', 'no'\)$/", $sql, $m ) ) {
			if ( isset( $this->options[ $m[1] ] ) ) {
				return 0;
			}

			$this->options[ $m[1] ] = $m[2];

			return 1;
		}

		if ( 1 === preg_match( "/^UPDATE \S+_options SET option_value = '([^']*)' WHERE option_name = '([^']*)' AND option_value = '([^']*)'$/", $sql, $m ) ) {
			if ( ! isset( $this->options[ $m[2] ] ) || $this->options[ $m[2] ] !== $m[3] ) {
				return 0;
			}

			$this->options[ $m[2] ] = $m[1];

			return 1;
		}

		if ( 0 === strpos( $sql, 'INSERT IGNORE INTO' ) && false !== strpos( $sql, '_wcspr_events' ) ) {
			return $this->insert_event( $sql );
		}

		if ( 0 === strpos( $sql, 'INSERT INTO' ) && false !== strpos( $sql, '_wcspr_attempts' ) ) {
			return $this->insert_attempt( $sql );
		}

		if ( 0 === strpos( $sql, 'UPDATE' ) && false !== strpos( $sql, '_wcspr_events' ) ) {
			return $this->update_event( $sql );
		}

		throw new \LogicException( 'InMemoryRecoveryDb does not understand: ' . $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double.
	}

	/**
	 * Handle get_var().
	 *
	 * @param string $sql SQL.
	 * @return string|null
	 *
	 * @throws \LogicException For SQL this double does not model.
	 */
	public function get_var( string $sql ) {
		$this->hook( $sql );

		if ( 1 === preg_match( '/^SELECT attempt_no FROM \S+ WHERE id = (\d+)$/', $sql, $m ) ) {
			$row = $this->attempts[ (int) $m[1] ] ?? null;

			return null === $row ? null : (string) $row['attempt_no'];
		}

		if ( 1 === preg_match( "/^SELECT option_value FROM \S+_options WHERE option_name = '([^']*)'$/", $sql, $m ) ) {
			return $this->options[ $m[1] ] ?? null;
		}

		$pattern = "/^SELECT COUNT\(\*\) FROM \S+ WHERE event_id = (\d+) AND template = '(\w+)' AND status = 'sent' AND error_code <> 'test'$/";

		if ( 1 === preg_match( $pattern, $sql, $m ) ) {
			$count = 0;

			foreach ( $this->emails as $row ) {
				if ( (int) $row['event_id'] === (int) $m[1] && $row['template'] === $m[2] && 'sent' === $row['status'] && 'test' !== $row['error_code'] ) {
					++$count;
				}
			}

			return (string) $count;
		}

		throw new \LogicException( 'InMemoryRecoveryDb does not understand: ' . $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double.
	}

	/**
	 * Handle get_results().
	 *
	 * @param string $sql SQL.
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws \LogicException For SQL this double does not model.
	 */
	public function get_results( string $sql ) {
		$this->hook( $sql );

		if ( 1 === preg_match( '/^SELECT \* FROM \S+_wcspr_emails WHERE event_id = (\d+) ORDER BY id ASC LIMIT (\d+)$/', $sql, $m ) ) {
			$rows = array_values(
				array_filter(
					$this->emails,
					static function ( $row ) use ( $m ) {
						return (int) $row['event_id'] === (int) $m[1];
					}
				)
			);

			return array_slice( $rows, 0, (int) $m[2] );
		}

		throw new \LogicException( 'InMemoryRecoveryDb does not understand: ' . $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double.
	}

	/**
	 * Handle get_row().
	 *
	 * @param string $sql SQL.
	 * @return array<string, mixed>|null
	 *
	 * @throws \LogicException For SQL this double does not model.
	 */
	public function get_row( string $sql ) {
		$this->hook( $sql );

		if ( 1 === preg_match( '/^SELECT \* FROM \S+ WHERE (id|renewal_order_id) = (\d+)$/', $sql, $m ) ) {
			foreach ( $this->events as $row ) {
				if ( (int) $row[ $m[1] ] === (int) $m[2] ) {
					return $row;
				}
			}

			return null;
		}

		if ( 1 === preg_match( '/^SELECT \* FROM \S+_wcspr_events ORDER BY id DESC LIMIT 1$/', $sql ) ) {
			return array() === $this->events ? null : $this->events[ max( array_keys( $this->events ) ) ];
		}

		throw new \LogicException( 'InMemoryRecoveryDb does not understand: ' . $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double.
	}

	/**
	 * Run the before hook.
	 *
	 * @param string $sql SQL.
	 * @return void
	 */
	private function hook( string $sql ): void {
		if ( null !== $this->before ) {
			( $this->before )( $sql, $this );
		}
	}

	/**
	 * INSERT IGNORE into events.
	 *
	 * @param string $sql SQL.
	 * @return int
	 */
	private function insert_event( string $sql ): int {
		preg_match( '/\(([^)]*)\) VALUES \((.*)\)$/s', $sql, $m );
		$columns = array_map( 'trim', explode( ',', $m[1] ) );
		preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'|(-?\d+)/", $m[2], $found, PREG_SET_ORDER );
		$values = array();

		foreach ( $found as $i => $match ) {
			$values[ $columns[ $i ] ] = isset( $match[2] ) && '' !== $match[2] ? (int) $match[2] : stripslashes( $match[1] );
		}

		foreach ( $this->events as $row ) {
			if ( $row['renewal_order_id'] === $values['renewal_order_id'] ) {
				$this->db()->insert_id = 0;

				return 0;
			}
		}

		$id                    = count( $this->events ) + 1;
		$this->events[ $id ]   = array_merge( array( 'recovered_at' => null ), $values, array( 'id' => $id ) );
		$this->db()->insert_id = $id;

		return 1;
	}

	/**
	 * INSERT ... SELECT MAX+1 into attempts.
	 *
	 * @param string $sql SQL.
	 * @return int
	 *
	 * @throws \LogicException For SQL this double does not model.
	 */
	private function insert_attempt( string $sql ): int {
		$pattern = "/SELECT (\d+), COALESCE\(MAX\(attempt_no\), 0\) \+ 1, '((?:[^'\\\\]|\\\\.)*)', (\d+), '((?:[^'\\\\]|\\\\.)*)', '([^']*)' FROM \S+ WHERE event_id = (\d+)$/";

		if ( 1 !== preg_match( $pattern, $sql, $m ) ) {
			throw new \LogicException( 'InMemoryRecoveryDb does not understand: ' . $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double.
		}

		$event_id = (int) $m[1];
		$number   = count( $this->attempts_for( $event_id ) ) + 1;
		$id       = count( $this->attempts ) + 1;

		$this->attempts[ $id ] = array(
			'id'         => $id,
			'event_id'   => $event_id,
			'attempt_no' => $number,
			'source'     => stripslashes( $m[2] ),
			'order_id'   => (int) $m[3],
			'result'     => stripslashes( $m[4] ),
			'created_at' => $m[5],
		);

		$this->db()->insert_id = $id;

		return 1;
	}

	/**
	 * Conditional status UPDATE. Returns changed rows, so an identical update reports 0.
	 *
	 * @param string $sql SQL.
	 * @return int
	 *
	 * @throws \LogicException For SQL this double does not model.
	 */
	private function update_event( string $sql ): int {
		$pattern = "/^UPDATE \S+ SET status = '([^']*)', updated_at = '([^']*)'(?:, recovered_at = '([^']*)')? WHERE id = (\d+) AND status IN \(([^)]*)\)$/";

		if ( 1 !== preg_match( $pattern, $sql, $m ) ) {
			throw new \LogicException( 'InMemoryRecoveryDb does not understand: ' . $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double.
		}

		$id   = (int) $m[4];
		$from = array_map(
			static function ( $item ) {
				return trim( $item, " '" );
			},
			explode( ',', $m[5] )
		);

		if ( ! isset( $this->events[ $id ] ) || ! in_array( $this->events[ $id ]['status'], $from, true ) ) {
			return 0;
		}

		$row     = $this->events[ $id ];
		$changed = $row['status'] !== $m[1] || $row['updated_at'] !== $m[2] || ( isset( $m[3] ) && '' !== $m[3] && $row['recovered_at'] !== $m[3] );

		$this->events[ $id ]['status']     = $m[1];
		$this->events[ $id ]['updated_at'] = $m[2];

		if ( isset( $m[3] ) && '' !== $m[3] ) {
			$this->events[ $id ]['recovered_at'] = $m[3];
		}

		return $changed ? 1 : 0;
	}
}
