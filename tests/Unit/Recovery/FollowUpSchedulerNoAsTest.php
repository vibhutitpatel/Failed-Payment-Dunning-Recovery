<?php
/**
 * FollowUpScheduler behaviour when Action Scheduler is not loaded.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Recovery;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Admin\Settings;
use SmartPaymentRecovery\Database\AuditRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Recovery\FollowUpScheduler;
use SmartPaymentRecovery\Recovery\StateCheck;
use SmartPaymentRecovery\Security\Redactor;
use SmartPaymentRecovery\Tests\Unit\Support\InMemoryRecoveryDb;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Runs in its own process so that no earlier test has defined the as_* functions.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class FollowUpSchedulerNoAsTest extends TestCase {

	/**
	 * Without Action Scheduler, one error is logged per request and nothing is scheduled.
	 */
	public function test_missing_action_scheduler_logs_once_and_schedules_nothing() {
		Functions\when( 'get_option' )->justReturn( array() );

		$db            = new InMemoryRecoveryDb();
		$logger        = new RecordingLogger();
		$db->events[1] = array(
			'id'               => 1,
			'subscription_id'  => 11,
			'renewal_order_id' => 22,
			'status'           => 'pending',
			'detected_at'      => gmdate( 'Y-m-d H:i:s' ),
			'recovered_at'     => null,
		);
		$scheduler     = new FollowUpScheduler(
			new EventRepository( $db->db(), $logger ),
			new AuditRepository( $db->db(), $logger, new Redactor() ),
			new Settings(),
			new StateCheck( $logger ),
			$logger
		);

		$scheduler->on_detected( 1, true );
		$scheduler->on_detected( 1, true );
		$scheduler->on_recovered( 1 );

		$this->assertFalse( function_exists( 'as_schedule_single_action' ) );
		$this->assertCount( 1, $logger->at( 'error' ) );
		$this->assertSame( array(), $db->recorder->executed, 'No query ran.' );
	}
}
