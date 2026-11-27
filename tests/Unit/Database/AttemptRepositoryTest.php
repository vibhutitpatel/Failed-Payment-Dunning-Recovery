<?php
/**
 * AttemptRepository tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Database;

use SmartPaymentRecovery\Database\AttemptRepository;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingWpdb;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers atomic attempt numbering.
 */
class AttemptRepositoryTest extends TestCase {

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
	 * Repository.
	 *
	 * @var AttemptRepository
	 */
	private $repo;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->wpdb   = new RecordingWpdb();
		$this->logger = new RecordingLogger();
		$this->repo   = new AttemptRepository( $this->wpdb->db(), $this->logger );
	}

	/**
	 * The number comes from one INSERT ... SELECT and is read back.
	 */
	public function test_attempt_number_increments() {
		$this->wpdb->on(
			'query',
			function () {
				$this->wpdb->db()->insert_id = 31;
				return 1;
			}
		);
		$this->wpdb->on(
			'get_var',
			static function () {
				return '3';
			}
		);

		$this->assertSame( 3, $this->repo->record( 12, 'wcs', 99, 'failed' ) );

		$sql = $this->wpdb->sql( 'query' )[0];
		$this->assertStringStartsWith( 'INSERT INTO wp_wcspr_attempts (event_id, attempt_no, source, order_id, result, created_at) SELECT 12, COALESCE(MAX(attempt_no), 0) + 1, \'wcs\', 99, \'failed\', \'', $sql );
		$this->assertStringContainsString( 'FROM wp_wcspr_attempts WHERE event_id = 12', $sql );
		$this->assertStringContainsString( 'WHERE id = 31', $this->wpdb->sql( 'get_var' )[0] );
	}

	/**
	 * A duplicate-key collision is retried once.
	 */
	public function test_duplicate_key_is_retried_once() {
		$calls = 0;
		$this->wpdb->on(
			'query',
			function () use ( &$calls ) {
				++$calls;
				if ( 1 === $calls ) {
					$this->wpdb->fail_with( "Duplicate entry '12-2' for key 'event_attempt'" );
					return false;
				}
				$this->wpdb->db()->last_error = '';
				$this->wpdb->db()->insert_id  = 40;
				return 1;
			}
		);
		$this->wpdb->on(
			'get_var',
			static function () {
				return '3';
			}
		);

		$this->assertSame( 3, $this->repo->record( 12, 'wcs', 99, 'failed' ) );
		$this->assertSame( 2, $calls );
		$this->assertSame( array(), $this->logger->entries );
	}

	/**
	 * Two duplicate collisions give up with 0 and a log entry.
	 */
	public function test_second_duplicate_returns_zero_and_logs() {
		$this->wpdb->on(
			'query',
			function () {
				$this->wpdb->fail_with( "Duplicate entry '12-2' for key 'event_attempt'" );
				return false;
			}
		);

		$this->assertSame( 0, $this->repo->record( 12, 'wcs', 99, 'failed' ) );
		$this->assertCount( 2, $this->wpdb->sql( 'query' ) );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Other errors are not retried.
	 */
	public function test_other_errors_are_not_retried() {
		$this->wpdb->on(
			'query',
			function () {
				$this->wpdb->fail_with( 'Table is full' );
				return false;
			}
		);

		$this->assertSame( 0, $this->repo->record( 12, 'wcs', 99, 'failed' ) );
		$this->assertCount( 1, $this->wpdb->sql( 'query' ) );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Attempts are listed oldest first.
	 */
	public function test_for_event_orders_by_attempt_no() {
		$this->wpdb->on(
			'get_results',
			static function () {
				return array(
					array(
						'id'         => '1',
						'attempt_no' => '1',
					),
				);
			}
		);

		$this->assertCount( 1, $this->repo->for_event( 12 ) );
		$this->assertStringContainsString( 'WHERE event_id = 12 ORDER BY attempt_no ASC', $this->wpdb->sql( 'get_results' )[0] );
	}

	/**
	 * A failed read throws.
	 */
	public function test_for_event_throws_on_error() {
		$this->wpdb->on(
			'get_results',
			function () {
				$this->wpdb->fail_with( 'gone away' );
				return array();
			}
		);

		$this->expectException( \RuntimeException::class );
		$this->repo->for_event( 12 );
	}
}
