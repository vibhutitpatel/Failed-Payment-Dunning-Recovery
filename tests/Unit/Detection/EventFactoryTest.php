<?php
/**
 * EventFactory tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Detection;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use SmartPaymentRecovery\Detection\EventFactory;
use SmartPaymentRecovery\Security\Redactor;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers row building, currency validation and the failure reason filter.
 */
class EventFactoryTest extends TestCase {

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wc_format_decimal' )->alias(
			static function ( $value, $decimals ) {
				return number_format( (float) $value, (int) $decimals, '.', '' );
			}
		);
	}

	/**
	 * Build the subscription and order doubles.
	 *
	 * @param string $currency Order currency.
	 * @return array{0: \Mockery\MockInterface, 1: \Mockery\MockInterface}
	 */
	private function doubles( string $currency = 'USD' ): array {
		$subscription = Mockery::mock( 'WC_Order' );
		$subscription->shouldReceive( 'get_id' )->andReturn( 11 );
		$subscription->shouldReceive( 'get_customer_id' )->andReturn( 7 );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 22 );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'Stripe' );
		$order->shouldReceive( 'get_total' )->andReturn( '19.9' );
		$order->shouldReceive( 'get_currency' )->andReturn( $currency );

		return array( $subscription, $order );
	}

	/**
	 * Row mapping.
	 */
	public function test_builds_row_from_renewal() {
		list( $subscription, $order ) = $this->doubles();

		$row = ( new EventFactory( new Redactor() ) )->from_renewal( $subscription, $order );

		$this->assertSame( 11, $row['subscription_id'] );
		$this->assertSame( 22, $row['renewal_order_id'] );
		$this->assertSame( 7, $row['customer_id'] );
		$this->assertSame( 'stripe', $row['gateway_id'] );
		$this->assertSame( '19.9000', $row['amount'] );
		$this->assertSame( 'USD', $row['currency'] );
		$this->assertSame( '', $row['failure_code'] );
		$this->assertSame( '', $row['failure_message'] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( $row['detected_at'], $row['updated_at'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['detected_at'] );
	}

	/**
	 * A currency that is not three capital letters is dropped.
	 */
	public function test_factory_rejects_bad_currency() {
		foreach ( array( 'usd', 'US', 'USDX', '<b>', '' ) as $bad ) {
			list( $subscription, $order ) = $this->doubles( $bad );

			$row = ( new EventFactory( new Redactor() ) )->from_renewal( $subscription, $order );

			$this->assertSame( '', $row['currency'], 'Currency ' . $bad );
		}
	}

	/**
	 * Filter output is sanitized, capped and redacted.
	 */
	public function test_failure_reason_filter_is_sanitized_and_redacted() {
		Filters\expectApplied( 'wcspr_failure_reason' )->once()->andReturn(
			array(
				'code'    => 'Card_Declined!' . str_repeat( 'x', 100 ),
				'message' => 'Declined using key sk_live_abcdef1234567890 ' . str_repeat( 'y', 400 ),
			)
		);
		list( $subscription, $order ) = $this->doubles();

		$row = ( new EventFactory( new Redactor() ) )->from_renewal( $subscription, $order );

		$this->assertSame( 64, strlen( $row['failure_code'] ) );
		$this->assertStringStartsWith( 'card_declined', $row['failure_code'] );
		$this->assertStringNotContainsString( 'sk_live_abcdef1234567890', $row['failure_message'] );
	}

	/**
	 * A secret that starts before character 255 and ends after it is still redacted.
	 */
	public function test_secret_straddling_255_is_redacted() {
		Filters\expectApplied( 'wcspr_failure_reason' )->once()->andReturn(
			array(
				'code'    => 'x',
				'message' => str_repeat( 'a', 250 ) . 'sk_live_abcdefghij0123456789 tail',
			)
		);
		list( $subscription, $order ) = $this->doubles();

		$row = ( new EventFactory( new Redactor() ) )->from_renewal( $subscription, $order );

		$this->assertStringNotContainsString( 'sk_live_', $row['failure_message'] );
		$this->assertStringNotContainsString( 'sk_', $row['failure_message'], 'No fragment of the secret may survive.' );
		$this->assertStringNotContainsString( 'abcdefghij', $row['failure_message'] );
	}

	/**
	 * The stored message never exceeds 255 characters.
	 */
	public function test_message_capped_at_255() {
		Filters\expectApplied( 'wcspr_failure_reason' )->once()->andReturn(
			array(
				'code'    => 'x',
				'message' => str_repeat( 'y', 400 ),
			)
		);
		list( $subscription, $order ) = $this->doubles();

		$row = ( new EventFactory( new Redactor() ) )->from_renewal( $subscription, $order );

		$this->assertSame( 255, mb_strlen( $row['failure_message'], 'UTF-8' ) );
	}

	/**
	 * A filter that returns a non-array is ignored.
	 */
	public function test_non_array_filter_result_is_ignored() {
		Filters\expectApplied( 'wcspr_failure_reason' )->once()->andReturn( 'nope' );
		list( $subscription, $order ) = $this->doubles();

		$row = ( new EventFactory( new Redactor() ) )->from_renewal( $subscription, $order );

		$this->assertSame( '', $row['failure_code'] );
		$this->assertSame( '', $row['failure_message'] );
	}
}
