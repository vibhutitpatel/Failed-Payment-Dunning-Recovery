<?php
/**
 * WcsListener tests.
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
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

use function Brain\Monkey\Actions\expectDone;

/**
 * Covers detection, repeat failures, recovery and failure isolation.
 */
class WcsListenerTest extends TestCase {

	/**
	 * Event repository double.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $events;

	/**
	 * Attempt repository double.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $attempts;

	/**
	 * Audit repository double.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $audit;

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
		Functions\when( 'wc_format_decimal' )->alias(
			static function ( $value, $decimals ) {
				return number_format( (float) $value, (int) $decimals, '.', '' );
			}
		);
		Functions\when( 'wcs_order_contains_renewal' )->justReturn( true );

		$this->events   = Mockery::mock( EventRepository::class );
		$this->attempts = Mockery::mock( AttemptRepository::class );
		$this->audit    = Mockery::mock( AuditRepository::class );
		$this->logger   = new RecordingLogger();

		$this->listener = new WcsListener(
			$this->events,
			$this->attempts,
			$this->audit,
			new EventFactory( new Redactor() ),
			$this->logger
		);
	}

	/**
	 * Record every wcspr_event_detected call.
	 *
	 * @return void
	 */
	private function capture_detected(): void {
		expectDone( 'wcspr_event_detected' )->whenHappen(
			function ( $id, $is_new ) {
				$this->detected[] = array( $id, $is_new );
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
	 * Event row.
	 *
	 * @param string $status Status.
	 * @return array<string, mixed>
	 */
	private function row( string $status ): array {
		return array(
			'id'     => 5,
			'status' => $status,
		);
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
		list( $subscription, $order ) = $this->doubles();
		$this->capture_detected();

		$this->events->shouldReceive( 'insert_or_get' )->once()->with(
			Mockery::on(
				static function ( $row ) {
					return 11 === $row['subscription_id'] && 22 === $row['renewal_order_id'] && 'pending' === $row['status'];
				}
			)
		)->andReturn(
			array(
				'id'      => 5,
				'created' => true,
			)
		);
		$this->attempts->shouldReceive( 'record' )->once()->with( 5, 'wcs_retry', 22, 'failed' )->andReturn( 1 );
		$this->audit->shouldReceive( 'record' )->once()->with( 0, 'auto_detected', 'event', 5, Mockery::type( 'array' ) )->andReturn( true );

		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertSame( array( array( 5, true ) ), $this->detected );
	}

	/**
	 * Second failure for the same renewal order.
	 */
	public function test_repeat_failure_same_order_increments_attempt_not_event() {
		list( $subscription, $order ) = $this->doubles();
		$this->capture_detected();

		$this->events->shouldReceive( 'insert_or_get' )->twice()->andReturn(
			array(
				'id'      => 5,
				'created' => true,
			),
			array(
				'id'      => 5,
				'created' => false,
			)
		);
		$this->events->shouldReceive( 'find' )->once()->with( 5 )->andReturn( $this->row( EventStatus::PENDING ) );
		$this->events->shouldReceive( 'update_status' )->once()->with( 5, EventStatus::open(), EventStatus::RETRYING )->andReturn( true );
		$this->attempts->shouldReceive( 'record' )->twice()->with( 5, 'wcs_retry', 22, 'failed' )->andReturn( 1, 2 );
		$this->audit->shouldReceive( 'record' )->atLeast()->once()->andReturn( true );

		$this->listener->on_renewal_failed( $subscription, $order );
		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertSame( array( array( 5, true ), array( 5, false ) ), $this->detected );
	}

	/**
	 * A final event is not touched.
	 */
	public function test_failure_on_final_event_is_ignored() {
		list( $subscription, $order ) = $this->doubles();
		expectDone( 'wcspr_event_detected' )->never();

		$this->events->shouldReceive( 'insert_or_get' )->once()->andReturn(
			array(
				'id'      => 5,
				'created' => false,
			)
		);
		$this->events->shouldReceive( 'find' )->once()->with( 5 )->andReturn( $this->row( EventStatus::RECOVERED ) );
		$this->events->shouldNotReceive( 'update_status' );
		$this->attempts->shouldNotReceive( 'record' );
		$this->audit->shouldNotReceive( 'record' );

		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertSame( array(), $this->detected );
		$this->assertCount( 1, $this->logger->at( 'info' ) );
	}

	/**
	 * A database failure on insert is already logged by the repository.
	 */
	public function test_insert_failure_returns_quietly() {
		list( $subscription, $order ) = $this->doubles();
		expectDone( 'wcspr_event_detected' )->never();

		$this->events->shouldReceive( 'insert_or_get' )->once()->andReturn(
			array(
				'id'      => 0,
				'created' => false,
			)
		);
		$this->attempts->shouldNotReceive( 'record' );

		$this->listener->on_renewal_failed( $subscription, $order );

		$this->assertSame( array(), $this->detected );
		$this->assertSame( array(), $this->logger->entries );
	}

	/**
	 * Recovery fires once even if the complete hook runs twice.
	 */
	public function test_complete_marks_recovered_once() {
		list( $subscription, $order ) = $this->doubles();
		$this->capture_recovered();

		$this->events->shouldReceive( 'find_by_renewal_order' )->twice()->with( 22 )->andReturn( $this->row( EventStatus::PENDING ) );
		$this->events->shouldReceive( 'update_status' )->twice()->with(
			5,
			array( EventStatus::PENDING, EventStatus::RETRYING, EventStatus::UNRECOVERED ),
			EventStatus::RECOVERED
		)->andReturn( true, false );
		$this->attempts->shouldReceive( 'record' )->once()->with( 5, 'wcs_retry', 22, 'paid' )->andReturn( 2 );
		$this->audit->shouldReceive( 'record' )->once()->with( 0, 'auto_recovered', 'event', 5, Mockery::type( 'array' ) )->andReturn( true );

		$this->listener->on_renewal_complete( $subscription, $order );
		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertSame( array( 5 ), $this->recovered );
	}

	/**
	 * A renewal that never failed is not ours.
	 */
	public function test_complete_for_unknown_order_is_noop() {
		list( $subscription, $order ) = $this->doubles();
		expectDone( 'wcspr_event_recovered' )->never();

		$this->events->shouldReceive( 'find_by_renewal_order' )->once()->with( 22 )->andReturn( null );
		$this->events->shouldNotReceive( 'update_status' );
		$this->attempts->shouldNotReceive( 'record' );

		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertSame( array(), $this->recovered );
	}

	/**
	 * Cancelled and manually resolved events stay as they are.
	 */
	public function test_complete_leaves_cancelled_and_manual_events() {
		list( $subscription, $order ) = $this->doubles();
		expectDone( 'wcspr_event_recovered' )->never();

		$this->events->shouldReceive( 'find_by_renewal_order' )->twice()->andReturn(
			$this->row( EventStatus::CANCELLED ),
			$this->row( EventStatus::MANUALLY_RESOLVED )
		);
		$this->events->shouldNotReceive( 'update_status' );

		$this->listener->on_renewal_complete( $subscription, $order );
		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertSame( array(), $this->recovered );
		$this->assertCount( 2, $this->logger->at( 'info' ) );
	}

	/**
	 * Exceptions never reach the payment request.
	 */
	public function test_handler_exception_logged_not_thrown() {
		list( $subscription, $order ) = $this->doubles();
		expectDone( 'wcspr_event_detected' )->never();
		expectDone( 'wcspr_event_recovered' )->never();

		$this->events->shouldReceive( 'insert_or_get' )->once()->andThrow( new \RuntimeException( 'boom' ) );
		$this->events->shouldReceive( 'find_by_renewal_order' )->once()->andThrow( new \RuntimeException( 'boom' ) );

		$this->listener->on_renewal_failed( $subscription, $order );
		$this->listener->on_renewal_complete( $subscription, $order );

		$this->assertCount( 2, $this->logger->at( 'error' ) );
	}
}
