<?php
/**
 * Dashboard tab: empty state until failed payments are detected.
 *
 * Included from page.php, which provides $args.
 *
 * @package SmartPaymentRecovery
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables live in the including method scope.

if ( ! isset( $args ) || ! is_array( $args ) ) {
	return;
}
?>
<?php foreach ( $args['notices'] as $notice_message ) : ?>
	<div class="notice notice-warning inline">
		<p><?php echo esc_html( $notice_message ); ?></p>
	</div>
<?php endforeach; ?>

<div class="card wcspr-empty-state">
	<h2><?php echo esc_html__( 'No failed payments recorded yet', 'smart-payment-recovery' ); ?></h2>
	<p><?php echo esc_html__( 'Failed subscription renewal payments will appear here once detection is active.', 'smart-payment-recovery' ); ?></p>
</div>
