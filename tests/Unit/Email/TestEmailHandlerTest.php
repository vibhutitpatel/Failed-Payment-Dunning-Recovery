<?php
/**
 * Test email handler tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Email;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;
use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Database\EmailLogRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Email\RecoveryEmail;
use SmartPaymentRecovery\Email\TestEmailHandler;
use SmartPaymentRecovery\Security\Guard;
use SmartPaymentRecovery\Security\RateLimiter;
use SmartPaymentRecovery\Tests\Unit\Support\InMemoryRecoveryDb;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

require_once dirname( __DIR__ ) . '/Support/wc-email-double.php';

/**
 * The admin-post test email action.
 */
class TestEmailHandlerTest extends TestCase {

	/**
	 * Store.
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
	 * @var TestEmailHandler
	 */
	private $handler;

	/**
	 * Redirect targets.
	 *
	 * @var string[]
	 */
	private $redirects = array();

	/**
	 * Transient store for the rate limiter.
	 *
	 * @var array<string, mixed>
	 */
	private $transients = array();

	/**
	 * Whether the current user has the capability.
	 *
	 * @var bool
	 */
	private $can = true;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->mem    = new InMemoryRecoveryDb();
		$this->logger = new RecordingLogger();
		$this->email  = Mockery::mock( RecoveryEmail::class );

