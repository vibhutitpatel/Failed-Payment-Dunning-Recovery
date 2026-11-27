<?php
/**
 * RateLimiter tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Security;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Security\RateLimiter;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Tests for the class.
 *
 * @covers \SmartPaymentRecovery\Security\RateLimiter
 */
final class RateLimiterTest extends TestCase {

	/**
	 * In-memory transients.
	 *
	 * @var array<string, mixed>
	 */
	private $store = array();

	/**
	 * Recorded TTLs.
	 *
	 * @var array<string, int>
	 */
	private $ttls = array();

	/**
	 * Fake clock.
	 *
	 * @var int
	 */
	private $now = 1000;

	/**
	 * Stub transients.
	 */
	protected function set_up() {
		parent::set_up();
		$this->store = array();
		$this->ttls  = array();
		$this->now   = 1000;
		Functions\when( 'get_transient' )->alias(
			function ( $key ) {
				return array_key_exists( $key, $this->store ) ? $this->store[ $key ] : false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value, $ttl ) {
				$this->store[ $key ] = $value;
				$this->ttls[ $key ]  = $ttl;
				return true;
			}
		);
	}

	/**
	 * Build a limiter on the fake clock.
	 *
	 * @return RateLimiter
	 */
	private function limiter() {
		return new RateLimiter(
			function () {
				return $this->now;
			}
		);
	}

	/**
	 * Blocks after limit.
	 */
	public function test_blocks_after_limit() {
		$rl = $this->limiter();
		$this->assertTrue( $rl->allow( 'retry', 1, 2, 60 ) );
		$this->assertTrue( $rl->allow( 'retry', 1, 2, 60 ) );
		$this->assertFalse( $rl->allow( 'retry', 1, 2, 60 ) );
		$this->assertFalse( $rl->allow( 'retry', 1, 2, 60 ) );
	}

	/**
	 * Separate users independent.
	 */
	public function test_separate_users_independent() {
		$rl = $this->limiter();
		$this->assertTrue( $rl->allow( 'retry', 1, 1, 60 ) );
		$this->assertFalse( $rl->allow( 'retry', 1, 1, 60 ) );
		$this->assertTrue( $rl->allow( 'retry', 2, 1, 60 ) );
	}

	/**
	 * Separate actions independent.
	 */
	public function test_separate_actions_independent() {
		$rl = $this->limiter();
		$this->assertTrue( $rl->allow( 'a', 1, 1, 60 ) );
		$this->assertTrue( $rl->allow( 'b', 1, 1, 60 ) );
	}

	/**
	 * Limit resets after window.
	 */
	public function test_limit_resets_after_window() {
		$rl = $this->limiter();
		$this->assertTrue( $rl->allow( 'retry', 1, 1, 60 ) );
		$this->assertFalse( $rl->allow( 'retry', 1, 1, 60 ) );
		$this->now += 60;
		$this->assertTrue( $rl->allow( 'retry', 1, 1, 60 ) );
	}

	/**
	 * Transient key and ttl.
	 */
	public function test_transient_key_and_ttl() {
		$this->limiter()->allow( 'retry', 7, 5, 90 );
		$key = 'wcspr_rl_' . md5( 'retry|7' );
		$this->assertArrayHasKey( $key, $this->store );
		$this->assertSame(
			array(
				'count' => 1,
				'reset' => 1090,
			),
			$this->store[ $key ]
		);
		$this->assertSame( 90, $this->ttls[ $key ] );
	}

	/**
	 * Window does not extend while counting.
	 */
	public function test_window_does_not_extend_while_counting() {
		$rl = $this->limiter();
		$rl->allow( 'retry', 1, 5, 60 );
		$this->now += 30;
		$rl->allow( 'retry', 1, 5, 60 );
		$key = 'wcspr_rl_' . md5( 'retry|1' );
		$this->assertSame( 1060, $this->store[ $key ]['reset'] );
		$this->assertSame( 30, $this->ttls[ $key ] );
	}

	/**
	 * Malformed stored value starts new window.
	 */
	public function test_malformed_stored_value_starts_new_window() {
		$this->store[ 'wcspr_rl_' . md5( 'retry|1' ) ] = 'garbage';
		$this->assertTrue( $this->limiter()->allow( 'retry', 1, 1, 60 ) );
	}

	/**
	 * Invalid limit throws.
	 */
	public function test_invalid_limit_throws() {
		$this->expectException( \InvalidArgumentException::class );
		$this->limiter()->allow( 'retry', 1, 0, 60 );
	}

	/**
	 * Invalid window throws.
	 */
	public function test_invalid_window_throws() {
		$this->expectException( \InvalidArgumentException::class );
		$this->limiter()->allow( 'retry', 1, 1, 0 );
	}
}
