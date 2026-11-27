<?php
/**
 * Payment reminder (customer) email.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Email;

/**
 * Payment reminder (customer) email, sent as the reminder step.
 */
final class PaymentReminderEmail extends RecoveryEmail {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id          = 'wcspr_payment_reminder';
		$this->title       = __( 'Payment reminder (customer)', 'smart-payment-recovery' );
		$this->description = __( 'Sent to the customer as a reminder while a renewal payment is still unpaid.', 'smart-payment-recovery' );

		parent::__construct();
	}

	/**
	 * Template key.
	 *
	 * @return string
	 */
	public function template_key(): string {
		return 'reminder';
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Reminder: payment needed for order {order_number}', 'smart-payment-recovery' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Payment reminder', 'smart-payment-recovery' );
	}
}
