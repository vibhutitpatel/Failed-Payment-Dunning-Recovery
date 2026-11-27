<?php
/**
 * Autoloader tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit;

/**
 * Exercises autoload.php against a temporary plugin directory.
 */
class AutoloaderTest extends TestCase {

	/**
	 * Temporary plugin directory.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Loader registered by the temp copy.
	 *
	 * @var callable|null
	 */
	private $loader;

	/**
	 * Build a temp plugin dir holding a copy of autoload.php.
	 */
	protected function set_up() {
		parent::set_up();

		$this->dir = sys_get_temp_dir() . '/wcspr-autoload-' . uniqid( '', true );
		mkdir( $this->dir . '/src/Fixture', 0777, true );

		copy(
			dirname( __DIR__, 2 ) . '/plugins/smart-payment-recovery/autoload.php',
			$this->dir . '/autoload.php'
		);
		file_put_contents(
			$this->dir . '/src/Fixture/Loaded.php',
			"<?php\nnamespace SmartPaymentRecovery\\Fixture;\nclass Loaded {}\n"
		);
		// Sits outside src/; including it would set the marker.
		file_put_contents(
			$this->dir . '/x.php',
			"<?php\n\$GLOBALS['wcspr_traversal_marker'] = true;\n"
		);
		unset( $GLOBALS['wcspr_traversal_marker'] );

		$before = spl_autoload_functions();
		require $this->dir . '/autoload.php';
		$after = spl_autoload_functions();

		$this->loader = end( $after );
		$this->assertCount( count( $before ) + 1, $after );
	}

	/**
	 * Unregister the loader and remove files.
	 */
	protected function tear_down() {
		spl_autoload_unregister( $this->loader );
		foreach ( array( '/src/Fixture/Loaded.php', '/x.php', '/autoload.php' ) as $file ) {
			unlink( $this->dir . $file );
		}
		rmdir( $this->dir . '/src/Fixture' );
		rmdir( $this->dir . '/src' );
		// Windows may still hold the included file briefly; a leftover empty temp dir is harmless.
		@rmdir( $this->dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		unset( $GLOBALS['wcspr_traversal_marker'] );
		parent::tear_down();
	}

	/**
	 * A class in the plugin namespace is loaded from src/.
	 */
	public function test_loads_class_in_namespace() {
		$this->assertTrue( class_exists( 'SmartPaymentRecovery\\Fixture\\Loaded' ) );
	}

	/**
	 * Other namespaces are left alone.
	 */
	public function test_ignores_foreign_namespace() {
		$this->assertNull( call_user_func( $this->loader, 'OtherVendor\\Fixture\\Loaded' ) );
		$this->assertFalse( class_exists( 'OtherVendor\\Fixture\\Loaded', false ) );
	}

	/**
	 * Traversal sequences never reach an include.
	 */
	public function test_rejects_path_traversal_in_class_name() {
		call_user_func( $this->loader, 'SmartPaymentRecovery\\..\\x' );

		$this->assertArrayNotHasKey( 'wcspr_traversal_marker', $GLOBALS );
		$this->assertFalse( class_exists( 'SmartPaymentRecovery\\..\\x', false ) );
	}
}
