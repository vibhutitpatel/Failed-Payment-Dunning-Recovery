<?php
/**
 * Detects failed renewals and their recovery from WooCommerce Subscriptions hooks.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Detection;

use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Database\AttemptRepository;
use SmartPaymentRecovery\Database\AuditRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Recovery\EventStatus;

/**
 * Listens to the two WCS renewal hooks.
 *
 * Source: subscriptions-core, includes/class-wc-subscription.php, payment_failed() and
 * payment_complete_for_order(). Both fire only when wcs_order_contains_renewal() is true.
 * WCS owns the retry charging (AD-2); this class only records what WCS reports.
 */
final class WcsListener implements Registrable {

	/**
	 * Attempt source for charges made by WCS.
	 */
	const SOURCE = 'wcs_retry';

	/**
	 * Event repository.
	 *
	 * @var EventRepository
	 */
	private $events;

	/**
	 * Attempt repository.
	 *
	 * @var AttemptRepository
	 */
	private $attempts;

	/**
	 * Audit repository.
	 *
	 * @var AuditRepository
	 */
	private $audit;

	/**
	 * Row builder.
	 *
	 * @var EventFactory
	 */
	private $factory;

	/**
	 * Logger.
	 *
	 * @var LoggerInterface
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param EventRepository   $events   Event repository.
	 * @param AttemptRepository $attempts Attempt repository.
	 * @param AuditRepository   $audit    Audit repository.
	 * @param EventFactory      $factory  Row builder.
	 * @param LoggerInterface   $logger   Logger.
	 */
	public function __construct( EventRepository $events, AttemptRepository $attempts, AuditRepository $audit, EventFactory $factory, LoggerInterface $logger ) {
		$this->events   = $events;
		$this->attempts = $attempts;
		$this->audit    = $audit;
		$this->factory  = $factory;
		$this->logger   = $logger;
	}

	/**
	 * Add the hooks.
	 *
	 * There is no WCS check here: when WCS loads relative to plugins_loaded is not verified, and a hook that never
	 * fires is harmless. Each handler checks for WCS when it runs.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_subscription_renewal_payment_failed', array( $this, 'on_renewal_failed' ), 20, 2 );
		add_action( 'woocommerce_subscription_renewal_payment_complete', array( $this, 'on_renewal_complete' ), 20, 2 );
	}

	/**
	 * A renewal payment failed.
	 *
	 * One event exists per renewal order, and only its first detection reports is_new = true. In this phase the WCS
	 * hook carries no unique attempt id, so a duplicate fire for the same failure cannot be told apart from a real
	 * repeat failure, and both count as an attempt.
	 *
	 * A repeat failure first claims the event with a conditional update (open to retrying). If that changes no row,
	 * the event is read again: a closed event (for example recovered by a concurrent complete hook) records nothing
	 * and fires nothing; an event that is still open (a same-second no-op on a retrying row) counts as an attempt.
	 *
	 * @param \WC_Order $subscription The subscription (a WC_Subscription).
	 * @param \WC_Order $last_order   The failed renewal order.
	 * @return void
	 */
	public function on_renewal_failed( $subscription, $last_order ): void {
		try {
			if ( ! $this->applies( $subscription, $last_order ) ) {
				return;
			}

			$result = $this->events->insert_or_get( $this->factory->from_renewal( $subscription, $last_order ) );
			$id     = (int) $result['id'];

			if ( $id <= 0 ) {
				return; // The repository already logged the failure.
			}

			$order_id = (int) $last_order->get_id();

			if ( $result['created'] ) {
				$this->record_attempt( $id, $order_id, 'failed' );
				$this->record_audit( 'auto_detected', $id, array( 'renewal_order_id' => $order_id ) );

				/**
				 * Fires after a failed renewal is recorded.
				 *
				 * @since 0.1.0
				 *
				 * @param int  $event_id Event id.
				 * @param bool $is_new   True only the first time this renewal order fails.
				 */
				do_action( 'wcspr_event_detected', $id, true );

				return;
			}

			$claimed = $this->events->update_status( $id, EventStatus::open(), EventStatus::RETRYING );

			if ( ! $claimed ) {
				$event = $this->events->find( $id );

				if ( null === $event || ! in_array( (string) $event['status'], EventStatus::open(), true ) ) {
					$this->logger->info(
						'A renewal failed again for an event that is already closed; nothing changed.',
						array(
							'event_id' => $id,
							'status'   => null === $event ? 'missing' : (string) $event['status'],
						)
					);

					return;
				}
			}

			$this->record_attempt( $id, $order_id, 'failed' );

			if ( $claimed ) {
				$this->record_audit( 'auto_retrying', $id, array( 'renewal_order_id' => $order_id ) );
			}

			/**
			 * Fires after a failed renewal is recorded; see the first call above.
			 *
			 * @since 0.1.0
			 *
			 * @param int  $event_id Event id.
			 * @param bool $is_new   False for a repeat failure of an open event.
			 */
			do_action( 'wcspr_event_detected', $id, false );
		} catch ( \Throwable $e ) {
			$this->log_failure( 'Could not record a failed renewal.', $e, $last_order );
		}
	}

