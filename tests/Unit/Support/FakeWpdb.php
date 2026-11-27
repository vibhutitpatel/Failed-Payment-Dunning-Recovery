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
	 * Naive prepare for a single %s.
	 *
	 * @param string $query Query.
	 * @param mixed  ...$args Args.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		return str_replace( '%s', "'" . $args[0] . "'", $query );
	}

	/**
	 * Record a query.
	 *
	 * @param string $query SQL.
	 * @return int
	 */
	public function query( $query ) {
		( $this->on_query )( $query );
		return 1;
	}
}
