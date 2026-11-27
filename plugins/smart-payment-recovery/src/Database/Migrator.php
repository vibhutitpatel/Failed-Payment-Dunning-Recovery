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
	 * The version option is updated only when every table exists afterwards.
	 *
	 * @return bool True when the schema is current, false when a table is still missing.
	 */
	public function maybe_migrate(): bool {
		if ( (string) get_option( Schema::OPTION, '' ) === Schema::VERSION ) {
			return true;
		}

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

		$missing = $this->missing_tables();

		if ( array() !== $missing ) {
			$this->logger->error(
				'Database migration incomplete: tables missing after dbDelta.',
				array(
					'tables'  => $missing,
					'version' => Schema::VERSION,
				)
			);

			return false;
		}

		update_option( Schema::OPTION, Schema::VERSION, true );

		return true;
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
