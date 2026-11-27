<?php
/**
 * FallbackLogger tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Logging;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Logging\FallbackLogger;
use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers the WooCommerce logger path, the error_log path and control-character stripping.
 */
class FallbackLoggerTest extends TestCase {

	/**
	 * Previous error_log ini value.
	 *
	 * @var string|false
	 */
	private $old_error_log;

	/**
	 * Temp log file.
	 *
	 * @var string
	 */
	private $log_file;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				return json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);
		$this->old_error_log = ini_get( 'error_log' );
		$this->log_file      = tempnam( sys_get_temp_dir(), 'wcspr' );
		ini_set( 'error_log', $this->log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky
	}

	/**
	 * Tear down.
	 */
	protected function tear_down() {
		ini_set( 'error_log', (string) $this->old_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		if ( is_file( $this->log_file ) ) {
			unlink( $this->log_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		parent::tear_down();
	}

	/**
	 * Implements the interface.
	 */
	public function test_implements_interface() {
		$this->assertInstanceOf( LoggerInterface::class, new FallbackLogger() );
	}

	/**
	 * Uses the WooCommerce logger when it is available.
	 */
	public function test_writes_through_wc_logger_when_available() {
		$wc = \Mockery::mock();
		$wc->shouldReceive( 'log' )
			->once()
			->with(
				'warning',
				\Mockery::on(
					static function ( $message ) {
						return 0 === strpos( $message, 'Something odd' ) && false !== strpos( $message, '"event_id":7' );
					}
				),
				array( 'source' => 'smart-payment-recovery' )
			);

		$logger = new FallbackLogger(
			static function () use ( $wc ) {
				return $wc;
			}
		);
		$logger->warning( 'Something odd', array( 'event_id' => 7 ) );

		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	/**
	 * Falls back to error_log without the WooCommerce logger.
	 */
	public function test_falls_back_to_error_log() {
		$logger = new FallbackLogger(
			static function () {
				return null;
			}
		);
		$logger->error( 'Table missing', array( 'tables' => array( 'a' ) ) );

		$written = (string) file_get_contents( $this->log_file );
		$this->assertStringContainsString( '[smart-payment-recovery] error: Table missing', $written );
		$this->assertStringContainsString( '"tables":["a"]', $written );
	}

	/**
	 * CR, LF and other control characters never reach the log line.
	 */
	public function test_strips_control_characters_from_message() {
		$logger = new FallbackLogger(
			static function () {
				return null;
			}
		);
		$logger->info( "line one\r\nline two\x00\x07end" );

		$written = (string) file_get_contents( $this->log_file );
		$this->assertStringContainsString( 'line one  line two  end', $written );
		$this->assertSame( 1, substr_count( $written, "\n" ), 'Exactly one line is written.' );
		$this->assertSame( 0, substr_count( rtrim( $written, "\r\n" ), "\r" ), 'No CR inside the entry.' );
	}

	/**
	 * Unknown levels are normalised for the WooCommerce logger.
	 */
	public function test_unknown_level_becomes_info() {
		$wc = \Mockery::mock();
		$wc->shouldReceive( 'log' )->once()->with( 'info', \Mockery::any(), \Mockery::any() );

		$logger = new FallbackLogger(
			static function () use ( $wc ) {
				return $wc;
			}
		);
		$logger->log( 'bogus', 'x' );
		$this->assertTrue( true );
	}
}
