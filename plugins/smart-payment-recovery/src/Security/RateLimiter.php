<?php
/**
 * Fixed-window rate limiter.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Security;

/**
 * Transient-backed fixed-window limiter for manual actions. Best effort: not atomic under
 * concurrent requests, so it throttles abuse but is not a correctness guard (use DB locks for that).
 */
final class RateLimiter {

	/**
	 * Clock returning a Unix timestamp.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param callable|null $now Optional clock, for tests.
	 */
	public function __construct( ?callable $now = null ) {
		$this->now = $now ?? 'time';
	}

	/**
	 * Count one attempt and report whether it is within the limit.
	 *
	 * @param string $action         Action name.
	 * @param int    $user_id        User id.
	 * @param int    $limit          Max attempts per window.
	 * @param int    $window_seconds Window length.
	 * @return bool True when allowed.
	 * @throws \InvalidArgumentException When limit or window is below 1.
	 */
	public function allow( string $action, int $user_id, int $limit, int $window_seconds ): bool {
		if ( $limit < 1 || $window_seconds < 1 ) {
			throw new \InvalidArgumentException( 'Rate limit and window must be at least 1.' );
		}

		$now    = (int) call_user_func( $this->now );
		$key    = 'wcspr_rl_' . md5( $action . '|' . $user_id );
		$state  = get_transient( $key );
		$active = is_array( $state )
			&& isset( $state['count'], $state['reset'] )
			&& is_int( $state['count'] )
			&& is_int( $state['reset'] )
			&& $state['reset'] > $now;

		if ( ! $active ) {
			$state = array(
				'count' => 0,
				'reset' => $now + $window_seconds,
			);
		}

		if ( $state['count'] >= $limit ) {
			return false;
		}

		++$state['count'];
		set_transient( $key, $state, max( 1, $state['reset'] - $now ) );
		return true;
	}
}
