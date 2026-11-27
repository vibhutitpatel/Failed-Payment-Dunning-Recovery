<?php
/**
 * Recovery email (HTML).
 *
 * Theme override: copy to yourtheme/woocommerce/emails/wcspr-recovery.php.
 *
 * Variables (set by RecoveryEmail): $email_heading, $order, $subscription, $pay_url, $update_payment_url,
 * $amount_html, $additional_content, $template_key, $is_test, $sent_to_admin, $plain_text, $email.
 *
 * The header and footer actions are WooCommerce's: WC_Emails::email_header() and email_footer() load
 * emails/email-header.php and emails/email-footer.php.
 *
 * @package SmartPaymentRecovery
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $order, $email_heading, $pay_url, $amount_html, $template_key ) ) {
	return;
}

$wcspr_update_url = isset( $update_payment_url ) ? (string) $update_payment_url : '';
$wcspr_extra      = isset( $additional_content ) ? (string) $additional_content : '';

/**
 * Output the WooCommerce email header (WC_Emails::email_header()).
 *
 * @since 0.1.0 (Fires a WooCommerce core hook.)
 *
 * @hooked WC_Emails::email_header() Output the email header
 */
do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
?>

<?php if ( ! empty( $is_test ) ) : ?>
	<p><strong><?php echo esc_html__( 'This is a test email. Links point to the My Account page.', 'smart-payment-recovery' ); ?></strong></p>
<?php endif; ?>

<?php if ( 'final' === $template_key ) : ?>
	<p><?php echo esc_html__( 'This is a final reminder that a payment for your order is still outstanding.', 'smart-payment-recovery' ); ?></p>
<?php elseif ( 'reminder' === $template_key ) : ?>
	<p><?php echo esc_html__( 'This is a reminder that a payment for your order is still outstanding.', 'smart-payment-recovery' ); ?></p>
<?php else : ?>
	<p><?php echo esc_html__( 'We could not process the payment for your order.', 'smart-payment-recovery' ); ?></p>
<?php endif; ?>

<p>
	<?php echo esc_html__( 'Order number:', 'smart-payment-recovery' ); ?> <?php echo esc_html( $order->get_order_number() ); ?><br />
	<?php echo esc_html__( 'Amount due:', 'smart-payment-recovery' ); ?> <?php echo wp_kses_post( $amount_html ); ?>
</p>

<p>
	<a href="<?php echo esc_url( $pay_url ); ?>"><?php echo esc_html__( 'Pay now', 'smart-payment-recovery' ); ?></a>
</p>

<?php if ( '' !== $wcspr_update_url ) : ?>
	<p>
		<a href="<?php echo esc_url( $wcspr_update_url ); ?>"><?php echo esc_html__( 'Update payment method', 'smart-payment-recovery' ); ?></a>
	</p>
<?php endif; ?>

<p><?php echo esc_html__( 'If you have any questions, please contact the store.', 'smart-payment-recovery' ); ?></p>

<?php
if ( '' !== $wcspr_extra ) {
	echo wp_kses_post( wpautop( wptexturize( $wcspr_extra ) ) );
}

/**
 * Output the WooCommerce email footer (WC_Emails::email_footer()).
 *
 * @since 0.1.0 (Fires a WooCommerce core hook.)
 *
 * @hooked WC_Emails::email_footer() Output the email footer
 */
do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