	/**
	 * A renewal payment completed. WCS confirming payment is the only automatic path to recovered (rule 3).
	 *
	 * An event that is unrecovered when the payment completes later is still marked recovered, because WCS
	 * confirmed payment. Cancelled and manually resolved events are left alone.
	 *
	 * Once the status change is committed, wcspr_event_recovered always fires, even if the attempt or audit write
	 * fails, because follow-up emails are cancelled from that action.
	 *
	 * @param \WC_Order $subscription The subscription (a WC_Subscription).
	 * @param \WC_Order $last_order   The renewal order that was paid.
	 * @return void
	 */
	public function on_renewal_complete( $subscription, $last_order ): void {
		try {
			if ( ! $this->applies( $subscription, $last_order ) ) {
				return;
			}

			$order_id = (int) $last_order->get_id();
			$event    = $this->events->find_by_renewal_order( $order_id );

			if ( null === $event ) {
				return; // This renewal never failed, so it is not ours.
			}

			$id     = (int) $event['id'];
			$status = (string) $event['status'];

			if ( EventStatus::CANCELLED === $status || EventStatus::MANUALLY_RESOLVED === $status ) {
				$this->logger->info(
					'A renewal was paid for an event that was closed by hand; nothing changed.',
					array(
						'event_id' => $id,
						'status'   => $status,
					)
				);

				return;
			}

			$from = array( EventStatus::PENDING, EventStatus::RETRYING, EventStatus::UNRECOVERED );

			if ( ! $this->events->update_status( $id, $from, EventStatus::RECOVERED ) ) {
				return; // Already recovered, or another request won the race.
			}

			$this->record_attempt( $id, $order_id, 'paid' );
			$this->record_audit(
				'auto_recovered',
				$id,
				array(
					'renewal_order_id' => $order_id,
					'from_status'      => $status,
				)
			);

			/**
			 * Fires after WCS confirms payment for a tracked renewal.
			 *
			 * @since 0.1.0
			 *
			 * @param int $event_id Event id.
			 */
			do_action( 'wcspr_event_recovered', $id );
		} catch ( \Throwable $e ) {
			$this->log_failure( 'Could not record a recovered renewal.', $e, $last_order );
		}
	}

	/**
	 * Record an attempt. A failure is logged and never stops the caller from firing its action.
	 *
	 * @param int    $event_id Event id.
	 * @param int    $order_id Renewal order id.
	 * @param string $result   Attempt result.
	 * @return void
	 */
	private function record_attempt( int $event_id, int $order_id, string $result ): void {
		try {
			if ( $this->attempts->record( $event_id, self::SOURCE, $order_id, $result ) <= 0 ) {
				$this->logger->error(
					'A payment attempt was not recorded.',
					array(
						'event_id' => $event_id,
						'result'   => $result,
					)
				);
			}
		} catch ( \Throwable $e ) {
			$this->logger->error(
				'A payment attempt was not recorded.',
				array(
					'event_id'  => $event_id,
					'result'    => $result,
					'exception' => get_class( $e ),
					'error'     => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Write an audit row for an automatic change. A failure is logged and never stops the caller.
	 *
	 * @param string       $action   Action code.
	 * @param int          $event_id Event id.
	 * @param array<mixed> $context  Context.
	 * @return void
	 */
	private function record_audit( string $action, int $event_id, array $context ): void {
		try {
			$this->audit->record( 0, $action, 'event', $event_id, $context );
		} catch ( \Throwable $e ) {
			$this->logger->error(
				'An audit entry was not recorded.',
				array(
					'event_id'  => $event_id,
					'action'    => $action,
					'exception' => get_class( $e ),
					'error'     => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Whether the hook arguments are usable.
	 *
	 * @param mixed $subscription Hook argument.
	 * @param mixed $order        Hook argument.
	 * @return bool
	 */
	private function applies( $subscription, $order ): bool {
		if ( ! function_exists( 'wcs_order_contains_renewal' ) ) {
			return false;
		}

		if ( ! $subscription instanceof \WC_Order || ! $order instanceof \WC_Order ) {
			$this->logger->warning( 'A subscription renewal hook passed unexpected arguments; ignored.' );

			return false;
		}

		return (bool) wcs_order_contains_renewal( $order );
	}

	/**
	 * Log a caught exception without rethrowing, so a payment request is never broken by this plugin.
	 *
	 * @param string     $message Message.
	 * @param \Throwable $e       Exception.
	 * @param mixed      $order   Renewal order.
	 * @return void
	 */
	private function log_failure( string $message, \Throwable $e, $order ): void {
		$this->logger->error(
			$message,
			array(
				'order_id'  => $order instanceof \WC_Order ? (int) $order->get_id() : 0,
				'exception' => get_class( $e ),
				'error'     => $e->getMessage(),
			)
		);
	}
}
