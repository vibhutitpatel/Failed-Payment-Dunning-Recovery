<?php
/**
 * Log retention cleanup job.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Logging;

use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Database\LogRepository;

/**
 * Deletes old log rows once a day, in bounded batches.
 *
 * Scheduling API verified against woocommerce/action-scheduler functions.php:
 * as_schedule_recurring_action( $timestamp, $interval_in_seconds, $hook, $args = array(), $group = '', $unique = false, $priority = 10 )
 * and as_has_scheduled_action( $hook, $args = null, $group = '' ).
 */
final class RetentionCleanup implements Registrable {

	/**
	 * Job hook.
	 */
	const HOOK = 'wcspr_cleanup';

	/**
	 * Action Scheduler group.
	 */
	const GROUP = 'wcspr';

	/**
	 * Rows deleted per batch.
	 */
	const BATCH_SIZE = 1000;

	/**
	 * Maximum batches per run.
	 */
	const MAX_BATCHES = 20;

	/**
	 * Repository.
	 *
	 * @var LogRepository
	 */
	private $repo;

	/**
	 * Logger.
	 *
	 * @var LoggerInterface
	 */
	private $logger;

	/**
	 * Days of log history kept.
	 *
	 * @var int
	 */
	private $retention_days;

	/**
	 * Returns the current Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Returns whether Action Scheduler functions are loaded.
	 *
	 * @var callable
	 */
	private $as_loaded;

	/**
	 * Constructor.
	 *
	 * @param LogRepository   $repo           Repository.
	 * @param LoggerInterface $logger         Logger.
	 * @param int             $retention_days Days to keep (at least 1).
	 * @param callable|null   $clock          Optional clock returning a Unix timestamp.
	 * @param callable|null   $as_loaded      Optional check that Action Scheduler is available.
	 */
	public function __construct( LogRepository $repo, LoggerInterface $logger, int $retention_days, ?callable $clock = null, ?callable $as_loaded = null ) {
		$this->repo           = $repo;
		$this->logger         = $logger;
		$this->retention_days = max( 1, $retention_days );
		$this->clock          = $clock ?? 'time';
		$this->as_loaded      = $as_loaded ?? static function (): bool {
			return function_exists( 'as_schedule_recurring_action' ) && function_exists( 'as_has_scheduled_action' );
		};
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'action_scheduler_init', array( $this, 'schedule_with_action_scheduler' ) );
		add_action( 'init', array( $this, 'schedule_with_wp_cron' ) );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Schedule the daily job through Action Scheduler unless already scheduled.
	 *
	 * @return void
	 */
	public function schedule_with_action_scheduler(): void {
		if ( ! ( $this->as_loaded )() ) {
			return;
		}

		if ( as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			return;
		}

		as_schedule_recurring_action( ( $this->clock )() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), self::GROUP, true );
	}

	/**
	 * WP-Cron fallback, used only when Action Scheduler is not loaded.
	 *
	 * @return void
	 */
	public function schedule_with_wp_cron(): void {
		if ( ( $this->as_loaded )() ) {
			return;
		}

		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		wp_schedule_event( ( $this->clock )() + HOUR_IN_SECONDS, 'daily', self::HOOK );
	}

	/**
	 * Delete expired rows, at most MAX_BATCHES batches of BATCH_SIZE.
	 *
	 * @return void
	 */
	public function run(): void {
		$cutoff  = gmdate( 'Y-m-d H:i:s', ( $this->clock )() - $this->retention_days * DAY_IN_SECONDS );
		$total   = 0;
		$batches = 0;

		try {
			while ( $batches < self::MAX_BATCHES ) {
				$deleted = $this->repo->delete_older_than( $cutoff, self::BATCH_SIZE );
				++$batches;
				$total += $deleted;

				if ( $deleted < self::BATCH_SIZE ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			$this->logger->error(
				'Log retention cleanup failed.',
				array(
					'deleted' => $total,
					'error'   => $e->getMessage(),
				)
			);
			return;
		}

		$this->logger->info(
			'Log retention cleanup finished.',
			array(
				'deleted' => $total,
				'batches' => $batches,
				'cutoff'  => $cutoff,
			)
		);
	}
}
