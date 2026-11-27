<?php
/**
 * Strict boolean flag reading.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * The single definition of when a stored or submitted flag counts as on.
 */
final class Flag {

	/**
	 * Whether a value is on: only boolean true or the string "1". Strings such as "no" or "yes" are off.
	 *
	 * @param mixed $value Stored or submitted value.
	 * @return bool
	 */
	public static function is_on( $value ): bool {
		return true === $value || '1' === $value;
	}
}
