<?php
/**
 * Logs tab: read-only filterable list. Filtering uses GET and changes no state.
 *
 * Included from page.php, which provides $args. The table arrives unprepared; its rows are loaded here so a
 * failed query shows an error instead of an empty list.
 *
 * @package SmartPaymentRecovery
 */

defined( 'ABSPATH' ) || exit;

use SmartPaymentRecovery\Logging\LoggerInterface;

if ( ! isset( $args ) || ! is_array( $args ) || ! is_object( $args['table'] ) ) {
	return;
}

try {
	$args['table']->prepare_items();
} catch ( \RuntimeException $e ) {
	// The exception message names the table only, never the query or the database error text.
	if ( isset( $args['logger'] ) && $args['logger'] instanceof LoggerInterface ) {
		$args['logger']->error( 'Logs could not be loaded.', array( 'error' => $e->getMessage() ) );
	} else {
		// No logger was passed: still record the failure rather than drop it.
		( new \SmartPaymentRecovery\Logging\FallbackLogger() )->error( 'Logs could not be loaded.', array( 'error' => $e->getMessage() ) );
	}
	?>
	<div class="notice notice-error inline"><p><?php echo esc_html__( 'Logs could not be loaded.', 'smart-payment-recovery' ); ?></p></div>
	<?php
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
