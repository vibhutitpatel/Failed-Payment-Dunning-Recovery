<?php
/**
 * RetentionCleanup tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Logging;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use SmartPaymentRecovery\Database\LogRepository;
use SmartPaymentRecovery\Logging\RetentionCleanup;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers batching, the batch cap and scheduling.
 */
class RetentionCleanupTest extends TestCase {

	/**
	 * Fixed clock value (2026-02-01 00:00:00 UTC).
	 */
	const NOW = 1769904000;

	/**
	 * Repository mock.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $repo;

	/**
	 * Logger.
	 *
	 * @var RecordingLogger
	 */
	private $logger;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();
		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
		}
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}
		$this->repo   = \Mockery::mock( LogRepository::class );
		$this->logger = new RecordingLogger();
	}

	/**
	 * Build the job.
	 *
	 * @param bool $as_loaded Whether Action Scheduler counts as loaded.
	 * @return RetentionCleanup
	 */
	private function job( bool $as_loaded = true ): RetentionCleanup {
		return new RetentionCleanup(
			$this->repo,
			$this->logger,
			30,
			static function () {
				return self::NOW;
			},
			static function () use ( $as_loaded ) {
				return $as_loaded;
			}
		);
	}

	/**
	 * Hooks are registered.
	 */
	public function test_register_adds_hooks() {
		$job = $this->job();
		Actions\expectAdded( 'action_scheduler_init' )->once()->with( array( $job, 'schedule_with_action_scheduler' ) );
		Actions\expectAdded( 'init' )->once()->with( array( $job, 'schedule_with_wp_cron' ) );
		Actions\expectAdded( 'wcspr_cleanup' )->once()->with( array( $job, 'run' ) );
		$job->register();
	}

	/**
	 * Batches continue while full and stop at the first short batch.
	 */
	public function test_cleanup_stops_on_short_batch() {
		$cutoff = gmdate( 'Y-m-d H:i:s', self::NOW - 30 * 86400 );
		$this->repo->shouldReceive( 'delete_older_than' )->once()->with( $cutoff, 1000 )->andReturn( 1000 );
		$this->repo->shouldReceive( 'delete_older_than' )->once()->with( $cutoff, 1000 )->andReturn( 40 );
		$this->job()->run();
		$info = $this->logger->at( 'info' );
		$this->assertSame( 1040, $info[0]['context']['deleted'] );
		$this->assertSame( 2, $info[0]['context']['batches'] );
	}

	/**
	 * A run never exceeds 20 batches.
	 */
	public function test_cleanup_deletes_in_batches_and_stops_at_cap() {
		$this->repo->shouldReceive( 'delete_older_than' )->times( 20 )->andReturn( 1000 );
		$this->job()->run();
		$info = $this->logger->at( 'info' );
		$this->assertSame( 20000, $info[0]['context']['deleted'] );
		$this->assertSame( 20, $info[0]['context']['batches'] );
	}

	/**
	 * A failing delete is logged as an error, not swallowed.
	 */
	public function test_cleanup_failure_is_logged() {
		$this->repo->shouldReceive( 'delete_older_than' )->once()->andThrow( new \RuntimeException( 'locked' ) );
		$this->job()->run();
		$this->assertCount( 1, $this->logger->at( 'error' ) );
		$this->assertCount( 0, $this->logger->at( 'info' ) );
	}

	/**
	 * Action Scheduler is used when loaded and nothing is scheduled yet.
	 */
	public function test_schedules_with_action_scheduler_when_available() {
		Functions\expect( 'as_has_scheduled_action' )->once()->with( 'wcspr_cleanup', array(), 'wcspr' )->andReturn( false );
		Functions\expect( 'as_schedule_recurring_action' )->once()->with( self::NOW + 3600, 86400, 'wcspr_cleanup', array(), 'wcspr', true );
		Functions\expect( 'wp_schedule_event' )->never();
		$job = $this->job();
		$job->schedule_with_action_scheduler();
		$job->schedule_with_wp_cron();
	}

	/**
	 * An existing schedule is never duplicated.
	 */
	public function test_does_not_double_schedule() {
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( true );
		Functions\expect( 'as_schedule_recurring_action' )->never();
		$this->job()->schedule_with_action_scheduler();

		Functions\expect( 'wp_next_scheduled' )->once()->with( 'wcspr_cleanup' )->andReturn( 123 );
		Functions\expect( 'wp_schedule_event' )->never();
		$this->job( false )->schedule_with_wp_cron();
	}

	/**
	 * WP-Cron is the fallback when Action Scheduler is missing.
	 */
	public function test_falls_back_to_wp_cron() {
		Functions\expect( 'wp_next_scheduled' )->once()->with( 'wcspr_cleanup' )->andReturn( false );
		Functions\expect( 'wp_schedule_event' )->once()->with( self::NOW + 3600, 'daily', 'wcspr_cleanup' );
		Functions\expect( 'as_schedule_recurring_action' )->never();
		$job = $this->job( false );
		$job->schedule_with_action_scheduler();
		$job->schedule_with_wp_cron();
	}

	/**
	 * Count Mockery and Brain Monkey expectations as assertions.
	 */
	protected function tear_down() {
		$container = \Mockery::getContainer();
		if ( null !== $container ) {
			$this->addToAssertionCount( $container->mockery_getExpectationCount() );
		}
		parent::tear_down();
	}
}
