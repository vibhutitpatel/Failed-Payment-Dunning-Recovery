<?php
/**
 * Boot failure guard.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

use SmartPaymentRecovery\Logging\LoggerInterface;

/**
 * Runs the boot callback, and on any Throwable logs it, shows an admin notice and carries on.
 */
final class BootGuard {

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
	 * Run the boot callback without letting a failure take the site down.
	 *
	 * @param callable $boot Boot callback.
	 * @return bool True when boot completed, false when it failed.
	 */
	public function run( callable $boot ): bool {
		try {
			$boot();
		} catch ( \Throwable $e ) {
			$this->logger->log(
				'critical',
				'Plugin boot failed.',
				array(
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
					'location'  => $e->getFile() . ':' . $e->getLine(),
				)
			);

			add_action( 'admin_notices', array( $this, 'render_notice' ) );

			return false;
		}

		return true;
	}

	/**
	 * Print the failure notice for users who can manage plugins.
	 *
	 * @return void
	 */
	public function render_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Smart Payment Recovery could not start. Details were written to the WooCommerce logs.', 'smart-payment-recovery' )
		);
	}
}
