<?php
/**
 * EmailDispatcher tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Email;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;
use SmartPaymentRecovery\Database\EmailLogRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Email\EmailDispatcher;
use SmartPaymentRecovery\Email\RecoveryEmail;
use SmartPaymentRecovery\Recovery\StateCheck;
use SmartPaymentRecovery\Tests\Unit\Support\InMemoryRecoveryDb;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

require_once dirname( __DIR__ ) . '/Support/wc-email-double.php';

/**
 * Dispatch order, pre-send state checks and logging.
 */
class EmailDispatcherTest extends TestCase {

	/**
	 * In-memory store.
	 *
	 * @var InMemoryRecoveryDb
	 */
	private $mem;

	/**
	 * Logger.
	 *
	 * @var RecordingLogger
	 */
	private $logger;

	/**
	 * Email double.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $email;

	/**
	 * Subject.
	 *
	 * @var EmailDispatcher
	 */
	private $dispatcher;

	/**
	 * Templates the resolver was asked for.
	 *
	 * @var string[]
	 */
	private $resolved = array();

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->mem    = new InMemoryRecoveryDb();
		$this->logger = new RecordingLogger();
		$this->email  = Mockery::mock( RecoveryEmail::class );
		$this->email->shouldReceive( 'is_enabled' )->andReturn( true )->byDefault();
		$this->email->shouldReceive( 'trigger' )->andReturn( true )->byDefault();

