<?php
/**
 * FallbackLogger tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Logging;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\BootGuard;
use SmartPaymentRecovery\Logging\FallbackLogger;
use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Security\Redactor;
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

	/**
	 * A logger that writes to error_log only.
	 *
	 * @return FallbackLogger
	 */
	private function error_log_logger(): FallbackLogger {
		return new FallbackLogger(
			static function () {
				return null;
			},
			new Redactor()
		);
	}

	/**
	 * A test secret, assembled so the literal never appears in the source.
	 *
	 * @return string
	 */
	private function live_secret(): string {
		return implode( '', array( 'sk_', 'live_', 'abcDEF123456' ) );
	}

	/**
	 * Rule 5: a BootGuard exception carrying a PAN and a live key is redacted before it reaches error_log.
	 */
	public function test_boot_guard_exception_with_pan_and_secret_is_redacted() {
		Functions\when( 'add_action' )->justReturn( true );
		$secret = $this->live_secret();

		( new BootGuard( $this->error_log_logger() ) )->run(
			static function () use ( $secret ) {
				throw new \RuntimeException( 'Gateway said card 4111 1111 1111 1111 rejected for key ' . $secret ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test exception, never output.
			}
		);

		$written = (string) file_get_contents( $this->log_file );
		$this->assertStringContainsString( 'Plugin boot failed.', $written );
		$this->assertStringNotContainsString( '4111 1111 1111 1111', $written );
		$this->assertStringNotContainsString( $secret, $written );
		$this->assertStringContainsString( '[REDACTED_CARD]', $written );
		$this->assertStringContainsString( '[REDACTED_SECRET]', $written );
	}

	/**
	 * The WooCommerce logger path receives the redacted line too, including secrets in the message itself.
	 */
	public function test_wc_logger_path_receives_redacted_line() {
		$secret = $this->live_secret();
		$seen   = new \ArrayObject();
		$wc     = \Mockery::mock();
		$wc->shouldReceive( 'log' )->once()->andReturnUsing(
			static function ( $level, $line ) use ( $seen ) {
				$seen['line'] = $line;
			}
		);

		$logger = new FallbackLogger(
			static function () use ( $wc ) {
				return $wc;
			}
		);
		$logger->error( 'Card 4111111111111111 failed', array( 'error' => 'Duplicate entry ' . $secret ) );

		$this->assertStringNotContainsString( '4111111111111111', $seen['line'] );
		$this->assertStringNotContainsString( $secret, $seen['line'] );
		$this->assertStringContainsString( 'Card [REDACTED_CARD] failed', $seen['line'] );
	}

	/**
	 * Text the central Logger already redacted passes through a second redaction unchanged.
	 */
	public function test_double_redaction_is_idempotent() {
		$redactor = new Redactor();
		$samples  = array(
			'card 4111 1111 1111 1111 and 4242-4242-4242-4242 and order 12345',
			'Bearer abc.def-123 then ' . $this->live_secret() . ' then whsec_xyz',
			'mixed 4111111111111111 5 4012888888881881 tail 99',
			'nothing sensitive here',
		);

		foreach ( $samples as $sample ) {
			$once = $redactor->redact_text( $sample );
			$this->assertSame( $once, $redactor->redact_text( $once ), $sample );

			file_put_contents( $this->log_file, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$this->error_log_logger()->info( $once );
			$this->assertStringContainsString( 'info: ' . $once, (string) file_get_contents( $this->log_file ), $sample );
		}
	}

	/**
	 * Control-character cleaning never depends on PCRE, so a failing regex engine cannot empty the line.
	 *
	 * Runs in its own process so no JIT-compiled copy of a pattern is cached when the PCRE limit is lowered.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_clean_does_not_drop_text_when_pcre_fails() {
		$method = new \ReflectionMethod( FallbackLogger::class, 'clean' );
		$method->setAccessible( true );

		$jit   = ini_get( 'pcre.jit' );
		$limit = ini_get( 'pcre.backtrack_limit' );
		ini_set( 'pcre.jit', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'pcre.backtrack_limit', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		try {
			$clean = $method->invoke( new FallbackLogger(), "abc\x01def\r\nghi\x7F" );
		} finally {
			ini_set( 'pcre.jit', (string) $jit ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			ini_set( 'pcre.backtrack_limit', (string) $limit ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		$this->assertSame( 'abc def  ghi ', $clean );
	}

	/**
	 * When redaction itself fails, the line is replaced by a fixed marker: never written raw, never silently empty.
	 *
	 * Runs in its own process so no JIT-compiled copy of a pattern is cached when the PCRE limit is lowered.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_failed_redaction_writes_marker_not_raw_text() {
		$jit   = ini_get( 'pcre.jit' );
		$limit = ini_get( 'pcre.backtrack_limit' );
		ini_set( 'pcre.jit', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'pcre.backtrack_limit', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		try {
			$this->error_log_logger()->error( 'card 4111 1111 1111 1111' );
		} finally {
			ini_set( 'pcre.jit', (string) $jit ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			ini_set( 'pcre.backtrack_limit', (string) $limit ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		$written = (string) file_get_contents( $this->log_file );
		$this->assertStringNotContainsString( '4111', $written );
		$this->assertStringContainsString( 'error: [log line withheld: redaction failed]', $written );
	}
}
