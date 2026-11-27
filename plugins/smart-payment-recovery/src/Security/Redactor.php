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
	 * Maximum bytes of text examined; longer input is truncated before any regex runs.
	 */
	const MAX_TEXT_BYTES = 65536;

	/**
	 * Digit spans: digit groups joined by 1 to 3 spaces or dashes (possessive, so linear).
	 * Control characters and Unicode spaces are turned into ASCII spaces before this runs.
	 */
	const SPAN_PATTERN = '/(?<!\d)\d++(?:[ -]{1,3}+\d++)*+(?!\d)/';

	/**
	 * Maximum entries kept per context array; the rest is summarised in one marker entry.
	 */
	const MAX_ENTRIES = 1000;

	/**
	 * Maximum key/value pairs visited per redact_context() call, counted at every depth.
	 */
	const MAX_TOTAL_ENTRIES = 10000;

	/**
	 * Unicode space sequences (NBSP, U+2000 to U+200A, narrow NBSP) mapped to an ASCII space.
	 */
	const UNICODE_SPACES = array(
		"\xC2\xA0"     => ' ',
		"\xE2\x80\x80" => ' ',
		"\xE2\x80\x81" => ' ',
		"\xE2\x80\x82" => ' ',
		"\xE2\x80\x83" => ' ',
		"\xE2\x80\x84" => ' ',
		"\xE2\x80\x85" => ' ',
		"\xE2\x80\x86" => ' ',
		"\xE2\x80\x87" => ' ',
		"\xE2\x80\x88" => ' ',
		"\xE2\x80\x89" => ' ',
		"\xE2\x80\x8A" => ' ',
		"\xE2\x80\xAF" => ' ',
	);

	/**
	 * Byte map used by normalize(), built once.
	 *
	 * @var array<string, string>|null
	 */
	private static $space_map = null;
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
		$text = $this->cap( $this->normalize( $text ) );
		$text = (string) preg_replace( self::SECRET_PATTERNS, '[REDACTED_SECRET]', $text );

		return (string) preg_replace_callback(
			self::SPAN_PATTERN,
			function ( array $found ): string {
				return $this->redact_span( $found[0] );
			},
			$text
		);
	}

	/**
	 * Map control characters and Unicode spaces to ASCII spaces, byte by byte.
	 *
	 * Uses strtr rather than a regex: it is linear, runs before the cap, and never fails on
	 * invalid UTF-8 (a /u regex would return null and wipe the text).
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private function normalize( string $text ): string {
		if ( null === self::$space_map ) {
			$map = self::UNICODE_SPACES;
			for ( $byte = 0; $byte < 32; $byte++ ) {
				$map[ chr( $byte ) ] = ' ';
			}
			$map[ chr( 127 ) ] = ' ';
			self::$space_map   = $map;
		}
		return strtr( $text, self::$space_map );
	}

	/**
	 * Truncate overlong text without splitting a digit span or a UTF-8 character.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private function cap( string $text ): string {
		if ( strlen( $text ) <= self::MAX_TEXT_BYTES ) {
			return $text;
		}
		$cut = self::MAX_TEXT_BYTES;
		// A span crossing the boundary is dropped entirely (digits and joining separators).
		if ( 1 === preg_match( '/[0-9 -]/', $text[ $cut - 1 ] ) && 1 === preg_match( '/[0-9 -]/', $text[ $cut ] ) ) {
			while ( $cut > 0 && 1 === preg_match( '/[0-9 -]/', $text[ $cut - 1 ] ) ) {
				--$cut;
			}
		}
		while ( $cut > 0 && ( ord( $text[ $cut ] ) & 0xC0 ) === 0x80 ) {
			--$cut;
		}
		return substr( $text, 0, $cut ) . '…[TRUNCATED]';
	}

	/**
	 * Redact the digit groups of one span that belong to a Luhn-valid 13 to 19 digit window.
	 *
	 * Every window of 13 to 19 consecutive digits is checked in O(1) with prefix sums for the two
	 * doubling parities. Windows that touch a group longer than 19 digits are ignored, so a plain
	 * 20+ digit run is not a card. All groups touched by a valid window are replaced by one token.
	 *
	 * @param string $span Digit groups joined by single spaces or dashes.
	 * @return string
	 */
	private function redact_span( string $span ): string {
		$parts  = preg_split( '/([ -]{1,3})/', $span, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts  = false === $parts ? array( $span ) : $parts;
		$pa     = array( 0 );
		$pb     = array( 0 );
		$long   = array( 0 );
		$owner  = array();
		$total  = 0;
		$groups = array();
		foreach ( $parts as $index => $part ) {
			if ( 0 !== $index % 2 ) {
				continue;
			}
			$group    = intdiv( $index, 2 );
			$length   = strlen( $part );
			$is_long  = $length > 19 ? 1 : 0;
			$groups[] = $part;
			for ( $i = 0; $i < $length; $i++ ) {
				$digit  = (int) $part[ $i ];
				$double = $digit * 2 > 9 ? $digit * 2 - 9 : $digit * 2;
				$even   = 0 === $total % 2;

				$pa[]    = $pa[ $total ] + ( $even ? $double : $digit );
				$pb[]    = $pb[ $total ] + ( $even ? $digit : $double );
				$long[]  = $long[ $total ] + $is_long;
				$owner[] = $group;
				++$total;
			}
		}
		if ( $total < 13 ) {
			return $span;
		}

		$covered = array();
		for ( $end = 13; $end <= $total; $end++ ) {
			$sums = 1 === ( $end - 1 ) % 2 ? $pa : $pb;
			for ( $len = 13; $len <= 19 && $len <= $end; $len++ ) {
				$begin = $end - $len;
				if ( $long[ $end ] - $long[ $begin ] > 0 || 0 !== ( $sums[ $end ] - $sums[ $begin ] ) % 10 ) {
					continue;
				}
				for ( $g = $owner[ $begin ]; $g <= $owner[ $end - 1 ]; $g++ ) {
					$covered[ $g ] = true;
				}
			}
		}
		if ( empty( $covered ) ) {
			return $span;
		}

		$out = '';
		foreach ( $groups as $g => $part ) {
			$hit  = isset( $covered[ $g ] );
			$prev = isset( $covered[ $g - 1 ] );
			if ( $g > 0 && ! ( $hit && $prev ) ) {
				$out .= $parts[ 2 * $g - 1 ];
			}
			if ( ! $hit ) {
				$out .= $part;
			} elseif ( ! $prev ) {
				$out .= '[REDACTED_CARD]';
			}
		}
		return $out;
	}
	/**
	 * Redact a context array recursively.
	 *
	 * @param array<mixed> $context Context.
	 * @return array<mixed>
	 */
	public function redact_context( array $context ): array {
		$budget = self::MAX_TOTAL_ENTRIES;
		return $this->walk( $context, $this->key_pattern(), 0, $budget );
	}

	/**
	 * Recursive worker.
	 *
	 * @param array<mixed> $data    Data.
	 * @param string       $pattern Sensitive key regex.
	 * @param int          $depth   Current depth.
	 * @param int          $budget  Pairs left for this redact_context() call, shared by reference.
	 * @return array<mixed>
	 */
	private function walk( array $data, string $pattern, int $depth, int &$budget ): array {
		$out   = array();
		$next  = array();
		$count = 0;
		foreach ( $data as $key => $value ) {
			if ( $count >= self::MAX_ENTRIES ) {
				$out = $this->put( $out, '[TRUNCATED]', ( count( $data ) - self::MAX_ENTRIES ) . ' more entries', $next );
				break;
			}
			if ( $budget <= 0 ) {
				// Total work cap: summarise what this level did not walk; every caller stops too.
				$out = $this->put( $out, '[TRUNCATED]', ( count( $data ) - $count ) . ' more entries', $next );
				break;
			}
			--$budget;
			++$count;
			if ( is_string( $key ) && 1 === preg_match( $pattern, $key ) ) {
				$redacted = '[REDACTED]';
			} elseif ( is_array( $value ) ) {
				$redacted = $depth + 1 >= self::MAX_DEPTH ? '[TRUNCATED]' : $this->walk( $value, $pattern, $depth + 1, $budget );
			} elseif ( is_object( $value ) ) {
				$redacted = get_class( $value );
			} elseif ( is_string( $value ) ) {
				$redacted = $this->redact_text( $value );
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				$redacted = $this->redact_number( $value );
			} else {
				$redacted = $value;
			}
			$out = $this->put( $out, $key, $redacted, $next );
		}
		return $out;
	}

	/**
	 * Store a value under a sanitized key, never overwriting an existing entry.
	 *
	 * @param array<mixed> $out   Output so far.
	 * @param int|string   $key   Original key.
	 * @param mixed        $value Redacted value.
	 * @param array<mixed> $next  Next suffix to try per base key (keeps collisions linear).
	 * @return array<mixed>
	 */
	private function put( array $out, $key, $value, array &$next ): array {
		$original  = (string) $key;
		$clean     = $this->redact_text( $original );
		$candidate = $clean;
		if ( array_key_exists( $candidate, $out ) ) {
			$n = isset( $next[ $clean ] ) ? $next[ $clean ] : 2;
			while ( array_key_exists( $clean . '#' . $n, $out ) ) {
				++$n;
			}
			$candidate      = $clean . '#' . $n;
			$next[ $clean ] = $n + 1;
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
}
