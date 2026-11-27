<?php
/**
 * Proves the boot decision does not translate.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\Requirements;
use SmartPaymentRecovery\Tests\Unit\Support\FakeEnvironment;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Translation functions are not stubbed here, so expectations on them are meaningful.
 */
class RequirementsTranslationTest extends TestCase {

	/**
	 * Start Brain Monkey without translation stubs.
	 */
	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
	}

	/**
	 * Tear down Brain Monkey.
	 */
	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}

	/**
	 * Hard failures on plugins_loaded must not trigger just-in-time textdomain loading.
	 */
	public function test_can_boot_calls_no_translation_function() {
		Functions\expect( '__' )->never();
		Functions\expect( '_x' )->never();
		Functions\expect( 'esc_html__' )->never();

		$requirements = new Requirements(
			new FakeEnvironment(
				array(
					'php' => '7.3.0',
					'wp'  => '6.0',
					'wc'  => null,
				)
			)
		);

		$this->assertFalse( $requirements->can_boot() );
		$this->assertFalse( $requirements->can_boot() );
	}
}
