<?php
/**
 * StateCheck tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Recovery;

use Brain\Monkey\Functions;
use Mockery;
use SmartPaymentRecovery\Recovery\StateCheck;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Every outcome of the live order and subscription check.
 */
class StateCheckTest extends TestCase {

	/**
	 * Logger double.
	 *
	 * @var RecordingLogger
	 */
	private $logger;

	/**
	 * Subject.
	 *
	 * @var StateCheck
	 */
	private $check;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->logger = new RecordingLogger();
		$this->check  = new StateCheck( $this->logger );
	}

	/**
	 * Event row.
	 *
	 * @param string $status Status.
	 * @return array<string, mixed>
	 */
	private function event( string $status = 'pending' ): array {
		return array(
			'id'               => 5,
			'subscription_id'  => 11,
			'renewal_order_id' => 22,
			'status'           => $status,
		);
	}

	/**
	 * Order double.
	 *
	 * @param string $status Order status.
	 * @param bool   $paid   Whether paid.
	 * @return \Mockery\MockInterface
	 */
	private function order( string $status = 'failed', bool $paid = false ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'is_paid' )->andReturn( $paid );

		return $order;
	}

	/**
	 * Subscription double.
	 *
	 * @param string $status Subscription status.
	 * @return \Mockery\MockInterface
	 */
	private function subscription( string $status ) {
		$subscription = Mockery::mock( 'WC_Order' );
		$subscription->shouldReceive( 'get_status' )->andReturn( $status );

		return $subscription;
	}

	/**
	 * Stub the WooCommerce lookups.
	 *
	 * @param mixed $order        wc_get_order() result.
	 * @param mixed $subscription wcs_get_subscription() result.
	 * @return void
	 */
	private function world( $order, $subscription ): void {
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wcs_get_subscription' )->justReturn( $subscription );
	}

	/**
	 * Final events are closed and nothing is read.
	 */
	public function test_final_event_is_closed() {
		$this->world( $this->order(), $this->subscription( 'active' ) );

		$this->assertSame( 'event_closed', $this->check->evaluate( $this->event( 'recovered' ) ) );
	}

	/**
	 * Unpaid order and active subscription.
	 */
	public function test_ok() {
		$this->world( $this->order(), $this->subscription( 'active' ) );

		$this->assertSame( 'ok', $this->check->evaluate( $this->event() ) );
	}

	/**
	 * Pending-cancel still counts as active: the customer is paid up until the period ends.
	 */
	public function test_pending_cancel_is_still_active() {
		$this->world( $this->order(), $this->subscription( 'pending-cancel' ) );

		$this->assertSame( 'ok', $this->check->evaluate( $this->event() ) );
	}

	/**
	 * Paid order.
	 */
	public function test_already_paid() {
		$this->world( $this->order( 'processing', true ), $this->subscription( 'active' ) );

		$this->assertSame( 'already_paid', $this->check->evaluate( $this->event() ) );
	}

	/**
	 * Missing or trashed order.
	 */
	public function test_order_missing_or_trashed() {
		$this->world( false, $this->subscription( 'active' ) );
		$this->assertSame( 'order_missing', $this->check->evaluate( $this->event() ) );

		$this->world( $this->order( 'trash' ), $this->subscription( 'active' ) );
		$this->assertSame( 'order_missing', $this->check->evaluate( $this->event() ) );
	}

	/**
	 * Missing subscription.
	 */
	public function test_subscription_missing() {
		$this->world( $this->order(), false );

		$this->assertSame( 'subscription_missing', $this->check->evaluate( $this->event() ) );
	}

	/**
	 * Cancelled, expired and trashed subscriptions are inactive.
	 */
	public function test_inactive_subscription_statuses() {
		foreach ( array( 'cancelled', 'expired', 'trash', 'switched' ) as $status ) {
			$this->world( $this->order(), $this->subscription( $status ) );

			$this->assertSame( 'subscription_inactive', $this->check->evaluate( $this->event() ), $status );
		}
	}

	/**
	 * A WooCommerce exception is logged as a warning and never escapes.
	 */
	public function test_exceptions_are_caught_and_logged() {
		Functions\when( 'wc_get_order' )->alias(
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);
		Functions\when( 'wcs_get_subscription' )->justReturn( false );

		$this->assertSame( 'order_missing', $this->check->evaluate( $this->event() ) );
		$this->assertCount( 1, $this->logger->at( 'warning' ) );

		$this->world( $this->order(), null );
		Functions\when( 'wcs_get_subscription' )->alias(
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);

		$this->assertSame( 'subscription_missing', $this->check->evaluate( $this->event() ) );
		$this->assertCount( 2, $this->logger->at( 'warning' ) );
	}
}
