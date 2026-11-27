<?php
/**
 * Payment failed (customer) email.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Email;

/**
 * Payment failed (customer) email, sent as the failed step.
 */
final class PaymentFailedEmail extends RecoveryEmail {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id          = 'wcspr_payment_failed';
		$this->title       = __( 'Payment failed (customer)', 'smart-payment-recovery' );
		$this->description = __( 'Sent to the customer when a subscription renewal payment fails.', 'smart-payment-recovery' );

		parent::__construct();
	}

	/**
	 * Template key.
	 *
	 * @return string
	 */
	public function template_key(): string {
		return 'failed';
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'There was a problem with your payment for order {order_number}', 'smart-payment-recovery' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'There was a problem with your payment', 'smart-payment-recovery' );
	}
}
