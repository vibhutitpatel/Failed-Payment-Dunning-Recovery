<?php
/**
 * Shared repository plumbing.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Database;

use SmartPaymentRecovery\Logging\LoggerInterface;

/**
 * Holds the database handle and logger, and reports failed queries the same way everywhere.
 *
 * Read methods throw a RuntimeException that names the table only; write methods log and return a failure value.
 */
abstract class AbstractRepository {

	/**
	 * Database handle.
	 *
	 * @var \wpdb
	 */
	protected $wpdb;

	/**
	 * Logger.
	 *
	 * @var LoggerInterface
	 */
	protected $logger;

	/**
	 * Constructor.
	 *
	 * @param \wpdb           $wpdb   Database handle.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct( \wpdb $wpdb, LoggerInterface $logger ) {
		$this->wpdb   = $wpdb;
		$this->logger = $logger;
	}

	/**
	 * Full table name.
	 *
	 * @param string $short Short name from Schema::TABLES.
	 * @return string
	 */
	protected function table( string $short ): string {
		return Schema::table( $short, $this->wpdb->prefix );
	}

	/**
	 * Last database error text.
	 *
	 * @return string
	 */
	protected function last_error(): string {
		return (string) $this->wpdb->last_error;
	}

	/**
	 * Throw when the last query failed, so a failure never looks like an empty result.
	 *
	 * The message names the table only: the query and the database error text can quote user input.
	 *
	 * @param string $table Table name.
	 * @return void
	 *
	 * @throws \RuntimeException When the last query reported an error.
	 */
	protected function throw_on_query_error( string $table ): void {
		if ( '' !== $this->last_error() ) {
			throw new \RuntimeException( sprintf( 'Query failed on table %s.', $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; callers show a fixed message.
		}
	}

	/**
	 * Log a failed write.
	 *
	 * @param string       $message Message.
	 * @param string       $table   Table name.
	 * @param array<mixed> $extra   Extra context (ids only).
	 * @return void
	 */
	protected function log_failure( string $message, string $table, array $extra = array() ): void {
		$this->logger->error(
			$message,
			array_merge(
				$extra,
				array(
					'table' => $table,
					'error' => $this->last_error(),
				)
			)
		);
	}
}
