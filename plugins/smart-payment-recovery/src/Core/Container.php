<?php
/**
 * Minimal service container.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * Holds service factories and builds each service once.
 */
final class Container {

	/**
	 * Factories keyed by service id.
	 *
	 * @var array<string, callable>
	 */
	private $factories = array();

	/**
	 * Built instances keyed by service id.
	 *
	 * @var array<string, object>
	 */
	private $instances = array();

	/**
	 * Ids currently being built, used to detect cycles.
	 *
	 * @var array<string, bool>
	 */
	private $resolving = array();

	/**
	 * Define a service. The factory receives the container and runs at most once.
	 *
	 * @param string   $id      Service id.
	 * @param callable $factory Factory returning the service object.
	 * @return void
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Whether a service is defined.
	 *
	 * @param string $id Service id.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] ) || isset( $this->instances[ $id ] );
	}

	/**
	 * Get a service, building it on first use.
	 *
	 * @param string $id Service id.
	 * @return object
	 *
	 * @throws \OutOfBoundsException When the id is not defined.
	 * @throws \LogicException       When the service depends on itself, directly or indirectly.
	 */
	public function get( string $id ): object {
		if ( isset( $this->instances[ $id ] ) ) {
			return $this->instances[ $id ];
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new \OutOfBoundsException( sprintf( 'Unknown service id "%s".', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer message, never rendered as HTML.
		}

		if ( isset( $this->resolving[ $id ] ) ) {
			throw new \LogicException( sprintf( 'Circular dependency detected while building service "%s".', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer message, never rendered as HTML.
		}

		$this->resolving[ $id ] = true;

		try {
			$instance = ( $this->factories[ $id ] )( $this );
		} finally {
			unset( $this->resolving[ $id ] );
		}

		$this->instances[ $id ] = $instance;

		return $instance;
	}
}
