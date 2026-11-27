<?php
/**
 * Request tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Security;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Security\Request;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Tests for the class.
 *
 * @covers \SmartPaymentRecovery\Security\Request
 */
final class RequestTest extends TestCase {

	/**
	 * Stub WordPress sanitizers with faithful-enough behaviour.
	 */
	protected function set_up() {
		parent::set_up();
		Functions\when( 'wp_unslash' )->alias(
			static function ( $value ) {
				return is_string( $value ) ? stripslashes( $value ) : $value;
			}
		);
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $value ) {
				return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) );
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( $value ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
			}
		);
	}

	/**
	 * Int parses numeric strings.
	 */
	public function test_int_parses_numeric_strings() {
		$this->assertSame( 42, Request::int( array( 'n' => '42' ), 'n' ) );
		$this->assertSame( -7, Request::int( array( 'n' => '-7' ), 'n' ) );
		$this->assertSame( 9, Request::int( array( 'n' => 9 ), 'n' ) );
	}

	/**
	 * Int rejects non numeric.
	 */
	public function test_int_rejects_non_numeric() {
		$this->assertSame( 5, Request::int( array( 'n' => 'abc' ), 'n', 5 ) );
		$this->assertSame( 5, Request::int( array( 'n' => '12abc' ), 'n', 5 ) );
		$this->assertSame( 5, Request::int( array( 'n' => '1.5' ), 'n', 5 ) );
		$this->assertSame( 5, Request::int( array( 'n' => array( '1' ) ), 'n', 5 ) );
		$this->assertSame( 5, Request::int( array(), 'n', 5 ) );
	}

	/**
	 * Text unslashes and strips tags.
	 */
	public function test_text_unslashes_and_strips_tags() {
		$this->assertSame( "O'Neil bold", Request::text( array( 't' => " O\\'Neil <b>bold</b> " ), 't' ) );
	}

	/**
	 * Text array returns default.
	 */
	public function test_text_array_returns_default() {
		$this->assertSame( 'd', Request::text( array( 't' => array( 'x' ) ), 't', 'd' ) );
		$this->assertSame( 'd', Request::text( array(), 't', 'd' ) );
	}

	/**
	 * Key sanitizes.
	 */
	public function test_key_sanitizes() {
		$this->assertSame( 'mykey_-1', Request::key( array( 'k' => 'My Key!_-1' ), 'k' ) );
		$this->assertSame( 'abc', Request::key( array( 'k' => 'ABC<>' ), 'k' ) );
		$this->assertSame( 'dflt', Request::key( array( 'k' => array() ), 'k', 'dflt' ) );
	}

	/**
	 * Enum accepts allowed value.
	 */
	public function test_enum_accepts_allowed_value() {
		$this->assertSame( 'paid', Request::enum( array( 's' => 'PAID' ), 's', array( 'paid', 'failed' ), 'failed' ) );
	}

	/**
	 * Enum outside allowlist returns default.
	 */
	public function test_enum_outside_allowlist_returns_default() {
		$this->assertSame( 'failed', Request::enum( array( 's' => 'hacked' ), 's', array( 'paid', 'failed' ), 'failed' ) );
		$this->assertSame( 'failed', Request::enum( array(), 's', array( 'paid', 'failed' ), 'failed' ) );
	}

	/**
	 * Enum is strict.
	 */
	public function test_enum_is_strict() {
		$this->assertSame( 'd', Request::enum( array( 's' => '0' ), 's', array( 0 ), 'd' ) );
	}

	/**
	 * Date accepts valid.
	 */
	public function test_date_accepts_valid() {
		$this->assertSame( '2026-02-28', Request::date( array( 'd' => '2026-02-28' ), 'd' ) );
	}

	/**
	 * Date rejects invalid calendar date.
	 */
	public function test_date_rejects_invalid_calendar_date() {
		$this->assertNull( Request::date( array( 'd' => '2026-02-30' ), 'd' ) );
		$this->assertNull( Request::date( array( 'd' => '2026-2-3' ), 'd' ) );
		$this->assertNull( Request::date( array( 'd' => 'garbage' ), 'd' ) );
		$this->assertNull( Request::date( array(), 'd' ) );
	}
}
