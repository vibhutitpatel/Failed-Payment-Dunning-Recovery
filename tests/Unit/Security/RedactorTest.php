<?php
/**
 * Redactor tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Security;

use Brain\Monkey\Filters;
use SmartPaymentRecovery\Security\Redactor;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Tests for the class.
 *
 * @covers \SmartPaymentRecovery\Security\Redactor
 */
final class RedactorTest extends TestCase {

	/**
	 * Redactor under test.
	 *
	 * @var Redactor
	 */
	private $redactor;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		$this->redactor = new Redactor();
	}

	/**
	 * Redacts valid card number in text.
	 */
	public function test_redacts_valid_card_number_in_text() {
		$out = $this->redactor->redact_text( 'card 4242 4242 4242 4242 declined' );
		$this->assertStringContainsString( '[REDACTED_CARD]', $out );
		$this->assertStringNotContainsString( '4242 4242', $out );
	}

	/**
	 * Card formats are redacted.
	 *
	 * @dataProvider card_formats
	 *
	 * @param string $input Input.
	 */
	public function test_redacts_card_formats( $input ) {
		$this->assertSame( 'x [REDACTED_CARD] y', $this->redactor->redact_text( 'x ' . $input . ' y' ) );
	}

	/**
	 * Provider.
	 *
	 * @return array<int, array<int, string>>
	 */
	public function card_formats() {
		return array(
			array( '4242 4242 4242 4242' ),
			array( '4242-4242-4242-4242' ),
			array( '4242424242424242' ),
		);
	}

	/**
	 * Keeps non luhn long numbers.
	 */
	public function test_keeps_non_luhn_long_numbers() {
		$this->assertSame( 'order 12345678901234 ok', $this->redactor->redact_text( 'order 12345678901234 ok' ) );
	}

	/**
	 * Keeps short numbers like timestamps.
	 */
	public function test_keeps_short_numbers_like_timestamps() {
		$this->assertSame( 'at 1700000000', $this->redactor->redact_text( 'at 1700000000' ) );
	}

	/**
	 * Keeps digit runs longer than nineteen.
	 */
	public function test_keeps_digit_runs_longer_than_nineteen() {
		$run = '42424242424242424242';
		$this->assertSame( $run, $this->redactor->redact_text( $run ) );
	}

	/**
	 * Strips newlines against log injection.
	 */
	public function test_strips_newlines_against_log_injection() {
		$out = $this->redactor->redact_text( "line1\r\nFAKE [error] entry\0 tab\there" );
		$this->assertStringNotContainsString( "\n", $out );
		$this->assertStringNotContainsString( "\r", $out );
		$this->assertStringNotContainsString( "\0", $out );
		$this->assertStringNotContainsString( "\t", $out );
		$this->assertStringContainsString( 'line1', $out );
	}

	/**
	 * Redacts stripe secret pattern.
	 */
	public function test_redacts_stripe_secret_pattern() {
		$out = $this->redactor->redact_text( 'key sk_live_abc123XYZ and pk_test_abc and sk_test_q' );
		$this->assertSame( 'key [REDACTED_SECRET] and [REDACTED_SECRET] and [REDACTED_SECRET]', $out );
	}

	/**
	 * Redacts webhook secret and bearer.
	 */
	public function test_redacts_webhook_secret_and_bearer() {
		$this->assertSame( 'a [REDACTED_SECRET]', $this->redactor->redact_text( 'a whsec_abc123' ) );
		$this->assertSame( 'h: [REDACTED_SECRET]', $this->redactor->redact_text( 'h: Bearer eyJhbGciOi.abc-def_ghi=' ) );
	}

	/**
	 * Redacts sensitive keys nested.
	 */
	public function test_redacts_sensitive_keys_nested() {
		$out = $this->redactor->redact_context(
			array(
				'gateway' => array(
					'api_key' => 'x',
					'meta'    => array( 'password' => 'y' ),
				),
			)
		);
		$this->assertSame( '[REDACTED]', $out['gateway']['api_key'] );
		$this->assertSame( '[REDACTED]', $out['gateway']['meta']['password'] );
	}

	/**
	 * Key matching is case insensitive substring.
	 */
	public function test_key_matching_is_case_insensitive_substring() {
		$out = $this->redactor->redact_context(
			array(
				'stripe_secret' => 'a',
				'X-Auth-Token'  => 'b',
				'CVV'           => 'c',
				'License_Key'   => 'd',
			)
		);
		foreach ( $out as $value ) {
			$this->assertSame( '[REDACTED]', $value );
		}
	}

	/**
	 * Innocent keys pass through.
	 */
	public function test_innocent_keys_pass_through() {
		$ctx = array(
			'event_id'        => 'evt_1',
			'order_id'        => 12,
			'subscription_id' => 34,
			'amount'          => '10.00',
			'currency'        => 'USD',
			'gateway'         => 'stripe',
		);
		$this->assertSame( $ctx, $this->redactor->redact_context( $ctx ) );
	}

	/**
	 * Integer keys are never sensitive.
	 */
	public function test_integer_keys_are_never_sensitive() {
		$out = $this->redactor->redact_context( array( 'first', 'second' ) );
		$this->assertSame( array( 'first', 'second' ), $out );
	}

	/**
	 * Scalars pass and strings are redacted.
	 */
	public function test_scalars_pass_and_strings_are_redacted() {
		$out = $this->redactor->redact_context(
			array(
				'n'   => 5,
				'b'   => true,
				'nul' => null,
				'msg' => "bad\nline sk_live_zzz",
			)
		);
		$this->assertSame( 5, $out['n'] );
		$this->assertTrue( $out['b'] );
		$this->assertNull( $out['nul'] );
		$this->assertSame( 'bad line [REDACTED_SECRET]', $out['msg'] );
	}

	/**
	 * Object becomes class name.
	 */
	public function test_object_becomes_class_name() {
		$out = $this->redactor->redact_context( array( 'thing' => new \ArrayObject( array( 'a' => 1 ) ) ) );
		$this->assertSame( 'ArrayObject', $out['thing'] );
	}

	/**
	 * Depth limit.
	 */
	public function test_depth_limit() {
		$deep = array( 'l1' => array( 'l2' => array( 'l3' => array( 'l4' => array( 'l5' => array( 'l6' => 'x' ) ) ) ) ) );
		$out  = $this->redactor->redact_context( $deep );
		$this->assertSame( '[TRUNCATED]', $out['l1']['l2']['l3']['l4']['l5'] );
	}

	/**
	 * Filter can add keys.
	 */
	public function test_filter_can_add_keys() {
		Filters\expectApplied( 'wcspr_redaction_keys' )->once()->andReturn( array( 'iban', 42, 'a.b(' ) );
		$out = $this->redactor->redact_context(
			array(
				'customer_iban' => 'DE00',
				'order_id'      => 1,
			)
		);
		$this->assertSame( '[REDACTED]', $out['customer_iban'] );
		$this->assertSame( 1, $out['order_id'] );
	}

	/**
	 * Filter cannot remove builtin keys or inject regex.
	 */
	public function test_filter_cannot_remove_builtin_keys_or_inject_regex() {
		Filters\expectApplied( 'wcspr_redaction_keys' )->once()->andReturn( array( '(a+)+$', 'x' ) );
		$out = $this->redactor->redact_context(
			array(
				'password' => 'p',
				'aaaa'     => 'v',
			)
		);
		$this->assertSame( '[REDACTED]', $out['password'] );
		$this->assertSame( 'v', $out['aaaa'] );
	}

	/**
	 * Filter returning non array is ignored.
	 */
	public function test_filter_returning_non_array_is_ignored() {
		Filters\expectApplied( 'wcspr_redaction_keys' )->once()->andReturn( 'nope' );
		$out = $this->redactor->redact_context( array( 'token' => 't' ) );
		$this->assertSame( '[REDACTED]', $out['token'] );
	}

	/**
	 * Cards beside short numbers are still redacted.
	 *
	 * @dataProvider adjacent_number_cases
	 *
	 * @param string $input Input.
	 */
	public function test_card_next_to_short_numbers_is_redacted( $input ) {
		$out = $this->redactor->redact_text( $input );
		$this->assertStringContainsString( '[REDACTED_CARD]', $out );
		$this->assertStringNotContainsString( '4242', $out );
		$this->assertStringNotContainsString( '4222222222222', $out );
	}

	/**
	 * Provider.
	 *
	 * @return array<int, array<int, string>>
	 */
	public function adjacent_number_cases() {
		return array(
			array( '4242424242424242 12/26' ),
			array( 'qty 1 4242424242424242' ),
			array( 'order 12 4242 4242 4242 4242' ),
			array( '4242424242424242 5 units' ),
			array( '2026-11-27 4242424242424242' ),
			array( '4242-4242-4242-4242 1' ),
			array( 'ref 7-4242-4242-4242-4242' ),
			array( 'v13 4222222222222' ),
		);
	}

	/**
	 * Long non-Luhn input is left alone (bounded work, no false positives).
	 */
	public function test_long_non_luhn_input_is_unchanged() {
		$input = str_repeat( '1 ', 2000 );
		$this->assertSame( $input, $this->redactor->redact_text( $input ) );
	}

	/**
	 * Card inside a context string value.
	 */
	public function test_card_in_context_string_value() {
		$out = $this->redactor->redact_context( array( 'note' => 'paid with 4242 4242 4242 4242 today' ) );
		$this->assertSame( 'paid with [REDACTED_CARD] today', $out['note'] );
	}

	/**
	 * Card held in an int or float.
	 */
	public function test_card_in_non_string_scalars() {
		$out = $this->redactor->redact_context(
			array(
				'number' => 4242424242424242,
				'float'  => 4242424242424242.0,
				'small'  => 1700000000,
				'order'  => 12345678901234,
				'ratio'  => 1.5,
				'flag'   => true,
			)
		);
		$this->assertSame( '[REDACTED_CARD]', $out['number'] );
		$this->assertSame( '[REDACTED_CARD]', $out['float'] );
		$this->assertSame( 1700000000, $out['small'] );
		$this->assertSame( 12345678901234, $out['order'] );
		$this->assertSame( 1.5, $out['ratio'] );
		$this->assertTrue( $out['flag'] );
	}

	/**
	 * String keys have control characters removed.
	 */
	public function test_context_keys_are_stripped_of_control_chars() {
		$out = $this->redactor->redact_context( array( "k\nINJECT" => 'v' ) );
		$this->assertSame( array( 'k INJECT' => 'v' ), $out );
	}

	/**
	 * Card numbers used as keys are replaced, including numeric-string keys PHP turns into ints.
	 */
	public function test_card_number_keys_are_replaced() {
		$out = $this->redactor->redact_context( array( '4242424242424242' => 'a' ) );
		$this->assertSame( array( '[REDACTED_CARD]' => 'a' ), $out );
	}

	/**
	 * Colliding sanitized keys get a numeric suffix.
	 */
	public function test_key_collisions_get_suffix() {
		$out = $this->redactor->redact_context(
			array(
				'4242424242424242'    => 'a',
				'4242 4242 4242 4242' => 'b',
				'4000056655665556'    => 'c',
			)
		);
		$this->assertSame(
			array(
				'[REDACTED_CARD]'   => 'a',
				'[REDACTED_CARD]#2' => 'b',
				'[REDACTED_CARD]#3' => 'c',
			),
			$out
		);
	}

	/**
	 * Whether any 13 to 19 digit window of the digits in the text passes Luhn.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private function has_luhn_run( $text ) {
		$digits = preg_replace( '/\D/', '', $text );
		$total  = strlen( $digits );
		for ( $len = 13; $len <= 19; $len++ ) {
			for ( $at = 0; $at + $len <= $total; $at++ ) {
				$sum = 0;
				$alt = false;
				for ( $i = $at + $len - 1; $i >= $at; $i-- ) {
					$n = (int) $digits[ $i ];
					if ( $alt ) {
						$n = $n * 2 > 9 ? $n * 2 - 9 : $n * 2;
					}
					$sum += $n;
					$alt  = ! $alt;
				}
				if ( 0 === $sum % 10 ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Cards preceded by short digit groups are fully redacted.
	 *
	 * @dataProvider prefixed_card_cases
	 *
	 * @param string $input Input.
	 */
	public function test_prefixed_cards_leave_no_luhn_run( $input ) {
		$out = $this->redactor->redact_text( $input );
		$this->assertStringContainsString( '[REDACTED_CARD]', $out );
		$this->assertFalse( $this->has_luhn_run( $out ), $out );
	}

	/**
	 * Provider.
	 *
	 * @return array<int, array<int, string>>
	 */
	public function prefixed_card_cases() {
		return array(
			array( '5549 4242 4242 4242 4242' ),
			array( '6662 4242 4242 4242 4242' ),
			array( '9-671-4242 4242 4242 4242' ),
			array( '7577-0-48-4242 4242 4242 4242' ),
			array( '433 27 9714 4242 4242 4242 4242' ),
			array( '2026-11-27 4242 4242 4242 4242' ),
			array( '9316-3569-6398-4242 4242 4242 4242' ),
			array( '2026 11 4000 0566 5566 5556' ),
			array( '1234242424242424242' ),
		);
	}

	/**
	 * Plain numbers that are not cards stay as they are.
	 */
	public function test_non_card_numbers_unchanged() {
		foreach ( array( '12345678901234', '1700000000', '42424242424242424242' ) as $input ) {
			$this->assertSame( $input, $this->redactor->redact_text( $input ) );
		}
	}

	/**
	 * Seeded fuzz: test cards behind random short-group prefixes never survive.
	 */
	public function test_fuzz_prefixed_cards_never_leak() {
		$cards      = array(
			'4242424242424242',
			'4000056655665556',
			'5555555555554444',
			'5200828282828210',
			'378282246310005',
			'371449635398431',
			'6011111111111117',
			'3056930009020004',
			'4222222222222',
		);
		$separators = array(
			' ',
			'-',
			'  ',
			"\n",
			"\r\n",
			"\t",
			'   ',
		);
		mt_srand( 12345 );
		$leaks = 0;
		for ( $i = 0; $i < 2000; $i++ ) {
			$card   = $cards[ mt_rand( 0, count( $cards ) - 1 ) ];
			$text   = '';
			$groups = mt_rand( 1, 3 );
			for ( $g = 0; $g < $groups; $g++ ) {
				$text .= str_pad( (string) mt_rand( 0, 9999 ), mt_rand( 1, 4 ), '0', STR_PAD_LEFT );
				$text .= $separators[ mt_rand( 0, count( $separators ) - 1 ) ];
			}
			$text .= 0 === mt_rand( 0, 1 ) ? $card : implode( $separators[ mt_rand( 0, count( $separators ) - 1 ) ], str_split( $card, 4 ) );
			if ( $this->has_luhn_run( $this->redactor->redact_text( $text ) ) ) {
				++$leaks;
			}
		}
		$this->assertSame( 0, $leaks );
	}

	/**
	 * Clean keys never overwrite keys that were rewritten to the same name.
	 */
	public function test_key_collisions_never_lose_entries() {
		$cases = array(
			array(
				'4242424242424242' => 'a',
				'[REDACTED_CARD]'  => 'b',
			),
			array(
				'4242424242424242'  => 'a',
				'4000056655665556'  => 'b',
				'[REDACTED_CARD]#2' => 'c',
			),
			array(
				"k\nX" => 'a',
				'k X'  => 'b',
			),
		);
		foreach ( $cases as $case ) {
			$out = $this->redactor->redact_context( $case );
			$this->assertCount( count( $case ), $out );
			// Keys containing "card" are sensitive, so their values may be masked; no entry may vanish.
			$this->assertCount( count( $case ), array_unique( array_keys( $out ) ) );
			if ( isset(
				$case[ 'k
X' ]
			) ) {
				$this->assertSame( array_values( $case ), array_values( $out ) );
			}
		}
	}

	/**
	 * A card straddling the byte cap leaves no card digits behind.
	 */
	public function test_card_straddling_the_cap_is_dropped() {
		$text = str_repeat( 'a', Redactor::MAX_TEXT_BYTES - 8 ) . '4242 4242 4242 4242 tail';
		$out  = $this->redactor->redact_text( $text );
		$this->assertStringEndsWith( '…[TRUNCATED]', $out );
		$this->assertFalse( $this->has_luhn_run( $out ) );
		$this->assertStringNotContainsString( '4242', $out );
		$this->assertLessThanOrEqual( Redactor::MAX_TEXT_BYTES + 20, strlen( $out ) );
	}

	/**
	 * Short text is not truncated.
	 */
	public function test_short_text_is_not_truncated() {
		$this->assertSame( 'plain text', $this->redactor->redact_text( 'plain text' ) );
	}

	/**
	 * One megabyte of digit groups is capped to the text byte limit.
	 */
	public function test_one_megabyte_input_is_capped() {
		$out = $this->redactor->redact_text( str_repeat( '1 ', 524288 ) );
		$this->assertLessThanOrEqual( Redactor::MAX_TEXT_BYTES + 20, strlen( $out ) );
	}

	/**
	 * One megabyte of digit groups is handled quickly. Wall-clock bound: run with composer test:perf.
	 *
	 * @group performance
	 */
	public function test_one_megabyte_input_is_fast() {
		$start = microtime( true );
		$this->redactor->redact_text( str_repeat( '1 ', 524288 ) );
		$this->assertLessThan( 1.0, microtime( true ) - $start );
	}

	/**
	 * Cards separated by whitespace or control characters are redacted anywhere in the text.
	 *
	 * @dataProvider whitespace_separators
	 *
	 * @param string $sep Separator.
	 */
	public function test_whitespace_separated_cards_are_redacted( $sep ) {
		$card = implode( $sep, array( '4000', '0566', '5566', '5556' ) );
		$out  = $this->redactor->redact_text( 'before ' . $card . ' after' );
		$this->assertSame( 'before [REDACTED_CARD] after', $out );
	}

	/**
	 * Provider.
	 *
	 * @return array<int, array<int, string>>
	 */
	public function whitespace_separators() {
		return array(
			array( "\r\n" ),
			array( "\n" ),
			array( "\t" ),
			array( '  ' ),
			array( '   ' ),
		);
	}

	/**
	 * A control-character separated card straddling the cap leaves no Luhn run.
	 *
	 * @dataProvider cap_separators
	 *
	 * @param string $sep Separator.
	 */
	public function test_control_separated_card_at_the_cap( $sep ) {
		$card = implode( $sep, array( '4000', '0566', '5566', '5556' ) );
		for ( $shift = 0; $shift < 25; $shift++ ) {
			$text = str_repeat( 'a', Redactor::MAX_TEXT_BYTES - $shift ) . $card . ' tail';
			$out  = $this->redactor->redact_text( $text );
			$this->assertFalse( $this->has_luhn_run( $out ), 'shift ' . $shift );
			$this->assertDoesNotMatchRegularExpression( '/\d{5}/', $out, 'shift ' . $shift );
		}
	}

	/**
	 * Provider.
	 *
	 * @return array<int, array<int, string>>
	 */
	public function cap_separators() {
		return array(
			array( "\n" ),
			array( "\t" ),
			array( "\r\n" ),
		);
	}

	/**
	 * Entry cap leaves a marker and keeps entries below the cap.
	 */
	public function test_context_entry_cap() {
		$ctx = array();
		for ( $i = 0; $i < Redactor::MAX_ENTRIES + 5; $i++ ) {
			$ctx[ 'k' . $i ] = $i;
		}
		$out = $this->redactor->redact_context( $ctx );
		$this->assertCount( Redactor::MAX_ENTRIES + 1, $out );
		$this->assertSame( '5 more entries', $out['[TRUNCATED]'] );
		$this->assertSame( 0, $out['k0'] );
	}

	/**
	 * Below the cap nothing is dropped, even with many colliding keys.
	 */
	public function test_colliding_keys_below_cap_all_survive() {
		$ctx = array();
		for ( $i = 0; $i < 500; $i++ ) {
			$ctx[ 'Bearer x' . $i ] = $i;
		}
		$out = $this->redactor->redact_context( $ctx );
		$this->assertCount( 500, $out );
		$this->assertSame( range( 0, 499 ), array_values( $out ) );
	}

	/**
	 * Twenty thousand keys that all redact to the same text.
	 *
	 * @return array<string, int>
	 */
	private function colliding_keys(): array {
		$ctx = array();
		for ( $i = 0; $i < 20000; $i++ ) {
			$ctx[ 'Bearer x' . $i ] = $i;
		}
		return $ctx;
	}

	/**
	 * Thousands of colliding keys are capped at the per-array entry limit.
	 */
	public function test_many_colliding_keys_are_capped() {
		$this->assertCount( Redactor::MAX_ENTRIES + 1, $this->redactor->redact_context( $this->colliding_keys() ) );
	}

	/**
	 * Thousands of colliding keys return quickly. Wall-clock bound: run with composer test:perf.
	 *
	 * @group performance
	 */
	public function test_many_colliding_keys_are_fast() {
		$ctx   = $this->colliding_keys();
		$start = microtime( true );
		$this->redactor->redact_context( $ctx );
		$this->assertLessThan( 1.0, microtime( true ) - $start );
	}

	/**
	 * Count every key/value pair in a redacted structure, at any depth.
	 *
	 * @param array<mixed> $data Data.
	 * @return int
	 */
	private function count_pairs( array $data ) {
		$total = 0;
		foreach ( $data as $value ) {
			++$total;
			if ( is_array( $value ) ) {
				$total += $this->count_pairs( $value );
			}
		}
		return $total;
	}

	/**
	 * A payload of exactly the entry budget is walked in full.
	 */
	public function test_payload_at_the_budget_is_walked_fully() {
		// 10 outer entries + 10 x 999 leaves = 10,000 key/value pairs in total.
		$ctx = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$ctx[ 'row' . $i ] = range( 0, 998 );
		}
		$this->assertSame( Redactor::MAX_TOTAL_ENTRIES, $this->count_pairs( $ctx ) );
		$out = $this->redactor->redact_context( $ctx );
		$this->assertSame( $ctx, $out );
	}

	/**
	 * One entry over the budget is summarised by the collision-safe marker.
	 */
	public function test_budget_overflow_leaves_markers() {
		$ctx = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$ctx[ 'row' . $i ] = range( 0, 998 );
		}
		$ctx['row9'][] = 999;
		$ctx['extra']  = 'x';
		$out           = $this->redactor->redact_context( $ctx );
		$this->assertCount( 999, array_filter( array_keys( $out['row9'] ), 'is_int' ) );
		$this->assertSame( '1 more entries', $out['row9']['[TRUNCATED]'] );
		$this->assertSame( '1 more entries', $out['[TRUNCATED]'] );
		$this->assertArrayNotHasKey( 'extra', $out );
	}

	/**
	 * The budget marker never overwrites a real "[TRUNCATED]" key.
	 */
	public function test_budget_marker_is_collision_safe() {
		// 10 outer entries + 9 x 999 leaves + 1,000 entries in row9 = 10,001 pairs.
		$ctx = array();
		for ( $i = 0; $i < 9; $i++ ) {
			$ctx[ 'row' . $i ] = range( 0, 998 );
		}
		$ctx['row9'] = array( '[TRUNCATED]' => 'real' ) + range( 0, 998 );
		$out         = $this->redactor->redact_context( $ctx );
		$this->assertSame( 'real', $out['row9']['[TRUNCATED]'] );
		$this->assertSame( '1 more entries', $out['row9']['[TRUNCATED]#2'] );
		$this->assertCount( 1000, $out['row9'] );
	}

	/**
	 * A 1,000 x 1,000 payload.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function wide_nested_payload(): array {
		$row = array();
		for ( $j = 0; $j < 1000; $j++ ) {
			$row[ 'field' . $j ] = 'value 4242 ' . $j;
		}
		return array_fill( 0, 1000, $row );
	}

	/**
	 * Total work is bounded across all levels: a 1,000 x 1,000 payload is cut at the total entry cap.
	 */
	public function test_wide_nested_payload_is_capped() {
		$out = $this->redactor->redact_context( $this->wide_nested_payload() );

		$this->assertLessThanOrEqual( Redactor::MAX_TOTAL_ENTRIES + 10, $this->count_pairs( $out ) );
		$this->assertSame( '990 more entries', $out['[TRUNCATED]'] );
	}

	/**
	 * A 1,000 x 1,000 payload returns quickly. Wall-clock bound: run with composer test:perf.
	 *
	 * @group performance
	 */
	public function test_wide_nested_payload_is_fast() {
		$ctx   = $this->wide_nested_payload();
		$start = microtime( true );
		$this->redactor->redact_context( $ctx );
		$this->assertLessThan( 2.0, microtime( true ) - $start );
	}

	/**
	 * Self-referencing and shared-reference structures still terminate.
	 */
	public function test_recursive_and_shared_references_terminate() {
		$self         = array( 'name' => 'loop' );
		$self['self'] = &$self;
		$out          = $this->redactor->redact_context( $self );
		$this->assertSame( 'loop', $out['name'] );
		$this->assertSame( '[TRUNCATED]', $out['self']['self']['self']['self']['self'] );

		$shared = range( 0, 999 );
		$ctx    = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$ctx[ 's' . $i ] = &$shared;
		}
		$out = $this->redactor->redact_context( $ctx );
		$this->assertLessThanOrEqual( Redactor::MAX_TOTAL_ENTRIES + 10, $this->count_pairs( $out ) );
		$this->assertArrayHasKey( '[TRUNCATED]', $out );
	}

	/**
	 * Cards separated by Unicode spaces are redacted.
	 *
	 * @dataProvider unicode_space_separators
	 *
	 * @param string $sep Separator.
	 */
	public function test_unicode_space_separated_cards_are_redacted( $sep ) {
		$card = implode( $sep, array( '4000', '0566', '5566', '5556' ) );
		$out  = $this->redactor->redact_text( 'before ' . $card . ' after' );
		$this->assertSame( 'before [REDACTED_CARD] after', $out );
	}

	/**
	 * Provider.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function unicode_space_separators() {
		return array(
			'nbsp'        => array( "\xC2\xA0" ),
			'en quad'     => array( "\xE2\x80\x80" ),
			'en space'    => array( "\xE2\x80\x82" ),
			'thin space'  => array( "\xE2\x80\x89" ),
			'hair space'  => array( "\xE2\x80\x8A" ),
			'narrow nbsp' => array( "\xE2\x80\xAF" ),
			'nbsp pair'   => array( "\xC2\xA0\xC2\xA0" ),
			'mixed'       => array( " \xE2\x80\x89" ),
		);
	}

	/**
	 * Invalid UTF-8 input is still redacted and never emptied.
	 */
	public function test_invalid_utf8_is_redacted_not_emptied() {
		$out = $this->redactor->redact_text( "\xC3\x28 4242 4242 4242 4242 end" );
		$this->assertSame( "\xC3\x28 [REDACTED_CARD] end", $out );

		$out = $this->redactor->redact_text( "\xFF\xFE4242\xC2\xA04242\xC2\xA04242\xC2\xA04242" );
		$this->assertSame( "\xFF\xFE[REDACTED_CARD]", $out );
	}

	/**
	 * Unicode spaces next to non-card numbers do not create false positives.
	 */
	public function test_unicode_spaces_keep_non_card_numbers() {
		foreach ( array( '12345678901234', '1700000000', '42424242424242424242' ) as $input ) {
			$this->assertSame( 'a ' . $input . ' b', $this->redactor->redact_text( "a\xC2\xA0" . $input . "\xE2\x80\x89b" ) );
		}
	}

	/**
	 * Many large digit-heavy strings stay within the byte budget.
	 */
	public function test_many_large_strings_stay_within_byte_budget() {
		$out = $this->redactor->redact_context( array_fill( 0, 160, str_repeat( '1234567890123 ', 4681 ) ) );

		$this->assertCount( 160, $out );
		$this->assertSame( '[TRUNCATED]', $out[159] );
	}

	/**
	 * Many large digit-heavy strings return quickly. Wall-clock bound: run with composer test:perf.
	 *
	 * @group performance
	 */
	public function test_many_large_strings_are_fast() {
		$ctx   = array_fill( 0, 160, str_repeat( '1234567890123 ', 4681 ) );
		$start = microtime( true );
		$this->redactor->redact_context( $ctx );
		$this->assertLessThan( 2.0, microtime( true ) - $start );
	}

	/**
	 * A card straddling the byte-budget cut does not survive.
	 */
	public function test_card_straddling_the_byte_budget_is_dropped() {
		$filler = Redactor::MAX_CONTEXT_BYTES - 3 * Redactor::MAX_TEXT_BYTES - 30000;
		// Shifts 0 to 19 put the budget cut on every position inside the 19-byte card.
		for ( $shift = 0; $shift < 20; $shift++ ) {
			$ctx = array(
				str_repeat( 'a', Redactor::MAX_TEXT_BYTES ),
				str_repeat( 'a', Redactor::MAX_TEXT_BYTES ),
				str_repeat( 'a', Redactor::MAX_TEXT_BYTES ),
				str_repeat( 'a', 30000 ),
				str_repeat( 'b', $filler - $shift ) . '4242 4242 4242 4242 tail',
			);
			$out = $this->redactor->redact_context( $ctx );
			$this->assertStringEndsWith( '…[TRUNCATED]', $out[4], 'shift ' . $shift );
			$this->assertFalse( $this->has_luhn_run( $out[4] ), 'shift ' . $shift );
			$this->assertStringNotContainsString( '4242', $out[4], 'shift ' . $shift );
		}
	}

	/**
	 * A payload just under the byte budget is only redacted, never cut.
	 */
	public function test_payload_under_byte_budget_is_not_cut() {
		$card = 'pay 4242 4242 4242 4242 ';
		$ctx  = array( $card . str_repeat( 'a', 52428 - strlen( $card ) ) );
		for ( $i = 1; $i < 5; $i++ ) {
			$ctx[] = str_repeat( 'a', 52428 );
		}
		$out = $this->redactor->redact_context( $ctx );
		$this->assertSame( 'pay [REDACTED_CARD] ' . str_repeat( 'a', 52428 - strlen( $card ) ), $out[0] );
		for ( $i = 1; $i < 5; $i++ ) {
			$this->assertSame( $ctx[ $i ], $out[ $i ] );
		}
	}

	/**
	 * A payload just over the byte budget gets the cut marker.
	 */
	public function test_payload_over_byte_budget_is_cut() {
		$ctx = array_fill( 0, 5, str_repeat( 'a', 52429 ) );
		$out = $this->redactor->redact_context( $ctx );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertSame( $ctx[ $i ], $out[ $i ] );
		}
		$this->assertSame( str_repeat( 'a', 52428 ) . '…[TRUNCATED]', $out[4] );
	}

	/**
	 * After the byte budget is spent strings are truncated and numbers are still redacted.
	 */
	public function test_spent_byte_budget_truncates_strings_and_redacts_numbers() {
		$ctx = array_fill( 0, 4, str_repeat( 'a', Redactor::MAX_TEXT_BYTES ) );

		$ctx['note']   = 'hello';
		$ctx['num']    = 4242424242424242;
		$ctx['small']  = 5;
		$ctx['nested'] = array(
			's' => 'x',
			'n' => 4242424242424242,
		);
		$out           = $this->redactor->redact_context( $ctx );
		$this->assertSame( '[TRUNCATED]', $out['note'] );
		$this->assertSame( '[REDACTED_CARD]', $out['num'] );
		$this->assertSame( 5, $out['small'] );
		$this->assertSame( '[TRUNCATED]', $out['nested']['s'] );
		$this->assertSame( '[REDACTED_CARD]', $out['nested']['n'] );
	}

	/**
	 * Card-number keys are still replaced after the byte budget is spent.
	 */
	public function test_spent_byte_budget_still_redacts_card_keys() {
		$ctx                       = array_fill( 0, 4, str_repeat( 'a', Redactor::MAX_TEXT_BYTES ) );
		$ctx['x 4242424242424242'] = 1;
		$out                       = $this->redactor->redact_context( $ctx );
		$this->assertSame( 1, $out['x [REDACTED_CARD]'] );
	}

	/**
	 * After the byte budget is spent, long keys are not scanned and their values are masked.
	 */
	public function test_spent_byte_budget_masks_long_keys() {
		$ctx = array_fill( 0, 4, str_repeat( 'a', Redactor::MAX_TEXT_BYTES ) );

		$ctx[ str_repeat( 'k', 100 ) . ' 4242 4242 4242 4242' ] = 'secret value';
		$ctx[ str_repeat( '4242 ', 40 ) ]                       = 'other';
		$out = $this->redactor->redact_context( $ctx );
		$this->assertCount( 6, $out );
		foreach ( array_slice( $out, 4, 2, true ) as $key => $value ) {
			$this->assertSame( '[REDACTED]', $value );
			$this->assertStringNotContainsString( '4242', (string) $key );
			$this->assertLessThanOrEqual( Redactor::SPENT_KEY_BYTES + 20, strlen( (string) $key ) );
		}
	}

	/**
	 * A spent byte budget followed by nine arrays of 999 long digit-heavy keys.
	 *
	 * @return array<int, mixed>
	 */
	private function long_keys_after_budget(): array {
		$key = str_repeat( '1234567890123 ', 428 );
		$ctx = array( str_repeat( 'a', Redactor::MAX_CONTEXT_BYTES ) );
		for ( $i = 0; $i < 9; $i++ ) {
			$sub = array();
			for ( $j = 0; $j < 999; $j++ ) {
				$sub[ $key . $j ] = $j;
			}
			$ctx[] = $sub;
		}
		return $ctx;
	}

	/**
	 * Long keys seen after the budget is spent are cut to the spent-key cap.
	 */
	public function test_many_long_keys_after_budget_are_capped() {
		$out = $this->redactor->redact_context( $this->long_keys_after_budget() );

		$this->assertCount( 10, $out );
		$longest = 0;
		foreach ( array_slice( $out, 1 ) as $sub ) {
			$this->assertIsArray( $sub );
			foreach ( array_keys( $sub ) as $key ) {
				$longest = max( $longest, strlen( (string) $key ) );
			}
		}
		$this->assertLessThanOrEqual( Redactor::SPENT_KEY_BYTES + 20, $longest );
	}

	/**
	 * Long digit-heavy keys after the budget is spent stay cheap. Wall-clock bound: run with composer test:perf.
	 *
	 * @group performance
	 */
	public function test_many_long_keys_after_budget_are_fast() {
		$ctx   = $this->long_keys_after_budget();
		$start = microtime( true );
		$this->redactor->redact_context( $ctx );
		$this->assertLessThan( 2.0, microtime( true ) - $start );
	}

	/**
	 * Secrets glued to a word character are still redacted.
	 *
	 * @dataProvider glued_secret_provider
	 *
	 * @param string $input Input.
	 */
	public function test_secrets_glued_to_word_characters_are_redacted( $input ) {
		$out = $this->redactor->redact_text( $input );
		$this->assertStringContainsString( '[REDACTED_SECRET]', $out );
		$this->assertStringNotContainsString( 'ABCDEF', $out );
		$this->assertStringNotContainsString( 'abc.def', $out );
	}

	/**
	 * Glued secret samples.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function glued_secret_provider() {
		return array(
			'letter before sk'  => array( 'xsk_live_ABCDEF' ),
			'underscore sk'     => array( 'a_sk_live_ABCDEF' ),
			'prefix underscore' => array( 'prefix_sk_live_ABCDEF' ),
			'glued bearer'      => array( 'tokenBearer abc.def' ),
			'glued whsec'       => array( 'xwhsec_ABCDEF' ),
		);
	}

	/**
	 * Ordinary words that merely contain "sk_" stay unchanged.
	 */
	public function test_task_list_view_is_unchanged() {
		$this->assertSame( 'task_list_view', $this->redactor->redact_text( 'task_list_view' ) );
	}

	/**
	 * An email address is redacted.
	 */
	public function test_email_address_is_redacted() {
		$this->assertSame( 'Invalid address: [REDACTED_EMAIL] given', $this->redactor->redact_text( 'Invalid address: jane.doe+shop@mail.example.co.uk given' ) );
	}

	/**
	 * Two addresses are both redacted.
	 */
	public function test_two_email_addresses_are_redacted() {
		$this->assertSame( '[REDACTED_EMAIL], [REDACTED_EMAIL]', $this->redactor->redact_text( 'a@b.com, c.d@e-f.org' ) );
	}

	/**
	 * An address next to a card number: both are redacted.
	 */
	public function test_email_next_to_card_number_both_redacted() {
		$out = $this->redactor->redact_text( 'user@example.com paid with 4111 1111 1111 1111' );

		$this->assertSame( '[REDACTED_EMAIL] paid with [REDACTED_CARD]', $out );
	}

	/**
	 * Addresses inside context values are redacted too.
	 */
	public function test_email_in_context_is_redacted() {
		$out = $this->redactor->redact_context( array( 'error' => 'Invalid address: x@y.com' ) );

		$this->assertSame( 'Invalid address: [REDACTED_EMAIL]', $out['error'] );
	}

	/**
	 * Text with @ signs but no address is untouched, and a long a@ run is capped like any text.
	 */
	public function test_at_signs_without_a_domain_are_kept_and_capped() {
		$this->assertSame( 'a@b and @c', $this->redactor->redact_text( 'a@b and @c' ) );
		$this->assertLessThanOrEqual( Redactor::MAX_TEXT_BYTES + 20, strlen( $this->redactor->redact_text( str_repeat( 'a@', 32768 * 2 ) ) ) );
	}

	/**
	 * A 64 KB run of a@ and a 64 KB run without an @ are handled quickly. Wall-clock bound: composer test:perf.
	 *
	 * @group performance
	 */
	public function test_email_pattern_is_fast_on_hostile_input() {
		foreach ( array( str_repeat( 'a@', 32768 ), str_repeat( 'a', 65536 ), str_repeat( 'a.', 32768 ) . '@' ) as $input ) {
			$start = microtime( true );
			$this->redactor->redact_text( $input );
			$this->assertLessThan( 1.0, microtime( true ) - $start );
		}
	}
}
