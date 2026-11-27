<?php
/**
 * Audit table access.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Table names come only from Schema::table(); values go through prepare(). Exception messages are not output.

namespace SmartPaymentRecovery\Database;

use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Security\Redactor;

/**
 * Records and lists admin actions. Context is redacted before it is stored, and the IP is stored only as a salted hash.
 */
final class AuditRepository extends AbstractRepository {

	/**
	 * Maximum rows any read returns.
	 */
	const MAX_ROWS = 200;

	/**
	 * Redactor.
	 *
	 * @var Redactor
	 */
	private $redactor;

	/**
	 * Constructor.
	 *
	 * @param \wpdb           $wpdb     Database handle.
	 * @param LoggerInterface $logger   Logger.
	 * @param Redactor        $redactor Redactor.
	 */
	public function __construct( \wpdb $wpdb, LoggerInterface $logger, Redactor $redactor ) {
		parent::__construct( $wpdb, $logger );
		$this->redactor = $redactor;
	}

	/**
	 * Record an action.
	 *
	 * @param int                  $user_id     Acting user id.
	 * @param string               $action      Action code.
	 * @param string               $object_type Object type.
	 * @param int                  $object_id   Object id.
	 * @param array<string, mixed> $context     Extra context; redacted before storage.
	 * @return bool True when the row was written; false on failure (logged).
	 */
	public function record( int $user_id, string $action, string $object_type, int $object_id, array $context ): bool {
		$table   = $this->table( 'audit' );
		$encoded = wp_json_encode( $this->redactor->redact_context( $context ) );

		$row     = array(
			'user_id'     => $user_id,
			'action'      => substr( $action, 0, 100 ),
			'object_type' => substr( $object_type, 0, 50 ),
			'object_id'   => $object_id,
			'context'     => is_string( $encoded ) ? $encoded : null,
			'ip_hash'     => $this->ip_hash(),
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
		);
		$formats = array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' );

		if ( false === $this->wpdb->insert( $table, $row, $formats ) ) {
			$this->log_failure( 'Could not write an audit entry.', $table, array( 'action' => $action ) );

			return false;
		}

		return true;
	}

	/**
	 * Latest entries, newest first.
	 *
	 * @param int $limit Rows, clamped to 1-200.
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws \RuntimeException When the query fails.
	 */
	public function recent( int $limit ): array {
		$table = $this->table( 'audit' );
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", min( self::MAX_ROWS, max( 1, $limit ) ) ),
			'ARRAY_A'
		);
		$this->throw_on_query_error( $table );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Latest entries for one object, newest first.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws \RuntimeException When the query fails.
	 */
	public function for_object( string $type, int $id ): array {
		$table = $this->table( 'audit' );
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$table} WHERE object_type = %s AND object_id = %d ORDER BY id DESC LIMIT %d", $type, $id, self::MAX_ROWS ),
			'ARRAY_A'
		);
		$this->throw_on_query_error( $table );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Salted HMAC of the request IP, or an empty string when the address is missing or invalid.
	 *
	 * @return string
	 */
	private function ip_hash(): string {
		if ( ! isset( $_SERVER['REMOTE_ADDR'] ) || ! is_string( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}

		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}

		return hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
	}
}
