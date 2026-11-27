<?php
/**
 * Uninstaller tests.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Tests install a fake wpdb global.

namespace SmartPaymentRecovery\Tests\Unit;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\Uninstaller;
use SmartPaymentRecovery\Database\Schema;
use SmartPaymentRecovery\Tests\Unit\Support\FakeRoleNames;
use SmartPaymentRecovery\Tests\Unit\Support\FakeWpdb;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;

/**
 * Data is kept unless the site opted in.
 */
class UninstallTest extends TestCase {

	/**
	 * Recorded events.
	 *
	 * @var string[]
	 */
	private $events = array();

	/**
	 * Queries sent to wpdb.
	 *
	 * @var string[]
	 */
	private $queries = array();

	/**
	 * Settings by blog id.
	 *
	 * @var array<int, mixed>
	 */
	private $settings = array();

	/**
	 * Current blog.
	 *
	 * @var int
	 */
	private $blog = 1;

	/**
	 * Previous wpdb.
	 *
	 * @var mixed
	 */
	private $old_wpdb;

	/**
	 * Stubs.
	 */
	protected function set_up() {
		parent::set_up();
		$this->events   = array();
		$this->queries  = array();
		$this->settings = array( 1 => array() );
		$this->blog     = 1;
		$this->old_wpdb = $GLOBALS['wpdb'] ?? null;

		$GLOBALS['wpdb'] = new FakeWpdb( array( $this, 'record_query' ) );

		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return 'wcspr_settings' === $name ? ( $this->settings[ $this->blog ] ?? array() ) : $fallback;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				$this->events[] = 'delete_option:' . $name;
			}
		);
		Functions\when( 'wp_roles' )->alias(
			function () {
				return new FakeRoleNames( array() );
			}
		);
		Functions\when( 'get_role' )->justReturn( null );
		Functions\when( 'remove_role' )->alias(
			function ( $name ) {
				$this->events[] = 'remove_role:' . $name;
			}
		);
		Functions\when( 'switch_to_blog' )->alias(
			function ( $id ) {
				$this->events[] = 'switch:' . $id;
				$this->blog     = $id;
			}
		);
		Functions\when( 'restore_current_blog' )->alias(
			function () {
				$this->events[] = 'restore';
			}
		);
	}

	/**
	 * Restore wpdb.
	 */
	protected function tear_down() {
		if ( null === $this->old_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->old_wpdb;
		}
		parent::tear_down();
	}

	/**
	 * Called by the fake wpdb.
	 *
	 * @param string $query SQL.
	 */
	public function record_query( string $query ): void {
		$this->queries[] = $query;
		$this->events[]  = 'query';
	}

	/**
	 * Default keeps data but still revokes.
	 */
	public function test_keeps_data_by_default() {
		Uninstaller::run();

		$this->assertSame( array( 'remove_role:wcspr_support' ), $this->events );
		$this->assertSame( array(), $this->queries );
	}

	/**
	 * Falsy-looking strings do not count as opt-in.
	 */
	public function test_empty_string_is_not_opt_in() {
		$this->settings[1] = array( 'delete_data_on_uninstall' => '' );
		Uninstaller::run();
		$this->assertSame( array(), $this->queries );
	}

	/**
	 * Stray strings such as "no" or "yes" never trigger deletion; true does.
	 */
	public function test_stray_strings_never_opt_in_to_deletion() {
		foreach ( array( 'no', 'yes', 'false', '0', 1 ) as $value ) {
			$this->queries     = array();
			$this->settings[1] = array( 'delete_data_on_uninstall' => $value );
			Uninstaller::run();
			$this->assertSame( array(), $this->queries, var_export( $value, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		}

		$this->settings[1] = array( 'delete_data_on_uninstall' => true );
		Uninstaller::run();
		$this->assertNotSame( array(), $this->queries );
	}

	/**
	 * Opt-in drops tables and deletes options.
	 */
	public function test_drops_tables_when_opted_in() {
		$this->settings[1] = array( 'delete_data_on_uninstall' => true );

		Uninstaller::run();

		$this->assertSame( 'remove_role:wcspr_support', $this->events[0] );
		$this->assertContains( 'delete_option:wcspr_settings', $this->events );
		$this->assertContains( 'delete_option:wcspr_db_version', $this->events );
		$this->assertContains( 'DROP TABLE IF EXISTS `wp_wcspr_events`', $this->queries );
		$this->assertCount( 5 + 3, $this->queries );
		$this->assertStringContainsString( "LIKE 'wcspr\\_%' AND", $this->queries[5] );
		$this->assertStringContainsString( "LIKE '\\_transient\\_wcspr\\_%'", $this->queries[6] );
		$this->assertStringContainsString( "LIKE '\\_transient\\_timeout\\_wcspr\\_%'", $this->queries[7] );
	}

	/**
	 * Only the five Schema tables are ever dropped.
	 */
	public function test_uninstall_never_drops_unlisted_tables() {
		$this->settings[1] = array( 'delete_data_on_uninstall' => true );

		Uninstaller::run();

		$allowed = Schema::table_names( 'wp_' );
		$drops   = array_values(
			array_filter(
				$this->queries,
				static function ( $q ) {
					return 0 === strpos( $q, 'DROP' );
				}
			)
		);
		$this->assertCount( 5, $drops );
		foreach ( $drops as $q ) {
			$this->assertSame( 1, preg_match( '/^DROP TABLE IF EXISTS `([^`]+)`$/', $q, $m ) );
			$this->assertContains( $m[1], $allowed );
		}
	}

	/**
	 * Multisite: per site decision from that site's own settings.
	 */
	public function test_uninstall_multisite_runs_per_site() {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->alias(
			static function () {
				static $calls = 0;
				return 0 === $calls++ ? array( 1, 2 ) : array();
			}
		);
		$this->settings = array(
			1 => array( 'delete_data_on_uninstall' => true ),
			2 => array(),
		);

		Uninstaller::run();

		$this->assertSame(
			array(
				'switch:1',
				'remove_role:wcspr_support',
				'delete_option:wcspr_settings',
				'delete_option:wcspr_db_version',
			),
			array_slice(
				array_values(
					array_filter(
						$this->events,
						static function ( $e ) {
							return 'query' !== $e; }
					)
				),
				0,
				4
			)
		);
		$tail = array_slice( $this->events, -4 );
		$this->assertSame( array( 'restore', 'switch:2', 'remove_role:wcspr_support', 'restore' ), $tail );
		$this->assertCount( 8, $this->queries );
	}

	/**
	 * Every option and transient delete excludes the wcspr_pro_ prefix.
	 */
	public function test_uninstall_keeps_pro_options() {
		$this->settings[1] = array( 'delete_data_on_uninstall' => true );

		Uninstaller::run();

		$deletes = array_values(
			array_filter(
				$this->queries,
				static function ( $q ) {
					return 0 === strpos( $q, 'DELETE' );
				}
			)
		);
		$this->assertCount( 3, $deletes );
		$this->assertStringContainsString( "NOT LIKE 'wcspr\\_pro\\_%'", $deletes[0] );
		$this->assertStringContainsString( "NOT LIKE '\\_transient\\_wcspr\\_pro\\_%'", $deletes[1] );
		$this->assertStringContainsString( "NOT LIKE '\\_transient\\_timeout\\_wcspr\\_pro\\_%'", $deletes[2] );
	}

	/**
	 * A failed DROP is logged with table and error, and the remaining work continues.
	 */
	public function test_failed_drop_is_logged_and_continues() {
		$this->settings[1]            = array( 'delete_data_on_uninstall' => true );
		$GLOBALS['wpdb']->fail_prefix = 'DROP TABLE IF EXISTS `wp_wcspr_events`';
		$logger                       = new RecordingLogger();

		Uninstaller::run( $logger );

		$this->assertCount( 1, $logger->entries );
		$this->assertSame( 'error', $logger->entries[0]['level'] );
		$this->assertSame( 'wp_wcspr_events', $logger->entries[0]['context']['table'] );
		$this->assertSame( 'simulated failure', $logger->entries[0]['context']['error'] );
		$this->assertCount( 5 + 3, $this->queries );
		$this->assertContains( 'delete_option:wcspr_db_version', $this->events );
	}
}
