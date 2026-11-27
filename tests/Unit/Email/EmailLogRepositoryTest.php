<?php
/**
 * EmailLogRepository tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Email;

use SmartPaymentRecovery\Database\EmailLogRepository;
use SmartPaymentRecovery\Tests\Unit\Support\InMemoryRecoveryDb;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Email log reads and writes.
 */
class EmailLogRepositoryTest extends TestCase {

	/**
	 * In-memory store.
	 *
	 * @var InMemoryRecoveryDb
	 */
	private $mem;

	/**
	 * Logger.
	 *
	 * @var RecordingLogger
	 */
	private $logger;

	/**
	 * Subject.
	 *
	 * @var EmailLogRepository
	 */
	private $repo;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->mem    = new InMemoryRecoveryDb();
		$this->logger = new RecordingLogger();
		$this->repo   = new EmailLogRepository( $this->mem->db(), $this->logger );
	}

	/**
	 * Only ids, template, status, code and time are stored. No address and no body.
	 */
	public function test_email_log_stores_no_address() {
		$this->assertTrue( $this->repo->record( 5, 'failed', 'sent', '' ) );

		$this->assertSame( 'wp_wcspr_emails', $this->mem->recorder->inserts[0][0] );
		$this->assertSame( array( 'event_id', 'template', 'status', 'error_code', 'sent_at' ), array_keys( $this->mem->recorder->inserts[0][1] ) );
		$this->assertSame( array( '%d', '%s', '%s', '%s', '%s' ), $this->mem->recorder->inserts[0][2] );

		$encoded = (string) json_encode( $this->mem->emails ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit test without WordPress.
		$this->assertStringNotContainsString( '@', $encoded );
	}

	/**
	 * Unknown status is a programming error.
	 */
	public function test_unknown_status_is_rejected() {
		$this->expectException( \InvalidArgumentException::class );

		$this->repo->record( 5, 'failed', 'delivered', '' );
	}

	/**
	 * A failed write is logged and reported as false.
	 */
	public function test_failed_write_is_logged() {
		$this->mem->recorder->on(
			'insert',
			static function () {
				return false;
			}
		);
		$this->mem->db()->last_error = 'boom';

		$this->assertFalse( $this->repo->record( 5, 'failed', 'sent', '' ) );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * The has_sent check matches the exact event and template, and ignores skipped, failed and test rows.
	 */
	public function test_has_sent_is_exact_and_ignores_test_rows() {
		$this->repo->record( 5, 'failed', 'sent', '' );
		$this->repo->record( 5, 'reminder', 'failed', 'send_false' );
		$this->repo->record( 5, 'final', 'sent', 'test' );
		$this->repo->record( 6, 'reminder', 'sent', '' );

		$this->assertTrue( $this->repo->has_sent( 5, 'failed' ) );
		$this->assertFalse( $this->repo->has_sent( 5, 'reminder' ) );
		$this->assertFalse( $this->repo->has_sent( 5, 'final' ), 'a test send is not a real send' );
		$this->assertFalse( $this->repo->has_sent( 7, 'failed' ) );
	}

	/**
	 * A query failure throws so callers never read it as "not sent".
	 */
	public function test_has_sent_throws_on_query_error() {
		$this->mem->before = function () {
			$this->mem->db()->last_error = 'gone';
		};

		$this->expectException( \RuntimeException::class );

		$this->repo->has_sent( 5, 'failed' );
	}

	/**
	 * Rows for one event, oldest first.
	 */
	public function test_for_event_lists_rows_in_order() {
		$this->repo->record( 5, 'failed', 'sent', '' );
		$this->repo->record( 6, 'failed', 'sent', '' );
		$this->repo->record( 5, 'reminder', 'skipped', 'already_paid' );

		$rows = $this->repo->for_event( 5 );

		$this->assertSame( array( 'failed', 'reminder' ), array_column( $rows, 'template' ) );
		$this->assertSame( 'already_paid', $rows[1]['error_code'] );
	}
}
