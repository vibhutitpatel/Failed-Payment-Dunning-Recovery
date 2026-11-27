<?php
/**
 * Log levels.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Logging;

/**
 * Allowed log levels, lowest severity first.
 */
final class LogLevel {

	const DEBUG    = 'debug';
	const INFO     = 'info';
	const WARNING  = 'warning';
	const ERROR    = 'error';
	const CRITICAL = 'critical';

	/**
	 * Every level, lowest severity first.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::DEBUG, self::INFO, self::WARNING, self::ERROR, self::CRITICAL );
	}

	/**
	 * Whether a level is known.
	 *
	 * @param string $level Level.
	 * @return bool
	 */
	public static function is_valid( string $level ): bool {
		return in_array( $level, self::all(), true );
	}

	/**
	 * Whether $level is at least as severe as $min. An unknown level on either side returns false.
	 *
	 * @param string $level Level under test.
	 * @param string $min   Minimum level.
	 * @return bool
	 */
	public static function at_least( string $level, string $min ): bool {
		$levels = self::all();
		$a      = array_search( $level, $levels, true );
		$b      = array_search( $min, $levels, true );

		if ( false === $a || false === $b ) {
			return false;
		}

		return $a >= $b;
	}
}
