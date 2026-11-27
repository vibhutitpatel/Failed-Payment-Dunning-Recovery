<?php
/**
 * Stand-in for WP_Roles.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Support;

/**
 * Returns a fixed role name map.
 */
class FakeRoleNames {

	/**
	 * Names.
	 *
	 * @var array<string, string>
	 */
	private $names;

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $names Role names.
	 */
	public function __construct( array $names ) {
		$this->names = $names;
	}

	/**
	 * Role names.
	 *
	 * @return array<string, string>
	 */
	public function get_names() {
		return $this->names;
	}
}
