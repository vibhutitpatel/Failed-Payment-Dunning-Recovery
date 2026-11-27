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
				return $this->luhn( $digits ) ? '[REDACTED_CARD]' : $found[0];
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
				$out[ $key ] = '[REDACTED]';
			} elseif ( is_array( $value ) ) {
				$out[ $key ] = $depth + 1 >= self::MAX_DEPTH ? '[TRUNCATED]' : $this->walk( $value, $pattern, $depth + 1 );
			} elseif ( is_object( $value ) ) {
				$out[ $key ] = get_class( $value );
			} elseif ( is_string( $value ) ) {
				$out[ $key ] = $this->redact_text( $value );
			} else {
				$out[ $key ] = $value;
			}
		}
		return $out;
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
