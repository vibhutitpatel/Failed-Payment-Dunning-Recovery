<?php
/**
 * Activator tests.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Tests install a fake wpdb global.

namespace SmartPaymentRecovery\Tests\Unit\Core;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\Activator;
use SmartPaymentRecovery\Database\Schema;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers single-site, network and batching branches plus blog restore on failure.
 */
class ActivatorTest extends TestCase {

	/**
	 * Ordered record of calls: "provision", "switch:ID", "restore".
	 *
	 * @var string[]
	 */
	private $events = array();

	/**
	 * Arguments passed to each get_sites() call.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $site_queries = array();

	/**
	 * Previous wpdb global.
	 *
	 * @var mixed
	 */
	private $old_wpdb;

	/**
	 * Set up stubs. get_option reporting the current version makes provisioning a recorded no-op.
	 */
	protected function set_up() {
		parent::set_up();
		$this->events       = array();
		$this->site_queries = array();
		$this->old_wpdb     = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']    = \Mockery::mock( 'wpdb' );

		Functions\when( 'get_option' )->alias(
			function ( $name = '', $fallback = false ) {
				if ( Schema::OPTION !== $name ) {
					return $fallback;
				}
				$this->events[] = 'provision';
				return Schema::VERSION;
			}
		);
		// With no support role present, Capabilities::grant() calls add_role once; that is the 'grant' marker.
		Functions\when( 'get_role' )->justReturn( null );
		Functions\when( 'add_role' )->alias(
			function () {
				$this->events[] = 'grant';
				return null;
			}
		);
		Functions\when( 'switch_to_blog' )->alias(
			function ( $id ) {
				$this->events[] = 'switch:' . $id;
				return true;
			}
		);
		Functions\when( 'restore_current_blog' )->alias(
			function () {
				$this->events[] = 'restore';
				return true;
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
	 * Make get_sites() return pages of ids.
	 *
	 * @param array<int, int[]> $pages Pages returned in order; later calls return an empty array.
	 */
	private function sites_pages( array $pages ): void {
		Functions\when( 'get_sites' )->alias(
			function ( $args ) use ( &$pages ) {
				$this->site_queries[] = $args;
				return (array) array_shift( $pages );
			}
		);
	}

	/**
	 * Single-site install provisions only the current site.
	 */
	public function test_single_site_provisions_current_site_only() {
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\expect( 'get_sites' )->never();

		Activator::activate( true );

		$this->assertSame( array( 'provision', 'grant' ), $this->events );
	}

	/**
	 * Multisite activated for one site only provisions the current site.
	 */
	public function test_multisite_not_network_wide_provisions_current_site_only() {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\expect( 'get_sites' )->never();

		Activator::activate( false );

		$this->assertSame( array( 'provision', 'grant' ), $this->events );
	}

	/**
	 * Network activation switches to every site and restores after each.
	 */
	public function test_network_activation_visits_each_site() {
		Functions\when( 'is_multisite' )->justReturn( true );
		$this->sites_pages( array( array( 1, 5, 9 ) ) );

		Activator::activate( true );

		$this->assertSame(
			array( 'switch:1', 'provision', 'grant', 'restore', 'switch:5', 'provision', 'grant', 'restore', 'switch:9', 'provision', 'grant', 'restore' ),
			$this->events
		);
		$this->assertCount( 1, $this->site_queries );
		$this->assertSame( 'ids', $this->site_queries[0]['fields'] );
		$this->assertSame( 100, $this->site_queries[0]['number'] );
		$this->assertSame( 0, $this->site_queries[0]['offset'] );
	}

	/**
	 * Exactly 100 sites: a second (empty) page is requested, nothing is visited twice.
	 */
	public function test_exactly_one_full_batch_requests_a_second_empty_page() {
		Functions\when( 'is_multisite' )->justReturn( true );
		$this->sites_pages( array( range( 1, 100 ) ) );

		Activator::activate( true );

		$this->assertCount( 2, $this->site_queries );
		$this->assertSame( 0, $this->site_queries[0]['offset'] );
		$this->assertSame( 100, $this->site_queries[1]['offset'] );
		$this->assertCount(
			100,
			array_filter(
				$this->events,
				static function ( $e ) {
					return 0 === strpos( $e, 'switch:' );
				}
			)
		);
		$this->assertCount( 100, array_keys( $this->events, 'restore', true ) );
	}

	/**
	 * 101 sites: two pages, the second holding the last site, and no third request.
	 */
	public function test_101_sites_use_two_pages() {
		Functions\when( 'is_multisite' )->justReturn( true );
		$this->sites_pages( array( range( 1, 100 ), array( 101 ) ) );

		Activator::activate( true );

		$this->assertCount( 2, $this->site_queries );
		$this->assertSame( 100, $this->site_queries[1]['offset'] );
		$this->assertCount( 101, array_keys( $this->events, 'restore', true ) );
		$this->assertSame( 'switch:101', $this->events[ count( $this->events ) - 4 ] );
	}

	/**
	 * Fewer than a full page stops after one request.
	 */
	public function test_partial_page_stops_after_one_request() {
		Functions\when( 'is_multisite' )->justReturn( true );
		$this->sites_pages( array( range( 1, 99 ) ) );

		Activator::activate( true );

		$this->assertCount( 1, $this->site_queries );
	}

	/**
	 * The blog is restored even when provisioning throws, and the exception propagates.
	 */
	public function test_restores_blog_when_provisioning_throws() {
		Functions\when( 'get_option' )->alias(
			function () {
				$this->events[] = 'provision';
				throw new \RuntimeException( 'boom' );
			}
		);

		try {
			Activator::activate_site( 4 );
			$this->fail( 'Exception was swallowed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}

		$this->assertSame( array( 'switch:4', 'provision', 'restore' ), $this->events );
	}
}
