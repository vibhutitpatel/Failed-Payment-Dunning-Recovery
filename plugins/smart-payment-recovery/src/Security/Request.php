<?php
/**
 * Request input reader.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Security;

/**
 * Typed, sanitized access to request arrays. Callers pass $_GET or $_POST and clamp ranges themselves.
 */
final class Request {

	/**
	 * Unslashed scalar value, or null when missing or not scalar.
	 *
	 * @param array<mixed> $src Source array.
	 * @param string       $key Key.
	 * @return string|null
	 */
	private static function raw( array $src, string $key ): ?string {
		if ( ! isset( $src[ $key ] ) || ! ( is_string( $src[ $key ] ) || is_int( $src[ $key ] ) || is_float( $src[ $key ] ) ) ) {
			return null;
		}
		return (string) wp_unslash( (string) $src[ $key ] );
	}

	/**
	 * Integer (negatives allowed). Anything not strictly an integer returns the default.
	 *
	 * @param array<mixed> $src     Source.
	 * @param string       $key     Key.
	 * @param int          $fallback Default.
	 * @return int
	 */
	public static function int( array $src, string $key, int $fallback = 0 ): int {
		$value = self::raw( $src, $key );
		return ( null !== $value && 1 === preg_match( '/^-?\d+$/', $value ) ) ? (int) $value : $fallback;
	}

	/**
	 * Key-style string.
	 *
	 * @param array<mixed> $src     Source.
	 * @param string       $key     Key.
	 * @param string       $fallback Default.
	 * @return string
	 */
	public static function key( array $src, string $key, string $fallback = '' ): string {
		$value = self::raw( $src, $key );
		return null === $value ? $fallback : sanitize_key( $value );
	}

	/**
	 * Plain text.
	 *
	 * @param array<mixed> $src     Source.
	 * @param string       $key     Key.
	 * @param string       $fallback Default.
	 * @return string
	 */
	public static function text( array $src, string $key, string $fallback = '' ): string {
		$value = self::raw( $src, $key );
		return null === $value ? $fallback : sanitize_text_field( $value );
	}

	/**
	 * Value restricted to an allow-list (strict comparison after sanitize_key).
	 *
	 * @param array<mixed> $src     Source.
	 * @param string       $key     Key.
	 * @param array<mixed> $allowed Allowed values.
	 * @param string       $fallback Default.
	 * @return string
	 */
	public static function enum( array $src, string $key, array $allowed, string $fallback ): string {
		$value = self::raw( $src, $key );
		if ( null === $value ) {
			return $fallback;
		}
		$value = sanitize_key( $value );
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	/**
	 * Valid calendar date in Y-m-d, or null.
	 *
	 * @param array<mixed> $src Source.
	 * @param string       $key Key.
	 * @return string|null
	 */
	public static function date( array $src, string $key ): ?string {
		$value = self::raw( $src, $key );
		if ( null === $value ) {
			return null;
		}
		$value = sanitize_text_field( $value );
		$date  = \DateTime::createFromFormat( '!Y-m-d', $value );
		return ( false !== $date && $date->format( 'Y-m-d' ) === $value ) ? $value : null;
	}
}
