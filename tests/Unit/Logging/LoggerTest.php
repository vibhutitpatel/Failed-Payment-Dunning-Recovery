<?php
/**
 * Logger tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Logging;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Database\LogRepository;
use SmartPaymentRecovery\Logging\LogLevel;
use SmartPaymentRecovery\Logging\Logger;
use SmartPaymentRecovery\Security\Redactor;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers level filtering, redaction, columns, truncation and the failure fallback.
 */
class LoggerTest extends TestCase {

	/**
	 * Repository mock.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $repo;

	/**
	 * Fallback sink.
	 *
	 * @var RecordingLogger
	 */
	private $fallback;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				return json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test stand-in for wp_json_encode.
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		$this->repo     = \Mockery::mock( LogRepository::class );
		$this->fallback = new RecordingLogger();
	}

	/**
	 * Build a logger.
	 *
	 * @param string $min Minimum level.
	 * @return Logger
	 */
	private function logger( string $min = 'debug' ): Logger {
		return new Logger( $this->repo, new Redactor(), $min, $this->fallback );
	}

	/**
	 * Entries below the minimum level are dropped.
	 */
	public function test_below_min_level_not_written() {
		$this->repo->shouldReceive( 'insert' )->never();
		$logger = $this->logger( 'warning' );
		$logger->debug( 'a' );
		$logger->info( 'b' );
		$this->assertSame( array(), $this->fallback->entries );
	}

	/**
	 * Entries at the minimum level are written.
	 */
	public function test_at_min_level_is_written() {
		$this->repo->shouldReceive( 'insert' )->once()->with( 'warning', 'general', 'hello', '', null )->andReturn( true );
		$this->logger( 'warning' )->warning( 'hello' );
		$this->assertSame( array(), $this->fallback->entries );
	}

	/**
	 * Cards and secrets never reach the repository.
	 */
	public function test_message_and_context_are_redacted() {
		$captured = array();
		$this->repo->shouldReceive( 'insert' )->once()->andReturnUsing(
			static function ( ...$args ) use ( &$captured ) {
				$captured = $args;
				return true;
			}
		);
		$this->logger()->error(
			'card 4242 4242 4242 4242 failed',
			array(
				'api_key' => 'sk_live_SECRETVALUE',
				'note'    => 'Bearer abc.def.ghi',
			)
		);
		$stored = implode( ' ', array_map( 'strval', $captured ) );
		$this->assertStringNotContainsString( '4242', $stored );
		$this->assertStringNotContainsString( 'SECRETVALUE', $stored );
		$this->assertStringNotContainsString( 'abc.def.ghi', $stored );
		$this->assertStringContainsString( 'api_key', $captured[3] );
	}

	/**
	 * A positive event id moves to its column; other values stay in the context.
	 */
	public function test_event_id_goes_to_column() {
		$this->repo->shouldReceive( 'insert' )->once()->with( 'error', 'general', 'm', '{"x":1}', 42 )->andReturn( true );
		$this->repo->shouldReceive( 'insert' )->once()->with( 'error', 'general', 'm', '{"event_id":"abc"}', null )->andReturn( true );
		$this->repo->shouldReceive( 'insert' )->once()->with( 'error', 'general', 'm', '', 7 )->andReturn( true );
		$logger = $this->logger();
		$logger->error(
			'm',
			array(
				'event_id' => 42,
				'x'        => 1,
			)
		);
		$logger->error( 'm', array( 'event_id' => 'abc' ) );
		$logger->error( 'm', array( 'event_id' => '7' ) );
	}

	/**
	 * A valid channel moves to its column; an invalid one is left in the context.
	 */
	public function test_channel_goes_to_column() {
		$this->repo->shouldReceive( 'insert' )->once()->with( 'error', 'retry', 'm', '', null )->andReturn( true );
		$this->repo->shouldReceive( 'insert' )->once()->with( 'error', 'general', 'm', '{"channel":"Bad Channel!"}', null )->andReturn( true );
		$logger = $this->logger();
		$logger->error( 'm', array( 'channel' => 'retry' ) );
		$logger->error( 'm', array( 'channel' => 'Bad Channel!' ) );
	}

	/**
	 * A secret-shaped or card-shaped channel is replaced by the default, in the column and the fallback.
	 *
	 * @dataProvider secret_channel_provider
	 *
	 * @param string $channel Channel value.
	 */
	public function test_secret_shaped_channel_is_not_stored( $channel ) {
		$stored = array();
		$this->repo->shouldReceive( 'insert' )->once()->andReturnUsing(
			static function ( ...$args ) use ( &$stored ) {
				$stored = $args;
				return false;
			}
		);
		$this->repo->shouldReceive( 'last_error' )->andReturn( '' );
		$this->logger()->error( 'm', array( 'channel' => $channel ) );

		$this->assertSame( 'general', $stored[1] );
		$this->assertStringNotContainsString( $channel, $stored[3] );
		$entry = $this->fallback->entries[0];
		$this->assertSame( 'general', $entry['context']['channel'] );
		$this->assertStringNotContainsString( $channel, wp_json_encode( $entry ) );
	}

	/**
	 * Secret-shaped channel values.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function secret_channel_provider() {
		return array(
			'stripe key'  => array( 'sk_live_abc123' ),
			'card number' => array( '4242424242424242' ),
		);
	}

	/**
	 * Unknown levels are stored as error.
	 */
	public function test_unknown_level_becomes_error() {
		$this->repo->shouldReceive( 'insert' )->once()->with( 'error', 'general', 'm', '', null )->andReturn( true );
		$this->logger()->log( 'bogus', 'm' );
	}

	/**
	 * A failed write goes to the fallback, redacted, with the database error.
	 */
	public function test_db_failure_falls_back_not_swallowed() {
		$this->repo->shouldReceive( 'insert' )->once()->andReturn( false );
		$this->repo->shouldReceive( 'last_error' )->andReturn( 'Table is gone' );
		$this->logger()->error(
			'card 4242424242424242',
			array(
				'event_id' => 5,
				'token'    => 'raw',
			)
		);
		$this->assertCount( 1, $this->fallback->entries );
		$entry = $this->fallback->entries[0];
		$this->assertSame( 'error', $entry['level'] );
		$this->assertStringNotContainsString( '4242', $entry['message'] );
		$this->assertSame( 'Table is gone', $entry['context']['db_error'] );
		$this->assertSame( 5, $entry['context']['event_id'] );
		$this->assertSame( '[REDACTED]', $entry['context']['token'] );
	}

	/**
	 * A throwing repository also falls back, and never throws out of log().
	 */
	public function test_repository_exception_falls_back() {
		$this->repo->shouldReceive( 'insert' )->once()->andThrow( new \RuntimeException( 'boom sk_live_LEAK' ) );
		$this->logger()->critical( 'm' );
		$this->assertCount( 1, $this->fallback->entries );
		$this->assertSame( 'critical', $this->fallback->entries[0]['level'] );
		$this->assertStringNotContainsString( 'LEAK', $this->fallback->entries[0]['context']['db_error'] );
		$this->assertStringContainsString( 'boom', $this->fallback->entries[0]['context']['db_error'] );
	}

	/**
	 * Messages are cut to 1000 characters after redaction.
	 */
	public function test_message_truncated_to_1000() {
		$message = '';
		$this->repo->shouldReceive( 'insert' )->once()->andReturnUsing(
			static function ( $level, $channel, $msg ) use ( &$message ) {
				$message = $msg;
				return true;
			}
		);
		$this->logger()->error( str_repeat( 'a', 5000 ) );
		$this->assertSame( 1000, strlen( $message ) );
	}

	/**
	 * A card that straddles the 1000 character cut is redacted before cutting.
	 */
	public function test_truncation_cannot_expose_partial_card() {
		$message = '';
		$this->repo->shouldReceive( 'insert' )->once()->andReturnUsing(
			static function ( $level, $channel, $msg ) use ( &$message ) {
				$message = $msg;
				return true;
			}
		);
		$this->logger()->error( str_repeat( 'a', 990 ) . ' 4242424242424242 tail' );
		$this->assertStringNotContainsString( '4242', $message );
	}

	/**
	 * Oversized context is replaced by a valid JSON marker.
	 */
	public function test_oversized_context_becomes_valid_marker() {
		$json = '';
		$this->repo->shouldReceive( 'insert' )->once()->andReturnUsing(
			static function ( $level, $channel, $msg, $ctx ) use ( &$json ) {
				$json = $ctx;
				return true;
			}
		);
		$this->logger()->error( 'm', array( 'blob' => str_repeat( 'x', 9000 ) ) );
		$decoded = json_decode( $json, true );
		$this->assertTrue( $decoded['_truncated'] );
		$this->assertGreaterThan( 8000, $decoded['_bytes'] );
	}

	/**
	 * An encoding failure stores a marker and notes it on the fallback.
	 */
	public function test_encode_failure_stores_marker_and_logs_fallback() {
		Functions\when( 'wp_json_encode' )->justReturn( false );
		$this->repo->shouldReceive( 'insert' )->once()->with( 'error', 'general', 'm', '{"_encode_error":true}', null )->andReturn( true );
		$this->logger()->error( 'm', array( 'a' => 1 ) );
		$this->assertCount( 1, $this->fallback->at( 'warning' ) );
	}

	/**
	 * LogLevel ordering.
	 */
	public function test_log_level_ordering() {
		$this->assertTrue( LogLevel::at_least( 'error', 'warning' ) );
		$this->assertTrue( LogLevel::at_least( 'warning', 'warning' ) );
		$this->assertFalse( LogLevel::at_least( 'info', 'warning' ) );
		$this->assertFalse( LogLevel::at_least( 'nope', 'warning' ) );
		$this->assertSame( array( 'debug', 'info', 'warning', 'error', 'critical' ), LogLevel::all() );
	}

	/**
	 * Count Mockery and Brain Monkey expectations as assertions.
	 */
	protected function tear_down() {
		$container = \Mockery::getContainer();
		if ( null !== $container ) {
			$this->addToAssertionCount( $container->mockery_getExpectationCount() );
		}
		parent::tear_down();
	}
}
