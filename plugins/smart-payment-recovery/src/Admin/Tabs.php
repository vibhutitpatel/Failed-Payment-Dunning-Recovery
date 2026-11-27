<?php
/**
 * Admin tab map.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Admin;

use SmartPaymentRecovery\Core\Capabilities;
use SmartPaymentRecovery\Security\Request;

/**
 * The tabs of the plugin admin page and the rules for adding more.
 */
final class Tabs {

	/**
	 * Every tab in display order: built-in tabs first, then valid filtered additions.
	 *
	 * The `wcspr_admin_tabs` filter may append tabs shaped as `slug => array( label, cap, template )`.
	 * It can never replace or remove a built-in tab. An addition is dropped unless its slug is
	 * identical to sanitize_key() of itself, cap and label are strings (cap not empty), and its
	 * template resolves with realpath() to a file inside this plugin's `templates/` directory.
	 * Add-ons that ship their own templates will need that allow-list extended in a later task.
	 *
	 * @return array<string, array{label: string, cap: string, template: string}>
	 */
	public static function all(): array {
		$tabs = array(
			'dashboard' => array(
				'label'    => __( 'Dashboard', 'smart-payment-recovery' ),
				'cap'      => Capabilities::VIEW,
				'template' => WCSPR_PATH . 'templates/admin/tab-dashboard.php',
			),
			'settings'  => array(
				'label'    => __( 'Settings', 'smart-payment-recovery' ),
				'cap'      => Capabilities::SETTINGS,
				'template' => WCSPR_PATH . 'templates/admin/tab-settings.php',
			),
			'logs'      => array(
				'label'    => __( 'Logs', 'smart-payment-recovery' ),
				'cap'      => Capabilities::LOGS,
				'template' => WCSPR_PATH . 'templates/admin/tab-logs.php',
			),
		);

		/**
		 * Filters the admin tabs. Built-in tabs cannot be replaced; invalid additions are dropped.
		 *
		 * @since 0.1.0
		 *
		 * @param mixed $tabs Array of tabs keyed by slug, each with label, cap and template. A non-array result is ignored.
		 */
		$filtered = apply_filters( 'wcspr_admin_tabs', $tabs );

		if ( ! is_array( $filtered ) ) {
			return $tabs;
		}

		foreach ( $filtered as $slug => $entry ) {
			if ( isset( $tabs[ $slug ] ) || ! self::is_valid( $slug, $entry ) ) {
				continue;
			}

			$tabs[ $slug ] = array(
				'label'    => $entry['label'],
				'cap'      => $entry['cap'],
				'template' => $entry['template'],
			);
		}

		return $tabs;
	}

	/**
	 * Tabs the current user may open, in display order.
	 *
	 * @return array<string, array{label: string, cap: string, template: string}>
	 */
	public static function permitted(): array {
		return array_filter(
			self::all(),
			static function ( array $tab ): bool {
				return current_user_can( $tab['cap'] );
			}
		);
	}

	/**
	 * Slug of the tab to show. An unknown or forbidden request falls back to the first permitted tab.
	 *
	 * @param array<mixed> $get Raw $_GET (unslashed and sanitized here).
	 * @return string
	 */
	public static function current( array $get ): string {
		$requested = Request::key( $get, 'tab', '' );
		$permitted = self::permitted();

		if ( isset( $permitted[ $requested ] ) ) {
			return $requested;
		}

		$slugs = array_keys( $permitted );
		if ( array() === $slugs ) {
			// Nothing is permitted: return the first tab so the caller's capability check denies it.
			$slugs = array_keys( self::all() );
		}

		return (string) $slugs[0];
	}

	/**
	 * Whether a filtered entry is safe to list.
	 *
	 * @param mixed $slug  Array key.
	 * @param mixed $entry Entry.
	 * @return bool
	 * @phpstan-assert-if-true array{label: string, cap: string, template: string} $entry
	 */
	private static function is_valid( $slug, $entry ): bool {
		if ( ! is_string( $slug ) || '' === $slug || sanitize_key( $slug ) !== $slug ) {
			return false;
		}

		if ( ! is_array( $entry )
			|| ! isset( $entry['label'], $entry['cap'], $entry['template'] )
			|| ! is_string( $entry['label'] )
			|| ! is_string( $entry['cap'] )
			|| '' === $entry['cap']
			|| ! is_string( $entry['template'] )
			// A NUL byte makes realpath() warn on PHP 7.4 and throw on PHP 8; reject it before the path is resolved.
			|| false !== strpos( $entry['template'], "\0" )
		) {
			return false;
		}

		return self::is_inside_templates( $entry['template'] );
	}

	/**
	 * Whether a path resolves to a file inside the plugin templates directory.
	 *
	 * @param string $template Template path.
	 * @return bool
	 */
	private static function is_inside_templates( string $template ): bool {
		$root = realpath( WCSPR_PATH . 'templates/' );
		$file = realpath( $template );

		if ( false === $root || false === $file || ! is_file( $file ) ) {
			return false;
		}

		$root = rtrim( str_replace( '\\', '/', $root ), '/' ) . '/';
		$file = str_replace( '\\', '/', $file );

		return 0 === strpos( $file, $root );
	}
}
