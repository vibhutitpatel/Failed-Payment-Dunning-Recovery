<?php
/**
 * The "send test email" admin action.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Email;

use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Database\EmailLogRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Recovery\FollowUpScheduler;
use SmartPaymentRecovery\Security\Guard;
use SmartPaymentRecovery\Security\RateLimiter;
use SmartPaymentRecovery\Security\Request;

/**
 * Sends one recovery email to the signed-in admin, built from the most recent real event.
 *
 * It bypasses the state check, the already-sent check and the enabled flag, because it exists to preview the
 * email. It never sends to a customer. Because the preview shows a real order's number and amount, it needs
 * manage_woocommerce as well as the settings capability. The email is marked as a test and its links go to the
 * My Account page, so no order key is sent. Each test is written to the email log with the code "test"; the log's
 * has_sent() ignores those rows, so a test never counts as the real send.
 */
final class TestEmailHandler implements Registrable {

	const ACTION = 'wcspr_test_email';

	/**
	 * WooCommerce capability that also gates the test email.
	 */
	const WC_CAP = 'manage_woocommerce';

	/**
	 * Notice codes this handler redirects with. The emails tab shows a message for each one.
	 */
	const NOTICES = array( 'test_sent', 'test_failed', 'test_rate_limited', 'test_no_event' );

	/**
	 * Event repository.
	 *
	 * @var EventRepository
	 */
	private $events;

	/**
	 * Email log.
	 *
	 * @var EmailLogRepository
	 */
	private $log;

	/**
	 * Capability guard.
	 *
	 * @var Guard
	 */
	private $guard;

	/**
	 * Rate limiter.
	 *
	 * @var RateLimiter
	 */
	private $limiter;

	/**
	 * Logger.
	 *
	 * @var LoggerInterface
	 */
	private $logger;

	/**
	 * Finds the email object for a template key.
	 *
	 * @var callable
	 */
	private $resolver;

	/**
	 * Ends the request after the redirect.
	 *
	 * @var callable
	 */
	private $terminate;

	/**
	 * Constructor.
	 *
	 * @param EventRepository    $events    Event repository.
	 * @param EmailLogRepository $log       Email log.
	 * @param Guard              $guard     Capability guard.
	 * @param RateLimiter        $limiter   Rate limiter.
	 * @param LoggerInterface    $logger    Logger.
	 * @param callable           $resolver  Receives a template key and returns a RecoveryEmail or null.
	 * @param callable|null      $terminate Ends the request. Defaults to exit; tests pass their own.
	 */
	public function __construct( EventRepository $events, EmailLogRepository $log, Guard $guard, RateLimiter $limiter, LoggerInterface $logger, callable $resolver, ?callable $terminate = null ) {
		$this->events    = $events;
		$this->log       = $log;
		$this->guard     = $guard;
		$this->limiter   = $limiter;
		$this->logger    = $logger;
		$this->resolver  = $resolver;
		$this->terminate = $terminate ?? static function (): void {
			exit;
		};
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Handle the admin-post request: nonce, then capability, then rate limit, then send.
	 *
	 * @return void
	 */
	public function handle(): void {
		check_admin_referer( self::ACTION );
		$this->guard->require_cap( Capabilities::SETTINGS );
		$this->guard->require_cap( self::WC_CAP );

		$template = Request::enum( $_POST, 'template', FollowUpScheduler::TEMPLATES, '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_admin_referer() above.
		$user     = wp_get_current_user();

		if ( '' === $template ) {
			$this->logger->warning( 'A test email request named an unknown template.', array( 'user_id' => (int) $user->ID ) );
			$this->finish( 'test_failed' );

			return;
		}

		if ( ! $this->limiter->allow( 'test_email', (int) $user->ID, 5, 600 ) ) {
			$this->finish( 'test_rate_limited' );

			return;
		}

		$this->finish( $this->send( $template, (string) $user->user_email ) );
	}

	/**
	 * Send the preview and log it.
	 *
	 * @param string $template Template key.
	 * @param string $to       Current user's address.
	 * @return string Notice code.
	 */
	private function send( string $template, string $to ): string {
		try {
			$event = $this->events->latest();

			if ( null === $event ) {
				return 'test_no_event';
			}

			$event_id     = (int) $event['id'];
			$order        = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $event['renewal_order_id'] ) : false;
			$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( (int) $event['subscription_id'] ) : false;
			$email        = call_user_func( $this->resolver, $template );

			if ( ! $order instanceof \WC_Order || ! $subscription instanceof \WC_Order || ! $email instanceof RecoveryEmail || ! is_email( $to ) ) {
				$this->logger->warning( 'A test email could not be built.', array( 'event_id' => $event_id ) );
				$this->log->record( $event_id, $template, EmailLogRepository::STATUS_FAILED, EmailLogRepository::CODE_TEST );

				return 'test_failed';
			}

			$sent = $email->trigger_test( $order, $subscription, $to );
			$this->log->record( $event_id, $template, $sent ? EmailLogRepository::STATUS_SENT : EmailLogRepository::STATUS_FAILED, EmailLogRepository::CODE_TEST );

			return $sent ? 'test_sent' : 'test_failed';
		} catch ( \Throwable $e ) {
			$this->logger->error(
				'A test email failed with an exception.',
				array(
					'exception' => get_class( $e ),
					'error'     => $e->getMessage(),
				)
			);

			return 'test_failed';
		}
	}

	/**
	 * Redirect back to the emails tab with a notice code, then end the request.
	 *
	 * @param string $notice One of NOTICES.
	 * @return void
	 */
	private function finish( string $notice ): void {
		wp_safe_redirect( add_query_arg( array( 'wcspr_notice' => $notice ), admin_url( 'admin.php?page=wcspr&tab=emails' ) ) );
		call_user_func( $this->terminate );
	}
}