		$user             = new \stdClass();
		$user->ID         = 7;
		$user->user_email = 'admin@example.com';

		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return is_string( $email ) && false !== strpos( $email, '@' ) ? $email : false;
			}
		);
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->alias(
			function () {
				return $this->can;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_get_current_user' )->justReturn( $user );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
			}
		);
		Functions\when( 'admin_url' )->alias(
			static function ( $path ) {
				return 'https://shop.test/wp-admin/' . $path;
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '&' . http_build_query( $args );
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			function ( $url ) {
				$this->redirects[] = $url;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $key ) {
				return $this->transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;

				return true;
			}
		);

		$order = Mockery::mock( 'WC_Order' );
		$sub   = Mockery::mock( 'WC_Order' );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wcs_get_subscription' )->justReturn( $sub );

		$this->mem->events[5] = array(
			'id'               => 5,
			'subscription_id'  => 11,
			'renewal_order_id' => 22,
			'status'           => 'recovered',
		);

		$this->handler = new TestEmailHandler(
			new EventRepository( $this->mem->db(), $this->logger ),
			new EmailLogRepository( $this->mem->db(), $this->logger ),
			new Guard( $this->logger ),
			new RateLimiter(),
			$this->logger,
			function () {
				return $this->email;
			},
			static function () {
				throw new \RuntimeException( 'exit' );
			}
		);
	}

	/**
	 * Run the handler, swallowing the scripted exit.
	 *
	 * @param string $template Posted template.
	 * @return void
	 */
	private function run_handler( string $template = 'failed' ): void {
		$_POST = array( 'template' => $template );

		try {
			$this->handler->handle();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'exit', $e->getMessage() );
		}
	}

	/**
	 * Notice code of the last redirect.
	 *
	 * @return string
	 */
	private function notice(): string {
		parse_str( (string) wp_parse_url( (string) end( $this->redirects ), PHP_URL_QUERY ), $query );

		return (string) ( $query['wcspr_notice'] ?? '' );
	}

	/**
	 * Registers on admin-post.
	 */
	public function test_registers_admin_post_action() {
		Actions\expectAdded( 'admin_post_wcspr_test_email' )->once()->with( array( $this->handler, 'handle' ) );

		$this->handler->register();

		$this->addToAssertionCount( 1 ); // The expectAdded() expectation above is verified in tear_down().
	}

	/**
	 * Nonce, capability and rate limit are all enforced.
	 */
	public function test_test_email_requires_nonce_cap_and_rate_limit() {
		// Nonce: a failed check stops the request (wp_die in WordPress), so nothing else runs.
		Functions\when( 'check_admin_referer' )->alias(
			static function () {
				throw new \LogicException( 'nonce' );
			}
		);
		$this->email->shouldReceive( 'trigger_test' )->never();

		try {
			$_POST = array( 'template' => 'failed' );
			$this->handler->handle();
			$this->fail( 'A failed nonce must stop the request.' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'nonce', $e->getMessage() );
		}

		// Capability.
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \LogicException( 'forbidden' );
			}
		);
		$this->can = false;

		try {
			$this->run_handler();
			$this->fail( 'A user without the capability must be stopped.' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'forbidden', $e->getMessage() );
		}

		$this->assertSame( array(), $this->mem->emails );

		// Rate limit: five allowed, the sixth is refused.
		$this->can = true;
		$this->email->shouldReceive( 'trigger_test' )->times( 5 )->andReturn( true );

		for ( $i = 0; $i < 6; $i++ ) {
			$this->run_handler();
		}

		$this->assertSame( 'test_rate_limited', $this->notice() );
		$this->assertCount( 5, $this->mem->emails );
	}

	/**
	 * Without a real event nothing is sent and no fake order is made.
	 */
	public function test_test_email_without_events_sends_nothing() {
		$this->mem->events = array();
		$this->email->shouldReceive( 'trigger_test' )->never();

		$this->run_handler();

		$this->assertSame( 'test_no_event', $this->notice() );
		$this->assertSame( array(), $this->mem->emails );
	}

	/**
	 * The recipient is always the current user, and the send is logged with code test.
	 */
	public function test_test_email_goes_to_current_user_only_and_is_logged_as_test() {
		$this->email->shouldReceive( 'trigger_test' )->once()->with( Mockery::type( 'WC_Order' ), Mockery::type( 'WC_Order' ), 'admin@example.com' )->andReturn( true );

		$this->run_handler( 'reminder' );

		$this->assertSame( 'test_sent', $this->notice() );
		$this->assertSame( 'reminder', $this->mem->emails[1]['template'] );
		$this->assertSame( 'sent', $this->mem->emails[1]['status'] );
		$this->assertSame( 'test', $this->mem->emails[1]['error_code'] );
		$this->assertStringContainsString( 'admin.php?page=wcspr&tab=emails', $this->redirects[0] );
	}

	/**
	 * A send that returns false is a failed test.
	 */
	public function test_test_email_failure_notice() {
		$this->email->shouldReceive( 'trigger_test' )->andReturn( false );

		$this->run_handler();

		$this->assertSame( 'test_failed', $this->notice() );
		$this->assertSame( 'failed', $this->mem->emails[1]['status'] );
		$this->assertSame( 'test', $this->mem->emails[1]['error_code'] );
	}

	/**
	 * An exception is logged and reported, never thrown.
	 */
	public function test_test_email_exception_is_logged() {
		$this->email->shouldReceive( 'trigger_test' )->andThrow( new \RuntimeException( 'smtp down' ) );

		$this->run_handler();

		$this->assertSame( 'test_failed', $this->notice() );
		$this->assertCount( 1, $this->logger->at( 'error' ) );
	}

	/**
	 * An unknown posted template falls back to the first one.
	 */
	public function test_unknown_template_is_rejected() {
		$this->email->shouldReceive( 'trigger_test' )->never();

		$this->run_handler( 'evil' );

		$this->assertSame( 'test_failed', $this->notice() );
		$this->assertSame( array(), $this->mem->emails );
		$this->assertCount( 1, $this->logger->at( 'warning' ) );
	}

	/**
	 * Ruling P24: the test email needs manage_woocommerce as well as the settings capability, and a denial is logged.
	 */
	public function test_test_email_requires_manage_woocommerce() {
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \LogicException( 'forbidden' );
			}
		);
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return Capabilities::SETTINGS === $cap;
			}
		);
		$this->email->shouldReceive( 'trigger_test' )->never();

		try {
			$this->run_handler();
			$this->fail( 'A user without manage_woocommerce must be stopped.' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'forbidden', $e->getMessage() );
		}

		$this->assertSame( array(), $this->mem->emails );
		$this->assertSame( 'manage_woocommerce', $this->logger->at( 'warning' )[0]['context']['cap'] );
	}

	/**
	 * The capability is the settings capability.
	 */
	public function test_requires_settings_capability() {
		$asked = array();
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) use ( &$asked ) {
				$asked[] = $cap;

				return true;
			}
		);
		$this->email->shouldReceive( 'trigger_test' )->andReturn( true );

		$this->run_handler();

		$this->assertContains( Capabilities::SETTINGS, $asked );
		$this->assertContains( 'manage_woocommerce', $asked );
	}
}
