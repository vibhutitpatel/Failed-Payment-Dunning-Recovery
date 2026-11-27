<?php
/**
 * Base class for the recovery emails.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Email;

/**
 * A customer email about an unpaid renewal order.
 *
 * Verified sources (WooCommerce trunk, raw.githubusercontent.com/woocommerce/woocommerce/trunk/plugins/woocommerce/):
 * - includes/emails/class-wc-email.php: the constructor merges $this->placeholders with {site_title} and the other
 *   defaults, defaults $template_base to WC()->plugin_path() . '/templates/' when it is null, and calls
 *   init_form_fields() (public, no parameters), which builds the enabled, subject, heading, additional_content and
 *   email_type fields from get_default_subject(), get_default_heading() and get_default_additional_content().
 *   send( $to, $subject, $message, $headers, $attachments ) returns bool. get_recipient() keeps only is_email() values.
 * - includes/wc-core-functions.php: wc_get_template_html( $template_name, $args, $template_path, $default_path )
 *   buffers wc_get_template(), which looks in the theme (woocommerce/<template>) first and then in $default_path.
 *   Passing template_base as $default_path therefore makes the templates overridable by themes.
 * - vendor/php-stubs/woocommerce-stubs: WC_Order::get_checkout_payment_url(), get_order_number(), get_currency(),
 *   get_total(), get_billing_email(), is_paid(); WC_Email::setup_locale(), restore_locale(), get_heading(),
 *   get_additional_content(), get_headers(), get_attachments(), get_content().
 * - WC_Subscription::get_change_payment_method_url(): subscriptions-core, listed in the plan's verified WCS APIs.
 */
abstract class RecoveryEmail extends \WC_Email {

	/**
	 * The subscription the email is about.
	 *
	 * @var \WC_Order|null
	 */
	public $subscription = null;

	/**
	 * Whether this send is an admin test: the subject is marked and no order-specific link is used.
	 *
	 * @var bool
	 */
	private $test_mode = false;

	/**
	 * Constructor. Subclasses set id, title and description first.
	 */
	public function __construct() {
		$this->customer_email = true;
		$this->template_html  = 'emails/wcspr-recovery.php';
		$this->template_plain = 'emails/plain/wcspr-recovery.php';
		$this->template_base  = WCSPR_PATH . 'templates/';
		$this->placeholders   = array(
			'{order_number}'        => '',
			'{subscription_number}' => '',
		);

		parent::__construct();
	}

	/**
	 * Template key this email belongs to: failed, reminder or final.
	 *
	 * @return string
	 */
	abstract public function template_key(): string;

	/**
	 * Send the email for an order.
	 *
	 * Callers decide whether to send (state checks, enabled flag, idempotency). This method only builds and sends.
	 *
	 * @param \WC_Order $order        The unpaid renewal order.
	 * @param \WC_Order $subscription The subscription it belongs to.
	 * @return bool True when WooCommerce reports the mail as sent; false when there is no valid recipient or send() fails.
	 */
	public function trigger( $order, $subscription ): bool {
		return $this->deliver( $order, $subscription, '' );
	}

	/**
	 * Send a test version to one address (the admin who asked for it).
	 *
	 * The subject starts with "[Test]", the body says it is a test, and both links point to the My Account page, so
	 * no order key leaves the site. The order number and amount are still those of the order passed in.
	 *
	 * @param \WC_Order $order        An existing order, used for its number and amount.
	 * @param \WC_Order $subscription Its subscription.
	 * @param string    $recipient    The address to send to.
	 * @return bool
	 */
	public function trigger_test( $order, $subscription, string $recipient ): bool {
		$this->test_mode = true;

		try {
			return $this->deliver( $order, $subscription, $recipient );
		} finally {
			$this->test_mode = false;
		}
	}

	/**
	 * Subject, marked in test mode.
	 *
	 * @return string
	 */
	public function get_subject() {
		$subject = (string) parent::get_subject();

		return $this->test_mode ? __( '[Test]', 'smart-payment-recovery' ) . ' ' . $subject : $subject;
	}

	/**
	 * Build and send.
	 *
	 * @param \WC_Order $order        Order.
	 * @param \WC_Order $subscription Subscription.
	 * @param string    $recipient    Recipient that replaces the billing address, or an empty string.
	 * @return bool
	 */
	private function deliver( $order, $subscription, string $recipient ): bool {
		$this->setup_locale();

		try {
			$this->object                                = $order;
			$this->subscription                          = $subscription;
			$this->recipient                             = '' !== $recipient ? $recipient : (string) $order->get_billing_email();
			$this->placeholders['{order_number}']        = (string) $order->get_order_number();
			$this->placeholders['{subscription_number}'] = (string) $subscription->get_order_number();

			$to = $this->get_recipient();

			if ( '' === $to ) {
				return false;
			}

			return (bool) $this->send( $to, $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		} finally {
			$this->restore_locale();
		}
	}

	/**
	 * HTML body.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain text body.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}

	/**
	 * Variables for the templates.
	 *
	 * @param bool $plain_text Whether the plain template is rendered.
	 * @return array<string, mixed>
	 */
	private function template_args( bool $plain_text ): array {
		$order        = $this->object;
		$subscription = $this->subscription;

		$pay_url    = '';
		$update_url = '';
		$amount     = '';

		if ( $order instanceof \WC_Order ) {
			$amount = wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) );
		}

		if ( $this->test_mode ) {
			// No order key may leave the site in a test: both links go to the My Account page.
			$pay_url    = (string) wc_get_page_permalink( 'myaccount' );
			$update_url = $pay_url;
		} else {
			if ( $order instanceof \WC_Order ) {
				$pay_url = (string) $order->get_checkout_payment_url();
			}

			if ( $subscription instanceof \WC_Order && is_callable( array( $subscription, 'get_change_payment_method_url' ) ) ) {
				$update_url = (string) call_user_func( array( $subscription, 'get_change_payment_method_url' ) );
			}
		}

		return array(
			'email_heading'      => $this->get_heading(),
			'order'              => $order,
			'subscription'       => $subscription,
			'pay_url'            => $pay_url,
			'update_payment_url' => $update_url,
			'amount_html'        => $amount,
			'additional_content' => $this->get_additional_content(),
			'template_key'       => $this->template_key(),
			'is_test'            => $this->test_mode,
			'sent_to_admin'      => false,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}
}
