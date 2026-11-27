<?php
/**
 * FollowUpScheduler tests, over the real repositories and an in-memory database.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Recovery;

use Brain\Monkey\Functions;
use Mockery;
use SmartPaymentRecovery\Admin\Settings;
use SmartPaymentRecovery\Database\AuditRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Recovery\FollowUpScheduler;
use SmartPaymentRecovery\Recovery\StateCheck;
use SmartPaymentRecovery\Security\Redactor;
use SmartPaymentRecovery\Tests\Unit\Support\InMemoryRecoveryDb;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Scheduling, unscheduling and the unrecovered cutoff.
 */
class FollowUpSchedulerTest extends TestCase {

	const DAY = 86400;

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
	 * Subject.
	 *
	 * @var FollowUpScheduler
	 */
	private $scheduler;

	/**
	 * Recorded as_enqueue_async_action calls.
	 *
	 * @var array<int, array<mixed>>
	 */
	private $async = array();

	/**
	 * Recorded as_schedule_single_action calls.
	 *
	 * @var array<int, array<mixed>>
	 */
	private $single = array();

	/**
	 * Recorded as_unschedule_action calls.
	 *
	 * @var array<int, array<mixed>>
	 */
	private $unscheduled = array();

	/**
	 * Detection time of the seeded event.
	 *
	 * @var int
	 */
	private $detected;

	/**
	 * Jobs the stateful as_has_scheduled_action stub reports as pending.
	 *
	 * @var array<string, bool>
	 */
	private $known = array();

	/**
	 * Remember a scheduled job for the as_has_scheduled_action stub.
	 *
	 * @param string $hook Hook.
	 * @param mixed  $args Args.
	 * @return void
	 */
	private function remember( string $hook, $args ): void {
		$this->known[ $hook . '|' . json_encode( $args ) . '|wcspr' ] = true; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $value ) {
				return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'as_enqueue_async_action' )->alias(
			function () {
				$args          = func_get_args();
				$this->async[] = $args;
				$this->remember( $args[0], $args[1] );
				return 1;
			}
		);
		Functions\when( 'as_schedule_single_action' )->alias(
			function () {
				$args           = func_get_args();
				$this->single[] = $args;
				$this->remember( $args[1], $args[2] );
				return 1;
			}
		);
		Functions\when( 'as_unschedule_action' )->alias(
			function () {
				$this->unscheduled[] = func_get_args();
				return null;
			}
		);

