<?php
/**
 * Capabilities and the support role.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Core;

/**
 * Capability matrix, role provisioning and revocation. Only touches wcspr_* capabilities.
 */
final class Capabilities {

	const VIEW         = 'wcspr_view_recovery';
	const MANAGE       = 'wcspr_manage_recovery';
	const SETTINGS     = 'wcspr_manage_settings';
	const EXPORT       = 'wcspr_export_reports';
	const LOGS         = 'wcspr_view_logs';
	const SUPPORT_ROLE = 'wcspr_support';

	/**
	 * WooCommerce's admin-access capability, held only by the support role.
	 *
	 * WC_Admin::prevent_admin_access() redirects any user without edit_posts, manage_woocommerce or
	 * view_admin_dashboard away from wp-admin. Without it the support role could never reach the plugin page.
	 * WooCommerce owns the capability name; this plugin adds it to, and removes it from, its own role only.
	 */
	const SUPPORT_ADMIN_ACCESS = 'view_admin_dashboard';

	/**
	 * Option holding the plugin settings array. Task 8's Settings class reuses this.
	 */
	const SETTINGS_OPTION = 'wcspr_settings';

	/**
	 * Every capability this plugin owns.
	 */
	const ALL = array( self::VIEW, self::MANAGE, self::SETTINGS, self::EXPORT, self::LOGS );

	/**
	 * Settings array with defaults for a missing or malformed option.
	 *
	 * @return array<mixed>
	 */
	public static function settings(): array {
		$settings = get_option( self::SETTINGS_OPTION, array() );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Whether a boolean setting is on. Only true or "1" counts, so "0", "no" and "" are off.
	 *
	 * @param string $key Settings key.
	 * @return bool
	 */
	public static function setting_enabled( string $key ): bool {
		$settings = self::settings();

		return Flag::is_on( $settings[ $key ] ?? null );
	}

	/**
	 * Role => capabilities. Filterable, then sanitized to known roles keys and known wcspr capabilities.
	 *
	 * @return array<string, string[]>
	 */
	public static function matrix(): array {
		$shop_manager = array( self::VIEW, self::MANAGE, self::SETTINGS, self::EXPORT );

		if ( self::setting_enabled( 'logs_for_shop_manager' ) ) {
			$shop_manager[] = self::LOGS;
		}

		$matrix = array(
			'administrator'    => self::ALL,
			'shop_manager'     => $shop_manager,
			self::SUPPORT_ROLE => array( self::VIEW ),
		);

		/**
		 * Filters the role to capability matrix.
		 *
		 * @since 0.1.0
		 *
		 * @param mixed $matrix Role => capabilities. Treated as untrusted and sanitized afterwards.
		 */
		$filtered = apply_filters( 'wcspr_capability_matrix', $matrix );

		if ( ! is_array( $filtered ) ) {
			return $matrix;
		}

		$clean = array();

		foreach ( $filtered as $role => $caps ) {
			if ( ! is_string( $role ) || '' === $role || ! is_array( $caps ) ) {
				continue;
			}

			$clean[ $role ] = array_values(
				array_unique(
					array_filter(
						$caps,
						static function ( $cap ) {
							return is_string( $cap ) && in_array( $cap, self::ALL, true );
						}
					)
				)
			);
		}

		return $clean;
	}

	/**
	 * Create the support role if missing, then add and remove plugin capabilities to match the matrix.
	 * The support role also gets SUPPORT_ADMIN_ACCESS. Idempotent; safe to call again after settings change.
	 *
	 * @return void
	 */
	public static function grant(): void {
		if ( null === get_role( self::SUPPORT_ROLE ) ) {
			add_role(
				self::SUPPORT_ROLE,
				__( 'Payment Recovery Support', 'smart-payment-recovery' ),
				array( 'read' => true )
			);
		}

		$matrix = self::matrix();
		$roles  = array_unique( array_merge( array( 'administrator', 'shop_manager', self::SUPPORT_ROLE ), array_keys( $matrix ) ) );

		foreach ( $roles as $name ) {
			$role = get_role( $name );

			if ( null === $role ) {
				continue; // The role does not exist on this site, for example WooCommerce roles are absent.
			}

			$wanted = $matrix[ $name ] ?? array();

			foreach ( self::ALL as $cap ) {
				if ( in_array( $cap, $wanted, true ) ) {
					$role->add_cap( $cap );
				} elseif ( isset( $role->capabilities[ $cap ] ) ) {
					$role->remove_cap( $cap );
				}
			}
		}

		$support = get_role( self::SUPPORT_ROLE );

		if ( null !== $support ) {
			$support->add_cap( self::SUPPORT_ADMIN_ACCESS );
		}
	}

	/**
	 * Remove every wcspr_* capability except the wcspr_pro_* ones (owned by Pro) from every role and delete the support role.
	 * SUPPORT_ADMIN_ACCESS is removed from the support role only; other roles that hold it keep it.
	 *
	 * @return void
	 */
	public static function revoke(): void {
		$names = array_keys( wp_roles()->get_names() );

		foreach ( $names as $name ) {
			$role = get_role( (string) $name );

			if ( null === $role ) {
				continue;
			}

			foreach ( array_keys( $role->capabilities ) as $cap ) {
				// Pro owns wcspr_pro_* capabilities; Free never strips them.
				if ( 0 === strpos( (string) $cap, 'wcspr_' ) && 0 !== strpos( (string) $cap, 'wcspr_pro_' ) ) {
					$role->remove_cap( (string) $cap );
				}
			}
		}

		$support = get_role( self::SUPPORT_ROLE );

		if ( null !== $support ) {
			$support->remove_cap( self::SUPPORT_ADMIN_ACCESS );
		}

		remove_role( self::SUPPORT_ROLE );
	}
}
