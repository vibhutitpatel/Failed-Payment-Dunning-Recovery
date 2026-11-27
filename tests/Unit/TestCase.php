<?php
/**
 * Base class for unit tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit;

use Brain\Monkey;
use Yoast\PHPUnitPolyfills\TestCases\TestCase as PolyfillTestCase;

/**
 * Sets up Brain Monkey and stubs the common i18n and escaping functions.
 */
abstract class TestCase extends PolyfillTestCase {

	/**
	 * Start Brain Monkey and stub pass-through helpers.
	 */
	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		Monkey\Functions\stubTranslationFunctions();
		Monkey\Functions\stubEscapeFunctions();
	}

	/**
	 * Tear down Brain Monkey.
	 */
	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}
}
