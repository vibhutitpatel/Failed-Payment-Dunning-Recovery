<?php
/**
 * Admin menu tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Admin\Menu;
use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Core\Registrable;
use SmartPaymentRecovery\Core\Requirements;
use SmartPaymentRecovery\Security\Guard;
use SmartPaymentRecovery\Tests\Unit\Support\FakeEnvironment;
use SmartPaymentRecovery\Tests\Unit\Support\RecordingLogger;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers menu registration, asset scoping, tab rendering and authorization.
 */
class MenuTest extends TestCase {

	/**
	 * Recording logger behind the guard.
	 *
	 * @var RecordingLogger
	 */
	private $logger;

	/**
	 * Recording fallback logger handed to the logs template.
	 *
	 * @var RecordingLogger
	 */
	private $fallback;

	/**
	 * Stub the helpers the page uses.
	 */
	protected function set_up() {
		parent::set_up();
		$this->logger   = new RecordingLogger();
		$this->fallback = new RecordingLogger();

		Functions\when( 'wp_unslash' )->alias(
			static function ( $value ) {
				return is_string( $value ) ? stripslashes( $value ) : $value;
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.test/wp-admin/' . $path;
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
	}

	/**
	 * Clean request globals.
	 */
	protected function tear_down() {
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	/**
	 * Build a menu.
	 *
	 * @param array         $env           Environment overrides.
	 * @param callable|null $table_factory Table factory.
	 * @return Menu
	 */
	private function menu( array $env = array(), $table_factory = null ): Menu {
		return new Menu(
			new Guard( $this->logger ),
			new Requirements( new FakeEnvironment( $env ) ),
			$table_factory ? $table_factory : static function () {
				throw new \LogicException( 'The table factory must not be called for this tab.' );
			},
			$this->fallback
		);
	}

	/**
	 * Render and capture output.
	 *
	 * @param Menu $menu Menu.
	 * @return string
	 */
	private function render( Menu $menu ): string {
		ob_start();
		try {
			$menu->render();
		} finally {
			$output = (string) ob_get_clean();
		}
		return $output;
	}

	/**
	 * Visible text of rendered HTML: tags and attributes removed, so only copy and numbers remain.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function text_of( string $html ): string {
		return strip_tags( $html );
	}

	/**
	 * Registers its hooks only in the admin.
	 */
	public function test_registers_hooks_only_in_admin() {
		Functions\when( 'is_admin' )->justReturn( false );
		$menu = $this->menu();
		$this->assertInstanceOf( Registrable::class, $menu );
		$menu->register();
		$this->assertFalse( has_action( 'admin_menu', array( $menu, 'add_menu' ) ) );
		$this->assertFalse( has_action( 'admin_enqueue_scripts', array( $menu, 'enqueue_assets' ) ) );

		Functions\when( 'is_admin' )->justReturn( true );
		$menu->register();
		$this->assertNotFalse( has_action( 'admin_menu', array( $menu, 'add_menu' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $menu, 'enqueue_assets' ) ) );
	}

	/**
	 * The submenu needs the view capability.
	 */
	public function test_menu_uses_view_capability() {
		Functions\expect( 'add_submenu_page' )
			->once()
			->with( 'woocommerce', 'Payment Recovery', 'Payment Recovery', Capabilities::VIEW, 'wcspr', \Mockery::type( 'array' ) )
			->andReturn( 'woocommerce_page_wcspr' );

		$this->menu()->add_menu();
		$this->addToAssertionCount( 1 ); // The Mockery expectation above is verified on tear down.
	}

	/**
	 * Assets load on the plugin screen and nowhere else.
	 */
	public function test_assets_only_enqueued_on_own_screen() {
		Functions\when( 'add_submenu_page' )->justReturn( 'woocommerce_page_wcspr' );
		$styles  = array();
		$scripts = array();
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( ...$args ) use ( &$styles ) {
				$styles[] = $args;
			}
		);
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( ...$args ) use ( &$scripts ) {
				$scripts[] = $args;
			}
		);

		$menu = $this->menu();
		$menu->add_menu();

		$menu->enqueue_assets( 'edit.php' );
		$menu->enqueue_assets( 'woocommerce_page_wc-settings' );
		$menu->enqueue_assets( '' );
		$this->assertSame( array(), $styles );
		$this->assertSame( array(), $scripts );

		$menu->enqueue_assets( 'woocommerce_page_wcspr' );
		$this->assertSame( array( array( 'wcspr-admin', WCSPR_URL . 'assets/css/admin.css', array(), WCSPR_VERSION ) ), $styles );
		$this->assertSame( array( array( 'wcspr-admin', WCSPR_URL . 'assets/js/admin.js', array(), WCSPR_VERSION, true ) ), $scripts );
	}

	/**
	 * Nothing loads when the page was never added (no capability).
	 */
	public function test_no_assets_when_menu_was_not_added() {
		Functions\when( 'add_submenu_page' )->justReturn( false );
		Functions\expect( 'wp_enqueue_style' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();

		$menu = $this->menu();
		$menu->add_menu();
		$menu->enqueue_assets( '' );
		$menu->enqueue_assets( 'anything' );
		$this->addToAssertionCount( 1 ); // The never() expectations above are verified on tear down.
	}

	/**
	 * The shipped asset files exist.
	 */
	public function test_asset_files_exist() {
		$this->assertFileExists( WCSPR_PATH . 'assets/css/admin.css' );
		$this->assertFileExists( WCSPR_PATH . 'assets/js/admin.js' );
	}

	/**
	 * Tab links and labels are escaped, and a tab the user cannot open is not listed.
	 */
	public function test_tab_links_escaped_and_only_permitted_tabs_shown() {
		$calls = array(
			'esc_html' => array(),
			'esc_url'  => array(),
			'esc_attr' => array(),
		);
		foreach ( array_keys( $calls ) as $fn ) {
			Functions\when( $fn )->alias(
				static function ( $text ) use ( &$calls, $fn ) {
					$calls[ $fn ][] = $text;
					return htmlspecialchars( (string) $text, ENT_QUOTES );
				}
			);
		}
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return Capabilities::LOGS !== $cap;
			}
		);
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				if ( 'wcspr_admin_tabs' === $hook ) {
					$value['extra'] = array(
						'label'    => '<img src=x onerror=alert(1)>',
						'cap'      => Capabilities::VIEW,
						'template' => WCSPR_PATH . 'templates/admin/tab-dashboard.php',
					);
				}
				return $value;
			}
		);

		$_GET['tab'] = 'settings';
		Functions\when( 'settings_errors' )->justReturn( null );
		Functions\when( 'settings_fields' )->justReturn( null );
		Functions\when( 'do_settings_sections' )->justReturn( null );
		Functions\when( 'submit_button' )->justReturn( null );

		$output = $this->render( $this->menu() );

		$this->assertContains( 'https://example.test/wp-admin/admin.php?page=wcspr&tab=dashboard', $calls['esc_url'] );
		$this->assertContains( 'https://example.test/wp-admin/admin.php?page=wcspr&tab=settings', $calls['esc_url'] );
		$this->assertContains( '<img src=x onerror=alert(1)>', $calls['esc_html'] );
		$this->assertStringNotContainsString( '<img', $output );
		$this->assertStringNotContainsString( 'tab=logs', $output, 'A forbidden tab must not be linked.' );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $output );

		$this->assertSame( 1, substr_count( $output, 'nav-tab-active' ) );
		$this->assertSame( 1, substr_count( $output, 'aria-current="page"' ) );
		$this->assertMatchesRegularExpression( '/class="nav-tab nav-tab-active"[^>]*aria-current="page"[^>]*>Settings</', $output );
		$this->assertStringContainsString( 'class="wrap wcspr-admin"', $output );
		$this->assertStringContainsString( 'nav-tab-wrapper', $output );
	}

	/**
	 * A forbidden tab request renders the fallback tab, not the forbidden one.
	 */
	public function test_forbidden_tab_request_renders_fallback() {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return Capabilities::VIEW === $cap;
			}
		);
		$_GET['tab'] = 'settings';

		$output = $this->render( $this->menu() );

		$this->assertStringContainsString( 'No failed payments recorded yet', $output );
		$this->assertStringNotContainsString( 'options.php', $output );
	}

	/**
	 * A VIEW-only user who asks for the logs tab gets the fallback tab, and the logs table is never built.
	 */
	public function test_view_only_user_requesting_logs_gets_fallback_without_building_table() {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return Capabilities::VIEW === $cap;
			}
		);
		$_GET['tab'] = 'logs';
		$built       = 0;

		$output = $this->render(
			$this->menu(
				array(),
				static function () use ( &$built ) {
					++$built;
					return new \stdClass();
				}
			)
		);

		$this->assertSame( 0, $built, 'The logs table factory must not run for a user without the logs capability.' );
		$this->assertStringContainsString( 'No failed payments recorded yet', $output );
		$this->assertStringNotContainsString( 'tab=logs', $output );
		$this->assertSame( array(), $this->logger->entries );
	}

	/**
	 * The dashboard is an honest empty state with no numbers.
	 */
	public function test_dashboard_shows_no_fake_numbers() {
		$output = $this->render( $this->menu() );

		$this->assertStringContainsString( 'No failed payments recorded yet', $output );
		$this->assertStringContainsString( 'wcspr-empty-state', $output );
		$this->assertDoesNotMatchRegularExpression( '/\d/', $this->text_of( $output ) );
		$this->assertStringNotContainsString( 'notice-warning', $output );
	}

	/**
	 * The dashboard shows the soft requirement messages when Subscriptions is inactive.
	 */
	public function test_dashboard_shows_soft_requirement_notice() {
		$output = $this->render( $this->menu( array( 'wcs' => false ) ) );

		$this->assertStringContainsString( 'notice notice-warning inline', $output );
		$this->assertStringContainsString( 'WooCommerce Subscriptions was not detected.', $output );
		$this->assertDoesNotMatchRegularExpression( '/\d/', $this->text_of( $output ) );
	}

	/**
	 * The settings tab posts the registered settings group to options.php.
	 */
	public function test_settings_tab_posts_registered_group_to_options_php() {
		$seen = array();
		Functions\when( 'settings_errors' )->justReturn( null );
		Functions\when( 'settings_fields' )->alias(
			static function ( $group ) use ( &$seen ) {
				$seen['group'] = $group;
			}
		);
		Functions\when( 'do_settings_sections' )->alias(
			static function ( $page ) use ( &$seen ) {
				$seen['page'] = $page;
			}
		);
		Functions\when( 'submit_button' )->alias(
			static function () use ( &$seen ) {
				$seen['submit'] = true;
			}
		);
		$_GET['tab'] = 'settings';

		$output = $this->render( $this->menu() );

		$this->assertSame(
			array(
				'group'  => 'wcspr_settings_group',
				'page'   => 'wcspr_settings',
				'submit' => true,
			),
			$seen
		);
		$this->assertStringContainsString( 'action="https://example.test/wp-admin/options.php"', $output );
		$this->assertStringContainsString( 'method="post"', $output );
	}

	/**
	 * The logs tab is a GET form with hidden page and tab fields around the table.
	 */
	public function test_logs_tab_renders_get_form_with_table() {
		$table       = new class() {
			/**
			 * Search box call.
			 *
			 * @var array
			 */
			public $search = array();

			/**
			 * Whether prepare_items() ran.
			 *
			 * @var bool
			 */
			public $prepared = false;

			/**
			 * Load rows.
			 */
			public function prepare_items() {
				$this->prepared = true;
			}

			/**
			 * Search box.
			 *
			 * @param string $text     Button text.
			 * @param string $input_id Input id.
			 */
			public function search_box( $text, $input_id ) {
				$this->search = array( $text, $input_id );
				echo '<p class="search-box"></p>';
			}

			/**
			 * Display.
			 */
			public function display() {
				echo '<table class="wp-list-table"></table>';
			}
		};
		$_GET['tab'] = 'logs';
		$prepared    = false;
		$menu        = $this->menu(
			array(),
			static function () use ( $table, &$prepared ) {
				$prepared = true;
				return $table;
			}
		);

		$output = $this->render( $menu );

		$this->assertTrue( $prepared );
		$this->assertTrue( $table->prepared, 'The logs template loads the rows.' );
		$this->assertStringContainsString( '<form method="get">', $output );
		$this->assertStringContainsString( '<input type="hidden" name="page" value="wcspr" />', $output );
		$this->assertStringContainsString( '<input type="hidden" name="tab" value="logs" />', $output );
		$this->assertStringContainsString( 'wp-list-table', $output );
		$this->assertSame( array( 'Search logs', 'wcspr-logs' ), $table->search );
	}

	/**
	 * Without the tab capability the page dies before any template output and the denial is logged.
	 */
	public function test_render_denies_without_cap() {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_die' )->alias(
			static function ( $message, $title, $args ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double.
				throw new \RuntimeException( 'wp_die:' . $args['response'] );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);
		$_GET['tab'] = 'settings';

		ob_start();
		try {
			$this->menu()->render();
			$this->fail( 'wp_die was not called.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die:403', $e->getMessage() );
		} finally {
			$output = (string) ob_get_clean();
		}

		$this->assertSame( '', $output, 'No template output before the capability check.' );
		$this->assertCount( 1, $this->logger->at( 'warning' ) );
		$this->assertSame( 'authorization denied', $this->logger->entries[0]['message'] );
		$this->assertSame( Capabilities::VIEW, $this->logger->entries[0]['context']['cap'] );
	}
}
