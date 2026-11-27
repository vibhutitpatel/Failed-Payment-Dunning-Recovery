<?php
/**
 * Repository and migration integration tests against real MySQL (WordPress test suite).
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Integration;

use SmartPaymentRecovery\Database\AttemptRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Database\Migrator;
use SmartPaymentRecovery\Database\Schema;
use SmartPaymentRecovery\Recovery\EventStatus;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;

/**
 * Needs WP_TESTS_DIR; the base class skips otherwise.
 *
 * Uses real tables, so set_up() removes the temporary-table query filters exactly as ActivationTest does.
 * True concurrency cannot be exercised from PHPUnit; the deadlock retry is covered by the unit tests.
 */
class RepositoryIntegrationTest extends IntegrationTestCase {

	/**
	 * Logger double.
	 *
	 * @var RecordingLogger
	 */
	private $logger;

	/**
	 * Drop plugin tables and options, so each test starts clean.
	 */
	private function reset_tables(): void {
		global $wpdb;

		foreach ( Schema::table_names( $wpdb->prefix ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from the Schema allow-list.
		}
		delete_option( Schema::OPTION );
		delete_option( Migrator::LOCK );
		delete_transient( Migrator::BACKOFF );
	}

	/**
	 * Create real tables and migrate to the current schema.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->logger = new RecordingLogger();
		$this->reset_tables();
		$this->assertTrue( ( new Migrator( $wpdb, $this->logger ) )->maybe_migrate() );
	}

	/**
	 * Drop the real tables.
	 */
	public function tear_down() {
		$this->reset_tables();
		parent::tear_down();
	}

	/**
	 * Event repository.
	 *
	 * @return EventRepository
	 */
	private function events(): EventRepository {
		global $wpdb;

		return new EventRepository( $wpdb, $this->logger );
	}

	/**
	 * A row for a renewal order.
	 *
	 * @param int    $order    Renewal order id.
	 * @param string $currency Currency.
	 * @param string $amount   Amount.
	 * @return array<string, mixed>
	 */
	private function row( int $order, string $currency = 'EUR', string $amount = '10.00' ): array {
		return array(
			'subscription_id'  => 5,
			'renewal_order_id' => $order,
			'customer_id'      => 3,
			'gateway_id'       => 'stripe',
			'amount'           => $amount,
			'currency'         => $currency,
		);
	}

	/**
	 * The same renewal order twice yields one row and the same id.
	 */
	public function test_duplicate_insert_returns_same_id() {
		$first  = $this->events()->insert_or_get( $this->row( 100 ) );
		$second = $this->events()->insert_or_get( $this->row( 100 ) );

		$this->assertGreaterThan( 0, $first['id'] );
		$this->assertTrue( $first['created'] );
		$this->assertSame( $first['id'], $second['id'] );
		$this->assertFalse( $second['created'] );
		$this->assertSame( 1, $this->events()->paginate( array(), 1, 20 )['total'] );
	}

	/**
	 * Two sequential record() calls give 1 and 2.
	 */
	public function test_attempt_numbers_increment() {
		global $wpdb;

		$id       = $this->events()->insert( $this->row( 101 ) );
		$attempts = new AttemptRepository( $wpdb, $this->logger );

		$this->assertSame( 1, $attempts->record( $id, 'wcs_hook', 101, 'failed' ) );
		$this->assertSame( 2, $attempts->record( $id, 'wcs_hook', 101, 'failed' ) );
		$this->assertCount( 2, $attempts->for_event( $id ) );
		$this->assertSame( 2, $this->events()->find( $id ) ? $this->events()->paginate( array(), 1, 20 )['items'][0]['attempts'] : 0 );
	}

	/**
	 * The second conditional update finds the status already changed.
	 */
	public function test_update_status_race_second_call_returns_false() {
		$id = $this->events()->insert( $this->row( 102 ) );

		$this->assertTrue( $this->events()->update_status( $id, EventStatus::open(), EventStatus::RECOVERED ) );
		$this->assertFalse( $this->events()->update_status( $id, EventStatus::open(), EventStatus::RECOVERED ) );
		$this->assertNotEmpty( $this->events()->find( $id )['recovered_at'] );
	}

	/**
	 * Metrics on seeded rows in two currencies never mix the currencies.
	 */
	public function test_metrics_on_two_currencies() {
		$events = $this->events();
		$a      = $events->insert( $this->row( 201, 'EUR', '120.00' ) );
		$b      = $events->insert( $this->row( 202, 'USD', '80.00' ) );
		$events->insert( $this->row( 203, 'USD', '5.00' ) );
		$events->update_status( $a, EventStatus::open(), EventStatus::RECOVERED );
		$events->update_status( $b, EventStatus::open(), EventStatus::RECOVERED );

		$metrics = $events->metrics( gmdate( 'Y-m-d H:i:s', time() - 3600 ), gmdate( 'Y-m-d H:i:s', time() + 3600 ) );

		$this->assertSame( 3, $metrics['total'] );
		$this->assertSame( 2, $metrics['by_status']['recovered'] );
		$this->assertSame( 1, $metrics['by_status']['pending'] );
		$this->assertEquals( 120.0, (float) $metrics['recovered_revenue']['EUR'] );
		$this->assertEquals( 80.0, (float) $metrics['recovered_revenue']['USD'] );
		$this->assertCount( 2, $metrics['recovered_revenue'] );
	}

	/**
	 * A v1 database (no v2 keys, version option 1) is upgraded by the migrator.
	 */
	public function test_migration_from_v1_adds_v2_indexes() {
		global $wpdb;

		$this->reset_tables();

		foreach ( Schema::statements( $wpdb->get_charset_collate(), $wpdb->prefix ) as $sql ) {
			if ( 0 === strpos( $sql, 'CREATE TABLE ' . Schema::table( 'events', $wpdb->prefix ) . ' ' ) || 0 === strpos( $sql, 'CREATE TABLE ' . Schema::table( 'log', $wpdb->prefix ) . ' ' ) ) {
				$sql = preg_replace( '/,\n  KEY (recovered_at|detected_at|created_at) \(\w+\)/', '', $sql );
			}
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Statements come from Schema::statements().
		}
		update_option( Schema::OPTION, '1' );

		$this->assertSame( array(), $this->index_rows( 'events', 'detected_at' ) );

		$this->assertTrue( ( new Migrator( $wpdb, $this->logger ) )->maybe_migrate() );

		$this->assertNotEmpty( $this->index_rows( 'events', 'recovered_at' ) );
		$this->assertNotEmpty( $this->index_rows( 'events', 'detected_at' ) );
		$this->assertNotEmpty( $this->index_rows( 'log', 'created_at' ) );
		$this->assertSame( '2', get_option( Schema::OPTION ) );
	}

	/**
	 * A date-filtered, detected_at ordered list can use the detected_at index.
	 */
	public function test_explain_paginate_with_date_filter_can_use_detected_at() {
		global $wpdb;

		$table = Schema::table( 'events', $wpdb->prefix );
		$plan  = $wpdb->get_results( "EXPLAIN SELECT * FROM {$table} WHERE detected_at >= '2026-01-01 00:00:00' AND detected_at <= '2026-01-31 23:59:59' ORDER BY detected_at DESC, id DESC LIMIT 20", 'ARRAY_A' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table from Schema.

		$this->assertNotEmpty( $plan );
		$this->assertStringContainsString( 'detected_at', (string) $plan[0]['possible_keys'] );
	}

	/**
	 * Rows of SHOW INDEX for one key.
	 *
	 * @param string $short Short table name.
	 * @param string $key   Key name.
	 * @return array<int, array<string, mixed>>
	 */
	private function index_rows( string $short, string $key ): array {
		global $wpdb;

		$table = Schema::table( $short, $wpdb->prefix );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $key ), 'ARRAY_A' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table from Schema.

		return is_array( $rows ) ? $rows : array();
	}
}
