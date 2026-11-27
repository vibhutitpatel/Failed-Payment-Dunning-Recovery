<?php
/**
 * Test double that records log calls.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Support;

use SmartPaymentRecovery\Logging\LoggerInterface;

/**
 * Keeps every logged entry in memory so tests can assert on them.
 */
final class RecordingLogger implements LoggerInterface {

	/**
	 * Recorded entries.
	 *
	 * @var array<int, array{level: string, message: string, context: array<mixed>}>
	 */
	public $entries = array();

	/**
	 * Record an entry.
	 *
	 * @param string       $level   Level.
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function log( string $level, string $message, array $context = array() ): void {
		$this->entries[] = array(
			'level'   => $level,
			'message' => $message,
			'context' => $context,
		);
	}

	/**
	 * Debug.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function debug( string $message, array $context = array() ): void {
		$this->log( 'debug', $message, $context );
	}

	/**
	 * Info.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function info( string $message, array $context = array() ): void {
		$this->log( 'info', $message, $context );
	}

	/**
	 * Warning.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	/**
	 * Error.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function error( string $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	/**
	 * Critical entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function critical( string $message, array $context = array() ): void {
		$this->log( 'critical', $message, $context );
	}

	/**
	 * Entries at one level.
	 *
	 * @param string $level Level.
	 * @return array<int, array<string, mixed>>
	 */
	public function at( string $level ): array {
		return array_values(
			array_filter(
				$this->entries,
				static function ( $entry ) use ( $level ) {
					return $entry['level'] === $level;
				}
			)
		);
	}
}
