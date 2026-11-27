<?php
/**
 * Plugin service wiring.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

use SmartPaymentRecovery\Admin\RequirementsNotice;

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
	 * @param Requirements $requirements Requirements gate.
	 * @return void
	 */
	public function boot( Requirements $requirements ): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		$services = $this->services( $requirements );

		foreach ( $services as $id => $factory ) {
			$this->container->set( $id, $factory );
		}

		foreach ( array_keys( $services ) as $id ) {
			$service = $this->container->get( $id );

			if ( $service instanceof Registrable ) {
				$service->register();
			}
		}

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
		);
	}
}
