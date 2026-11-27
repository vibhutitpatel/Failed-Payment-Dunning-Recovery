<?php
/**
 * Recovery email class, template and registrar tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Email;

use Brain\Monkey\Functions;
use Mockery;
use SmartPaymentRecovery\Email\EmailRegistrar;
use SmartPaymentRecovery\Email\FinalNoticeEmail;
use SmartPaymentRecovery\Email\PaymentFailedEmail;
use SmartPaymentRecovery\Email\PaymentReminderEmail;
use SmartPaymentRecovery\Tests\Unit\TestCase;

require_once dirname( __DIR__ ) . '/Support/wc-email-double.php';

/**
 * The three WC_Email subclasses, their templates and the registrar.
 */
class RecoveryEmailTest extends TestCase {

	/**
	 * Arguments the template helper received.
	 *
	 * @var array<int, mixed>
	 */
	private $template_call = array();

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();

		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return is_string( $email ) && false !== strpos( $email, '@' ) ? $email : false;
			}
		);
		Functions\when( 'wc_price' )->alias(
			static function ( $amount, $args = array() ) {
				return '<span class="amount">' . $amount . ' ' . $args['currency'] . '</span>';
			}
		);
		Functions\when( 'wc_get_template_html' )->alias(
			function () {
				$this->template_call = func_get_args();

				return '<p>BODY</p>';
			}
		);
	}

	/**
	 * Order double.
	 *
	 * @param string $email    Billing email.
	 * @param bool   $with_url Whether the payment URL is expected to be read.
	 * @return \Mockery\MockInterface
	 */
	private function order( string $email = 'buyer@example.com', bool $with_url = true ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_billing_email' )->andReturn( $email );
		$order->shouldReceive( 'get_order_number' )->andReturn( '1042' );
		$order->shouldReceive( 'get_total' )->andReturn( '19.99' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'EUR' );
		if ( $with_url ) {
			$order->shouldReceive( 'get_checkout_payment_url' )->andReturn( 'https://shop.test/pay/1042?key=wc_order_x' );
		} else {
			$order->shouldReceive( 'get_checkout_payment_url' )->never();
		}

		return $order;
	}

	/**
	 * Subscription double.
	 *
	 * @param bool $with_url Whether the change-payment URL is expected to be read.
	 * @return \Mockery\MockInterface
	 */
	private function subscription( bool $with_url = true ) {
		$subscription = Mockery::mock( 'WC_Order' );
		$subscription->shouldReceive( 'get_order_number' )->andReturn( '900' );
		if ( $with_url ) {
			$subscription->shouldReceive( 'get_change_payment_method_url' )->andReturn( 'https://shop.test/my-account/change/900' );
		} else {
			$subscription->shouldReceive( 'get_change_payment_method_url' )->never();
		}

		return $subscription;
	}

	/**
	 * Ids, flags and template locations.
	 */
	public function test_email_definitions() {
		$expected = array(
			array( PaymentFailedEmail::class, 'wcspr_payment_failed' ),
			array( PaymentReminderEmail::class, 'wcspr_payment_reminder' ),
			array( FinalNoticeEmail::class, 'wcspr_final_notice' ),
		);

		foreach ( $expected as $row ) {
			$email = new $row[0]();

			$this->assertSame( $row[1], $email->id );
			$this->assertSame( 'emails/wcspr-recovery.php', $email->template_html );
			$this->assertSame( 'emails/plain/wcspr-recovery.php', $email->template_plain );
			$this->assertSame( WCSPR_PATH . 'templates/', $email->template_base );
			$reader = function () {
				return $this->customer_email;
			};

			$this->assertTrue( $reader->call( $email ) );
		}
	}

	/**
	 * Default subjects are the specified copy with the order number filled in.
	 */
	public function test_default_subjects() {
		$order        = $this->order();
		$subscription = $this->subscription();
		$cases        = array(
			array( new PaymentFailedEmail(), 'There was a problem with your payment for order 1042' ),
			array( new PaymentReminderEmail(), 'Reminder: payment needed for order 1042' ),
			array( new FinalNoticeEmail(), 'Final reminder: payment needed for order 1042' ),
		);

		foreach ( $cases as $case ) {
			$case[0]->trigger( $order, $subscription );

			$this->assertSame( $case[1], $case[0]->sent[0][1] );
		}
	}

	/**
	 * The trigger method sends to the billing address through send() and returns its result.
	 */
	public function test_trigger_sends_to_billing_email_and_returns_result() {
		$email = new PaymentFailedEmail();

		$this->assertTrue( $email->trigger( $this->order(), $this->subscription() ) );
		$this->assertSame( 'buyer@example.com', $email->sent[0][0] );
		$this->assertSame( '<p>BODY</p>', $email->sent[0][2] );

		$email->send_result = false;

		$this->assertFalse( $email->trigger( $this->order(), $this->subscription() ) );
	}

	/**
	 * An invalid address is never sent to.
	 */
	public function test_trigger_does_not_send_without_valid_recipient() {
		$email = new PaymentFailedEmail();

		$this->assertFalse( $email->trigger( $this->order( 'nope' ), $this->subscription() ) );
		$this->assertSame( array(), $email->sent );
	}

	/**
	 * The test-email path overrides the recipient.
	 */
	public function test_trigger_test_recipient_override() {
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://shop.test/my-account/' );
		$email = new PaymentFailedEmail();

		$email->trigger_test( $this->order( 'customer@example.com', false ), $this->subscription( false ), 'admin@example.com' );

		$this->assertSame( 'admin@example.com', $email->sent[0][0] );
	}

	/**
	 * Ruling P24: a test email carries no order-key link, so no payment key leaves the site.
	 */
	public function test_test_email_has_no_order_key_link() {
		Functions\when( 'wc_get_page_permalink' )->alias(
			static function ( $page ) {
				return 'myaccount' === $page ? 'https://shop.test/my-account/' : '';
			}
		);
		$email = new PaymentFailedEmail();

		$this->assertTrue( $email->trigger_test( $this->order( 'customer@example.com', false ), $this->subscription( false ), 'admin@example.com' ) );

		$args = $this->template_call[1];

		$this->assertSame( 'https://shop.test/my-account/', $args['pay_url'] );
		$this->assertSame( 'https://shop.test/my-account/', $args['update_payment_url'] );
		$this->assertTrue( $args['is_test'] );
		$this->assertStringNotContainsString( 'key=', $args['pay_url'] . $args['update_payment_url'] );
	}

	/**
	 * Ruling P24: the subject of a test email starts with [Test], and a real send does not.
	 */
	public function test_test_email_subject_prefixed() {
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://shop.test/my-account/' );
		$email = new PaymentFailedEmail();

		$email->trigger_test( $this->order( 'customer@example.com', false ), $this->subscription( false ), 'admin@example.com' );
		$email->trigger( $this->order(), $this->subscription() );

		$this->assertSame( '[Test] There was a problem with your payment for order 1042', $email->sent[0][1] );
		$this->assertSame( 'There was a problem with your payment for order 1042', $email->sent[1][1] );
		$this->assertFalse( $this->template_call[1]['is_test'], 'test mode must not leak into the next send' );
	}

	/**
	 * Test mode never reaches the order's own payment URL.
	 */
	public function test_test_mode_resets_after_an_exception() {
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://shop.test/my-account/' );
		$email = new PaymentFailedEmail();
		$bad   = Mockery::mock( 'WC_Order' );
		$bad->shouldReceive( 'get_order_number' )->andThrow( new \RuntimeException( 'x' ) );

		try {
			$email->trigger_test( $bad, $this->subscription( false ), 'admin@example.com' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'x', $e->getMessage() );
		}

		$email->trigger( $this->order(), $this->subscription() );

		$this->assertSame( 'There was a problem with your payment for order 1042', $email->sent[0][1] );
	}

	/**
	 * The template receives the documented variables, and WooCommerce is told where to find the template.
	 */
	public function test_template_variables_and_base() {
		$email = new PaymentReminderEmail();
		$email->trigger( $this->order(), $this->subscription() );

		$this->assertSame( 'emails/wcspr-recovery.php', $this->template_call[0] );
		$this->assertSame( '', $this->template_call[2] );
		$this->assertSame( WCSPR_PATH . 'templates/', $this->template_call[3] );

		$args = $this->template_call[1];

		foreach ( array( 'email_heading', 'order', 'subscription', 'pay_url', 'update_payment_url', 'amount_html', 'additional_content', 'sent_to_admin', 'plain_text', 'email' ) as $key ) {
			$this->assertArrayHasKey( $key, $args );
		}

		$this->assertSame( 'https://shop.test/pay/1042?key=wc_order_x', $args['pay_url'] );
		$this->assertSame( 'https://shop.test/my-account/change/900', $args['update_payment_url'] );
		$this->assertSame( '<span class="amount">19.99 EUR</span>', $args['amount_html'] );
		$this->assertFalse( $args['sent_to_admin'] );
		$this->assertFalse( $args['plain_text'] );
		$this->assertSame( 'reminder', $args['template_key'] );
	}

	/**
	 * The registrar adds exactly the three classes, keyed by class name, and keeps the others.
	 */
	public function test_registrar_adds_three_classes() {
		$registrar = new EmailRegistrar();
		$result    = $registrar->add_classes( array( 'WC_Email_New_Order' => 'existing' ) );

		$this->assertSame( 'existing', $result['WC_Email_New_Order'] );
		$this->assertInstanceOf( PaymentFailedEmail::class, $result[ PaymentFailedEmail::class ] );
		$this->assertInstanceOf( PaymentReminderEmail::class, $result[ PaymentReminderEmail::class ] );
		$this->assertInstanceOf( FinalNoticeEmail::class, $result[ FinalNoticeEmail::class ] );
		$this->assertCount( 4, $result );
	}

	/**
	 * The registrar hooks the WooCommerce filter.
	 */
	public function test_registrar_hooks_email_classes_filter() {
		$registrar = new EmailRegistrar();
		\Brain\Monkey\Filters\expectAdded( 'woocommerce_email_classes' )->once()->with( array( $registrar, 'add_classes' ) );

		$registrar->register();

		$this->addToAssertionCount( 1 ); // The expectAdded() expectation above is verified in tear_down().
	}

	/**
	 * Install the escape spies. Every wrapper records its input and returns it unchanged.
	 *
	 * @return \ArrayObject
	 */
	private function spy_escapes(): \ArrayObject {
		$calls = new \ArrayObject(
			array(
				'esc_html' => array(),
				'esc_url'  => array(),
				'esc_attr' => array(),
				'kses'     => array(),
			)
		);

		foreach ( array( 'esc_html', 'esc_url', 'esc_attr' ) as $fn ) {
			Functions\when( $fn )->alias(
				static function ( $value ) use ( $calls, $fn ) {
					$calls[ $fn ] = array_merge( $calls[ $fn ], array( (string) $value ) );

					return $value;
				}
			);
		}

		Functions\when( 'esc_url_raw' )->alias(
			static function ( $value ) use ( $calls ) {
				$calls['esc_url'] = array_merge( $calls['esc_url'], array( (string) $value ) );

				return $value;
			}
		);
		Functions\when( 'wp_kses_post' )->alias(
			static function ( $value ) use ( $calls ) {
				$calls['kses'] = array_merge( $calls['kses'], array( (string) $value ) );

				return $value;
			}
		);
		Functions\when( 'wp_strip_all_tags' )->alias(
			static function ( $value ) {
				return strip_tags( (string) $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Unit test without WordPress.
			}
		);
		Functions\when( 'wptexturize' )->returnArg();
		Functions\when( 'get_bloginfo' )->justReturn( 'UTF-8' );
		Functions\when( 'wpautop' )->returnArg();
		Functions\when( 'do_action' )->justReturn( null );

		return $calls;
	}

	/**
	 * Render a template with hostile values.
	 *
	 * @param string $file Template path under templates/.
	 * @param string $key     Template key.
	 * @param string $amount  Amount HTML.
	 * @param bool   $test    Whether to render in test mode.
	 * @param string $heading Email heading.
	 * @return string
	 */
	private function render( string $file, string $key, string $amount = '<span>19.99 EUR</span>', bool $test = false, string $heading = '<b>Heading</b>' ): string {
		$email_heading      = $heading;
		$is_test            = $test;
		$order              = $this->order();
		$subscription       = $this->subscription();
		$pay_url            = 'https://shop.test/pay/1042?key=a&b=<x>';
		$update_payment_url = 'https://shop.test/update?k=<y>';
		$amount_html        = $amount;
		$additional_content = '<i>Extra</i>';
		$template_key       = $key;
		$sent_to_admin      = false;
		$plain_text         = false;
		$email              = new PaymentFailedEmail();

		ob_start();
		include WCSPR_PATH . 'templates/' . $file;

		return (string) ob_get_clean();
	}

	/**
	 * Every dynamic value is escaped with the matching function, in both templates and for every wording.
	 */
	public function test_templates_escape_all_dynamic_values() {
		foreach ( array( 'failed', 'reminder', 'final' ) as $key ) {
			$calls = $this->spy_escapes();
			$html  = $this->render( 'emails/wcspr-recovery.php', $key );

			$this->assertContains( '1042', $calls['esc_html'], $key . ' order number' );
			$this->assertContains( 'https://shop.test/pay/1042?key=a&b=<x>', $calls['esc_url'], $key . ' pay url' );
			$this->assertContains( 'https://shop.test/update?k=<y>', $calls['esc_url'], $key . ' update url' );
			$this->assertContains( '<span>19.99 EUR</span>', $calls['kses'], $key . ' amount' );
			$this->assertStringNotContainsString( '<script', $html );

			$plain_calls = $this->spy_escapes();
			$this->render( 'emails/plain/wcspr-recovery.php', $key );

			$this->assertSame( array(), $plain_calls['esc_html'], 'the plain template does not HTML-escape' );
			$this->assertContains( 'https://shop.test/pay/1042?key=a&b=<x>', $plain_calls['esc_url'], $key . ' plain pay url' );
		}
	}

	/**
	 * The copy never claims a consequence the plugin cannot know about.
	 */
	public function test_copy_does_not_claim_suspension_or_cancellation() {
		foreach ( array( 'failed', 'reminder', 'final' ) as $key ) {
			$this->spy_escapes();

			foreach ( array( 'emails/wcspr-recovery.php', 'emails/plain/wcspr-recovery.php' ) as $file ) {
				$text = strtolower( $this->render( $file, $key ) );

				$this->assertStringNotContainsString( 'suspend', $text );
				$this->assertStringNotContainsString( 'cancelled', $text );
				$this->assertStringNotContainsString( 'canceled', $text );
				$this->assertStringContainsString( 'pay now', $text );
				$this->assertStringContainsString( 'update payment method', $text );
			}
		}
	}

	/**
	 * The HTML template uses the WooCommerce header and footer actions.
	 */
	public function test_html_template_uses_woocommerce_header_and_footer() {
		$this->spy_escapes();
		$seen = array();
		Functions\when( 'do_action' )->alias(
			static function ( $hook ) use ( &$seen ) {
				$seen[] = $hook;
			}
		);

		$this->render( 'emails/wcspr-recovery.php', 'failed' );

		$this->assertSame( array( 'woocommerce_email_header', 'woocommerce_email_footer' ), $seen );
	}

	/**
	 * Ruling I3: wc_price() entities are decoded in the plain text email.
	 */
	public function test_plain_amount_entities_are_decoded() {
		$this->spy_escapes();

		$out = $this->render( 'emails/plain/wcspr-recovery.php', 'failed', '<span class="amount"><bdi><span>&#36;</span>10.00</bdi></span>' );

		$this->assertStringContainsString( 'Amount due: $10.00', $out );
		$this->assertStringNotContainsString( '&#36;', $out );

		$out = $this->render( 'emails/plain/wcspr-recovery.php', 'failed', '<span>&euro;5.50 &amp; tax</span>' );

		$this->assertStringContainsString( 'Amount due: €5.50 & tax', $out );
	}

	/**
	 * The plain template strips tags and control characters but keeps new lines.
	 */
	public function test_plain_template_strips_tags_and_control_characters() {
		$this->spy_escapes();

		$out = $this->render( 'emails/plain/wcspr-recovery.php', 'failed', '<span>1.00</span>', false, "<b>Head\x07ing</b>" );

		$this->assertStringContainsString( '= Heading =', $out );
		$this->assertStringNotContainsString( "\x07", $out );
		$this->assertStringContainsString( "\n", $out );
	}

	/**
	 * The test notice line is shown only in test mode, in both templates.
	 */
	public function test_test_notice_line_only_in_test_mode() {
		$this->spy_escapes();

		foreach ( array( 'emails/wcspr-recovery.php', 'emails/plain/wcspr-recovery.php' ) as $file ) {
			$this->assertStringContainsString( 'This is a test email. Links point to the My Account page.', $this->render( $file, 'failed', '<span>1</span>', true ), $file );
			$this->assertStringNotContainsString( 'This is a test email', $this->render( $file, 'failed' ), $file );
		}
	}
}
