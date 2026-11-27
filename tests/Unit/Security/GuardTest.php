<?php
/**
 * Guard tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Security;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Security\Guard;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Tests for the class.
 *
 * @covers \SmartPaymentRecovery\Security\Guard
 */
final class GuardTest extends TestCase {

	/**
	 * Allowed user passes silently.
	 */
	public function test_allowed_user_passes_silently() {
		Functions\when( 'current_user_can' )->justReturn( true );
		$logger = new RecordingLogger();
		( new Guard( $logger ) )->require_cap( Capabilities::VIEW );
		$this->assertSame( array(), $logger->entries );
	}

	/**
	 * Denied logs without sensitive data and dies.
	 */
	public function test_denied_logs_without_sensitive_data_and_dies() {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		Functions\when( 'wp_die' )->alias(
			static function ( $message, $title, $args ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double.
				throw new \RuntimeException( 'wp_die:' . $message . ':' . $title . ':' . $args['response'] );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);
		$_GET['secret'] = 'should-not-be-logged';

		$logger = new RecordingLogger();
		try {
			( new Guard( $logger ) )->require_cap( Capabilities::MANAGE );
			$this->fail( 'wp_die was not called' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die:Sorry, you are not allowed to do that.::403', $e->getMessage() );
		} finally {
			unset( $_GET['secret'] );
		}

		$this->assertCount( 1, $logger->entries );
		$this->assertSame( 'warning', $logger->entries[0]['level'] );
		$this->assertSame( 'authorization denied', $logger->entries[0]['message'] );
		$this->assertSame(
			array(
				'cap'     => Capabilities::MANAGE,
				'user_id' => 9,
			),
			$logger->entries[0]['context']
		);
	}
}
