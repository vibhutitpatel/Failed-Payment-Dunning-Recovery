<?php
/**
 * AuditRepository tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Database;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Database\AuditRepository;
use SmartPaymentRecovery\Security\Redactor;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingWpdb;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers redaction, IP hashing and reads.
 */
class AuditRepositoryTest extends TestCase {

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
	 * @var AuditRepository
	 */
	private $repo;

	/**
	 * Previous $_SERVER.
	 *
	 * @var array<string, mixed>
	 */
	private $server;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->server = $_SERVER;
		unset( $_SERVER['REMOTE_ADDR'] );

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $value ) {
				return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);

		$this->wpdb   = new RecordingWpdb();
		$this->logger = new RecordingLogger();
		$this->repo   = new AuditRepository( $this->wpdb->db(), $this->logger, new Redactor() );
	}

	/**
	 * Restore $_SERVER.
	 */
	protected function tear_down() {
		$_SERVER = $this->server;
		parent::tear_down();
	}

	/**
	 * A card number in the context does not survive.
	 */
	public function test_audit_context_is_redacted() {
		$this->assertTrue(
			$this->repo->record(
				7,
				'event.manual_status',
				'event',
				12,
				array(
					'note'     => 'Customer paid with 4111 1111 1111 1111',
					'api_key'  => 'sk_live_abcdefghijklmnop',
					'event_id' => 12,
				)
			)
		);

		$stored = $this->wpdb->inserts[0][1]['context'];
		$this->assertStringNotContainsString( '4111', $stored );
		$this->assertStringNotContainsString( 'sk_live_abcdefghijklmnop', $stored );
		$this->assertStringContainsString( '"event_id":12', $stored );
		$this->assertSame( 'wp_wcspr_audit', $this->wpdb->inserts[0][0] );
		$this->assertSame( 7, $this->wpdb->inserts[0][1]['user_id'] );
		$this->assertSame( 'event', $this->wpdb->inserts[0][1]['object_type'] );
	}

	/**
	 * The IP is stored only as a salted HMAC.
	 */
	public function test_ip_is_hashed_with_salt() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

		$this->repo->record( 1, 'a', 'event', 1, array() );

		$row = $this->wpdb->inserts[0][1];
		$this->assertSame( hash_hmac( 'sha256', '203.0.113.9', 'test-salt' ), $row['ip_hash'] );
		$this->assertStringNotContainsString( '203.0.113.9', implode( '|', array_map( 'strval', $row ) ) );
	}

	/**
	 * Missing or invalid addresses store an empty hash.
	 */
	public function test_missing_or_invalid_ip_stores_empty_hash() {
		$this->repo->record( 1, 'a', 'event', 1, array() );
		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
		$this->repo->record( 1, 'a', 'event', 1, array() );

		$this->assertSame( '', $this->wpdb->inserts[0][1]['ip_hash'] );
		$this->assertSame( '', $this->wpdb->inserts[1][1]['ip_hash'] );
	}

	/**
	 * A failed write returns false and logs.
	 */
	public function test_record_failure_returns_false_and_logs() {
		$this->wpdb->on(
			'insert',
			function () {
				$this->wpdb->fail_with( 'boom' );
				return false;
			}
		);

		$this->assertFalse( $this->repo->record( 1, 'a', 'event', 1, array() ) );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Recent entries are newest first and the limit is clamped.
	 */
	public function test_recent_orders_and_clamps() {
		$this->repo->recent( 5000 );

		$this->assertStringContainsString( 'ORDER BY id DESC LIMIT 200', $this->wpdb->sql( 'get_results' )[0] );
	}

	/**
	 * Entries for one object.
	 */
	public function test_for_object_filters_by_type_and_id() {
		$this->repo->for_object( 'event', 12 );

		$sql = $this->wpdb->sql( 'get_results' )[0];
		$this->assertStringContainsString( "WHERE object_type = 'event' AND object_id = 12 ORDER BY id DESC", $sql );
	}

	/**
	 * Failed reads throw.
	 */
	public function test_reads_throw_on_error() {
		$this->wpdb->on(
			'get_results',
			function () {
				$this->wpdb->fail_with( 'gone away' );
				return array();
			}
		);

		$this->expectException( \RuntimeException::class );
		$this->repo->recent( 10 );
	}
}
