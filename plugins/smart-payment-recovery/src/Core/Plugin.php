<?php
/**
 * Plugin service wiring.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

use SmartPaymentRecovery\Admin\LogsListTable;
use SmartPaymentRecovery\Admin\Menu;
use SmartPaymentRecovery\Admin\RequirementsNotice;
use SmartPaymentRecovery\Admin\Settings;
use SmartPaymentRecovery\Database\AttemptRepository;
use SmartPaymentRecovery\Database\AuditRepository;
use SmartPaymentRecovery\Database\EmailLogRepository;
use SmartPaymentRecovery\Database\EventRepository;
use SmartPaymentRecovery\Database\LogRepository;
use SmartPaymentRecovery\Database\Migrator;
use SmartPaymentRecovery\Database\SiteInitializer;
use SmartPaymentRecovery\Detection\EventFactory;
use SmartPaymentRecovery\Detection\WcsListener;
use SmartPaymentRecovery\Email\EmailDispatcher;
use SmartPaymentRecovery\Email\EmailRegistrar;
use SmartPaymentRecovery\Email\SendLock;
use SmartPaymentRecovery\Email\TestEmailHandler;
use SmartPaymentRecovery\Logging\FallbackLogger;
use SmartPaymentRecovery\Logging\Logger;
use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Logging\RetentionCleanup;
use SmartPaymentRecovery\Recovery\FollowUpScheduler;
use SmartPaymentRecovery\Recovery\StateCheck;
use SmartPaymentRecovery\Security\Guard;
use SmartPaymentRecovery\Security\RateLimiter;
use SmartPaymentRecovery\Security\Redactor;

/**
 * Builds the service container and registers every service once.
 */
final class Plugin {

	/**
	 * Shared instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Whether boot() has already run.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Ids of services whose register() has already run.
	 *
	 * @var array<string, bool>
	 */
	private $registered = array();

	/**
	 * Constructor. Public so tests can build isolated instances; production code uses instance().
	 */
	public function __construct() {
		$this->container = new Container();
	}

	/**
	 * Shared plugin instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Service container.
	 *
	 * @return Container
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Register services and call register() on each Registrable. Later calls do nothing.
	 *
	 * Every service is built before any register() runs, and the plugin counts as booted only after
	 * all registrations succeed. An exception propagates, and a later boot() can retry.
	 *
	 * @param Requirements $requirements Requirements gate.
	 * @return void
	 */
	public function boot( Requirements $requirements ): void {
		if ( $this->booted ) {
			return;
		}

		$services = $this->services( $requirements );

		foreach ( $services as $id => $factory ) {
			if ( ! $this->container->has( $id ) ) {
				$this->container->set( $id, $factory );
			}
		}

		$built = array();

		foreach ( array_keys( $services ) as $id ) {
			$built[ $id ] = $this->container->get( $id );
		}

		foreach ( $built as $id => $service ) {
			if ( $service instanceof Registrable && ! isset( $this->registered[ $id ] ) ) {
				$service->register();
				$this->registered[ $id ] = true;
			}
		}

		$this->booted = true;

		/**
		 * Fires after core services are registered. Extension point for add-ons.
		 *
		 * @since 0.1.0
		 *
		 * @param Container $container Service container.
		 */
		do_action( 'wcspr_booted', $this->container );
	}

