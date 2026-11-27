<?php
/**
 * Admin tab template tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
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

	/**
	 * A list table double that records calls and can fail while loading rows.
	 *
	 * @param bool $fail Whether prepare_items() throws.
	 * @return object
	 */
	private function table( bool $fail ) {
		return new class( $fail ) {
			/**
			 * Calls in order.
			 *
			 * @var string[]
			 */
			public $calls = array();

			/**
			 * Whether prepare_items() throws.
			 *
			 * @var bool
			 */
			private $fail;

			/**
			 * Constructor.
			 *
			 * @param bool $fail Whether prepare_items() throws.
			 */
			public function __construct( bool $fail ) {
				$this->fail = $fail;
			}

			/**
			 * Load rows.
			 *
			 * @throws \RuntimeException When configured to fail.
			 */
			public function prepare_items() {
				$this->calls[] = 'prepare_items';
				if ( $this->fail ) {
					throw new \RuntimeException( 'Log query failed on table wp_wcspr_log.' );
				}
			}

			/**
			 * Search box.
			 */
			public function search_box() {
				$this->calls[] = 'search_box';
			}

			/**
			 * Display.
			 */
			public function display() {
				$this->calls[] = 'display';
				echo '<table class="wp-list-table"></table>';
			}
		};
	}

	/**
	 * The logs tab loads the rows before showing the table.
	 */
	public function test_logs_tab_prepares_items_then_displays() {
		$table  = $this->table( false );
		$logger = new RecordingLogger();

		$output = $this->render(
			'tab-logs.php',
			array(
				'table'  => $table,
				'logger' => $logger,
			)
		);

		$this->assertSame( array( 'prepare_items', 'search_box', 'display' ), $table->calls );
		$this->assertStringContainsString( 'wp-list-table', $output );
		$this->assertStringNotContainsString( 'notice-error', $output );
		$this->assertSame( array(), $logger->entries );
	}

	/**
	 * A failed log query shows an inline error instead of an empty table, and is logged through the fallback logger.
	 */
	public function test_logs_tab_shows_error_when_logs_cannot_load() {
		$table  = $this->table( true );
		$logger = new RecordingLogger();

		$output = $this->render(
			'tab-logs.php',
			array(
				'table'  => $table,
				'logger' => $logger,
			)
		);

		$this->assertSame( array( 'prepare_items' ), $table->calls );
		$this->assertStringContainsString( '<div class="notice notice-error inline"><p>Logs could not be loaded.</p></div>', $output );
		$this->assertStringNotContainsString( 'wp-list-table', $output );
		$this->assertStringNotContainsString( 'No log entries found.', $output );
		$errors = $logger->at( 'error' );
		$this->assertCount( 1, $errors );
		$this->assertSame( 'Logs could not be loaded.', $errors[0]['message'] );
		$this->assertSame( 'Log query failed on table wp_wcspr_log.', $errors[0]['context']['error'] );
	}
}
