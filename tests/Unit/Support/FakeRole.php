<?php
/**
 * In-memory stand-in for WP_Role.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Support;

/**
 * Records capability changes.
 */
class FakeRole {

	/**
	 * Capabilities.
	 *
	 * @var array<string, bool>
	 */
	public $capabilities;

	/**
	 * Constructor.
	 *
	 * @param array<string, bool> $capabilities Initial capabilities.
	 */
	public function __construct( array $capabilities = array() ) {
		$this->capabilities = $capabilities;
	}

	/**
	 * Add a capability.
	 *
	 * @param string $cap   Capability.
	 * @param bool   $grant Grant flag.
	 */
	public function add_cap( $cap, $grant = true ) {
		$this->capabilities[ $cap ] = $grant;
	}

	/**
	 * Remove a capability.
	 *
	 * @param string $cap Capability.
	 */
	public function remove_cap( $cap ) {
		unset( $this->capabilities[ $cap ] );
	}
}
