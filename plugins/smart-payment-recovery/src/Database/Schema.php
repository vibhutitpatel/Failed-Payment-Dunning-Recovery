<?php
/**
 * Database schema.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Database;

/**
 * Table names and CREATE TABLE statements. All datetimes are stored in UTC.
 */
final class Schema {

	/**
	 * Schema version. Bump when any statement changes.
	 */
	const VERSION = '3';

	/**
	 * Option holding the installed schema version.
	 */
	const OPTION = 'wcspr_db_version';

	/**
	 * Allowed short table names.
	 */
	const TABLES = array( 'events', 'attempts', 'emails', 'audit', 'log' );

	/**
	 * Indexes added or relied on since version 2 (emails.event_template since version 3), by short table name. The migrator verifies them before it
	 * stores the version, because dbDelta() can fail to add a KEY without any table going missing.
	 */
	const REQUIRED_INDEXES = array(
		'events' => array( 'recovered_at', 'detected_at' ),
		'log'    => array( 'created_at' ),
		'emails' => array( 'event_template' ),
	);

	/**
	 * Full table name for a short name.
	 *
	 * @param string      $short  One of events, attempts, emails, audit, log.
	 * @param string|null $prefix Table prefix. Defaults to the current $wpdb->prefix.
	 * @return string
	 *
	 * @throws \InvalidArgumentException For a name outside the allow-list.
	 */
	public static function table( string $short, ?string $prefix = null ): string {
		if ( ! in_array( $short, self::TABLES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown table name.' );
		}

		if ( null === $prefix ) {
			global $wpdb;
			$prefix = $wpdb->prefix;
		}

		return $prefix . 'wcspr_' . $short;
	}

	/**
	 * Names of every table for a prefix.
	 *
	 * @param string|null $prefix Table prefix.
	 * @return string[]
	 */
	public static function table_names( ?string $prefix = null ): array {
		$names = array();
		foreach ( self::TABLES as $short ) {
			$names[] = self::table( $short, $prefix );
		}

		return $names;
	}

	/**
	 * CREATE TABLE statements formatted for dbDelta().
	 *
	 * @param string      $charset_collate Charset and collate clause from $wpdb->get_charset_collate().
	 * @param string|null $prefix          Table prefix. Defaults to the current $wpdb->prefix.
	 * @return string[]
	 */
	public static function statements( string $charset_collate, ?string $prefix = null ): array {
		$events   = self::table( 'events', $prefix );
		$attempts = self::table( 'attempts', $prefix );
		$emails   = self::table( 'emails', $prefix );
		$audit    = self::table( 'audit', $prefix );
		$log      = self::table( 'log', $prefix );

		return array(
			"CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  subscription_id bigint(20) unsigned NOT NULL,
  renewal_order_id bigint(20) unsigned NOT NULL,
  customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
  gateway_id varchar(100) NOT NULL DEFAULT '',
  amount decimal(19,4) NOT NULL DEFAULT 0.0000,
  currency char(3) NOT NULL DEFAULT '',
  failure_code varchar(100) NOT NULL DEFAULT '',
  failure_message varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'pending',
  detected_at datetime NOT NULL,
  recovered_at datetime NULL DEFAULT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY renewal_order (renewal_order_id),
  KEY status_detected (status,detected_at),
  KEY customer_id (customer_id),
  KEY subscription_id (subscription_id),
  KEY recovered_at (recovered_at),
  KEY detected_at (detected_at)
) {$charset_collate};",
			"CREATE TABLE {$attempts} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL,
  attempt_no int(10) unsigned NOT NULL,
  source varchar(32) NOT NULL DEFAULT '',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  result varchar(32) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_attempt (event_id,attempt_no)
) {$charset_collate};",
			"CREATE TABLE {$emails} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL,
  template varchar(64) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT '',
  error_code varchar(64) NOT NULL DEFAULT '',
  sent_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY event_id (event_id),
  KEY event_template (event_id,template)
) {$charset_collate};",
			"CREATE TABLE {$audit} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  action varchar(100) NOT NULL DEFAULT '',
  object_type varchar(50) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  context longtext NULL,
  ip_hash char(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY user_id (user_id)
) {$charset_collate};",
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  level varchar(20) NOT NULL DEFAULT '',
  channel varchar(50) NOT NULL DEFAULT '',
  message text NOT NULL,
  context longtext NULL,
  event_id bigint(20) unsigned NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY level_created (level,created_at),
  KEY event_id (event_id),
  KEY created_at (created_at)
) {$charset_collate};",
		);
	}
}
