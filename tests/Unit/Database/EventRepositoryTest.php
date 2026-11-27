<?php
/**
 * EventRepository tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Database;

use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Recovery\EventStatus;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingWpdb;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers prepared SQL, the race guard, filters, metrics and keyset paging.
 */
class EventRepositoryTest extends TestCase {

	/**
	 * Database double.
	 *
	 * @var RecordingWpdb
	 */
	private $wpdb;

	/**
	 * Logger double.
	 *
	 * @var RecordingLogger
	 */
	private $logger;

	/**
	 * Repository under test.
	 *
	 * @var EventRepository
	 */
	private $repo;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->wpdb   = new RecordingWpdb();
		$this->logger = new RecordingLogger();
		$this->repo   = new EventRepository( $this->wpdb->db(), $this->logger );
	}

	/**
	 * A minimal valid row.
	 *
	 * @return array<string, mixed>
	 */
	private function row(): array {
		return array(
			'subscription_id'  => 5,
			'renewal_order_id' => 99,
			'customer_id'      => 3,
			'gateway_id'       => 'stripe',
			'amount'           => '10.00',
			'currency'         => 'EUR',
		);
	}

	/**
	 * A new row returns the insert id and uses INSERT IGNORE.
	 */
	public function test_insert_returns_new_id() {
		$this->wpdb->on(
			'query',
			function () {
				$this->wpdb->db()->insert_id = 7;
				return 1;
			}
		);

		$this->assertSame( 7, $this->repo->insert( $this->row() ) );

		$sql = $this->wpdb->sql( 'query' )[0];
		$this->assertStringStartsWith( 'INSERT IGNORE INTO wp_wcspr_events (', $sql );
		$this->assertStringContainsString( "'pending'", $sql );
		$this->assertSame( array(), $this->wpdb->sql( 'get_row' ) );
	}

	/**
	 * A duplicate renewal order returns the existing row id and never throws.
	 */
	public function test_insert_duplicate_renewal_order_returns_existing_id() {
		$this->wpdb->on(
			'query',
			static function () {
				return 0;
			}
		);
		$this->wpdb->on(
			'get_row',
			static function () {
				return array(
					'id'               => '42',
					'renewal_order_id' => '99',
				);
			}
		);

		$this->assertSame( 42, $this->repo->insert( $this->row() ) );
		$this->assertStringContainsString( 'renewal_order_id = 99', $this->wpdb->sql( 'get_row' )[0] );
	}

	/**
	 * A failed insert returns 0 and logs.
	 */
	public function test_insert_failure_returns_zero_and_logs() {
		$this->wpdb->on(
			'query',
			function () {
				$this->wpdb->fail_with( 'boom' );
				return false;
			}
		);

		$this->assertSame( 0, $this->repo->insert( $this->row() ) );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
		$this->assertSame( 'wp_wcspr_events', $this->logger->entries[0]['context']['table'] );
	}

	/**
	 * Ignored insert with no row to read back returns 0 and logs.
	 */
	public function test_insert_ignored_without_existing_row_returns_zero() {
		$this->wpdb->on(
			'query',
			static function () {
				return 0;
			}
		);

		$this->assertSame( 0, $this->repo->insert( $this->row() ) );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Missing keys and bad statuses are programmer errors.
	 */
	public function test_insert_validates_input() {
		$row = $this->row();
		unset( $row['renewal_order_id'] );
		try {
			$this->repo->insert( $row );
			$this->fail( 'Expected InvalidArgumentException.' );
		} catch ( \InvalidArgumentException $e ) {
			$this->addToAssertionCount( 1 );
		}

		$this->expectException( \InvalidArgumentException::class );
		$this->repo->insert( array_merge( $this->row(), array( 'status' => 'bogus' ) ) );
	}

	/**
	 * Unknown columns are dropped, never interpolated.
	 */
	public function test_insert_ignores_unknown_columns() {
		$this->wpdb->db()->insert_id = 1;
		$this->repo->insert( array_merge( $this->row(), array( 'evil; DROP TABLE x' => 'y' ) ) );

		$this->assertStringNotContainsString( 'DROP', $this->wpdb->sql( 'query' )[0] );
	}

	/**
	 * Find returns null for a missing row.
	 */
	public function test_find_returns_null_when_missing() {
		$this->assertNull( $this->repo->find( 12 ) );
		$this->assertStringContainsString( 'WHERE id = 12', $this->wpdb->sql( 'get_row' )[0] );
	}

	/**
	 * Read methods throw, naming the table only.
	 */
	public function test_find_throws_on_query_error() {
		$this->wpdb->on(
			'get_row',
			function () {
				$this->wpdb->fail_with( "syntax error near 'secret'" );
				return null;
			}
		);

		try {
			$this->repo->find( 1 );
			$this->fail( 'Expected RuntimeException.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_wcspr_events', $e->getMessage() );
			$this->assertStringNotContainsString( 'secret', $e->getMessage() );
		}
	}

	/**
	 * The race guard succeeds once, then reports no change.
	 */
	public function test_update_status_is_conditional() {
		$calls = 0;
		$this->wpdb->on(
			'query',
			static function () use ( &$calls ) {
				return 1 === ++$calls ? 1 : 0;
			}
		);

		$this->assertTrue( $this->repo->update_status( 4, array( EventStatus::PENDING ), EventStatus::RECOVERED, '2026-11-27 10:00:00' ) );
		$this->assertFalse( $this->repo->update_status( 4, array( EventStatus::PENDING ), EventStatus::RECOVERED, '2026-11-27 10:00:00' ) );

		$sql = $this->wpdb->sql( 'query' )[0];
		$this->assertStringStartsWith( "UPDATE wp_wcspr_events SET status = 'recovered', updated_at = '", $sql );
		$this->assertStringContainsString( "recovered_at = '2026-11-27 10:00:00'", $sql );
		$this->assertStringContainsString( "WHERE id = 4 AND status IN ('pending')", $sql );
	}

	/**
	 * Without recovered_at the column is left alone.
	 */
	public function test_update_status_without_recovered_at_leaves_column() {
		$this->repo->update_status( 4, EventStatus::open(), EventStatus::CANCELLED );

		$sql = $this->wpdb->sql( 'query' )[0];
		$this->assertStringNotContainsString( 'recovered_at', $sql );
		$this->assertStringContainsString( "status IN ('pending', 'retrying')", $sql );
	}

	/**
	 * Unknown statuses throw before any SQL runs.
	 */
	public function test_update_status_rejects_unknown_statuses() {
		foreach ( array( array( array( 'pending' ), 'bogus' ), array( array( 'bogus' ), 'recovered' ), array( array(), 'recovered' ) ) as $case ) {
			try {
				$this->repo->update_status( 1, $case[0], $case[1] );
				$this->fail( 'Expected InvalidArgumentException.' );
			} catch ( \InvalidArgumentException $e ) {
				$this->addToAssertionCount( 1 );
			}
		}

		$this->assertSame( array(), $this->wpdb->sql( 'query' ) );
	}

	/**
	 * A failed update returns false and logs.
	 */
	public function test_update_status_failure_logs() {
		$this->wpdb->on(
			'query',
			function () {
				$this->wpdb->fail_with( 'deadlock' );
				return false;
			}
		);

		$this->assertFalse( $this->repo->update_status( 4, EventStatus::open(), EventStatus::CANCELLED ) );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Filters are applied through placeholders and per_page is clamped.
	 */
	public function test_paginate_filters_and_clamps() {
		$this->repo->paginate(
			array(
				'status'          => 'recovered',
				'customer_id'     => '8',
				'subscription_id' => 5,
				'order_id'        => 99,
			),
			0,
			500
		);

		$list = $this->wpdb->sql( 'get_results' )[0];
		$this->assertStringContainsString( "status = 'recovered'", $list );
		$this->assertStringContainsString( 'customer_id = 8', $list );
		$this->assertStringContainsString( 'subscription_id = 5', $list );
		$this->assertStringContainsString( 'renewal_order_id = 99', $list );
		$this->assertStringContainsString( 'ORDER BY detected_at DESC, id DESC LIMIT 100 OFFSET 0', $list );

		$this->repo->paginate( array(), 3, 0 );
		$this->assertStringContainsString( 'LIMIT 1 OFFSET 2', $this->wpdb->sql( 'get_results' )[1] );
	}

	/**
	 * Unknown statuses and bad ids are dropped rather than interpolated.
	 */
	public function test_paginate_ignores_invalid_filters() {
		$this->repo->paginate(
			array(
				'status'      => "x' OR 1=1 --",
				'customer_id' => 'abc',
				'date_from'   => '2026-13-45',
				'date_to'     => 'yesterday',
			),
			1,
			20
		);

		$list = $this->wpdb->sql( 'get_results' )[0];
		$this->assertStringNotContainsString( 'OR 1=1', $list );
		$this->assertStringNotContainsString( 'customer_id =', $list );
		$this->assertStringNotContainsString( 'detected_at >=', $list );
		$this->assertStringNotContainsString( 'detected_at <=', $list );
	}

	/**
	 * Day bounds cover the whole of both days.
	 */
	public function test_paginate_date_bounds_inclusive_utc() {
		$this->repo->paginate(
			array(
				'date_from' => '2026-01-02',
				'date_to'   => '2026-01-03',
			),
			1,
			20
		);

		$count = $this->wpdb->sql( 'get_var' )[0];
		$this->assertStringContainsString( "detected_at >= '2026-01-02 00:00:00'", $count );
		$this->assertStringContainsString( "detected_at <= '2026-01-03 23:59:59'", $count );
		$this->assertStringContainsString( "detected_at >= '2026-01-02 00:00:00'", $this->wpdb->sql( 'get_results' )[0] );
	}

	/**
	 * Rows carry an integer attempts count from a prepared correlated subquery.
	 */
	public function test_paginate_rows_include_attempts() {
		$this->wpdb->on(
			'get_var',
			static function () {
				return '2';
			}
		);
		$this->wpdb->on(
			'get_results',
			static function () {
				return array(
					array(
						'id'       => '1',
						'attempts' => '3',
					),
					array( 'id' => '2' ),
				);
			}
		);

		$page = $this->repo->paginate( array(), 1, 20 );

		$this->assertSame( 2, $page['total'] );
		$this->assertSame( 3, $page['items'][0]['attempts'] );
		$this->assertSame( 0, $page['items'][1]['attempts'] );
		$this->assertStringContainsString(
			'(SELECT COUNT(*) FROM wp_wcspr_attempts a WHERE a.event_id = wp_wcspr_events.id) AS attempts',
			$this->wpdb->sql( 'get_results' )[0]
		);
	}

	/**
	 * Paginate throws when a query fails.
	 */
	public function test_paginate_throws_on_query_error() {
		$this->wpdb->on(
			'get_var',
			function () {
				$this->wpdb->fail_with( 'gone away' );
				return null;
			}
		);

		$this->expectException( \RuntimeException::class );
		$this->repo->paginate( array(), 1, 20 );
	}

	/**
	 * Revenue is grouped per currency and never summed across currencies.
	 */
	public function test_metrics_groups_revenue_by_currency() {
		$this->wpdb->on(
			'get_results',
			static function ( $sql ) {
				if ( false !== strpos( $sql, 'GROUP BY status' ) ) {
					return array(
						array(
							'status' => 'recovered',
							'c'      => '2',
						),
						array(
							'status' => 'pending',
							'c'      => '3',
						),
					);
				}
				if ( false !== strpos( $sql, 'GROUP BY currency' ) ) {
					return array(
						array(
							'currency' => 'EUR',
							'revenue'  => '120.0000',
						),
						array(
							'currency' => 'USD',
							'revenue'  => '80.0000',
						),
					);
				}
				return array();
			}
		);

		$metrics = $this->repo->metrics( '2026-01-01 00:00:00', '2026-01-31 23:59:59' );

		$this->assertSame( 5, $metrics['total'] );
		$this->assertSame( 2, $metrics['by_status']['recovered'] );
		$this->assertSame( 0, $metrics['by_status']['cancelled'] );
		$this->assertSame(
			array(
				'EUR' => '120.0000',
				'USD' => '80.0000',
			),
			$metrics['recovered_revenue']
		);

		$sql = $this->wpdb->sql( 'get_results' );
		$this->assertStringContainsString( "detected_at >= '2026-01-01 00:00:00'", $sql[0] );
		$this->assertStringContainsString( "status = 'recovered' AND recovered_at >= '2026-01-01 00:00:00'", $sql[1] );
	}

	/**
	 * Breakdown only accepts allow-listed fields.
	 */
	public function test_breakdown_rejects_unknown_field() {
		$this->expectException( \InvalidArgumentException::class );
		$this->repo->breakdown( 'amount; DROP TABLE x', '2026-01-01 00:00:00', '2026-01-31 23:59:59' );
	}

	/**
	 * Breakdown groups by an allowed field.
	 */
	public function test_breakdown_groups_by_field() {
		$this->wpdb->on(
			'get_results',
			static function () {
				return array(
					array(
						'k' => 'stripe',
						'c' => '4',
					),
					array(
						'k' => '',
						'c' => '1',
					),
				);
			}
		);

		$this->assertSame(
			array(
				'stripe' => 4,
				''       => 1,
			),
			$this->repo->breakdown( 'gateway_id', '2026-01-01 00:00:00', '2026-01-31 23:59:59' )
		);
		$this->assertStringContainsString( 'GROUP BY gateway_id', $this->wpdb->sql( 'get_results' )[0] );
	}

	/**
	 * Stream pages by id, not offset.
	 */
	public function test_stream_uses_keyset_pagination() {
		$this->repo->stream( array( 'status' => 'pending' ), 250, 500 );

		$this->assertStringContainsString( 'id > %d ORDER BY id ASC LIMIT %d', end( $this->wpdb->templates ) );
		$sql = $this->wpdb->sql( 'get_results' )[0];
		$this->assertStringContainsString( 'id > 250 ORDER BY id ASC LIMIT 500', $sql );
		$this->assertStringNotContainsString( 'OFFSET', $sql );
		$this->assertStringContainsString( "status = 'pending'", $sql );
	}

	/**
	 * Streamed rows carry an integer attempts count.
	 */
	public function test_stream_rows_include_attempts() {
		$this->wpdb->on(
			'get_results',
			static function () {
				return array(
					array(
						'id'       => '1',
						'attempts' => '2',
					),
				);
			}
		);

		$rows = $this->repo->stream( array(), 0, 50 );

		$this->assertSame( 2, $rows[0]['attempts'] );
		$this->assertStringContainsString( 'AS attempts', $this->wpdb->sql( 'get_results' )[0] );
	}

	/**
	 * Stream limit is clamped.
	 */
	public function test_stream_clamps_limit() {
		$this->repo->stream( array(), -5, 100000 );

		$this->assertStringContainsString( 'id > 0 ORDER BY id ASC LIMIT 1000', $this->wpdb->sql( 'get_results' )[0] );
	}

	/**
	 * Anonymising removes the customer link and the free-text message.
	 */
	public function test_anonymize_customer() {
		$this->wpdb->on(
			'query',
			static function () {
				return 3;
			}
		);

		$this->assertSame( 3, $this->repo->anonymize_customer( 8 ) );
		$this->assertStringContainsString( "SET customer_id = 0, failure_message = '' WHERE customer_id = 8", $this->wpdb->sql( 'query' )[0] );
		$this->assertSame( 0, $this->repo->anonymize_customer( 0 ) );
		$this->assertCount( 1, $this->wpdb->sql( 'query' ) );
	}

	/**
	 * Retention deletes closed events first, repeats the closed guard, and returns the ids really gone.
	 */
	public function test_delete_older_than_deletes_closed_events_and_returns_ids() {
		$this->wpdb->on(
			'get_results',
			static function ( $sql ) {
				if ( 0 === strpos( $sql, 'SELECT id FROM wp_wcspr_events WHERE detected_at' ) ) {
					return array(
						array( 'id' => '4' ),
						array( 'id' => '9' ),
					);
				}
				// Read-back: id 9 was reopened and is still there.
				return array( array( 'id' => '9' ) );
			}
		);
		$this->wpdb->on(
			'query',
			static function () {
				return 1;
			}
		);

		$this->assertSame( array( 4 ), $this->repo->delete_older_than( '2026-01-01 00:00:00', 5000 ) );

		$select = $this->wpdb->sql( 'get_results' )[0];
		$this->assertStringContainsString( "detected_at < '2026-01-01 00:00:00'", $select );
		$this->assertStringContainsString( "status NOT IN ('pending', 'retrying')", $select );
		$this->assertStringContainsString( 'LIMIT 1000', $select );

		$queries = $this->wpdb->sql( 'query' );
		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( "DELETE FROM wp_wcspr_events WHERE id IN (4, 9) AND status NOT IN ('pending', 'retrying')", $queries[0] );
		$this->assertStringNotContainsString( 'attempts', $queries[0] );
	}

	/**
	 * A failed events DELETE returns no ids, so the caller removes no attempts.
	 */
	public function test_delete_older_than_failure_returns_empty() {
		$this->wpdb->on(
			'get_results',
			static function () {
				return array( array( 'id' => '4' ) );
			}
		);
		$this->wpdb->on(
			'query',
			function () {
				$this->wpdb->fail_with( 'deadlock' );
				return false;
			}
		);

		$this->assertSame( array(), $this->repo->delete_older_than( '2026-01-01 00:00:00', 10 ) );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Nothing to delete issues no delete.
	 */
	public function test_delete_older_than_with_no_rows() {
		$this->assertSame( array(), $this->repo->delete_older_than( '2026-01-01 00:00:00', 100 ) );
		$this->assertSame( array(), $this->wpdb->sql( 'query' ) );
	}

	/**
	 * A new row reports created = true.
	 */
	public function test_insert_or_get_reports_created() {
		$this->wpdb->on(
			'query',
			function () {
				$this->wpdb->db()->insert_id = 7;
				return 1;
			}
		);

		$this->assertSame(
			array(
				'id'      => 7,
				'created' => true,
			),
			$this->repo->insert_or_get( $this->row() )
		);
	}

	/**
	 * A duplicate renewal order reports the existing id with created = false.
	 */
	public function test_insert_or_get_reports_existing_row_as_not_created() {
		$this->wpdb->on(
			'query',
			static function () {
				return 0;
			}
		);
		$this->wpdb->on(
			'get_row',
			static function () {
				return array( 'id' => '42' );
			}
		);

		$this->assertSame(
			array(
				'id'      => 42,
				'created' => false,
			),
			$this->repo->insert_or_get( $this->row() )
		);
	}

	/**
	 * A database failure reports id 0 and logs.
	 */
	public function test_insert_or_get_failure() {
		$this->wpdb->on(
			'query',
			function () {
				$this->wpdb->fail_with( 'boom' );
				return false;
			}
		);

		$this->assertSame(
			array(
				'id'      => 0,
				'created' => false,
			),
			$this->repo->insert_or_get( $this->row() )
		);
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Recovering without a timestamp stamps recovered_at with the current UTC time.
	 */
	public function test_update_status_to_recovered_defaults_recovered_at() {
		$this->repo->update_status( 4, EventStatus::open(), EventStatus::RECOVERED );

		$this->assertMatchesRegularExpression( "/recovered_at = '\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}'/", $this->wpdb->sql( 'query' )[0] );
	}
}