	/**
	 * Service factories keyed by id. Each later task adds one entry here.
	 *
	 * @param Requirements $requirements Requirements gate.
	 * @return array<string, callable>
	 */
	private function services( Requirements $requirements ): array {
		return array(
			'requirements'        => static function () use ( $requirements ) {
				return $requirements;
			},
			'requirements.notice' => static function () use ( $requirements ) {
				return new RequirementsNotice( $requirements );
			},
			'logger.fallback'     => static function ( Container $container ) {
				$redactor = $container->get( 'redactor' );

				if ( ! $redactor instanceof Redactor ) {
					throw new \LogicException( 'The redactor service must be a Redactor.' );
				}

				return new FallbackLogger( null, $redactor );
			},
			'redactor'            => static function () {
				return new Redactor();
			},
			'log.repository'      => static function () {
				global $wpdb;

				if ( ! $wpdb instanceof \wpdb ) {
					throw new \RuntimeException( 'The wpdb database handle is not available.' );
				}

				return new LogRepository( $wpdb );
			},
			'event.repository'    => static function ( Container $container ) {
				return new EventRepository( self::database(), self::logger_from( $container ) );
			},
			'attempt.repository'  => static function ( Container $container ) {
				return new AttemptRepository( self::database(), self::logger_from( $container ) );
			},
			'audit.repository'    => static function ( Container $container ) {
				$redactor = $container->get( 'redactor' );

				if ( ! $redactor instanceof Redactor ) {
					throw new \LogicException( 'The redactor service must be a Redactor.' );
				}

				return new AuditRepository( self::database(), self::logger_from( $container ), $redactor );
			},
			'detection.listener'  => static function ( Container $container ) {
				$events   = $container->get( 'event.repository' );
				$attempts = $container->get( 'attempt.repository' );
				$audit    = $container->get( 'audit.repository' );
				$redactor = $container->get( 'redactor' );

				if ( ! $events instanceof EventRepository || ! $attempts instanceof AttemptRepository || ! $audit instanceof AuditRepository || ! $redactor instanceof Redactor ) {
					throw new \LogicException( 'The repositories and redactor are required by the detection listener.' );
				}

				return new WcsListener( $events, $attempts, $audit, new EventFactory( $redactor ), self::logger_from( $container ) );
			},
			'followup.scheduler'  => static function ( Container $container ) {
				$events   = $container->get( 'event.repository' );
				$audit    = $container->get( 'audit.repository' );
				$settings = $container->get( 'settings' );

				if ( ! $events instanceof EventRepository || ! $audit instanceof AuditRepository || ! $settings instanceof Settings ) {
					throw new \LogicException( 'The repositories and settings are required by the follow-up scheduler.' );
				}

				$logger = self::logger_from( $container );

				return new FollowUpScheduler( $events, $audit, $settings, new StateCheck( $logger ), $logger );
			},
			'email.log'           => static function ( Container $container ) {
				return new EmailLogRepository( self::database(), self::logger_from( $container ) );
			},
			'email.registrar'     => static function () {
				return new EmailRegistrar();
			},
			'email.dispatcher'    => static function ( Container $container ) {
				$events = $container->get( 'event.repository' );
				$log    = $container->get( 'email.log' );

				if ( ! $events instanceof EventRepository || ! $log instanceof EmailLogRepository ) {
					throw new \LogicException( 'The event repository and email log are required by the email dispatcher.' );
				}

				$logger = self::logger_from( $container );

				return new EmailDispatcher( $events, $log, new StateCheck( $logger ), $logger, array( EmailRegistrar::class, 'find' ), new SendLock( self::database(), $logger ) );
			},
			'email.test'          => static function ( Container $container ) {
				$events = $container->get( 'event.repository' );
				$log    = $container->get( 'email.log' );

				if ( ! $events instanceof EventRepository || ! $log instanceof EmailLogRepository ) {
					throw new \LogicException( 'The event repository and email log are required by the test email handler.' );
				}

				$logger = self::logger_from( $container );

				return new TestEmailHandler( $events, $log, new Guard( $logger ), new RateLimiter(), $logger, array( EmailRegistrar::class, 'find' ) );
			},
			'settings'            => static function () {
				return new Settings();
			},
			'logger'              => static function ( Container $container ) {
				return new Logger(
					$container->get( 'log.repository' ),
					$container->get( 'redactor' ),
					(string) $container->get( 'settings' )->get( 'log_level' ),
					$container->get( 'logger.fallback' )
				);
			},
			'retention'           => static function ( Container $container ) {
				return new RetentionCleanup( $container->get( 'log.repository' ), $container->get( 'logger' ), (int) $container->get( 'settings' )->get( 'retention_days' ) );
			},
			'migrator'            => static function ( Container $container ) {
				global $wpdb;

				if ( ! $wpdb instanceof \wpdb ) {
					throw new \RuntimeException( 'The wpdb database handle is not available.' );
				}

				$logger = $container->get( 'logger' );

				if ( ! $logger instanceof LoggerInterface ) {
					throw new \LogicException( 'The logger service must implement LoggerInterface.' );
				}

				return new Migrator( $wpdb, $logger );
			},
			'admin.menu'          => static function ( Container $container ) use ( $requirements ) {
				$repository = $container->get( 'log.repository' );
				$logger     = $container->get( 'logger' );
				$fallback   = $container->get( 'logger.fallback' );

				if ( ! $repository instanceof LogRepository || ! $logger instanceof LoggerInterface || ! $fallback instanceof LoggerInterface ) {
					throw new \LogicException( 'The log repository, logger and fallback logger services are required by the admin menu.' );
				}

				return new Menu(
					new Guard( $logger ),
					$requirements,
					static function () use ( $repository ) {
						if ( ! class_exists( 'WP_List_Table', false ) ) {
							require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
						}

						// The logs template calls prepare_items(), so it can show an error when the rows cannot be loaded.
						return new LogsListTable( $repository );
					},
					$fallback
				);
			},
			'site.initializer'    => static function () {
				return new SiteInitializer( array( Activator::class, 'activate_site' ) );
			},
			'role.sync'           => static function () {
				return new RoleSync();
			},
		);
	}

	/**
	 * The wpdb global.
	 *
	 * @return \wpdb
	 *
	 * @throws \RuntimeException When wpdb is not available.
	 */
	private static function database(): \wpdb {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			throw new \RuntimeException( 'The wpdb database handle is not available.' );
		}

		return $wpdb;
	}

	/**
	 * The logger service, checked for its type.
	 *
	 * @param Container $container Service container.
	 * @return LoggerInterface
	 *
	 * @throws \LogicException When the service is not a logger.
	 */
	private static function logger_from( Container $container ): LoggerInterface {
		$logger = $container->get( 'logger' );

		if ( ! $logger instanceof LoggerInterface ) {
			throw new \LogicException( 'The logger service must implement LoggerInterface.' );
		}

		return $logger;
	}
}
