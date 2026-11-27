<?php
/**
 * Schedules the customer emails and the unrecovered cutoff.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Recovery;

use SmartPaymentRecovery\Admin\Settings;
use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Database\AuditRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Logging\LoggerInterface;

/**
 * Action Scheduler jobs for one failed renewal: three emails (sent by the email handler) and the cutoff.
 *
 * Verified Action Scheduler signatures (woocommerce/action-scheduler functions.php):
 * as_enqueue_async_action( $hook, $args, $group, $unique, $priority ),
 * as_schedule_single_action( $timestamp, $hook, $args, $group, $unique, $priority ),
 * as_unschedule_action( $hook, $args, $group ), as_has_scheduled_action( $hook, $args, $group ).
 *
 * Every time is computed from the stored detected_at, so a delayed hook still schedules relative to the failure.
 */
final class FollowUpScheduler implements Registrable {

	const GROUP       = 'wcspr';
	const EMAIL_HOOK  = 'wcspr_send_recovery_email';
	const CUTOFF_HOOK = 'wcspr_mark_unrecovered';
	const TEMPLATES   = array( 'failed', 'reminder', 'final' );
	const MIN_LEAD    = 60;

	/**
	 * Whether the missing Action Scheduler was already logged in this request.
	 *
	 * @var bool
	 */
	private static $unavailable_logged = false;

	/**
	 * Event repository.
	 *
	 * @var EventRepository
	 */
	private $events;

	/**
	 * Audit repository.
	 *
	 * @var AuditRepository
	 */
	private $audit;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * State check.
	 *
	 * @var StateCheck
	 */
	private $state;

	/**
	 * Logger.
	 *
	 * @var LoggerInterface
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param EventRepository $events   Event repository.
	 * @param AuditRepository $audit    Audit repository.
	 * @param Settings        $settings Settings.
	 * @param StateCheck      $state    State check.
	 * @param LoggerInterface $logger   Logger.
	 */
	public function __construct( EventRepository $events, AuditRepository $audit, Settings $settings, StateCheck $state, LoggerInterface $logger ) {
		$this->events   = $events;
		$this->audit    = $audit;
		$this->settings = $settings;
		$this->state    = $state;
		$this->logger   = $logger;
	}

	/**
	 * Add the hooks. The email hook is handled elsewhere; this class only schedules it.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wcspr_event_detected', array( $this, 'on_detected' ), 10, 2 );
		add_action( 'wcspr_event_recovered', array( $this, 'on_recovered' ), 10, 1 );
		add_action( self::CUTOFF_HOOK, array( $this, 'mark_unrecovered' ), 10, 1 );
	}

	/**
	 * A failure was detected. Only the first detection of an event schedules anything.
	 *
	 * @param int  $event_id Event id.
	 * @param bool $is_new   True only for the first detection.
	 * @return void
	 */
	public function on_detected( $event_id, $is_new = false ): void {
		if ( ! $is_new ) {
			return;
		}

		$event_id = (int) $event_id;

		try {
			if ( ! $this->scheduler_available() ) {
				return;
			}

			$event = $this->events->find( $event_id );

			// Closed meanwhile (the narrow race with a concurrent recovery): nothing to schedule.
			if ( null === $event || EventStatus::is_final( (string) $event['status'] ) ) {
				return;
			}

			$detected = strtotime( (string) $event['detected_at'] . ' UTC' );
			$detected = false === $detected ? time() : $detected;
			$day      = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;

			$this->schedule_once( self::EMAIL_HOOK, $this->email_args( $event_id, 'failed' ), null, $event_id, 'failed' );
			$this->schedule_once( self::EMAIL_HOOK, $this->email_args( $event_id, 'reminder' ), $detected + (int) $this->settings->get( 'reminder_days' ) * $day, $event_id, 'reminder' );
			$this->schedule_once( self::EMAIL_HOOK, $this->email_args( $event_id, 'final' ), $detected + (int) $this->settings->get( 'final_notice_days' ) * $day, $event_id, 'final' );
			$this->schedule_once( self::CUTOFF_HOOK, $this->cutoff_args( $event_id ), $detected + (int) $this->settings->get( 'recovery_window_days' ) * $day, $event_id, 'cutoff' );
		} catch ( \Throwable $e ) {
			$this->log_exception( 'Follow-up jobs could not be scheduled.', $event_id, $e );
		}
	}

	/**
	 * WCS confirmed payment: remove every pending job for the event.
	 *
	 * @param int $event_id Event id.
	 * @return void
	 */
	public function on_recovered( $event_id ): void {
		$this->unschedule_all( (int) $event_id );
	}

	/**
	 * The recovery window ended. Closes the event only while the order is still unpaid.
	 *
	 * The event is re-read first, and the status change is conditional, so a recovery that wins the race is kept.
	 * A paid order never sets recovered here: WCS confirming payment owns that (rule 3).
	 *
	 * @param int $event_id Event id.
	 * @return void
	 */
	public function mark_unrecovered( $event_id ): void {
		$event_id = (int) $event_id;

		try {
			$event = $this->events->find( $event_id );

			if ( null === $event || EventStatus::is_final( (string) $event['status'] ) ) {
				return;
			}

			$code = $this->state->evaluate( $event );

			switch ( $code ) {
				case StateCheck::OK:
					$this->close( $event, EventStatus::UNRECOVERED, $code );
					break;

				case StateCheck::SUBSCRIPTION_INACTIVE:
					if ( $this->close( $event, EventStatus::CANCELLED, $code ) ) {
						$this->unschedule_all( $event_id ); // Nothing left to send for a cancelled subscription.
					}
					break;

				case StateCheck::ALREADY_PAID:
					$this->logger->warning( 'The order is paid but no recovery hook was seen; the event was left open.', array( 'event_id' => $event_id ) );
					break;

				case StateCheck::ORDER_MISSING:
				case StateCheck::SUBSCRIPTION_MISSING:
					$this->logger->warning(
						'The order or subscription is missing; the event was left unchanged.',
						array(
							'event_id' => $event_id,
							'reason'   => $code,
						)
					);
					break;

				default:
					break;
			}
		} catch ( \Throwable $e ) {
			$this->log_exception( 'The unrecovered cutoff failed.', $event_id, $e );
		}
	}

