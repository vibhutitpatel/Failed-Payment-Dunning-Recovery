<?php
/**
 * Deactivator tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Core;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\Deactivator;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Unschedules work and keeps data.
 */
class DeactivatorTest extends TestCase {

	/**
	 * Events.
	 *
	 * @var string[]
	 */
	private $events = array();

	/**
	 * Stubs.
	 */
	protected function set_up() {
		parent::set_up();
		$this->events = array();
		Functions\when( 'as_unschedule_all_actions' )->alias(
			function ( $hook, $args, $group ) {
				$this->events[] = 'as:' . wp_json_encode( $hook ) . ':' . count( $args ) . ':' . $group;
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook ) {
				$this->events[] = 'cron:' . $hook;
			}
		);
		Functions\when( 'switch_to_blog' )->alias(
			function ( $id ) {
				$this->events[] = 'switch:' . $id;
			}
		);
		Functions\when( 'restore_current_blog' )->alias(
			function () {
				$this->events[] = 'restore';
			}
		);
	}

	/**
	 * Single site.
	 */
	public function test_unschedules_group_and_cron() {
		Functions\when( 'is_multisite' )->justReturn( false );

		Deactivator::deactivate( true );

		$this->assertSame( array( 'as:"":0:wcspr', 'cron:wcspr_cleanup' ), $this->events );
	}

	/**
	 * Network deactivation repeats per site.
	 */
	public function test_network_deactivation_runs_per_site() {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->alias(
			static function () {
				static $calls = 0;
				return 0 === $calls++ ? array( 3, 4 ) : array();
			}
		);

		Deactivator::deactivate( true );

		$this->assertSame(
			array( 'switch:3', 'as:"":0:wcspr', 'cron:wcspr_cleanup', 'restore', 'switch:4', 'as:"":0:wcspr', 'cron:wcspr_cleanup', 'restore' ),
			$this->events
		);
	}
}
