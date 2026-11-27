<?php
/**
 * Central database logger.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Logging;

use SmartPaymentRecovery\Database\LogRepository;
use SmartPaymentRecovery\Security\Redactor;

/**
 * Redacts, truncates and stores log entries. A failed write goes to the fallback logger, never nowhere.
 *
 * Redaction always runs before truncation, so a cut can never leave a partial card number behind.
 */
final class Logger implements LoggerInterface {

	/**
	 * Maximum stored message length, in characters.
	 */
	const MAX_MESSAGE = 1000;

	/**
	 * Maximum stored context JSON length, in bytes.
	 */
	const MAX_CONTEXT = 8000;

	/**
	 * Channel used when the context names none.
	 */
	const DEFAULT_CHANNEL = 'general';

	/**
	 * Repository.
	 *
	 * @var LogRepository
	 */
	private $repo;

	/**
	 * Redactor.
	 *
	 * @var Redactor
	 */
	private $redactor;

	/**
	 * Minimum level stored.
	 *
	 * @var string
	 */
	private $min_level;

	/**
	 * Sink for entries the database could not take.
	 *
	 * @var LoggerInterface
	 */
	private $fallback;

	/**
	 * Constructor.
	 *
	 * @param LogRepository   $repo      Repository.
	 * @param Redactor        $redactor  Redactor.
	 * @param string          $min_level Minimum level; an unknown value falls back to warning.
	 * @param LoggerInterface $fallback  Fallback sink.
	 */
	public function __construct( LogRepository $repo, Redactor $redactor, string $min_level, LoggerInterface $fallback ) {
		$this->repo      = $repo;
		$this->redactor  = $redactor;
		$this->min_level = LogLevel::is_valid( $min_level ) ? $min_level : LogLevel::WARNING;
		$this->fallback  = $fallback;
	}

	/**
	 * Log an entry. Never throws.
	 *
	 * @param string       $level   Level; an unknown level is treated as error.
	 * @param string       $message Message.
	 * @param array<mixed> $context Context. Keys event_id and channel are stored in their own columns.
	 * @return void
	 */
	public function log( string $level, string $message, array $context = array() ): void {
		try {
			$this->write( $level, $message, $context );
		} catch ( \Throwable $e ) {
			$this->fallback->error(
				'Logger failed.',
				array( 'exception' => $this->redactor->redact_text( get_class( $e ) . ': ' . $e->getMessage() ) )
			);
		}
	}

	/**
	 * Debug entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function debug( string $message, array $context = array() ): void {
		$this->log( LogLevel::DEBUG, $message, $context );
	}

	/**
	 * Info entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function info( string $message, array $context = array() ): void {
		$this->log( LogLevel::INFO, $message, $context );
	}

	/**
	 * Warning entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->log( LogLevel::WARNING, $message, $context );
	}

	/**
	 * Error entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function error( string $message, array $context = array() ): void {
		$this->log( LogLevel::ERROR, $message, $context );
	}

	/**
	 * Critical entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function critical( string $message, array $context = array() ): void {
		$this->log( LogLevel::CRITICAL, $message, $context );
	}

	/**
	 * Build and store one entry.
	 *
	 * @param string       $level   Level.
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	private function write( string $level, string $message, array $context ): void {
		$level = LogLevel::is_valid( $level ) ? $level : LogLevel::ERROR;

		if ( ! LogLevel::at_least( $level, $this->min_level ) ) {
			return;
		}

		$event_id = $this->take_event_id( $context );
		$channel  = $this->take_channel( $context );

		// Redact first, truncate second.
		$message = $this->truncate_message( $this->redactor->redact_text( $message ) );
		$context = $this->redactor->redact_context( $context );
		$json    = $this->encode_context( $context, $level, $channel );

		$error = '';
		try {
			if ( $this->repo->insert( $level, $channel, $message, $json, $event_id ) ) {
				return;
			}
			$error = $this->repo->last_error();
		} catch ( \Throwable $e ) {
			$error = get_class( $e ) . ': ' . $e->getMessage();
		}

		$fallback_context = $context;
		if ( null !== $event_id ) {
			$fallback_context['event_id'] = $event_id;
		}
		$fallback_context['channel']  = $channel;
		$fallback_context['db_error'] = $this->redactor->redact_text( $error );

		$this->fallback->log( $level, $message, $fallback_context );
	}

	/**
	 * Remove a positive integer event id from the context and return it.
	 *
	 * @param array<mixed> $context Context, by reference.
	 * @return int|null
	 */
	private function take_event_id( array &$context ): ?int {
		if ( ! array_key_exists( 'event_id', $context ) ) {
			return null;
		}

		$value = $context['event_id'];
		$id    = null;

		if ( is_int( $value ) ) {
			$id = $value;
		} elseif ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,18}$/', $value ) ) {
			$id = (int) $value;
		}

		if ( null === $id || $id <= 0 ) {
			return null;
		}

		unset( $context['event_id'] );

		return $id;
	}

	/**
	 * Remove a valid channel from the context and return it, or the default.
	 *
	 * @param array<mixed> $context Context, by reference.
	 * @return string
	 */
	private function take_channel( array &$context ): string {
		$value = $context['channel'] ?? null;

		if ( is_string( $value ) && '' !== $value && strlen( $value ) <= 50 && sanitize_key( $value ) === $value && $this->redactor->redact_text( $value ) === $value ) {
			unset( $context['channel'] );
			return $value;
		}

		return self::DEFAULT_CHANNEL;
	}

	/**
	 * Cut a message to the maximum length.
	 *
	 * @param string $message Redacted message.
	 * @return string
	 */
	private function truncate_message( string $message ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $message, 0, self::MAX_MESSAGE, 'UTF-8' );
		}

		return substr( $message, 0, self::MAX_MESSAGE );
	}

	/**
	 * Encode the redacted context. Oversized or unencodable context becomes a small valid JSON marker.
	 *
	 * @param array<mixed> $context Redacted context.
	 * @param string       $level   Level, for the fallback note.
	 * @param string       $channel Channel, for the fallback note.
	 * @return string Empty string for an empty context.
	 */
	private function encode_context( array $context, string $level, string $channel ): string {
		if ( array() === $context ) {
			return '';
		}

		$json = wp_json_encode( $context );

		if ( ! is_string( $json ) ) {
			$this->fallback->warning(
				'Log context could not be JSON-encoded.',
				array(
					'level'   => $level,
					'channel' => $channel,
				)
			);
			return '{"_encode_error":true}';
		}

		if ( strlen( $json ) > self::MAX_CONTEXT ) {
			return '{"_truncated":true,"_bytes":' . strlen( $json ) . '}';
		}

		return $json;
	}
}
