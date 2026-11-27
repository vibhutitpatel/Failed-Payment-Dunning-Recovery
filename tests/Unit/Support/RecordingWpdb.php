<?php
/**
 * Recording wpdb double for repository tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Support;

/**
 * Wraps a Mockery wpdb. prepare() really substitutes %d and %s, every executed statement is recorded,
 * and each method can be scripted with a responder.
 */
final class RecordingWpdb {

	/**
	 * Executed statements, as [method, sql] pairs, in order.
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	public $executed = array();

	/**
	 * Templates passed to prepare(), before substitution.
	 *
	 * @var string[]
	 */
	public $templates = array();

	/**
	 * Arguments passed to wpdb::insert() as [table, data, formats].
	 *
	 * @var array<int, array<int, mixed>>
	 */
	public $inserts = array();

	/**
	 * Responders keyed by method name. Each receives the SQL (insert receives the table) and returns the result.
	 *
	 * @var array<string, callable>
	 */
	private $responders = array();

	/**
	 * The wpdb mock.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $mock;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->mock             = \Mockery::mock( 'wpdb' );
		$this->mock->prefix     = 'wp_';
		$this->mock->options    = 'wp_options';
		$this->mock->last_error = '';
		$this->mock->insert_id  = 0;

		$this->mock->shouldReceive( 'esc_like' )->andReturnUsing(
			static function ( $text ) {
				return addcslashes( $text, '_%\\' );
			}
		);
		$this->mock->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $query, ...$args ) {
				$this->templates[] = $query;
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$args = array_values( $args );
				$i    = 0;

				return preg_replace_callback(
					'/%([ds])/',
					static function ( $m ) use ( &$i, $args ) {
						$value = $args[ $i++ ];
						return 'd' === $m[1] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
					},
					$query
				);
			}
		);

		foreach ( array( 'query', 'get_var', 'get_row', 'get_results' ) as $method ) {
			$this->mock->shouldReceive( $method )->andReturnUsing(
				function ( $sql ) use ( $method ) {
					$this->executed[] = array( $method, $sql );
					return $this->respond( $method, $sql );
				}
			);
		}

		$this->mock->shouldReceive( 'insert' )->andReturnUsing(
			function ( $table, $data, $formats = null ) {
				$this->inserts[]  = array( $table, $data, $formats );
				$this->executed[] = array( 'insert', $table );
				return $this->respond( 'insert', $table, $data );
			}
		);
	}

	/**
	 * The wpdb mock to pass to a repository.
	 *
	 * @return \Mockery\MockInterface
	 */
	public function db() {
		return $this->mock;
	}

	/**
	 * Script a method.
	 *
	 * @param string   $method   query, get_var, get_row, get_results or insert.
	 * @param callable $callback Receives the SQL; returns the method result.
	 * @return void
	 */
	public function on( string $method, callable $callback ): void {
		$this->responders[ $method ] = $callback;
	}

	/**
	 * Set last_error.
	 *
	 * @param string $error Error text.
	 * @return void
	 */
	public function fail_with( string $error ): void {
		$this->mock->last_error = $error;
	}

	/**
	 * Executed SQL for a method.
	 *
	 * @param string $method Method name.
	 * @return string[]
	 */
	public function sql( string $method ): array {
		$out = array();
		foreach ( $this->executed as $entry ) {
			if ( $entry[0] === $method ) {
				$out[] = $entry[1];
			}
		}

		return $out;
	}

	/**
	 * Run the responder for a method.
	 *
	 * @param string $method Method.
	 * @param string $sql    SQL or table.
	 * @param mixed  $extra  Extra argument.
	 * @return mixed
	 */
	private function respond( string $method, string $sql, $extra = null ) {
		if ( ! isset( $this->responders[ $method ] ) ) {
			return in_array( $method, array( 'query', 'insert' ), true ) ? 1 : ( 'get_results' === $method ? array() : null );
		}

		return ( $this->responders[ $method ] )( $sql, $extra );
	}
}
