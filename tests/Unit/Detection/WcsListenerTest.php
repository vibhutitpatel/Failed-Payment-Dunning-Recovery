<?php
/**
 * WcsListener tests, over the real repositories and an in-memory database.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Detection;

use Brain\Monkey\Functions;
use Mockery;
use SmartPaymentRecovery\Database\AttemptRepository;
use SmartPaymentRecovery\Database\AuditRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Detection\EventFactory;
use SmartPaymentRecovery\Detection\WcsListener;
use SmartPaymentRecovery\Recovery\EventStatus;
use SmartPaymentRecovery\Security\Redactor;
use SmartPaymentRecovery\Tests\Unit\Support\InMemoryRecoveryDb;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

use function Brain\Monkey\Actions\expectDone;

/**
 * Covers detection, repeat failures, recovery, ordering and failure isolation.
 */
class WcsListenerTest extends TestCase {

	/**
	 * In-memory database.
	 *
	 * @var InMemoryRecoveryDb
	 */
	private $db;

	/**
	 * Logger double.
	 *
	 * @var RecordingLogger
	 */
	private $logger;

	/**
	 * Listener.
	 *
	 * @var WcsListener
	 */
	private $listener;

	/**
	 * Detected-action calls.
	 *
	 * @var array<int, array{0: int, 1: bool}>
	 */
	private $detected = array();

	/**
	 * Recovered-action calls.
	 *
	 * @var int[]
	 */
	private $recovered = array();

