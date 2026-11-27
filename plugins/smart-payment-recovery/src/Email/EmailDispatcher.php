<?php
/**
 * Sends scheduled recovery emails after re-checking live state.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Email;

use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Database\EmailLogRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Recovery\EventStatus;
use SmartPaymentRecovery\Recovery\FollowUpScheduler;
use SmartPaymentRecovery\Recovery\StateCheck;

/**
 * Handles the wcspr_send_recovery_email Action Scheduler job.
 *
 * Order of checks: template allow-list, event, StateCheck (order paid or gone, subscription gone or inactive),
 * already-sent log row, enabled flag, recipient, then a per-(event, template) lock, a second already-sent check under
 * the lock, and the send. The lock stops overlapping runs of the same job from both sending; the second check covers a
 * run that finished between the first check and the lock. Every outcome is written to the email log, which never holds an
 * address or a message body. The event status is never changed here: only the WCS renewal hook recovers an event.
 */
final class EmailDispatcher implements Registrable {

	/**
	 * Event repository.
	 *
	 * @var EventRepository
	 */
	private $events;

	/**
	 * Email log.
	 *
	 * @var EmailLogRepository
	 */
	private $log;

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
	 * Finds the email object for a template key.
	 *
	 * @var callable
	 */
	private $resolver;

	/**
	 * Send lock.
	 *
	 * @var SendLock
	 */
	private $lock;

	/**
	 * Constructor.
	 *
	 * @param EventRepository    $events   Event repository.
	 * @param EmailLogRepository $log      Email log.
	 * @param StateCheck         $state    State check.
	 * @param LoggerInterface    $logger   Logger.
	 * @param callable           $resolver Receives a template key and returns a RecoveryEmail or null.
	 * @param SendLock           $lock     Send lock.
	 */
	public function __construct( EventRepository $events, EmailLogRepository $log, StateCheck $state, LoggerInterface $logger, callable $resolver, SendLock $lock ) {
		$this->events   = $events;
		$this->log      = $log;
		$this->state    = $state;
		$this->logger   = $logger;
		$this->resolver = $resolver;
		$this->lock     = $lock;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( FollowUpScheduler::EMAIL_HOOK, array( $this, 'handle' ), 10, 2 );
	}

	/**
	 * Job handler. Never throws.
	 *
	 * @param mixed $event_id Event id (Action Scheduler passes the stored argument values).
	 * @param mixed $template Template key: failed, reminder or final.
	 * @return void
	 */
	public function handle( $event_id = 0, $template = '' ): void {
		$event_id = (int) $event_id;
		$template = is_string( $template ) ? $template : '';

		if ( ! in_array( $template, FollowUpScheduler::TEMPLATES, true ) ) {
			$this->logger->warning( 'A recovery email job named an unknown template and was ignored.', array( 'event_id' => $event_id ) );

			return;
		}

		try {
			$this->dispatch( $event_id, $template );
		} catch ( \Throwable $e ) {
			$this->logger->error(
				'A recovery email job failed with an exception.',
				array(
					'event_id'  => $event_id,
					'template'  => $template,
					'exception' => get_class( $e ),
					'error'     => $e->getMessage(),
				)
			);
			$this->log->record( $event_id, $template, EmailLogRepository::STATUS_FAILED, 'exception' );
		}
	}

	/**
	 * Run the checks and send.
	 *
	 * @param int    $event_id Event id.
	 * @param string $template Template key from the allow-list.
	 * @return void
	 */
	private function dispatch( int $event_id, string $template ): void {
		$event = $this->events->find( $event_id );

		if ( null === $event || EventStatus::is_final( (string) $event['status'] ) ) {
			$this->skip( $event_id, $template, StateCheck::EVENT_CLOSED );

			return;
		}

		$state = $this->state->evaluate( $event );

		if ( StateCheck::OK !== $state ) {
			$this->skip( $event_id, $template, $state );

			return;
		}

		if ( $this->log->has_sent( $event_id, $template ) ) {
			$this->skip( $event_id, $template, 'already_sent' );

			return;
		}

		$email = call_user_func( $this->resolver, $template );

		if ( ! $email instanceof RecoveryEmail ) {
			$this->logger->error(
				'The recovery email is not registered with WooCommerce.',
				array(
					'event_id' => $event_id,
					'template' => $template,
				)
			);
			$this->log->record( $event_id, $template, EmailLogRepository::STATUS_FAILED, 'email_unavailable' );

			return;
		}

		if ( ! $email->is_enabled() ) {
			$this->skip( $event_id, $template, 'disabled' );

			return;
		}

		// StateCheck has just loaded both objects, so these reads confirm they are still there rather than discover them.
		$order        = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $event['renewal_order_id'] ) : false;
		$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( (int) $event['subscription_id'] ) : false;

		if ( ! $order instanceof \WC_Order ) {
			$this->skip( $event_id, $template, StateCheck::ORDER_MISSING );

			return;
		}

		if ( ! $subscription instanceof \WC_Order ) {
			$this->skip( $event_id, $template, StateCheck::SUBSCRIPTION_MISSING );

			return;
		}

		if ( ! is_email( (string) $order->get_billing_email() ) ) {
			$this->skip( $event_id, $template, 'no_recipient' );

			return;
		}

		if ( ! $this->lock->acquire( $event_id, $template ) ) {
			$this->skip( $event_id, $template, 'locked' );

			return;
		}

		try {
			// Another run may have finished between the first check and the lock.
			if ( $this->log->has_sent( $event_id, $template ) ) {
				$this->skip( $event_id, $template, 'already_sent' );

				return;
			}

			if ( $email->trigger( $order, $subscription ) ) {
				if ( ! $this->log->record( $event_id, $template, EmailLogRepository::STATUS_SENT, '' ) ) {
					// The mail is out but nothing records it, so a later job could send it again.
					$this->logger->error(
						'A recovery email was sent but its log row could not be written; a repeat send is possible.',
						array(
							'event_id' => $event_id,
							'template' => $template,
						)
					);
				}

				return;
			}

			$this->logger->error(
				'WooCommerce reported that a recovery email was not sent.',
				array(
					'event_id' => $event_id,
					'template' => $template,
				)
			);
			$this->log->record( $event_id, $template, EmailLogRepository::STATUS_FAILED, 'send_false' );
		} finally {
			$this->lock->release( $event_id, $template );
		}
	}

	/**
	 * Record a skipped job. Missing objects are a warning, because someone removed data the job relied on.
	 *
	 * @param int    $event_id Event id.
	 * @param string $template Template key.
	 * @param string $code     Reason code.
	 * @return void
	 */
	private function skip( int $event_id, string $template, string $code ): void {
		if ( in_array( $code, array( StateCheck::ORDER_MISSING, StateCheck::SUBSCRIPTION_MISSING ), true ) ) {
			$this->logger->warning(
				'A recovery email was skipped because the order or subscription is gone.',
				array(
					'event_id' => $event_id,
					'template' => $template,
					'reason'   => $code,
				)
			);
		}

		$this->log->record( $event_id, $template, EmailLogRepository::STATUS_SKIPPED, $code );
	}
}