		$this->mem->events[5] = array(
			'id'               => 5,
			'subscription_id'  => 11,
			'renewal_order_id' => 22,
			'status'           => 'pending',
		);

		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return is_string( $email ) && false !== strpos( $email, '@' ) ? $email : false;
			}
		);

		$this->world( $this->order(), $this->subscription() );

		$this->dispatcher = new EmailDispatcher(
			new EventRepository( $this->mem->db(), $this->logger ),
			new EmailLogRepository( $this->mem->db(), $this->logger ),
			new StateCheck( $this->logger ),
			$this->logger,
			function ( string $template ) {
				$this->resolved[] = $template;

				return $this->email;
			}
		);
	}

	/**
	 * Order double.
	 *
	 * @param bool   $paid  Whether paid.
	 * @param string $email Billing email.
	 * @return \Mockery\MockInterface
	 */
	private function order( bool $paid = false, string $email = 'buyer@example.com' ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'failed' );
		$order->shouldReceive( 'is_paid' )->andReturn( $paid );
		$order->shouldReceive( 'get_billing_email' )->andReturn( $email );

		return $order;
	}

	/**
	 * Subscription double.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function subscription() {
		$subscription = Mockery::mock( 'WC_Order' );
		$subscription->shouldReceive( 'get_status' )->andReturn( 'active' );

		return $subscription;
	}

	/**
	 * Stub the WooCommerce lookups.
	 *
	 * @param mixed $order        Order.
	 * @param mixed $subscription Subscription.
	 * @return void
	 */
	private function world( $order, $subscription ): void {
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wcs_get_subscription' )->justReturn( $subscription );
	}

	/**
	 * Log rows as template/status/code triples.
	 *
	 * @return array<int, array<int, string>>
	 */
	private function log_rows(): array {
		return array_map(
			static function ( $row ) {
				return array( $row['template'], $row['status'], $row['error_code'] );
			},
			array_values( $this->mem->emails )
		);
	}

	/**
	 * Registers the job hook with both arguments.
	 */
	public function test_registers_job_hook_with_two_args() {
		Actions\expectAdded( 'wcspr_send_recovery_email' )->once()->with( array( $this->dispatcher, 'handle' ), 10, 2 );

		$this->dispatcher->register();

		$this->addToAssertionCount( 1 ); // The expectAdded() expectation above is verified in tear_down().
	}

	/**
	 * Normal send: trigger gets the live order and subscription and the result is logged.
	 */
	public function test_dispatch_sends_and_logs_sent() {
		$this->email->shouldReceive( 'trigger' )->once()->with( Mockery::type( 'WC_Order' ), Mockery::type( 'WC_Order' ) )->andReturn( true );

		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame( array( array( 'failed', 'sent', '' ) ), $this->log_rows() );
		$this->assertSame( array( 'failed' ), $this->resolved );
	}

	/**
	 * Review Focus 2: the customer paid between scheduling and sending.
	 */
	public function test_dispatch_skips_when_already_paid_and_logs() {
		$this->world( $this->order( true ), $this->subscription() );
		$this->email->shouldReceive( 'trigger' )->never();

		$this->dispatcher->handle( 5, 'reminder' );

		$this->assertSame( array( array( 'reminder', 'skipped', 'already_paid' ) ), $this->log_rows() );
		$this->assertSame( 'pending', $this->mem->events[5]['status'], 'only the WCS hook may recover an event' );
	}

	/**
	 * Review Focus 3: the order was deleted.
	 */
	public function test_dispatch_skips_when_order_missing() {
		$this->world( false, $this->subscription() );
		$this->email->shouldReceive( 'trigger' )->never();

		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame( array( array( 'failed', 'skipped', 'order_missing' ) ), $this->log_rows() );
		$this->assertCount( 1, $this->logger->at( 'warning' ) );
		$this->assertSame( 'pending', $this->mem->events[5]['status'] );
	}

	/**
	 * Subscription gone.
	 */
	public function test_dispatch_skips_when_subscription_missing() {
		$this->world( $this->order(), false );
		$this->email->shouldReceive( 'trigger' )->never();

		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame( array( array( 'failed', 'skipped', 'subscription_missing' ) ), $this->log_rows() );
	}

	/**
	 * Final events and unknown events are closed.
	 */
	public function test_dispatch_skips_closed_event() {
		$this->mem->events[5]['status'] = 'recovered';
		$this->email->shouldReceive( 'trigger' )->never();

		$this->dispatcher->handle( 5, 'failed' );
		$this->dispatcher->handle( 99, 'failed' );

		$this->assertSame(
			array(
				array( 'failed', 'skipped', 'event_closed' ),
				array( 'failed', 'skipped', 'event_closed' ),
			),
			$this->log_rows()
		);
	}

	/**
	 * A template outside the allow-list is rejected before anything is read or stored.
	 */
	public function test_dispatch_rejects_unknown_template() {
		$this->email->shouldReceive( 'trigger' )->never();

		$this->dispatcher->handle( 5, 'promo' );

		$this->assertSame( array(), $this->mem->emails );
		$this->assertSame( array(), $this->resolved );
		$this->assertCount( 1, $this->logger->at( 'warning' ) );
	}

	/**
	 * A false return from send() is a failure.
	 */
	public function test_send_false_logged_failed() {
		$this->email->shouldReceive( 'trigger' )->andReturn( false );

		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame( array( array( 'failed', 'failed', 'send_false' ) ), $this->log_rows() );
	}

	/**
	 * An exception is logged at error level and never escapes.
	 */
	public function test_exception_logged_not_thrown() {
		$this->email->shouldReceive( 'trigger' )->andThrow( new \RuntimeException( 'mail broke' ) );

		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame( array( array( 'failed', 'failed', 'exception' ) ), $this->log_rows() );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * Ruling P20: a replay of the same template does not send again.
	 */
	public function test_second_dispatch_same_template_not_resent() {
		$this->email->shouldReceive( 'trigger' )->once()->andReturn( true );

		$this->dispatcher->handle( 5, 'failed' );
		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame(
			array(
				array( 'failed', 'sent', '' ),
				array( 'failed', 'skipped', 'already_sent' ),
			),
			$this->log_rows()
		);
	}

	/**
	 * Different templates for one event are independent.
	 */
	public function test_different_templates_both_sent() {
		$this->email->shouldReceive( 'trigger' )->twice()->andReturn( true );

		$this->dispatcher->handle( 5, 'failed' );
		$this->dispatcher->handle( 5, 'reminder' );

		$this->assertSame(
			array(
				array( 'failed', 'sent', '' ),
				array( 'reminder', 'sent', '' ),
			),
			$this->log_rows()
		);
	}

	/**
	 * A failed first send can be retried: only a sent row blocks a resend.
	 */
	public function test_failed_send_does_not_block_a_later_send() {
		$this->email->shouldReceive( 'trigger' )->andReturn( false, true );

		$this->dispatcher->handle( 5, 'failed' );
		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame( 'sent', $this->mem->emails[2]['status'] );
	}

	/**
	 * A test send never blocks the real one.
	 */
	public function test_test_send_row_does_not_block_real_send() {
		$this->mem->emails[1] = array(
			'id'         => 1,
			'event_id'   => 5,
			'template'   => 'failed',
			'status'     => 'sent',
			'error_code' => 'test',
		);
		$this->email->shouldReceive( 'trigger' )->once()->andReturn( true );

		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame( 'sent', $this->mem->emails[2]['status'] );
		$this->assertSame( '', $this->mem->emails[2]['error_code'] );
	}

	/**
	 * Disabled in WooCommerce settings.
	 */
	public function test_dispatch_skips_disabled_email() {
		$this->email->shouldReceive( 'is_enabled' )->andReturn( false );
		$this->email->shouldReceive( 'trigger' )->never();

		$this->dispatcher->handle( 5, 'final' );

		$this->assertSame( array( array( 'final', 'skipped', 'disabled' ) ), $this->log_rows() );
	}

	/**
	 * Empty and invalid billing addresses send nothing.
	 *
	 * @dataProvider bad_recipients
	 *
	 * @param string $address Billing email.
	 */
	public function test_dispatch_skips_without_valid_recipient( string $address ) {
		$this->world( $this->order( false, $address ), $this->subscription() );
		$this->email->shouldReceive( 'trigger' )->never();

		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame( array( array( 'failed', 'skipped', 'no_recipient' ) ), $this->log_rows() );
	}

	/**
	 * Bad addresses.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function bad_recipients(): array {
		return array(
			'empty'   => array( '' ),
			'invalid' => array( 'not-an-address' ),
		);
	}

	/**
	 * Nothing is read from WooCommerce for the template until every cheap check has passed.
	 */
	public function test_email_object_is_resolved_only_after_state_and_idempotency_checks() {
		$this->world( $this->order( true ), $this->subscription() );

		$this->dispatcher->handle( 5, 'failed' );

		$this->assertSame( array(), $this->resolved );
	}

	/**
	 * A missing email class is logged as an error, not sent.
	 */
	public function test_unavailable_email_class_is_failed_and_logged() {
		$dispatcher = new EmailDispatcher(
			new EventRepository( $this->mem->db(), $this->logger ),
			new EmailLogRepository( $this->mem->db(), $this->logger ),
			new StateCheck( $this->logger ),
			$this->logger,
			static function () {
				return null;
			}
		);

		$dispatcher->handle( 5, 'failed' );

		$this->assertSame( array( array( 'failed', 'failed', 'email_unavailable' ) ), $this->log_rows() );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * When the idempotency read fails the dispatcher fails closed.
	 */
	public function test_log_read_failure_does_not_send() {
		$this->mem->before = function ( $sql ) {
			if ( false !== strpos( $sql, 'COUNT(*)' ) ) {
				$this->mem->db()->last_error = 'gone';
			}
		};
		$this->email->shouldReceive( 'trigger' )->never();

		$this->dispatcher->handle( 5, 'failed' );

		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}
}
