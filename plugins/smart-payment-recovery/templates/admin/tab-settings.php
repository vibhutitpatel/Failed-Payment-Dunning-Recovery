<?php
/**
 * Settings tab. The Settings API validates the nonce and capability on options.php.
 *
 * Included from page.php, which provides $args.
 *
 * @package SmartPaymentRecovery
 */

defined( 'ABSPATH' ) || exit;

use SmartPaymentRecovery\Admin\Settings;

if ( ! isset( $args ) || ! is_array( $args ) ) {
	return;
}

// Core prints settings notices by itself only on pages under options-general.php; this page sits under WooCommerce.
// No argument, so the "Settings saved." notice (general/settings_updated) shows too.
settings_errors();
?>
<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
	<?php
	settings_fields( Settings::GROUP );
	do_settings_sections( Settings::PAGE );
	submit_button();
	?>
</form>