	/**
	 * Attempt rows present each time wcspr_event_detected fired.
	 *
	 * @var int[]
	 */
	private $attempts_at_detection = array();

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $value ) {
				return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);
		Functions\when( 'wc_format_decimal' )->alias(
			static function ( $value, $decimals ) {
				return number_format( (float) $value, (int) $decimals, '.', '' );
			}
		);
		Functions\when( 'wcs_order_contains_renewal' )->justReturn( true );

		$this->db     = new InMemoryRecoveryDb();
		$this->logger = new RecordingLogger();
		$redactor     = new Redactor();

		$this->listener = new WcsListener(
			new EventRepository( $this->db->db(), $this->logger ),
			new AttemptRepository( $this->db->db(), $this->logger ),
			new AuditRepository( $this->db->db(), $this->logger, $redactor ),
			new EventFactory( $redactor ),
			$this->logger
		);

		$this->detected              = array();
		$this->recovered             = array();
		$this->attempts_at_detection = array();
	}

	/**
	 * Record every wcspr_event_detected call, with the attempt rows that existed at that moment.
	 *
	 * @return void
	 */
	private function capture_detected(): void {
		expectDone( 'wcspr_event_detected' )->whenHappen(
			function ( $id, $is_new ) {
				$this->detected[]              = array( $id, $is_new );
				$this->attempts_at_detection[] = count( $this->db->attempts_for( (int) $id ) );
			}
		);
	}

	/**
	 * Record every wcspr_event_recovered call.
	 *
	 * @return void
	 */
	private function capture_recovered(): void {
		expectDone( 'wcspr_event_recovered' )->whenHappen(
			function ( $id ) {
				$this->recovered[] = $id;
			}
		);
	}

	/**
	 * Build doubles.
	 *
	 * @return array{0: \Mockery\MockInterface, 1: \Mockery\MockInterface}
	 */
	private function doubles(): array {
		$subscription = Mockery::mock( 'WC_Order' );
		$subscription->shouldReceive( 'get_id' )->andReturn( 11 );
		$subscription->shouldReceive( 'get_customer_id' )->andReturn( 7 );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 22 );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'stripe' );
		$order->shouldReceive( 'get_total' )->andReturn( '10' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );

		return array( $subscription, $order );
	}

	/**
	 * Put an event for renewal order 22 into the store by firing the failed hook once.
	 *
	 * @param string|null $status Status to force afterwards.
	 * @return void
	 */
	private function seed_event( ?string $status = null ): void {
		list( $subscription, $order ) = $this->doubles();
		$this->listener->on_renewal_failed( $subscription, $order );

		if ( null !== $status ) {
			$this->db->events[1]['status'] = $status;
		}
	}

	/**
	 * Hooks are added at priority 20 with two arguments, with no WCS gate.
	 */
	public function test_hooks_registered_unconditionally() {
		$this->listener->register();

		$this->assertSame( 20, has_action( 'woocommerce_subscription_renewal_payment_failed', array( $this->listener, 'on_renewal_failed' ) ) );
		$this->assertSame( 20, has_action( 'woocommerce_subscription_renewal_payment_complete', array( $this->listener, 'on_renewal_complete' ) ) );
	}

	/**
	 * First failure.
	 */
	public function test_first_failure_creates_event_and_attempt() {
		$this->capture_detected();
		list( $subscription, $order ) = $this->doubles();

		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertCount( 1, $this->db->events );
		$this->assertSame( 'pending', $this->db->events[1]['status'] );
		$this->assertSame( 22, $this->db->events[1]['renewal_order_id'] );
		$attempts = $this->db->attempts_for( 1 );
		$this->assertCount( 1, $attempts );
		$this->assertSame( 'wcs_retry', $attempts[0]['source'] );
		$this->assertSame( 'failed', $attempts[0]['result'] );
		$this->assertSame( 'auto_detected', $this->db->audit[0]['action'] );
		$this->assertSame( 0, $this->db->audit[0]['user_id'] );
		$this->assertSame( array( array( 1, true ) ), $this->detected );
	}

	/**
	 * Review Focus 1: two fires give one event, two attempts, is_new true then false, and the attempt exists
	 * before the action fires.
	 */
	public function test_repeat_failure_same_order_increments_attempt_not_event() {
		$this->capture_detected();
		list( $subscription, $order ) = $this->doubles();

		$this->listener->on_renewal_failed( $subscription, $order );
		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertCount( 1, $this->db->events );
		$this->assertSame( 'retrying', $this->db->events[1]['status'] );
		$this->assertSame( array( 1, 2 ), array_column( $this->db->attempts_for( 1 ), 'attempt_no' ) );
		$this->assertSame( array( array( 1, true ), array( 1, false ) ), $this->detected );
		$this->assertSame( array( 1, 2 ), $this->attempts_at_detection, 'Each attempt is stored before its action fires.' );
	}

	/**
	 * A concurrent complete hook recovers the event between our read and our claim.
	 */
	public function test_repeat_failure_after_concurrent_recovery_records_nothing() {
		list( $subscription, $order ) = $this->doubles();
		$this->seed_event();
		$this->db->before = function ( $sql, $db ) {
			if ( 0 === strpos( $sql, 'UPDATE' ) ) {
				$db->events[1]['status'] = EventStatus::RECOVERED;
			}
		};
		expectDone( 'wcspr_event_detected' )->never();

		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertSame( 'recovered', $this->db->events[1]['status'] );
		$this->assertCount( 1, $this->db->attempts_for( 1 ), 'No second attempt after recovery.' );
		$this->assertCount( 1, $this->logger->at( 'info' ) );
	}

	/**
	 * A repeat failure in the same second as the last update changes no row but still counts.
	 */
	public function test_repeat_failure_same_second_still_counts() {
		list( $subscription, $order ) = $this->doubles();
		$this->seed_event( EventStatus::RETRYING );
		$this->capture_detected();
		// Make the stored row identical to what the UPDATE writes, so MySQL would report zero changed rows.
		$this->db->before = function ( $sql, $db ) {
			if ( 0 === strpos( $sql, 'UPDATE' ) && 1 === preg_match( "/updated_at = '([^']*)'/", $sql, $m ) ) {
				$db->events[1]['updated_at'] = $m[1];
			}
		};

		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertCount( 2, $this->db->attempts_for( 1 ) );
		$this->assertSame( array( array( 1, false ) ), $this->detected );
	}

	/**
	 * A final event is not touched.
	 */
	public function test_failure_on_final_event_is_ignored() {
		list( $subscription, $order ) = $this->doubles();
		$this->seed_event( EventStatus::RECOVERED );
		expectDone( 'wcspr_event_detected' )->never();

		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertSame( 'recovered', $this->db->events[1]['status'] );
		$this->assertCount( 1, $this->db->attempts_for( 1 ) );
		$this->assertCount( 1, $this->logger->at( 'info' ) );
	}

	/**
	 * A failed attempt write is logged, and the detection action still fires.
	 */
	public function test_failed_attempt_write_logs_error_and_still_fires() {
		$this->capture_detected();
		list( $subscription, $order ) = $this->doubles();
		$this->db->before             = function ( $sql ) {
			if ( 0 === strpos( $sql, 'INSERT INTO' ) ) {
				throw new \RuntimeException( 'attempt table down' );
			}
		};

		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertSame( array( array( 1, true ) ), $this->detected );
		$this->assertNotEmpty( $this->logger->at( 'error' ) );
	}

	/**
	 * A database failure on insert is already logged by the repository.
	 */
	public function test_insert_failure_returns_quietly() {
		list( $subscription, $order ) = $this->doubles();
		$this->db->recorder->on(
			'query',
			function () {
				$this->db->db()->last_error = 'down';

				return false;
			}
		);
		expectDone( 'wcspr_event_detected' )->never();

		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertSame( array(), $this->db->attempts );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Recovery fires once even if the complete hook runs twice.
	 */
	public function test_complete_marks_recovered_once() {
		$this->capture_recovered();
		list( $subscription, $order ) = $this->doubles();
		$this->seed_event();

		$this->listener->on_renewal_complete( $subscription, $order );
		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertSame( 'recovered', $this->db->events[1]['status'] );
		$this->assertNotEmpty( $this->db->events[1]['recovered_at'] );
		$this->assertSame( array( 'failed', 'paid' ), array_column( $this->db->attempts_for( 1 ), 'result' ) );
		$this->assertSame( array( 1 ), $this->recovered );
	}

	/**
	 * An unrecovered event is still recovered when WCS confirms payment.
	 */
	public function test_complete_recovers_an_unrecovered_event() {
		$this->capture_recovered();
		list( $subscription, $order ) = $this->doubles();
		$this->seed_event( EventStatus::UNRECOVERED );

		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertSame( 'recovered', $this->db->events[1]['status'] );
		$this->assertSame( array( 1 ), $this->recovered );
	}

	/**
	 * Attempt and audit failures after the status change must not swallow the recovered action.
	 */
	public function test_recovered_action_fires_even_if_attempt_and_audit_fail() {
		$this->capture_recovered();
		list( $subscription, $order ) = $this->doubles();
		$this->seed_event();
		$this->db->before = function ( $sql ) {
			if ( 0 === strpos( $sql, 'INSERT INTO' ) ) {
				throw new \RuntimeException( 'attempt table down' );
			}
		};
		$this->db->recorder->on(
			'insert',
			static function () {
				throw new \RuntimeException( 'audit table down' );
			}
		);

		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertSame( 'recovered', $this->db->events[1]['status'] );
		$this->assertSame( array( 1 ), $this->recovered );
		$this->assertGreaterThanOrEqual( 2, count( $this->logger->at( 'error' ) ) );
	}

	/**
	 * A renewal that never failed is not ours.
	 */
	public function test_complete_for_unknown_order_is_noop() {
		list( $subscription, $order ) = $this->doubles();
		expectDone( 'wcspr_event_recovered' )->never();

		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertSame( array(), $this->db->events );
		$this->assertSame( array(), $this->db->attempts );
	}

	/**
	 * Cancelled and manually resolved events stay as they are.
	 */
	public function test_complete_leaves_cancelled_and_manual_events() {
		list( $subscription, $order ) = $this->doubles();
		$this->seed_event( EventStatus::CANCELLED );
		expectDone( 'wcspr_event_recovered' )->never();

		$this->listener->on_renewal_complete( $subscription, $order );
		$this->db->events[1]['status'] = EventStatus::MANUALLY_RESOLVED;
		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertSame( 'manually_resolved', $this->db->events[1]['status'] );
		$this->assertCount( 2, $this->logger->at( 'info' ) );
	}

	/**
	 * Exceptions never reach the payment request.
	 */
	public function test_handler_exception_logged_not_thrown() {
		list( $subscription, $order ) = $this->doubles();
		$this->db->before             = static function () {
			throw new \RuntimeException( 'boom' );
		};

		$this->listener->on_renewal_failed( $subscription, $order );
		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertCount( 2, $this->logger->at( 'error' ) );
	}

	/**
	 * A throw from the WCS helper itself is caught too.
	 */
	public function test_wcs_helper_exception_logged_not_thrown() {
		list( $subscription, $order ) = $this->doubles();
		Functions\when( 'wcs_order_contains_renewal' )->alias(
			static function () {
				throw new \RuntimeException( 'wcs broke' );
			}
		);

		$this->listener->on_renewal_failed( $subscription, $order );
		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertCount( 2, $this->logger->at( 'error' ) );
		$this->assertSame( array(), $this->db->events );
	}
}
