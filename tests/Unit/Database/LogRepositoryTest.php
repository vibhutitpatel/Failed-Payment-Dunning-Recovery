<?php
/**
 * LogRepository tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Database;

use SmartPaymentRecovery\Database\LogRepository;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers prepared queries, filters and clamping.
 */
class LogRepositoryTest extends TestCase {

	/**
	 * Mock wpdb.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $db;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->db             = \Mockery::mock( 'wpdb' );
		$this->db->prefix     = 'wp_';
		$this->db->last_error = '';
	}

	/**
	 * Expect prepare to pass its template and args through, capturing them.
	 *
	 * @param array $calls Captured calls.
	 */
	private function capture_prepare( array &$calls ) {
		$this->db->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, $args ) use ( &$calls ) {
				$calls[] = array( $sql, $args );
				return 'PREPARED:' . count( $calls );
			}
		);
	}

	/**
	 * Insert passes values and formats and reports success.
	 */
	public function test_insert_writes_row() {
		$this->db->shouldReceive( 'insert' )->once()->andReturnUsing(
			function ( $table, $row, $formats ) {
				$this->assertSame( 'wp_wcspr_log', $table );
				$this->assertSame( 'warning', $row['level'] );
				$this->assertNull( $row['context'] );
				$this->assertSame( 7, $row['event_id'] );
				$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['created_at'] );
				$this->assertSame( '%d', $formats[4] );
				return 1;
			}
		);
		$this->assertTrue( ( new LogRepository( $this->db ) )->insert( 'warning', 'general', 'm', '', 7 ) );
	}

	/**
	 * Insert reports failure.
	 */
	public function test_insert_failure_returns_false() {
		$this->db->shouldReceive( 'insert' )->once()->andReturn( false );
		$this->assertFalse( ( new LogRepository( $this->db ) )->insert( 'warning', 'general', 'm', '{}', null ) );
	}

	/**
	 * Rows per page are clamped to 1-100 and the page to at least 1.
	 */
	public function test_paginate_clamps_per_page() {
		$calls = array();
		$this->capture_prepare( $calls );
		$this->db->shouldReceive( 'get_var' )->andReturn( '0' );
		$this->db->shouldReceive( 'get_results' )->andReturn( array() );
		$repo = new LogRepository( $this->db );

		$repo->paginate( array(), 0, 5000 );
		$this->assertSame( array( 1, 100, 0 ), $calls[1][1] );

		$calls = array();
		$repo->paginate( array(), 3, 0 );
		$this->assertSame( array( 1, 1, 2 ), $calls[1][1] );
	}

	/**
	 * Every query is prepared; LIKE input is escaped; the level is allow-listed.
	 */
	public function test_paginate_uses_prepare_and_esc_like() {
		$calls = array();
		$this->capture_prepare( $calls );
		$this->db->shouldReceive( 'esc_like' )->once()->with( '50%_off' )->andReturn( '50\\%\\_off' );
		$this->db->shouldReceive( 'get_var' )->once()->with( 'PREPARED:1' )->andReturn( '12' );
		$this->db->shouldReceive( 'get_results' )->once()->with( 'PREPARED:2', 'ARRAY_A' )->andReturn( array( array( 'id' => '9' ) ) );

		$result = ( new LogRepository( $this->db ) )->paginate(
			array(
				'level'    => 'error',
				'search'   => '50%_off',
				'event_id' => '4',
			),
			2,
			10
		);

		$this->assertSame( 12, $result['total'] );
		$this->assertSame( array( array( 'id' => '9' ) ), $result['items'] );
		$this->assertStringContainsString( 'level = %s AND message LIKE %s AND event_id = %d', $calls[0][0] );
		$this->assertStringContainsString( 'ORDER BY id DESC LIMIT %d OFFSET %d', $calls[1][0] );
		$this->assertStringContainsString( 'wp_wcspr_log', $calls[0][0] );
		$this->assertSame( array( 1, 'error', '%50\\%\\_off%', 4 ), $calls[0][1] );
		$this->assertSame( array( 1, 'error', '%50\\%\\_off%', 4, 10, 10 ), $calls[1][1] );
	}

	/**
	 * Unknown levels and non-positive event ids are ignored.
	 */
	public function test_paginate_ignores_invalid_filters() {
		$calls = array();
		$this->capture_prepare( $calls );
		$this->db->shouldReceive( 'get_var' )->andReturn( '0' );
		$this->db->shouldReceive( 'get_results' )->andReturn( array() );
		( new LogRepository( $this->db ) )->paginate(
			array(
				'level'    => "error' OR 1=1",
				'event_id' => 0,
			),
			1,
			10
		);
		$this->assertStringNotContainsString( 'level =', $calls[0][0] );
		$this->assertStringNotContainsString( 'event_id =', $calls[0][0] );
	}

	/**
	 * Cleanup deletes with a prepared, bounded query.
	 */
	public function test_delete_older_than_is_prepared_and_limited() {
		$calls = array();
		$this->capture_prepare( $calls );
		$this->db->shouldReceive( 'query' )->once()->with( 'PREPARED:1' )->andReturn( 17 );
		$this->assertSame( 17, ( new LogRepository( $this->db ) )->delete_older_than( '2026-01-01 00:00:00', 1000 ) );
		$this->assertStringContainsString( 'created_at < %s ORDER BY id LIMIT %d', $calls[0][0] );
	}

	/**
	 * A failed delete throws instead of reporting zero.
	 */
	public function test_delete_failure_throws() {
		$this->db->last_error = 'locked';
		$this->db->shouldReceive( 'prepare' )->andReturn( 'Q' );
		$this->db->shouldReceive( 'query' )->andReturn( false );
		$this->expectException( \RuntimeException::class );
		( new LogRepository( $this->db ) )->delete_older_than( '2026-01-01 00:00:00', 10 );
	}

	/**
	 * A failed COUNT query (get_var() null, last_error set) throws instead of looking like an empty log.
	 */
	public function test_paginate_throws_when_count_query_fails() {
		$this->db->shouldReceive( 'prepare' )->andReturn( 'Q' );
		$this->db->shouldReceive( 'esc_like' )->andReturnArg( 0 );
		$this->db->shouldReceive( 'get_var' )->once()->andReturnUsing(
			function () {
				$this->db->last_error = "Table 'wp_wcspr_log' doesn't exist near 'secret-value'";
				return null;
			}
		);
		$this->db->shouldReceive( 'get_results' )->never();

		try {
			( new LogRepository( $this->db ) )->paginate( array( 'search' => 'secret-value' ), 1, 10 );
			$this->fail( 'paginate() should have thrown.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Log query failed on table wp_wcspr_log.', $e->getMessage() );
		}
	}

	/**
	 * A failed rows query throws too. On error wpdb::get_results( ARRAY_A ) returns an empty array, not null,
	 * so the check is on last_error, which wpdb::flush() resets before every query.
	 */
	public function test_paginate_throws_when_rows_query_fails() {
		$this->db->shouldReceive( 'prepare' )->andReturn( 'Q' );
		$this->db->shouldReceive( 'get_var' )->once()->andReturn( '3' );
		$this->db->shouldReceive( 'get_results' )->once()->andReturnUsing(
			function () {
				$this->db->last_error = 'Lost connection';
				return array();
			}
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Log query failed on table wp_wcspr_log.' );
		( new LogRepository( $this->db ) )->paginate( array(), 1, 10 );
	}

	/**
	 * A genuinely empty log is still an empty result.
	 */
	public function test_paginate_empty_log_without_error_is_empty() {
		$this->db->shouldReceive( 'prepare' )->andReturn( 'Q' );
		$this->db->shouldReceive( 'get_var' )->once()->andReturn( '0' );
		$this->db->shouldReceive( 'get_results' )->once()->andReturn( array() );

		$this->assertSame(
			array(
				'items' => array(),
				'total' => 0,
			),
			( new LogRepository( $this->db ) )->paginate( array(), 1, 10 )
		);
	}
}
