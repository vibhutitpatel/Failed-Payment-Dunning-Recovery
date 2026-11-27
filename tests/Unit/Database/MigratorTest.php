<?php
/**
 * Migrator tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Database;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Database\Migrator;
use SmartPaymentRecovery\Database\Schema;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers the versioned migration flow against a fake wpdb.
 */
class MigratorTest extends TestCase {

	/**
	 * Fake option store.
	 *
	 * @var array<string, mixed>
	 */
	private $options = array();

	/**
	 * Fake transient store, name => [value, ttl].
	 *
	 * @var array<string, array<int, mixed>>
	 */
	private $transients = array();

	/**
	 * Number of dbDelta calls.
	 *
	 * @var int
	 */
	private $delta_calls = 0;

	/**
	 * Updates recorded as [name, value, autoload].
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private $updates = array();

	/**
	 * Logger double.
	 *
	 * @var RecordingLogger
	 */
	private $logger;

	/**
	 * Set up option and dbDelta stubs.
	 */
	protected function set_up() {
		parent::set_up();
		$this->options     = array();
		$this->delta_calls = 0;
		$this->updates     = array();
		$this->transients  = array();
		$this->logger      = new RecordingLogger();

		Functions\when( 'add_option' )->alias(
			function ( $name, $value = '' ) {
				if ( array_key_exists( $name, $this->options ) ) {
					return false;
				}
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				return $this->transients[ $name ][0] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value, $ttl = 0 ) {
				$this->transients[ $name ] = array( $value, $ttl );
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->transients[ $name ] );
				return true;
			}
		);

		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				$this->updates[]        = array( $name, $value, $autoload );
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'dbDelta' )->alias(
			function () {
				++$this->delta_calls;
				return array();
			}
		);
	}

	/**
	 * Build a fake wpdb.
	 *
	 * @param string[] $missing         Short table names reported absent.
	 * @param string[] $missing_indexes Index names (Key_name) reported absent.
	 * @return \Mockery\MockInterface
	 */
	private function fake_db( array $missing = array(), array $missing_indexes = array() ) {
		$db             = \Mockery::mock( 'wpdb' );
		$db->prefix     = 'wp_';
		$db->last_error = '';
		$db->shouldReceive( 'get_charset_collate' )->andReturn( 'DEFAULT CHARACTER SET utf8mb4' );
		$db->shouldReceive( 'esc_like' )->andReturnUsing(
			static function ( $text ) {
				return addcslashes( $text, '_%\\' );
			}
		);
		$db->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $query, $arg ) {
				return str_replace( '%s', "'" . $arg . "'", $query );
			}
		);
		$db->shouldReceive( 'get_results' )->andReturnUsing(
			static function ( $query ) use ( $missing_indexes ) {
				foreach ( $missing_indexes as $key ) {
					if ( false !== strpos( $query, "Key_name = '" . $key . "'" ) ) {
						return array();
					}
				}
				return array( array( 'Key_name' => 'x' ) );
			}
		);
		$db->shouldReceive( 'get_var' )->andReturnUsing(
			static function ( $query ) use ( $missing ) {
				foreach ( $missing as $short ) {
					if ( false !== strpos( $query, 'wp\\_wcspr\\_' . $short ) ) {
						return null;
					}
				}
				preg_match( "/'(.*)'/", $query, $m );
				return stripslashes( $m[1] );
			}
		);
		return $db;
	}

	/**
	 * Migrator is Registrable and hooks init at priority 5, not admin_init.
	 */
	public function test_registers_on_init_priority_5() {
		$migrator = new Migrator( $this->fake_db(), $this->logger );

		$this->assertInstanceOf( Registrable::class, $migrator );
		Actions\expectAdded( 'init' )->once()->with( array( $migrator, 'handle_init' ), 5 );
		Actions\expectAdded( 'admin_init' )->never();
		$migrator->register();
	}

	/**
	 * A front-end request (is_admin false) still migrates when the version is behind.
	 */
	public function test_migrator_runs_on_init_for_non_admin_requests() {
		Functions\when( 'is_admin' )->justReturn( false );
		$migrator = new Migrator( $this->fake_db(), $this->logger );

		$migrator->handle_init();

		$this->assertSame( 5, $this->delta_calls );
		$this->assertSame( Schema::VERSION, $this->options['wcspr_db_version'] );
	}

	/**
	 * The init callback does nothing but one option compare when the schema is current.
	 */
	public function test_init_is_a_noop_when_current() {
		$this->options['wcspr_db_version'] = Schema::VERSION;

		( new Migrator( $this->fake_db(), $this->logger ) )->handle_init();

		$this->assertSame( 0, $this->delta_calls );
		$this->assertSame( array(), $this->updates );
	}

	/**
	 * A dbDelta error is logged with the table name.
	 */
	public function test_dbdelta_error_is_logged() {
		$db = $this->fake_db();
		Functions\when( 'dbDelta' )->alias(
			function ( $statement ) use ( $db ) {
				++$this->delta_calls;
				$db->last_error = 0 === strpos( $statement, 'CREATE TABLE wp_wcspr_log ' ) ? 'Specified key was too long' : '';
				return array();
			}
		);

		( new Migrator( $db, $this->logger ) )->maybe_migrate();

		$errors = $this->logger->at( 'error' );
		$this->assertCount( 1, $errors );
		$this->assertSame( 'wp_wcspr_log', $errors[0]['context']['table'] );
		$this->assertStringContainsString( 'Specified key was too long', $errors[0]['context']['error'] );
	}

	/**
	 * Nothing happens when the stored version is current.
	 */
	public function test_skips_when_version_current() {
		$this->options['wcspr_db_version'] = Schema::VERSION;
		$migrator                          = new Migrator( $this->fake_db(), $this->logger );

		$this->assertTrue( $migrator->maybe_migrate() );
		$this->assertSame( 0, $this->delta_calls );
		$this->assertSame( array(), $this->updates );
	}

	/**
	 * Outdated version runs dbDelta and bumps the option with autoload on.
	 */
	public function test_db_version_autoloaded() {
		$migrator = new Migrator( $this->fake_db(), $this->logger );

		$this->assertTrue( $migrator->maybe_migrate() );
		$this->assertSame( 5, $this->delta_calls );
		$this->assertSame( array( array( 'wcspr_db_version', Schema::VERSION, true ) ), $this->updates );
		$this->assertSame( array(), $this->logger->entries );
	}

	/**
	 * A missing table keeps the old version and logs one error.
	 */
	public function test_does_not_bump_version_when_table_missing() {
		$migrator = new Migrator( $this->fake_db( array( 'audit' ) ), $this->logger );

		$this->assertFalse( $migrator->maybe_migrate() );
		$this->assertSame( array(), $this->updates );
		$this->assertArrayNotHasKey( 'wcspr_db_version', $this->options );

		$errors = $this->logger->at( 'error' );
		$this->assertCount( 1, $errors );
		$this->assertSame( array( 'wp_wcspr_audit' ), $errors[0]['context']['tables'] );
	}

	/**
	 * A second run does nothing.
	 */
	public function test_running_twice_is_idempotent() {
		$migrator = new Migrator( $this->fake_db(), $this->logger );

		$this->assertTrue( $migrator->maybe_migrate() );
		$this->assertTrue( $migrator->maybe_migrate() );
		$this->assertSame( 5, $this->delta_calls );
		$this->assertCount( 1, $this->updates );
	}

	/**
	 * After a failed run the next run retries.
	 */
	public function test_retries_after_failed_run() {
		$this->assertFalse( ( new Migrator( $this->fake_db( array( 'log' ) ), $this->logger ) )->maybe_migrate() );
		$this->assertArrayHasKey( 'wcspr_migrate_backoff', $this->transients );
		$this->transients = array();
		$this->assertTrue( ( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate() );
		$this->assertSame( 10, $this->delta_calls );
		$this->assertSame( Schema::VERSION, $this->options['wcspr_db_version'] );
	}

	/**
	 * A fresh lock held by another request means this one skips and runs nothing.
	 */
	public function test_lock_held_means_skipped() {
		$this->options['wcspr_migrating'] = time() - 10;

		$this->assertFalse( ( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate() );
		$this->assertSame( 0, $this->delta_calls );
		$this->assertArrayHasKey( 'wcspr_migrating', $this->options, 'Another request still owns the lock.' );
	}

	/**
	 * A lock older than 300 seconds is stale and is taken over, then released.
	 */
	public function test_stale_lock_is_taken_over() {
		$this->options['wcspr_migrating'] = time() - 301;

		$this->assertTrue( ( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate() );
		$this->assertSame( 5, $this->delta_calls );
		$this->assertArrayNotHasKey( 'wcspr_migrating', $this->options );
	}

	/**
	 * The lock is released on success and on failure.
	 */
	public function test_lock_is_released_after_run() {
		( new Migrator( $this->fake_db( array( 'log' ) ), $this->logger ) )->maybe_migrate();

		$this->assertArrayNotHasKey( 'wcspr_migrating', $this->options );
	}

	/**
	 * The lock is released when dbDelta throws.
	 */
	public function test_lock_is_released_when_migration_throws() {
		Functions\when( 'dbDelta' )->alias(
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);

		try {
			( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate();
			$this->fail( 'Expected exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertArrayNotHasKey( 'wcspr_migrating', $this->options );
		}
	}

	/**
	 * While the failure backoff transient exists, nothing runs.
	 */
	public function test_backoff_means_skipped() {
		$this->transients['wcspr_migrate_backoff'] = array( 1, 900 );

		$this->assertFalse( ( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate() );
		$this->assertSame( 0, $this->delta_calls );
		$this->assertArrayNotHasKey( 'wcspr_migrating', $this->options );
	}

	/**
	 * A required index that is still missing blocks the version bump and starts a 15 minute backoff.
	 */
	public function test_missing_index_means_no_version_bump_and_backoff() {
		$migrator = new Migrator( $this->fake_db( array(), array( 'detected_at' ) ), $this->logger );

		$this->assertFalse( $migrator->maybe_migrate() );
		$this->assertSame( array(), $this->updates );
		$this->assertSame( 900, $this->transients['wcspr_migrate_backoff'][1] );

		$errors = $this->logger->at( 'error' );
		$this->assertSame( array( 'wp_wcspr_events.detected_at' ), $errors[ count( $errors ) - 1 ]['context']['indexes'] );
	}

	/**
	 * Success clears the backoff transient.
	 */
	public function test_success_clears_backoff() {
		$this->assertTrue( ( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate() );
		$this->assertArrayNotHasKey( 'wcspr_migrate_backoff', $this->transients );
	}

	/**
	 * Forcing ignores and clears an active backoff.
	 */
	public function test_force_ignores_and_clears_backoff() {
		$this->transients['wcspr_migrate_backoff'] = array( 1, 900 );

		$this->assertTrue( ( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate( true ) );
		$this->assertSame( 5, $this->delta_calls );
		$this->assertArrayNotHasKey( 'wcspr_migrate_backoff', $this->transients );
	}

	/**
	 * Forcing never takes over a fresh lock held by another request.
	 */
	public function test_force_does_not_take_over_fresh_lock() {
		$this->options['wcspr_migrating'] = time() - 5;

		$this->assertFalse( ( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate( true ) );
		$this->assertSame( 0, $this->delta_calls );
	}

	/**
	 * Forcing takes over a stale lock.
	 */
	public function test_force_takes_over_stale_lock() {
		$this->options['wcspr_migrating'] = time() - 400;

		$this->assertTrue( ( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate( true ) );
	}

	/**
	 * A successful migration clears the activation failure option.
	 */
	public function test_success_clears_activation_failure_option() {
		$this->options['wcspr_activation_migration_failed'] = 1700000000;

		$this->assertTrue( ( new Migrator( $this->fake_db(), $this->logger ) )->maybe_migrate() );
		$this->assertArrayNotHasKey( 'wcspr_activation_migration_failed', $this->options );
	}

	/**
	 * A failed migration leaves the activation failure option alone.
	 */
	public function test_failure_keeps_activation_failure_option() {
		$this->options['wcspr_activation_migration_failed'] = 1700000000;

		( new Migrator( $this->fake_db( array( 'log' ) ), $this->logger ) )->maybe_migrate();

		$this->assertArrayHasKey( 'wcspr_activation_migration_failed', $this->options );
	}
}
