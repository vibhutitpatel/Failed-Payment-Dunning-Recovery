<?php
/**
 * Final payment reminder (customer) email.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Email;

/**
 * Final payment reminder (customer) email, sent as the final step.
 */
final class FinalNoticeEmail extends RecoveryEmail {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id          = 'wcspr_final_notice';
		$this->title       = __( 'Final payment reminder (customer)', 'smart-payment-recovery' );
		$this->description = __( 'Sent to the customer as the last reminder while a renewal payment is still unpaid.', 'smart-payment-recovery' );

		parent::__construct();
	}

	/**
	 * Template key.
	 *
	 * @return string
	 */
	public function template_key(): string {
		return 'final';
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Final reminder: payment needed for order {order_number}', 'smart-payment-recovery' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Final payment reminder', 'smart-payment-recovery' );
	}
}
