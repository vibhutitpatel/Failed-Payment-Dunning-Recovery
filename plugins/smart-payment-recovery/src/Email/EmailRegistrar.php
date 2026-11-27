<?php
/**
 * Registers the recovery emails with WooCommerce.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Email;

use SmartPaymentRecovery\Core\Registrable;

/**
 * Adds the three email classes on the woocommerce_email_classes filter.
 *
 * Verified: woocommerce_email_classes receives an array of WC_Email instances keyed by class name
 * (WC_Emails::init() in includes/class-wc-emails.php; WC_Emails::get_emails() in vendor/php-stubs/woocommerce-stubs).
 */
final class EmailRegistrar implements Registrable {

	/**
	 * WooCommerce email id for each template key.
	 */
	const IDS = array(
		'failed'   => 'wcspr_payment_failed',
		'reminder' => 'wcspr_payment_reminder',
		'final'    => 'wcspr_final_notice',
	);

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_email_classes', array( $this, 'add_classes' ) );
	}

	/**
	 * Add the recovery emails.
	 *
	 * @param mixed $emails Email instances keyed by class name.
	 * @return mixed The same value with the three emails added; a non-array is returned untouched.
	 */
	public function add_classes( $emails ) {
		if ( ! is_array( $emails ) ) {
			return $emails;
		}

		$emails[ PaymentFailedEmail::class ]   = new PaymentFailedEmail();
		$emails[ PaymentReminderEmail::class ] = new PaymentReminderEmail();
		$emails[ FinalNoticeEmail::class ]     = new FinalNoticeEmail();

		return $emails;
	}

	/**
	 * The registered email object for a template key.
	 *
	 * @param string $template failed, reminder or final.
	 * @return RecoveryEmail|null Null when WooCommerce is not loaded or the email is not registered.
	 */
	public static function find( string $template ): ?RecoveryEmail {
		if ( ! isset( self::IDS[ $template ] ) || ! function_exists( 'WC' ) ) {
			return null;
		}

		foreach ( WC()->mailer()->get_emails() as $email ) {
			if ( $email instanceof RecoveryEmail && self::IDS[ $template ] === $email->id ) {
				return $email;
			}
		}

		return null;
	}
}