	/**
	 * Move an open event to a closing status and audit it.
	 *
	 * @param array<string, mixed> $event  Event row.
	 * @param string               $to     New status.
	 * @param string               $reason State check code.
	 * @return bool Whether this call changed the row.
	 */
	private function close( array $event, string $to, string $reason ): bool {
		$event_id = (int) $event['id'];

		if ( ! $this->events->update_status( $event_id, EventStatus::open(), $to ) ) {
			return false; // Another request changed it first.
		}

		try {
			$this->audit->record(
				0,
				'auto_status',
				'event',
				$event_id,
				array(
					'from'   => (string) $event['status'],
					'to'     => $to,
					'reason' => $reason,
				)
			);
		} catch ( \Throwable $e ) {
			$this->log_exception( 'An audit entry was not recorded.', $event_id, $e );
		}

		return true;
	}

	/**
	 * Unschedule every job for an event.
	 *
	 * Action Scheduler's as_unschedule_action() removes only the next pending match. Each job is unique per hook and args, so one call
	 * per hook and args set removes it.
	 *
	 * @param int $event_id Event id.
	 * @return void
	 */
	private function unschedule_all( int $event_id ): void {
		try {
			if ( ! $this->scheduler_available() ) {
				return;
			}

			foreach ( self::TEMPLATES as $template ) {
				as_unschedule_action( self::EMAIL_HOOK, $this->email_args( $event_id, $template ), self::GROUP );
			}

			as_unschedule_action( self::CUTOFF_HOOK, $this->cutoff_args( $event_id ), self::GROUP );
		} catch ( \Throwable $e ) {
			$this->log_exception( 'Follow-up jobs could not be unscheduled.', $event_id, $e );
		}
	}

	/**
	 * Schedule one job unless the same hook, args and group is already pending or running.
	 *
	 * The as_has_scheduled_action( $hook, $args, $group ) check matches the exact args and counts pending and in-progress actions
	 * (action-scheduler functions.php). The guard makes a replayed detection harmless and never lets one event's job
	 * suppress another's, because the args carry the event id. $unique stays false: the guard is the single mechanism.
	 *
	 * @param string               $hook      Hook.
	 * @param array<string, mixed> $args      Args from the args builders.
	 * @param int|null             $timestamp Run time, or null for an async action.
	 * @param int                  $event_id  Event id.
	 * @param string               $job       Job label for the log.
	 * @return void
	 */
	private function schedule_once( string $hook, array $args, ?int $timestamp, int $event_id, string $job ): void {
		if ( as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
			return;
		}

		if ( null === $timestamp ) {
			as_enqueue_async_action( $hook, $args, self::GROUP, false );

			return;
		}

		as_schedule_single_action( $this->due( $timestamp, $event_id, $job ), $hook, $args, self::GROUP, false );
	}

	/**
	 * Args for an email job. One builder for scheduling and unscheduling: AS matches args by their JSON form, so key
	 * order matters.
	 *
	 * @param int    $event_id Event id.
	 * @param string $template Template id.
	 * @return array<string, mixed>
	 */
	private function email_args( int $event_id, string $template ): array {
		return array(
			'event_id' => $event_id,
			'template' => $template,
		);
	}

	/**
	 * Args for the cutoff job.
	 *
	 * @param int $event_id Event id.
	 * @return array<string, int>
	 */
	private function cutoff_args( int $event_id ): array {
		return array( 'event_id' => $event_id );
	}

	/**
	 * A timestamp that is not in the past. An overdue one runs a minute from now.
	 *
	 * @param int    $timestamp Computed time.
	 * @param int    $event_id  Event id.
	 * @param string $job       Job label for the log.
	 * @return int
	 */
	private function due( int $timestamp, int $event_id, string $job ): int {
		$earliest = time() + self::MIN_LEAD;

		if ( $timestamp >= $earliest ) {
			return $timestamp;
		}

		$this->logger->info(
			'A follow-up time was already in the past and was moved to a minute from now.',
			array(
				'event_id' => $event_id,
				'job'      => $job,
			)
		);

		return $earliest;
	}

	/**
	 * Whether Action Scheduler is loaded. Logs an error once per request when it is not.
	 *
	 * @return bool
	 */
	private function scheduler_available(): bool {
		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) ) {
			return true;
		}

		if ( ! self::$unavailable_logged ) {
			self::$unavailable_logged = true;
			$this->logger->error( 'Action Scheduler is not available, so no follow-up jobs were scheduled.' );
		}

		return false;
	}

	/**
	 * Log a caught exception.
	 *
	 * @param string     $message  Message.
	 * @param int        $event_id Event id.
	 * @param \Throwable $e        Exception.
	 * @return void
	 */
	private function log_exception( string $message, int $event_id, \Throwable $e ): void {
		$this->logger->error(
			$message,
			array(
				'event_id'  => $event_id,
				'exception' => get_class( $e ),
				'error'     => $e->getMessage(),
			)
		);
	}
}