		Functions\when( 'as_has_scheduled_action' )->alias(
			function ( $hook, $args = null, $group = '' ) {
				return isset( $this->known[ $hook . '|' . json_encode( $args ) . '|' . $group ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);

		$this->known       = array();
		$this->async       = array();
		$this->single      = array();
		$this->unscheduled = array();
		$this->db          = new InMemoryRecoveryDb();
		$this->logger      = new RecordingLogger();
		$this->scheduler   = new FollowUpScheduler(
			new EventRepository( $this->db->db(), $this->logger ),
			new AuditRepository( $this->db->db(), $this->logger, new Redactor() ),
			new Settings(),
			new StateCheck( $this->logger ),
			$this->logger
		);
	}

	/**
	 * Put one event into the store.
	 *
	 * @param string $status       Status.
	 * @param int    $hours_before Hours before now that it was detected.
	 * @return void
	 */
	private function seed( string $status = 'pending', int $hours_before = 1 ): void {
		$this->detected = time() - $hours_before * 3600;

		$this->db->events[1] = array(
			'id'               => 1,
			'subscription_id'  => 11,
			'renewal_order_id' => 22,
			'customer_id'      => 7,
			'gateway_id'       => 'stripe',
			'amount'           => '10.0000',
			'currency'         => 'USD',
			'failure_code'     => '',
			'failure_message'  => '',
			'status'           => $status,
			'detected_at'      => gmdate( 'Y-m-d H:i:s', $this->detected ),
			'recovered_at'     => null,
			'updated_at'       => gmdate( 'Y-m-d H:i:s', $this->detected ),
		);
	}

	/**
	 * Stub the live order and subscription.
	 *
	 * @param mixed $order        wc_get_order() result, or a status string for an unpaid order.
	 * @param mixed $subscription wcs_get_subscription() result, or a status string.
	 * @param bool  $paid         Whether the order is paid.
	 * @return void
	 */
	private function world( $order, $subscription, bool $paid = false ): void {
		if ( is_string( $order ) ) {
			$mock = Mockery::mock( 'WC_Order' );
			$mock->shouldReceive( 'get_status' )->andReturn( $order );
			$mock->shouldReceive( 'is_paid' )->andReturn( $paid );
			$order = $mock;
		}

		if ( is_string( $subscription ) ) {
			$mock = Mockery::mock( 'WC_Order' );
			$mock->shouldReceive( 'get_status' )->andReturn( $subscription );
			$subscription = $mock;
		}

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wcs_get_subscription' )->justReturn( $subscription );
	}

	/**
	 * Hooks.
	 */
	public function test_register_hooks() {
		$this->scheduler->register();

		$this->assertSame( 10, has_action( 'wcspr_event_detected', array( $this->scheduler, 'on_detected' ) ) );
		$this->assertSame( 10, has_action( 'wcspr_event_recovered', array( $this->scheduler, 'on_recovered' ) ) );
		$this->assertSame( 10, has_action( 'wcspr_mark_unrecovered', array( $this->scheduler, 'mark_unrecovered' ) ) );
		$this->assertFalse( has_action( 'wcspr_send_recovery_email' ), 'The email job is handled by the email task.' );
	}

	/**
	 * First detection: three emails and the cutoff, unique, in group wcspr, timed from detected_at.
	 */
	public function test_new_event_schedules_three_emails_and_cutoff_with_unique() {
		$this->seed();

		$this->scheduler->on_detected( 1, true );

		$this->assertSame(
			array(
				array(
					'wcspr_send_recovery_email',
					array(
						'event_id' => 1,
						'template' => 'failed',
					),
					'wcspr',
					false,
				),
			),
			$this->async
		);
		$this->assertSame(
			array(
				array(
					$this->detected + 3 * self::DAY,
					'wcspr_send_recovery_email',
					array(
						'event_id' => 1,
						'template' => 'reminder',
					),
					'wcspr',
					false,
				),
				array(
					$this->detected + 7 * self::DAY,
					'wcspr_send_recovery_email',
					array(
						'event_id' => 1,
						'template' => 'final',
					),
					'wcspr',
					false,
				),
				array( $this->detected + 14 * self::DAY, 'wcspr_mark_unrecovered', array( 'event_id' => 1 ), 'wcspr', false ),
			),
			$this->single
		);
		$this->assertSame( array(), $this->logger->entries );
	}

	/**
	 * Configured delays are used.
	 */
	public function test_configured_delays_are_used() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'reminder_days'        => 2,
				'final_notice_days'    => 5,
				'recovery_window_days' => 10,
			)
		);
		$this->seed();

		$this->scheduler->on_detected( 1, true );

