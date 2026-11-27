<?php
/**
 * Logger contract.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Logging;

/**
 * Minimal logging contract used across the plugin.
 */
interface LoggerInterface {

	/**
	 * Log at an arbitrary level.
	 *
	 * @param string       $level   Level name (debug, info, warning, error, ...).
	 * @param string       $message Message.
	 * @param array<mixed> $context Structured context. Callers must not pass secrets.
	 * @return void
	 */
	public function log( string $level, string $message, array $context = array() ): void;

	/**
	 * Debug entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function debug( string $message, array $context = array() ): void;

	/**
	 * Info entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function info( string $message, array $context = array() ): void;

	/**
	 * Warning entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function warning( string $message, array $context = array() ): void;

	/**
	 * Error entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function error( string $message, array $context = array() ): void;

	/**
	 * Critical entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function critical( string $message, array $context = array() ): void;
}
