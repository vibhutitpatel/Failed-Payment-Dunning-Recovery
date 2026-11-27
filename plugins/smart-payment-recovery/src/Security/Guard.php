<?php
/**
 * Capability guard.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Security;

use SmartPaymentRecovery\Logging\LoggerInterface;

/**
 * Server-side capability enforcement. Nonces are CSRF protection only, never authorization.
 */
final class Guard {

	/**
	 * Logger.
	 *
	 * @var LoggerInterface
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct( LoggerInterface $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Require a capability or stop with 403.
	 *
	 * @param string $cap Capability.
	 * @return void
	 */
	public function require_cap( string $cap ): void {
		if ( current_user_can( $cap ) ) {
			return;
		}

		$this->logger->warning(
			'authorization denied',
			array(
				'cap'     => $cap,
				'user_id' => get_current_user_id(),
			)
		);

		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'smart-payment-recovery' ), '', array( 'response' => 403 ) );
	}
}