		$this->assertSame( $this->detected + 2 * self::DAY, $this->single[0][0] );
		$this->assertSame( $this->detected + 5 * self::DAY, $this->single[1][0] );
		$this->assertSame( $this->detected + 10 * self::DAY, $this->single[2][0] );
	}

	/**
	 * A replayed detection (gateway webhook replay) must not schedule a second set of jobs.
	 */
	public function test_replayed_detection_does_not_double_schedule() {
		$this->seed();

		$this->scheduler->on_detected( 1, true );
		$this->scheduler->on_detected( 1, true );

		$this->assertCount( 1, $this->async );
		$this->assertCount( 3, $this->single );
		$this->assertCount( 4, array_merge( $this->async, $this->single ) );
	}

	/**
	 * One event's pending jobs never suppress another event's jobs.
	 */
	public function test_other_events_jobs_not_suppressed() {
		$this->seed();
		$this->db->events[2]                     = $this->db->events[1];
		$this->db->events[2]['id']               = 2;
		$this->db->events[2]['renewal_order_id'] = 23;

		$this->scheduler->on_detected( 1, true );
		$this->scheduler->on_detected( 2, true );

		$this->assertCount( 2, $this->async );
		$this->assertCount( 6, $this->single );

		$by_event = array();
		foreach ( array_merge( $this->async, $this->single ) as $call ) {
			$args                          = is_array( $call[1] ) ? $call[1] : $call[2];
			$by_event[ $args['event_id'] ] = ( $by_event[ $args['event_id'] ] ?? 0 ) + 1;
		}
		$this->assertSame(
			array(
				1 => 4,
				2 => 4,
			),
			$by_event
		);
	}

	/**
	 * A switched subscription is replaced, so the cutoff cancels the event and removes the jobs.
	 */
	public function test_cutoff_cancelled_when_subscription_switched() {
		$this->seed();
		$this->world( 'failed', 'switched' );

		$this->scheduler->mark_unrecovered( 1 );

		$this->assertSame( 'cancelled', $this->db->events[1]['status'] );
		$this->assertCount( 4, $this->unscheduled );
	}

	/**
	 * A repeat failure schedules nothing.
	 */
	public function test_repeat_detection_schedules_nothing() {
		$this->seed();

		$this->scheduler->on_detected( 1, false );

		$this->assertSame( array(), $this->async );
		$this->assertSame( array(), $this->single );
		$this->assertSame( array(), $this->db->recorder->executed );
	}

	/**
	 * A closed event (the narrow race with a concurrent recovery) schedules nothing.
	 */
	public function test_closed_event_schedules_nothing() {
		$this->seed( 'recovered' );

		$this->scheduler->on_detected( 1, true );

		$this->assertSame( array(), $this->async );
		$this->assertSame( array(), $this->single );
	}

	/**
	 * Overdue times (a long queue backlog) run a minute from now, with an info log.
	 */
	public function test_overdue_times_are_pushed_to_a_minute_from_now() {
		$this->seed( 'pending', 24 * 10 ); // Detected ten days ago: reminder and final are past, the cutoff is not.

		$before = time();
		$this->scheduler->on_detected( 1, true );
		$after = time();

		$this->assertGreaterThanOrEqual( $before + 60, $this->single[0][0] );
		$this->assertLessThanOrEqual( $after + 60, $this->single[0][0] );
		$this->assertGreaterThanOrEqual( $before + 60, $this->single[1][0] );
		$this->assertSame( $this->detected + 14 * self::DAY, $this->single[2][0] );
		$this->assertCount( 2, $this->logger->at( 'info' ) );
	}

	/**
	 * A scheduler exception is logged and never escapes the hook.
	 */
	public function test_scheduling_exception_is_logged() {
		$this->seed();
		Functions\when( 'as_enqueue_async_action' )->alias(
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);

		$this->scheduler->on_detected( 1, true );

		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Recovery unschedules every job with exactly the scheduling args, in the same key order.
	 */
	public function test_recovery_unschedules_all_jobs() {
		$this->seed();
		$this->scheduler->on_detected( 1, true );
		$this->scheduler->on_recovered( 1 );

		$this->assertSame(
			array(
				array(
					'wcspr_send_recovery_email',
					array(
						'event_id' => 1,
						'template' => 'failed',
					),
					'wcspr',
				),
				array(
					'wcspr_send_recovery_email',
					array(
						'event_id' => 1,
						'template' => 'reminder',
					),
					'wcspr',
				),
				array(
					'wcspr_send_recovery_email',
					array(
						'event_id' => 1,
						'template' => 'final',
					),
					'wcspr',
				),
				array( 'wcspr_mark_unrecovered', array( 'event_id' => 1 ), 'wcspr' ),
			),
			$this->unscheduled
		);

		$scheduled = array_merge(
			array_map(
				static function ( $call ) {
					return array( $call[0], json_encode( $call[1] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
				},
				$this->async
			),
			array_map(
				static function ( $call ) {
					return array( $call[1], json_encode( $call[2] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
				},
				$this->single
			)
		);
		$removed   = array_map(
			static function ( $call ) {
				return array( $call[0], json_encode( $call[1] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			},
			$this->unscheduled
		);

		$this->assertSame( $scheduled, $removed, 'Unschedule matches schedule by hook and JSON args.' );
	}

	/**
	 * Cutoff on an unpaid order with an active subscription.
	 */
	public function test_cutoff_marks_unrecovered() {
		$this->seed();
		$this->world( 'failed', 'active' );

		$this->scheduler->mark_unrecovered( 1 );

		$this->assertSame( 'unrecovered', $this->db->events[1]['status'] );
		$this->assertCount( 1, $this->db->audit );
		$this->assertSame( 0, $this->db->audit[0]['user_id'] );
		$this->assertSame( 'auto_status', $this->db->audit[0]['action'] );
		$this->assertSame( 'event', $this->db->audit[0]['object_type'] );
		$this->assertSame( 1, $this->db->audit[0]['object_id'] );
		$this->assertSame(
			array(
				'from'   => 'pending',
				'to'     => 'unrecovered',
				'reason' => 'ok',
			),
			json_decode( (string) $this->db->audit[0]['context'], true )
		);
		$this->assertSame( array(), $this->unscheduled );
	}

	/**
	 * A retrying event is closed too.
	 */
	public function test_cutoff_closes_a_retrying_event() {
		$this->seed( 'retrying' );
		$this->world( 'failed', 'pending-cancel' );

		$this->scheduler->mark_unrecovered( 1 );

		$this->assertSame( 'unrecovered', $this->db->events[1]['status'] );
	}

	/**
	 * An ended subscription closes the event as cancelled and removes the remaining jobs.
	 */
	public function test_cutoff_cancelled_when_subscription_inactive() {
		$this->seed();
		$this->world( 'failed', 'cancelled' );

		$this->scheduler->mark_unrecovered( 1 );

		$this->assertSame( 'cancelled', $this->db->events[1]['status'] );
		$this->assertStringContainsString( '"reason":"subscription_inactive"', (string) $this->db->audit[0]['context'] );
		$this->assertStringContainsString( '"to":"cancelled"', (string) $this->db->audit[0]['context'] );
		$this->assertCount( 4, $this->unscheduled );
	}

	/**
	 * A paid order is never marked recovered here; the WCS hook owns that.
	 */
	public function test_cutoff_paid_order_does_not_set_recovered() {
		$this->seed();
		$this->world( 'processing', 'active', true );

		$this->scheduler->mark_unrecovered( 1 );

		$this->assertSame( 'pending', $this->db->events[1]['status'] );
		$this->assertSame( array(), $this->db->audit );
		$this->assertCount( 1, $this->logger->at( 'warning' ) );
	}

	/**
	 * Missing order or subscription: event unchanged, one warning, no fatal.
	 */
	public function test_cutoff_missing_order_leaves_event_and_warns() {
		$this->seed();
		$this->world( false, 'active' );

		$this->scheduler->mark_unrecovered( 1 );

		$this->assertSame( 'pending', $this->db->events[1]['status'] );
		$this->assertCount( 1, $this->logger->at( 'warning' ) );

		$this->world( 'failed', false );
		$this->scheduler->mark_unrecovered( 1 );

		$this->assertSame( 'pending', $this->db->events[1]['status'] );
		$this->assertCount( 2, $this->logger->at( 'warning' ) );
		$this->assertSame( array(), $this->db->audit );
	}

	/**
	 * A missing or closed event returns before the live state is read.
	 */
	public function test_cutoff_ignores_missing_and_final_events() {
		Functions\expect( 'wc_get_order' )->never();

		$this->scheduler->mark_unrecovered( 99 );

		$this->seed( 'recovered' );
		$this->scheduler->mark_unrecovered( 1 );

		$this->assertSame( 'recovered', $this->db->events[1]['status'] );
		$this->assertSame( array(), $this->db->audit );
	}

	/**
	 * A recovery that lands between the read and the update wins: no status change and no audit row.
	 */
	public function test_cutoff_loses_race_against_recovery() {
		$this->seed();
		$this->world( 'failed', 'active' );
		$this->db->before = function ( $sql, $db ) {
			if ( 0 === strpos( $sql, 'UPDATE' ) ) {
				$db->events[1]['status'] = 'recovered';
			}
		};

		$this->scheduler->mark_unrecovered( 1 );

		$this->assertSame( 'recovered', $this->db->events[1]['status'] );
		$this->assertSame( array(), $this->db->audit );
	}

	/**
	 * A repository failure is logged, not thrown.
	 */
	public function test_cutoff_exception_is_logged() {
		$this->seed();
		$this->world( 'failed', 'active' );
		$this->db->before = static function ( $sql ) {
			if ( 0 === strpos( $sql, 'UPDATE' ) ) {
				throw new \RuntimeException( 'db down' );
			}
		};

		$this->scheduler->mark_unrecovered( 1 );

		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}
}
