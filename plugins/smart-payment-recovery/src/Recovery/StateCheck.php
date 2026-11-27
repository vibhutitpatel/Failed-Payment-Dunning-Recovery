<?php
/**
 * Re-checks the live order and subscription before a follow-up job acts.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Recovery;

use SmartPaymentRecovery\Logging\LoggerInterface;

/**
 * Decides whether a scheduled job should still act on an event.
 *
 * Verified sources:
 * - WC_Order::is_paid() and get_status(): vendor/php-stubs/woocommerce-stubs (WC_Abstract_Order / WC_Order).
 * - WC_Subscription extends WC_Order and uses get_status(); statuses cancelled, expired and trash appear in
 *   includes/class-wc-subscription.php (subscriptions-core trunk).
 * - wcs_get_subscription( $id ) returns a WC_Subscription or false: wcs-functions.php (subscriptions-core trunk).
 * - wcs_get_subscription_statuses() lists pending, active, on-hold, cancelled, switched, expired and pending-cancel.
 *
 * pending-cancel is deliberately not inactive: the customer has cancelled but is still paid up until the end of
 * the period, so recovery of an outstanding renewal still matters. Only cancelled, expired, switched and trash end
 * recovery. A switched subscription was replaced by another one, so its outstanding renewal is no longer chased.
 */
final class StateCheck {

	const OK                    = 'ok';
	const ALREADY_PAID          = 'already_paid';
	const ORDER_MISSING         = 'order_missing';
	const SUBSCRIPTION_MISSING  = 'subscription_missing';
	const SUBSCRIPTION_INACTIVE = 'subscription_inactive';
	const EVENT_CLOSED          = 'event_closed';

	/**
	 * Subscription statuses that end recovery.
	 */
	const INACTIVE_STATUSES = array( 'cancelled', 'expired', 'switched', 'trash' );

	/**
	 * Logger.
	 *
	 * @var LoggerInterface
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct( LoggerInterface $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Evaluate an event row.
	 *
	 * Never throws: a WooCommerce exception is logged as a warning and reported as a missing order or subscription.
	 *
	 * @param array<string, mixed> $event Event row.
	 * @return string One of the class constants.
	 */
	public function evaluate( array $event ): string {
		if ( EventStatus::is_final( (string) ( $event['status'] ?? '' ) ) ) {
			return self::EVENT_CLOSED;
		}

		$event_id = (int) ( $event['id'] ?? 0 );

		try {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) ( $event['renewal_order_id'] ?? 0 ) ) : false;

			if ( ! $order instanceof \WC_Order || 'trash' === $order->get_status() ) {
				return self::ORDER_MISSING;
			}

			if ( $order->is_paid() ) {
				return self::ALREADY_PAID;
			}
		} catch ( \Throwable $e ) {
			$this->log_failure( $event_id, 'order', $e );

			return self::ORDER_MISSING;
		}

		try {
			$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( (int) ( $event['subscription_id'] ?? 0 ) ) : false;

			if ( ! $subscription instanceof \WC_Order ) {
				return self::SUBSCRIPTION_MISSING;
			}

			if ( in_array( (string) $subscription->get_status(), self::INACTIVE_STATUSES, true ) ) {
				return self::SUBSCRIPTION_INACTIVE;
			}
		} catch ( \Throwable $e ) {
			$this->log_failure( $event_id, 'subscription', $e );

			return self::SUBSCRIPTION_MISSING;
		}

		return self::OK;
	}

	/**
	 * Log a WooCommerce exception.
	 *
	 * @param int        $event_id Event id.
	 * @param string     $what     order or subscription.
	 * @param \Throwable $e        Exception.
	 * @return void
	 */
	private function log_failure( int $event_id, string $what, \Throwable $e ): void {
		$this->logger->warning(
			'The ' . $what . ' could not be read while checking an event.',
			array(
				'event_id'  => $event_id,
				'exception' => get_class( $e ),
				'error'     => $e->getMessage(),
			)
		);
	}
}
