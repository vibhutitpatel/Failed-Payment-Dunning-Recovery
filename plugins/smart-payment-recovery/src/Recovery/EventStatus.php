<?php
/**
 * Recovery event statuses.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Recovery;

/**
 * The only place event statuses are defined.
 */
final class EventStatus {

	const PENDING           = 'pending';
	const RETRYING          = 'retrying';
	const RECOVERED         = 'recovered';
	const UNRECOVERED       = 'unrecovered';
	const CANCELLED         = 'cancelled';
	const MANUALLY_RESOLVED = 'manually_resolved';

	/**
	 * Every status.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array(
			self::PENDING,
			self::RETRYING,
			self::RECOVERED,
			self::UNRECOVERED,
			self::CANCELLED,
			self::MANUALLY_RESOLVED,
		);
	}

	/**
	 * Statuses where recovery is still in progress.
	 *
	 * @return string[]
	 */
	public static function open(): array {
		return array( self::PENDING, self::RETRYING );
	}

	/**
	 * Whether a status is a known closed status.
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	public static function is_final( string $status ): bool {
		return in_array( $status, self::all(), true ) && ! in_array( $status, self::open(), true );
	}
}
