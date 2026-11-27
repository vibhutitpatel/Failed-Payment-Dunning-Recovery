<?php
/**
 * Requirements admin notices.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Admin;

use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Core\Requirements;
use SmartPaymentRecovery\Database\Migrator;

/**
 * Shows requirement failures to administrators.
 */
final class RequirementsNotice implements Registrable {

	/**
	 * Requirements gate.
	 *
	 * @var Requirements
	 */
	private $requirements;

	/**
	 * Constructor.
	 *
	 * @param Requirements $requirements Requirements gate.
	 */
	public function __construct( Requirements $requirements ) {
		$this->requirements = $requirements;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Output the notices.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		foreach ( $this->requirements->hard_failures() as $message ) {
			$this->print_notice( 'error', $message );
		}

		if ( false !== get_option( Migrator::ACTIVATION_FAILED, false ) ) {
			$this->print_notice( 'error', __( 'Smart Payment Recovery could not finish updating its database tables. Details were written to the logs.', 'smart-payment-recovery' ) );
		}

		foreach ( $this->requirements->soft_failures() as $message ) {
			$this->print_notice( 'warning', $message );
		}
	}

	/**
	 * Print one notice.
	 *
	 * @param string $type    Notice type: error or warning.
	 * @param string $message Plain-text message.
	 * @return void
	 */
	private function print_notice( string $type, string $message ): void {
		printf(
			'<div class="notice notice-%1$s"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}
}
