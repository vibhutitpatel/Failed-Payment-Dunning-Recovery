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
?>
<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
	<?php
	settings_fields( Settings::GROUP );
	do_settings_sections( Settings::PAGE );
	submit_button();
	?>
</form>
