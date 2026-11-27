<?php
/**
 * Minimal wpdb stand-in that records queries.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Support;

/**
 * Records every query string.
 */
class FakeWpdb {

	/**
	 * Table prefix.
	 *
	 * @var string
	 */
	public $prefix = 'wp_';

	/**
	 * Options table.
	 *
	 * @var string
	 */
	public $options = 'wp_options';

	/**
	 * Last error text.
	 *
	 * @var string
	 */
	public $last_error = '';

	/**
	 * Return false for queries starting with this string.
	 *
	 * @var string|null
	 */
	public $fail_prefix = null;

	/**
	 * Called with each query.
	 *
	 * @var callable
	 */
	private $on_query;

	/**
	 * Constructor.
	 *
	 * @param callable $on_query Receives each query string.
	 */
	public function __construct( callable $on_query ) {
		$this->on_query = $on_query;
	}

	/**
	 * Escape LIKE wildcards.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * Naive prepare that fills each %s in order.
	 *
	 * @param string $query Query.
	 * @param mixed  ...$args Args.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%s/', "'" . addcslashes( $arg, '\\\\$' ) . "'", $query, 1 );
		}

		return $query;
	}

	/**
	 * Record a query.
	 *
	 * @param string $query SQL.
	 * @return int
	 */
	public function query( $query ) {
		( $this->on_query )( $query );

		if ( null !== $this->fail_prefix && 0 === strpos( $query, $this->fail_prefix ) ) {
			$this->last_error = 'simulated failure';
			return false;
		}

		return 1;
	}
}
