<?php
/**
 * Minimal PSR-4 style autoloader for the plugin namespace.
 *
 * @package SmartPaymentRecovery
 */

defined( 'ABSPATH' ) || exit;

// Registers the loader; class files live under src/ only.

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'SmartPaymentRecovery\\';

		if ( ! is_string( $class_name ) || 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		// Only plain class names: letters, digits, underscores and namespace separators.
		if ( ! preg_match( '/^[A-Za-z0-9_\\\\]+$/', $class_name ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = __DIR__ . '/src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);
