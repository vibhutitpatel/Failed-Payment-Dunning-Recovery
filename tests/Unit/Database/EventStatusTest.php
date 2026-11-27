<?php
/**
 * EventStatus tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Database;

use SmartPaymentRecovery\Recovery\EventStatus;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers the status vocabulary.
 */
class EventStatusTest extends TestCase {

	/**
	 * Exactly six statuses.
	 */
	public function test_all_lists_six_statuses() {
		$this->assertSame(
			array( 'pending', 'retrying', 'recovered', 'unrecovered', 'cancelled', 'manually_resolved' ),
			EventStatus::all()
		);
	}

	/**
	 * Open and final partition the set.
	 */
	public function test_open_and_final_partition_all() {
		$this->assertSame( array( 'pending', 'retrying' ), EventStatus::open() );

		foreach ( EventStatus::all() as $status ) {
			$this->assertSame( ! in_array( $status, EventStatus::open(), true ), EventStatus::is_final( $status ) );
		}

		$this->assertFalse( EventStatus::is_final( 'bogus' ) );
	}
}
