<?php
/**
 * WcsListener behaviour when WooCommerce Subscriptions is not loaded.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Detection;

use SmartPaymentRecovery\Database\AttemptRepository;
use SmartPaymentRecovery\Database\AuditRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Detection\EventFactory;
use SmartPaymentRecovery\Detection\WcsListener;
use SmartPaymentRecovery\Security\Redactor;
use SmartPaymentRecovery\Tests\Unit\Support\InMemoryRecoveryDb;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Runs in its own process so that no earlier test has defined wcs_order_contains_renewal().
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WcsListenerNoWcsTest extends TestCase {

	/**
	 * Without the WCS functions at fire time, handlers do nothing and log nothing.
	 */
	public function test_handlers_noop_without_wcs_functions() {
		$db       = new InMemoryRecoveryDb();
		$logger   = new RecordingLogger();
		$redactor = new Redactor();
		$listener = new WcsListener(
			new EventRepository( $db->db(), $logger ),
			new AttemptRepository( $db->db(), $logger ),
			new AuditRepository( $db->db(), $logger, $redactor ),
			new EventFactory( $redactor ),
			$logger
		);

		$listener->on_renewal_failed( new \stdClass(), new \stdClass() );
		$listener->on_renewal_complete( new \stdClass(), new \stdClass() );

		$this->assertFalse( function_exists( 'wcs_order_contains_renewal' ) );
		$this->assertSame( array(), $db->recorder->executed, 'No query ran.' );
		$this->assertSame( array(), $logger->entries );
	}
}
