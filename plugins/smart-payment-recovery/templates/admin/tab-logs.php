<?php
/**
 * Logs tab: read-only filterable list. Filtering uses GET and changes no state.
 *
 * Included from page.php, which provides $args. The table arrives already prepared.
 *
 * @package SmartPaymentRecovery
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $args ) || ! is_array( $args ) || ! is_object( $args['table'] ) ) {
	return;
}
?>
<form method="get">
	<input type="hidden" name="page" value="<?php echo esc_attr( 'wcspr' ); ?>" />
	<input type="hidden" name="tab" value="<?php echo esc_attr( 'logs' ); ?>" />
	<?php
	$args['table']->search_box( __( 'Search logs', 'smart-payment-recovery' ), 'wcspr-logs' );
	$args['table']->display();
	?>
</form>
