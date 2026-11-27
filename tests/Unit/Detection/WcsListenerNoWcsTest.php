<?php
/**
 * WcsListener behaviour when WooCommerce Subscriptions is not loaded.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Detection;

use Mockery;
use SmartPaymentRecovery\Database\AttemptRepository;
use SmartPaymentRecovery\Database\AuditRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Detection\EventFactory;
use SmartPaymentRecovery\Detection\WcsListener;
use SmartPaymentRecovery\Security\Redactor;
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
		$events   = Mockery::mock( EventRepository::class );
		$logger   = new RecordingLogger();
		$listener = new WcsListener( $events, Mockery::mock( AttemptRepository::class ), Mockery::mock( AuditRepository::class ), new EventFactory( new Redactor() ), $logger );

		$events->shouldNotReceive( 'insert_or_get' );
		$events->shouldNotReceive( 'find_by_renewal_order' );

		$listener->on_renewal_failed( new \stdClass(), new \stdClass() );
		$listener->on_renewal_complete( new \stdClass(), new \stdClass() );

		$this->assertFalse( function_exists( 'wcs_order_contains_renewal' ) );
		$this->assertSame( array(), $logger->entries );
	}
}
