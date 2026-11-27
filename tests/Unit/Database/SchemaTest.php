<?php
/**
 * Schema tests.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Tests install a fake wpdb global.

namespace SmartPaymentRecovery\Tests\Unit\Database;

use SmartPaymentRecovery\Database\Schema;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers table names and the CREATE TABLE statements.
 */
class SchemaTest extends TestCase {

	/**
	 * Give Schema a wpdb-like global.
	 */
	protected function set_up() {
		parent::set_up();
		$GLOBALS['wpdb']         = new \stdClass();
		$GLOBALS['wpdb']->prefix = 'wp_';
	}

	/**
	 * Remove the global.
	 */
	protected function tear_down() {
		unset( $GLOBALS['wpdb'] );
		parent::tear_down();
	}

	/**
	 * Statements for all five tables.
	 */
	public function test_statements_cover_five_tables() {
		$statements = Schema::statements( 'DEFAULT CHARACTER SET utf8mb4', 'wp_' );

		$this->assertCount( 5, $statements );
		foreach ( array( 'events', 'attempts', 'emails', 'audit', 'log' ) as $short ) {
			$found = false;
			foreach ( $statements as $sql ) {
				if ( 0 === strpos( $sql, 'CREATE TABLE wp_wcspr_' . $short . ' (' ) ) {
					$found = true;
					$this->assertStringEndsWith( ') DEFAULT CHARACTER SET utf8mb4;', $sql );
				}
			}
			$this->assertTrue( $found, "No statement for $short" );
		}
	}

	/**
	 * Dedupe key on the renewal order.
	 */
	public function test_events_has_unique_renewal_order_key() {
		$sql = $this->statement( 'events' );

		$this->assertStringContainsString( 'UNIQUE KEY renewal_order (renewal_order_id)', $sql );
		$this->assertStringContainsString( 'KEY status_detected (status,detected_at)', $sql );
		$this->assertStringContainsString( 'KEY customer_id (customer_id)', $sql );
		$this->assertStringContainsString( 'KEY subscription_id (subscription_id)', $sql );
		$this->assertStringContainsString( 'amount decimal(19,4)', $sql );
		$this->assertStringContainsString( 'currency char(3)', $sql );
		$this->assertStringContainsString( 'recovered_at datetime NULL DEFAULT NULL', $sql );
		$this->assertStringContainsString( 'updated_at datetime NOT NULL', $sql );
		$this->assertStringContainsString( 'PRIMARY KEY  (id)', $sql );
	}

	/**
	 * One attempt number per event.
	 */
	public function test_attempts_has_unique_event_attempt_key() {
		$this->assertStringContainsString( 'UNIQUE KEY event_attempt (event_id,attempt_no)', $this->statement( 'attempts' ) );
	}

	/**
	 * Log and audit indexes.
	 */
	public function test_log_and_audit_indexes() {
		$log = $this->statement( 'log' );
		$this->assertStringContainsString( 'KEY level_created (level,created_at)', $log );
		$this->assertStringContainsString( 'KEY event_id (event_id)', $log );

		$audit = $this->statement( 'audit' );
		$this->assertStringContainsString( 'KEY created_at (created_at)', $audit );
		$this->assertStringContainsString( 'KEY user_id (user_id)', $audit );
	}

	/**
	 * Version 2 adds the retention and revenue indexes; version 3 adds the email idempotency index.
	 */
	public function test_schema_v2_has_new_indexes() {
		$this->assertSame( '3', Schema::VERSION );
		$this->assertStringContainsString( 'KEY event_template (event_id,template)', $this->statement( 'emails' ) );
		$this->assertStringContainsString( 'KEY created_at (created_at)', $this->statement( 'log' ) );
		$this->assertStringContainsString( 'KEY recovered_at (recovered_at)', $this->statement( 'events' ) );
		$this->assertStringContainsString( 'KEY detected_at (detected_at)', $this->statement( 'events' ) );
		$this->assertSame(
			array(
				'events' => array( 'recovered_at', 'detected_at' ),
				'log'    => array( 'created_at' ),
				'emails' => array( 'event_template' ),
			),
			Schema::REQUIRED_INDEXES
		);
	}

	/**
	 * Every ID column is an unsigned bigint and datetimes are NOT NULL (except recovered_at).
	 */
	public function test_id_and_datetime_conventions() {
		foreach ( Schema::statements( '', 'wp_' ) as $sql ) {
			$this->assertStringContainsString( 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT', $sql );
			$this->assertSame( 0, preg_match( '/^  (?!gateway_id)\w+_id (?!bigint\(20\) unsigned)/m', $sql ), 'Non-bigint id column in: ' . $sql );
			$this->assertSame( 0, preg_match( '/datetime (?!NOT NULL)(?!NULL DEFAULT NULL)/', $sql ) );
		}
	}

	/**
	 * Table name uses the prefix and the allow-list.
	 */
	public function test_table_name_uses_prefix() {
		$this->assertSame( 'wp_wcspr_events', Schema::table( 'events' ) );
		$this->assertSame( 'x_wcspr_log', Schema::table( 'log', 'x_' ) );
	}

	/**
	 * Unknown names are rejected.
	 */
	public function test_table_rejects_unknown_name() {
		$this->expectException( \InvalidArgumentException::class );
		Schema::table( 'events; DROP TABLE x' );
	}

	/**
	 * Get one table's statement.
	 *
	 * @param string $short Short name.
	 * @return string
	 */
	private function statement( string $short ): string {
		foreach ( Schema::statements( '', 'wp_' ) as $sql ) {
			if ( 0 === strpos( $sql, 'CREATE TABLE wp_wcspr_' . $short . ' (' ) ) {
				return $sql;
			}
		}
		$this->fail( "No statement for $short" );
	}
}
