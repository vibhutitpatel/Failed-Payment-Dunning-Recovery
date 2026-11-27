<?php
/**
 * BootGuard tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Core;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\BootGuard;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers catch, log at critical, notice and no rethrow.
 */
class BootGuardTest extends TestCase {

	/**
	 * Successful boot passes through untouched.
	 */
	public function test_successful_boot_returns_true_and_adds_no_notice() {
		$logger = new RecordingLogger();
		Actions\expectAdded( 'admin_notices' )->never();

		$this->assertTrue( ( new BootGuard( $logger ) )->run( static function () {} ) );
		$this->assertSame( array(), $logger->entries );
	}

	/**
	 * A throwing boot is logged at critical, a notice is registered and nothing is rethrown.
	 */
	public function test_failure_is_logged_at_critical_and_not_rethrown() {
		$logger = new RecordingLogger();
		$guard  = new BootGuard( $logger );
		Actions\expectAdded( 'admin_notices' )->once()->with( array( $guard, 'render_notice' ) );

		$result = $guard->run(
			static function () {
				throw new \RuntimeException( 'kaboom' );
			}
		);

		$this->assertFalse( $result );
		$entries = $logger->at( 'critical' );
		$this->assertCount( 1, $entries );
		$this->assertSame( \RuntimeException::class, $entries[0]['context']['exception'] );
		$this->assertSame( 'kaboom', $entries[0]['context']['message'] );
		$this->assertMatchesRegularExpression( '/BootGuardTest\.php:\d+$/', $entries[0]['context']['location'] );
		$this->assertArrayNotHasKey( 'trace', $entries[0]['context'] );
	}

	/**
	 * Errors (not just Exceptions) are caught too.
	 */
	public function test_catches_errors() {
		$logger = new RecordingLogger();
		Actions\expectAdded( 'admin_notices' )->once();

		$this->assertFalse(
			( new BootGuard( $logger ) )->run(
				static function () {
					throw new \TypeError( 'bad type' );
				}
			)
		);
		$this->assertCount( 1, $logger->at( 'critical' ) );
	}

	/**
	 * The notice goes through escaping and only shows to users who can activate plugins.
	 */
	public function test_notice_renders_escaped_for_admins_only() {
		Functions\when( 'esc_html__' )->alias(
			static function ( $text ) {
				return 'ESC[' . $text . ']';
			}
		);
		$guard = new BootGuard( new RecordingLogger() );

		Functions\expect( 'current_user_can' )->twice()->with( 'activate_plugins' )->andReturn( false, true );

		ob_start();
		$guard->render_notice();
		$this->assertSame( '', ob_get_clean() );

		ob_start();
		$guard->render_notice();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'notice notice-error', $html );
		$this->assertStringContainsString( 'ESC[Smart Payment Recovery could not start. Details were written to the WooCommerce logs.]', $html );
	}
}
