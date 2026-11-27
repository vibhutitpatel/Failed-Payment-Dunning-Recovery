<?php
/**
 * Requirements notice tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Admin\RequirementsNotice;
use SmartPaymentRecovery\Core\Requirements;
use SmartPaymentRecovery\Tests\Unit\Support\FakeEnvironment;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers hook registration, capability gating and output.
 */
class RequirementsNoticeTest extends TestCase {

	/**
	 * Build a notice around a real gate with a fake environment.
	 *
	 * @param array $env Environment overrides.
	 * @return RequirementsNotice
	 */
	private function notice( array $env ): RequirementsNotice {
		return new RequirementsNotice( new Requirements( new FakeEnvironment( $env ) ) );
	}

	/**
	 * Registers on admin_notices.
	 */
	public function test_registers_admin_notices_hook() {
		$notice = $this->notice( array() );
		$notice->register();

		$this->assertNotFalse( has_action( 'admin_notices', array( $notice, 'render' ) ) );
	}

	/**
	 * Hard failures render as errors, soft as warnings, each escaped inside its own notice.
	 */
	public function test_renders_error_and_warning_escaped() {
		Functions\when( 'current_user_can' )->justReturn( true );
		// Real escaping, so removing esc_html from the notice would fail this test.
		Functions\when( 'esc_html' )->alias( 'htmlspecialchars' );
		Functions\when( 'esc_attr' )->alias( 'htmlspecialchars' );

		$notice = $this->notice(
			array(
				'php' => '7.3.0<script>alert(1)</script>',
				'wcs' => false,
			)
		);

		ob_start();
		$notice->render();
		$html = ob_get_clean();

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertMatchesRegularExpression(
			'#<div class="notice notice-error"><p>[^<]*PHP 7\.3\.0&lt;script&gt;alert\(1\)&lt;/script&gt;[^<]*</p></div>#',
			$html
		);
		$this->assertMatchesRegularExpression(
			'#<div class="notice notice-warning"><p>WooCommerce Subscriptions was not detected[^<]*</p></div>#',
			$html
		);
		$this->assertSame( 1, substr_count( $html, 'notice-error' ) );
		$this->assertSame( 1, substr_count( $html, 'notice-warning' ) );
	}

	/**
	 * Nothing is shown when all requirements are met.
	 */
	public function test_outputs_nothing_when_all_met() {
		Functions\when( 'current_user_can' )->justReturn( true );

		$notice = $this->notice( array() );

		ob_start();
		$notice->render();
		$html = ob_get_clean();

		$this->assertSame( '', $html );
	}

	/**
	 * Users without activate_plugins see nothing.
	 */
	public function test_outputs_nothing_without_capability() {
		Functions\expect( 'current_user_can' )->once()->with( 'activate_plugins' )->andReturn( false );

		$notice = $this->notice(
			array(
				'wc'  => null,
				'wcs' => false,
			)
		);

		ob_start();
		$notice->render();
		$html = ob_get_clean();

		$this->assertSame( '', $html );
	}
}
