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
}
