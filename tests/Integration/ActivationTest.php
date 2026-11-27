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
 * Table creation implicitly commits in MySQL, so tables are dropped explicitly in tear_down().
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
	 * Clean up after each test.
	 */
	public function tear_down() {
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			foreach ( $this->created_blogs as $blog_id ) {
				switch_to_blog( $blog_id );
				$this->reset_current_site();
				restore_current_blog();
			}
		}
		$this->reset_current_site();
		parent::tear_down();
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

		try {
			// Hook SiteInitializer as Plugin::boot() does on a normal request (the plugin may not boot without WooCommerce).
			( new SiteInitializer( array( Activator::class, 'activate_site' ) ) )->register();

			$blog_id               = (int) self::factory()->blog->create();
			$this->created_blogs[] = $blog_id;

			switch_to_blog( $blog_id );
			$this->assertSame( 5, $this->count_tables() );
			$this->assertSame( '1', (string) get_option( Schema::OPTION ) );
			restore_current_blog();
		} finally {
			unset( $sitewide[ $basename ] );
			update_site_option( 'active_sitewide_plugins', $sitewide );
		}
	}
}
