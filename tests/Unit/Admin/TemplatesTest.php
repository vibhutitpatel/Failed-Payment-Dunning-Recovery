<?php
/**
 * Admin tab template tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Renders the tab templates with stubbed WordPress functions.
 */
class TemplatesTest extends TestCase {

	/**
	 * Include a template with $args in scope and return its output.
	 *
	 * @param string       $file Template file name in templates/admin/.
	 * @param array<mixed> $args Template arguments.
	 * @return string
	 */
	private function render( string $file, array $args ): string {
		ob_start();
		include WCSPR_PATH . 'templates/admin/' . $file;
		return (string) ob_get_clean();
	}

	/**
	 * The settings tab prints the settings notices itself, before the form, because the page is not under options-general.php.
	 */
	public function test_settings_tab_prints_settings_errors_before_the_form() {
		$calls = array();

		Functions\expect( 'settings_errors' )->once()->withNoArgs()->andReturnUsing(
			static function () use ( &$calls ) {
				$calls[] = 'settings_errors';
			}
		);
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/options.php' );
		foreach ( array( 'settings_fields', 'do_settings_sections', 'submit_button' ) as $fn ) {
			Functions\when( $fn )->alias(
				static function () use ( &$calls, $fn ) {
					$calls[] = $fn;
				}
			);
		}

		$this->render( 'tab-settings.php', array() );

		$this->assertSame( array( 'settings_errors', 'settings_fields', 'do_settings_sections', 'submit_button' ), $calls );
	}
}
