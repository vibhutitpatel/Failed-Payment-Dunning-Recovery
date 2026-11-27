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
 * @covers 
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
	 * One megabyte of digit groups is handled quickly.
	 *
	 * @group performance
	 */
	public function test_one_megabyte_input_is_fast() {
		$start = microtime( true );
		$out   = $this->redactor->redact_text( str_repeat( '1 ', 524288 ) );
		$time  = microtime( true ) - $start;
		$this->assertLessThan( 1.0, $time );
		$this->assertLessThanOrEqual( Redactor::MAX_TEXT_BYTES + 20, strlen( $out ) );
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
	 * Thousands of colliding keys return quickly.
	 *
	 * @group performance
	 */
	public function test_many_colliding_keys_are_fast() {
		$ctx = array();
		for ( $i = 0; $i < 20000; $i++ ) {
			$ctx[ 'Bearer x' . $i ] = $i;
		}
		$start = microtime( true );
		$out   = $this->redactor->redact_context( $ctx );
		$time  = microtime( true ) - $start;
		$this->assertLessThan( 1.0, $time );
		$this->assertCount( Redactor::MAX_ENTRIES + 1, $out );
	}
}
