<?php
/**
 * Activation and migration integration tests (WordPress test suite).
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Integration;

use SmartPaymentRecovery\Core\Activator;
use SmartPaymentRecovery\Database\Schema;
use SmartPaymentRecovery\Database\SiteInitializer;

/**
 * Creates real tables, so it needs WP_TESTS_DIR; the base class skips otherwise.
 *
 * WP_UnitTestCase::start_transaction() (run from set_up) adds 'query' filters that rewrite CREATE TABLE to
 * CREATE TEMPORARY TABLE and DROP TABLE to DROP TEMPORARY TABLE. SHOW TABLES does not list temporary tables,
 * so the Migrator would report every table missing. set_up() removes both filters, as WooCommerce's own tests
 * do. Real table creation implicitly commits in MySQL, so tear_down() drops the tables and deletes the sites
 * this test created.
 */
class ActivationTest extends IntegrationTestCase {

	/**
	 * Blog ids created by a test.
	 *
	 * @var int[]
	 */
	private $created_blogs = array();

	/**
	 * Drop plugin tables and options for the current site.
	 */
	private function reset_current_site(): void {
		global $wpdb;

		foreach ( Schema::table_names( $wpdb->prefix ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from the Schema allow-list.
		}
		delete_option( Schema::OPTION );
	}

	/**
	 * Count existing plugin tables for the current site.
	 *
	 * @return int
	 */
	private function count_tables(): int {
		global $wpdb;

		$count = 0;
		foreach ( Schema::table_names( $wpdb->prefix ) as $table ) {
			if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Create real tables instead of temporary ones.
	 *
	 * Public to match WP_UnitTestCase::set_up(), which this class extends when WordPress is loaded.
	 * Filter method names verified in wordpress-develop trunk tests/phpunit/includes/abstract-testcase.php
	 * (start_transaction() L756-757, _create_temporary_tables() L779, _drop_temporary_tables() L792).
	 */
	public function set_up() {
		parent::set_up();
		$this->created_blogs = array();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Clean up after each test: plugin tables, then the sites this test created (their core tables are real too).
	 */
	public function tear_down() {
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			foreach ( $this->created_blogs as $blog_id ) {
				switch_to_blog( $blog_id );
				$this->reset_current_site();
				restore_current_blog();
				wp_delete_site( $blog_id );
			}
		}
		$this->created_blogs = array();
		$this->reset_current_site();
		parent::tear_down();
	}

	/**
	 * Whether a SiteInitializer is already hooked to wp_initialize_site (the plugin booted with WooCommerce loaded).
	 *
	 * @return bool
	 */
	private function site_initializer_hooked(): bool {
		global $wp_filter;

		if ( ! isset( $wp_filter['wp_initialize_site'] ) ) {
			return false;
		}

		foreach ( $wp_filter['wp_initialize_site']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof SiteInitializer ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Single-site activation creates five tables and stores the version.
	 */
	public function test_single_site_activation_creates_tables() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single-site test.' );
		}

		$this->reset_current_site();
		Activator::activate( false );

		$this->assertSame( 5, $this->count_tables() );
		$this->assertSame( '1', (string) get_option( Schema::OPTION ) );
	}

	/**
	 * Network activation creates tables on every site.
	 */
	public function test_network_activation_creates_tables_on_each_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs WP_TESTS_MULTISITE=1.' );
		}

		$first  = (int) self::factory()->blog->create();
		$second = (int) self::factory()->blog->create();

		$this->created_blogs = array( $first, $second );

		Activator::activate( true );

		foreach ( $this->created_blogs as $blog_id ) {
			switch_to_blog( $blog_id );
			$this->assertSame( 5, $this->count_tables(), "Site $blog_id is missing tables." );
			$this->assertSame( '1', (string) get_option( Schema::OPTION ) );
			restore_current_blog();
		}
	}

	/**
	 * A site created after network activation is provisioned through wp_initialize_site.
	 */
	public function test_site_created_after_activation_gets_tables() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs WP_TESTS_MULTISITE=1.' );
		}

		$basename = plugin_basename( WCSPR_FILE );
		$sitewide = (array) get_site_option( 'active_sitewide_plugins', array() );

		$sitewide[ $basename ] = time();
		update_site_option( 'active_sitewide_plugins', $sitewide );

		// Hook SiteInitializer as Plugin::boot() does, unless the plugin already booted (WC_PLUGIN_FILE set) and
		// hooked its own, which would provision the new site twice.
		$initializer = null;
		if ( ! $this->site_initializer_hooked() ) {
			$initializer = new SiteInitializer( array( Activator::class, 'activate_site' ) );
			$initializer->register();
		}

		try {

			$blog_id               = (int) self::factory()->blog->create();
			$this->created_blogs[] = $blog_id;

			switch_to_blog( $blog_id );
			$this->assertSame( 5, $this->count_tables() );
			$this->assertSame( '1', (string) get_option( Schema::OPTION ) );
			restore_current_blog();
		} finally {
			if ( null !== $initializer ) {
				remove_action( 'wp_initialize_site', array( $initializer, 'on_new_site' ), 10 );
			}
			unset( $sitewide[ $basename ] );
			update_site_option( 'active_sitewide_plugins', $sitewide );
		}
	}
}
