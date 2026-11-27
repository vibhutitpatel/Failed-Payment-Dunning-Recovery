<?php
/**
 * Builds recovery event rows from renewal orders.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Detection;

use SmartPaymentRecovery\Recovery\EventStatus;
use SmartPaymentRecovery\Security\Redactor;

/**
 * Turns a failed renewal order into a row for EventRepository::insert_or_get().
 *
 * Free does no gateway-specific failure parsing. Pro gateway adapters supply the failure code and message
 * through the wcspr_failure_reason filter.
 */
final class EventFactory {

	/**
	 * Redactor for the failure message.
	 *
	 * @var Redactor
	 */
	private $redactor;

	/**
	 * Constructor.
	 *
	 * @param Redactor $redactor Redactor.
	 */
	public function __construct( Redactor $redactor ) {
		$this->redactor = $redactor;
	}

	/**
	 * Build an event row from a subscription and its failed renewal order.
	 *
	 * Methods used: subscription get_id() and get_customer_id() (WC_Order; WC_Subscription extends it); order get_id(),
	 * get_payment_method(), get_total() and get_currency().
	 *
	 * @param \WC_Order $subscription The subscription (a WC_Subscription, which extends WC_Order).
	 * @param \WC_Order $order        The renewal order.
	 * @return array<string, mixed>
	 */
	public function from_renewal( $subscription, $order ): array {
		$currency = (string) $order->get_currency();

		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$currency = '';
		}

		$default = array(
			'code'    => '',
			'message' => '',
		);

		/**
		 * Filters the failure reason for a failed renewal.
		 *
		 * Free passes an empty reason. Gateway adapters (Pro) can fill in the code and message.
		 * Both values are sanitized, truncated and redacted after this filter runs.
		 *
		 * @since 0.1.0
		 *
		 * @param array{code: string, message: string} $reason       Reason, empty by default.
		 * @param \WC_Order                            $order        Renewal order.
		 * @param \WC_Order                            $subscription Subscription.
		 */
		$reason  = apply_filters( 'wcspr_failure_reason', $default, $order, $subscription );
		$code    = $this->reason_field( $reason, 'code' );
		$message = $this->reason_field( $reason, 'message' );
		$now     = gmdate( 'Y-m-d H:i:s' );

		return array(
			'subscription_id'  => (int) $subscription->get_id(),
			'renewal_order_id' => (int) $order->get_id(),
			'customer_id'      => (int) $subscription->get_customer_id(),
			'gateway_id'       => sanitize_key( (string) $order->get_payment_method() ),
			'amount'           => (string) wc_format_decimal( $order->get_total(), 4 ),
			'currency'         => $currency,
			'failure_code'     => substr( sanitize_key( $code ), 0, 64 ),
			'failure_message'  => mb_substr( $this->redactor->redact_text( sanitize_text_field( $message ) ), 0, 255, 'UTF-8' ),
			'status'           => EventStatus::PENDING,
			'detected_at'      => $now,
			'updated_at'       => $now,
		);
	}

	/**
	 * One scalar field of the filtered reason, as a string. A filter may return anything.
	 *
	 * @param mixed  $reason Filter result.
	 * @param string $key    Field name.
	 * @return string
	 */
	private function reason_field( $reason, string $key ): string {
		if ( ! is_array( $reason ) || ! isset( $reason[ $key ] ) || ! is_scalar( $reason[ $key ] ) ) {
			return '';
		}

		return (string) $reason[ $key ];
	}
}
