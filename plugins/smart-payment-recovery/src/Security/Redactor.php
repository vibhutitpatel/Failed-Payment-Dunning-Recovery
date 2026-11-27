<?php
/**
 * Log and context redaction.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Security;

/**
 * Removes card numbers, secrets and control characters from log text and context.
 *
 * Fail-safe by design: key matching is a case-insensitive substring match, so some harmless keys
 * (for example "author") are redacted too. Leaking is worse than over-redacting.
 */
final class Redactor {

	const MAX_DEPTH = 5;

	/**
	 * Built-in sensitive key pattern body (matched case-insensitively as a substring).
	 */
	const SENSITIVE_KEYS = 'pass|secret|token|key|auth|cvv|cvc|card|pan|signature|license|licence';

	/**
	 * Candidate card numbers: 13 to 19 digits with single spaces or dashes between digits,
	 * not part of a longer digit run.
	 */
	const CARD_PATTERN = '/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/';

	/**
	 * Secret token patterns.
	 */
	const SECRET_PATTERNS = array(
		'/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i',
		'/\b(?:sk|pk)_(?:live|test)_\w+/',
		'/\bwhsec_\w+/',
	);

	/**
	 * Redact one string.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public function redact_text( string $text ): string {
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]/', ' ', $text );
		$text = (string) preg_replace( self::SECRET_PATTERNS, '[REDACTED_SECRET]', $text );

		return (string) preg_replace_callback(
			self::CARD_PATTERN,
			function ( array $found ): string {
				$digits = (string) preg_replace( '/\D/', '', $found[0] );
				return $this->contains_card( $digits ) ? '[REDACTED_CARD]' : $found[0];
			},
			$text
		);
	}

	/**
	 * Redact a context array recursively.
	 *
	 * @param array<mixed> $context Context.
	 * @return array<mixed>
	 */
	public function redact_context( array $context ): array {
		return $this->walk( $context, $this->key_pattern(), 0 );
	}

	/**
	 * Recursive worker.
	 *
	 * @param array<mixed> $data    Data.
	 * @param string       $pattern Sensitive key regex.
	 * @param int          $depth   Current depth.
	 * @return array<mixed>
	 */
	private function walk( array $data, string $pattern, int $depth ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && 1 === preg_match( $pattern, $key ) ) {
				$redacted = '[REDACTED]';
			} elseif ( is_array( $value ) ) {
				$redacted = $depth + 1 >= self::MAX_DEPTH ? '[TRUNCATED]' : $this->walk( $value, $pattern, $depth + 1 );
			} elseif ( is_object( $value ) ) {
				$redacted = get_class( $value );
			} elseif ( is_string( $value ) ) {
				$redacted = $this->redact_text( $value );
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				$redacted = $this->redact_number( $value );
			} else {
				$redacted = $value;
			}
			$out = $this->put( $out, $key, $redacted );
		}
		return $out;
	}

	/**
	 * Store a value under a sanitized key, never overwriting an existing entry.
	 *
	 * @param array<mixed> $out   Output so far.
	 * @param int|string   $key   Original key.
	 * @param mixed        $value Redacted value.
	 * @return array<mixed>
	 */
	private function put( array $out, $key, $value ): array {
		$original = (string) $key;
		$clean    = $this->redact_text( $original );
		if ( $clean === $original ) {
			$out[ $key ] = $value;
			return $out;
		}
		$candidate = $clean;
		$n         = 1;
		while ( array_key_exists( $candidate, $out ) ) {
			++$n;
			$candidate = $clean . '#' . $n;
		}
		$out[ $candidate ] = $value;
		return $out;
	}

	/**
	 * Redact an int or float that holds a card number.
	 *
	 * @param int|float $value Number.
	 * @return int|float|string
	 */
	private function redact_number( $value ) {
		$forms = array( (string) $value );
		if ( is_float( $value ) ) {
			$forms[] = sprintf( '%.0f', $value );
		}
		foreach ( $forms as $form ) {
			if ( $this->redact_text( $form ) !== $form ) {
				return '[REDACTED_CARD]';
			}
		}
		return $value;
	}

	/**
	 * Whether any contiguous 13 to 19 digit window of the digits passes Luhn.
	 * At most 7 lengths times 7 offsets for a 19 digit candidate, so bounded work.
	 *
	 * @param string $digits Digits only (13 to 19 long).
	 * @return bool
	 */
	private function contains_card( string $digits ): bool {
		$total = strlen( $digits );
		$max   = min( 19, $total );
		for ( $len = 13; $len <= $max; $len++ ) {
			for ( $offset = 0; $offset + $len <= $total; $offset++ ) {
				if ( $this->luhn( substr( $digits, $offset, $len ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Build the key regex. The filter can only add literal keys.
	 *
	 * @return string
	 */
	private function key_pattern(): string {
		/**
		 * Filter the extra literal key fragments to redact. Can only add keys, never remove built-ins.
		 *
		 * @since 0.1.0
		 *
		 * @param mixed $extra Extra key fragments (array of strings expected).
		 */
		$extra = apply_filters( 'wcspr_redaction_keys', array() );
		$parts = array( self::SENSITIVE_KEYS );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $word ) {
				if ( is_string( $word ) && '' !== $word ) {
					$parts[] = preg_quote( $word, '/' );
				}
			}
		}
		return '/' . implode( '|', $parts ) . '/i';
	}

	/**
	 * Luhn checksum.
	 *
	 * @param string $digits Digits only.
	 * @return bool
	 */
	private function luhn( string $digits ): bool {
		$sum = 0;
		$alt = false;
		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$n = (int) $digits[ $i ];
			if ( $alt ) {
				$n *= 2;
				if ( $n > 9 ) {
					$n -= 9;
				}
			}
			$sum += $n;
			$alt  = ! $alt;
		}
		return 0 === $sum % 10;
	}
}
