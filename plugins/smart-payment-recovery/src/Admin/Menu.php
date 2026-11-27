<?php
/**
 * Admin menu and page.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Admin;

use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Core\Requirements;
use SmartPaymentRecovery\Logging\LoggerInterface;
use SmartPaymentRecovery\Security\Guard;

/**
 * Registers the WooCommerce submenu page, enqueues its assets on that screen only and renders the tabs.
 */
final class Menu implements Registrable {

	/**
	 * Page slug.
	 */
	const SLUG = 'wcspr';

	/**
	 * Capability guard.
	 *
	 * @var Guard
	 */
	private $guard;

	/**
	 * Requirements gate.
	 *
	 * @var Requirements
	 */
	private $requirements;

	/**
	 * Builds the logs list table when the logs tab renders.
	 *
	 * @var callable
	 */
	private $table_factory;

	/**
	 * Fallback logger for failures the database logger cannot record (the logs tab failing to load).
	 *
	 * @var LoggerInterface
	 */
	private $fallback;

	/**
	 * Hook suffix returned by add_submenu_page(), or an empty string.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param Guard           $guard         Capability guard.
	 * @param Requirements    $requirements  Requirements gate.
	 * @param callable        $table_factory Returns the logs list table object; the logs template loads its rows.
	 * @param LoggerInterface $fallback      Fallback logger.
	 */
	public function __construct( Guard $guard, Requirements $requirements, callable $table_factory, LoggerInterface $fallback ) {
		$this->guard         = $guard;
		$this->requirements  = $requirements;
		$this->table_factory = $table_factory;
		$this->fallback      = $fallback;
	}

	/**
	 * Register hooks. Does nothing outside the admin.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Add the submenu page under WooCommerce.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		$title  = __( 'Payment Recovery', 'smart-payment-recovery' );
		$suffix = add_submenu_page( 'woocommerce', $title, $title, Capabilities::VIEW, self::SLUG, array( $this, 'render' ) );

		$this->hook_suffix = is_string( $suffix ) ? $suffix : '';
	}

	/**
	 * Enqueue the admin assets, only on this plugin's screen.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ): void {
		if ( '' === $this->hook_suffix || $hook !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'wcspr-admin', WCSPR_URL . 'assets/css/admin.css', array(), WCSPR_VERSION );
		wp_enqueue_script( 'wcspr-admin', WCSPR_URL . 'assets/js/admin.js', array(), WCSPR_VERSION, true );
	}

	/**
	 * Render the page for the current tab, after the capability check.
	 *
	 * @return void
	 */
	public function render(): void {
		$tabs = Tabs::all();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Tabs::current() unslashes and sanitizes; read-only navigation.
		$slug = Tabs::current( $_GET );
		$tab  = $tabs[ $slug ];

		$this->guard->require_cap( $tab['cap'] );

		$nav = array();
		foreach ( Tabs::permitted() as $nav_slug => $nav_tab ) {
			$nav[] = array(
				'label'  => $nav_tab['label'],
				'url'    => add_query_arg(
					array(
						'page' => self::SLUG,
						'tab'  => $nav_slug,
					),
					admin_url( 'admin.php' )
				),
				'active' => $nav_slug === $slug,
			);
		}

		$args = array(
			'tab'      => $slug,
			'nav'      => $nav,
			'template' => $tab['template'],
			'notices'  => 'dashboard' === $slug ? $this->requirements->soft_failures() : array(),
			'table'    => 'logs' === $slug ? ( $this->table_factory )() : null,
			'logger'   => $this->fallback,
		);

		$this->include_template( WCSPR_PATH . 'templates/admin/page.php', $args );
	}

	/**
	 * Include a template with an explicit argument array.
	 *
	 * @param string       $file Template file inside this plugin.
	 * @param array<mixed> $args Variables for the template, read as $args.
	 * @return void
	 */
	private function include_template( string $file, array $args ): void {
		include $file;
	}
}
