<?php
/**
 * Versioned schema migrator.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Database;

use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Logging\LoggerInterface;

/**
 * Creates or updates the plugin tables when the stored schema version is behind.
 */
final class Migrator implements Registrable {

	/**
	 * Option used as an atomic lock while a request migrates.
	 */
	const LOCK = 'wcspr_migrating';

	/**
	 * Seconds after which a lock is considered stale.
	 */
	const LOCK_TTL = 300;

	/**
	 * Option recording that activation could not finish the migration (value: timestamp). Cleared on success.
	 */
	const ACTIVATION_FAILED = 'wcspr_activation_migration_failed';

	/**
	 * Transient set after a failed migration, so requests do not retry on every load.
	 */
	const BACKOFF = 'wcspr_migrate_backoff';

	/**
	 * Backoff length in seconds (15 minutes).
	 */
	const BACKOFF_SECONDS = 900;

	/**
	 * Database handle.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Logger.
	 *
	 * @var LoggerInterface
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param \wpdb           $db     Database handle.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct( \wpdb $db, LoggerInterface $logger ) {
		$this->db     = $db;
		$this->logger = $logger;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'handle_init' ), 5 );
	}

	/**
	 * Handle init for every request type. Actions return nothing, so this wraps maybe_migrate(), which
	 * costs one option read when the schema is current.
	 *
	 * @return void
	 */
	public function handle_init(): void {
		$this->maybe_migrate();
	}

	/**
	 * Run dbDelta when the stored version differs from Schema::VERSION.
	 *
	 * Only one request migrates at a time (option lock), and after a failure further attempts wait for a backoff
	 * transient. The version is stored only when every table and every required index exists.
	 *
	 * With $force (activation) a backoff is cleared and ignored, and a stale lock is taken over as usual. A fresh lock
	 * held by another request is never taken over: two concurrent dbDelta runs are worse than a skipped one.
	 *
	 * @param bool $force Ignore the failure backoff.
	 * @return bool True when the schema is current, false when migration was skipped or incomplete.
	 */
	public function maybe_migrate( bool $force = false ): bool {
		if ( (string) get_option( Schema::OPTION, '' ) === Schema::VERSION ) {
			return true;
		}

		if ( $force ) {
			delete_transient( self::BACKOFF );
		} elseif ( false !== get_transient( self::BACKOFF ) ) {
			return false;
		}

		if ( ! $this->acquire_lock() ) {
			return false;
		}

		try {
			return $this->migrate();
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Take the migration lock. add_option() fails when the option exists, which makes it atomic.
	 * A lock older than LOCK_TTL is stale (a request died) and is taken over.
	 *
	 * @return bool
	 */
	private function acquire_lock(): bool {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}

		if ( time() - (int) get_option( self::LOCK, 0 ) <= self::LOCK_TTL ) {
			return false;
		}

		delete_option( self::LOCK );

		return (bool) add_option( self::LOCK, time(), '', false );
	}

	/**
	 * Run dbDelta and verify the result.
	 *
	 * @return bool
	 */
	private function migrate(): bool {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( Schema::statements( $this->db->get_charset_collate(), $this->db->prefix ) as $statement ) {
			dbDelta( $statement );

			if ( '' !== (string) $this->db->last_error ) {
				$this->logger->error(
					'Database migration reported an error.',
					array(
						'table'   => 1 === preg_match( '/^CREATE TABLE (\S+)/', $statement, $m ) ? $m[1] : '',
						'error'   => (string) $this->db->last_error,
						'version' => Schema::VERSION,
					)
				);
			}
		}

		$missing         = $this->missing_tables();
		$missing_indexes = $this->missing_indexes();

		if ( array() !== $missing || array() !== $missing_indexes ) {
			$this->logger->error(
				'Database migration incomplete: tables or indexes missing after dbDelta.',
				array(
					'tables'  => $missing,
					'indexes' => $missing_indexes,
					'version' => Schema::VERSION,
				)
			);
			set_transient( self::BACKOFF, 1, self::BACKOFF_SECONDS );

			return false;
		}

		delete_transient( self::BACKOFF );
		delete_option( self::ACTIVATION_FAILED );
		update_option( Schema::OPTION, Schema::VERSION, true );

		return true;
	}

	/**
	 * Required indexes that do not exist, as "table.index".
	 *
	 * @return string[]
	 */
	private function missing_indexes(): array {
		$missing = array();

		foreach ( Schema::REQUIRED_INDEXES as $short => $keys ) {
			$table = Schema::table( $short, $this->db->prefix );

			foreach ( $keys as $key ) {
				$rows = $this->db->get_results( $this->db->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $key ), 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Table from Schema::table().

				if ( ! is_array( $rows ) || array() === $rows ) {
					$missing[] = $table . '.' . $key;
				}
			}
		}

		return $missing;
	}

	/**
	 * Tables that do not exist.
	 *
	 * @return string[]
	 */
	private function missing_tables(): array {
		$missing = array();

		foreach ( Schema::table_names( $this->db->prefix ) as $table ) {
			$found = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );

			if ( $found !== $table ) {
				$missing[] = $table;
			}
		}

		return $missing;
	}
}
