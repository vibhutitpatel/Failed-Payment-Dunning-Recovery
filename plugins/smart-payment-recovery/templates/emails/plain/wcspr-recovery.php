<?php
/**
 * Recovery email (plain text).
 *
 * Theme override: copy to yourtheme/woocommerce/emails/plain/wcspr-recovery.php.
 *
 * @package SmartPaymentRecovery
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $order, $email_heading, $pay_url, $amount_html, $template_key ) ) {
	return;
}

$wcspr_update_url = isset( $update_payment_url ) ? (string) $update_payment_url : '';
$wcspr_extra      = isset( $additional_content ) ? (string) $additional_content : '';

echo '= ' . esc_html( wp_strip_all_tags( wptexturize( $email_heading ) ) ) . " =\n\n";

if ( 'final' === $template_key ) {
	echo esc_html__( 'This is a final reminder that a payment for your order is still outstanding.', 'smart-payment-recovery' ) . "\n\n";
} elseif ( 'reminder' === $template_key ) {
	echo esc_html__( 'This is a reminder that a payment for your order is still outstanding.', 'smart-payment-recovery' ) . "\n\n";
} else {
	echo esc_html__( 'We could not process the payment for your order.', 'smart-payment-recovery' ) . "\n\n";
}

echo esc_html__( 'Order number:', 'smart-payment-recovery' ) . ' ' . esc_html( $order->get_order_number() ) . "\n";
echo esc_html__( 'Amount due:', 'smart-payment-recovery' ) . ' ' . esc_html( wp_strip_all_tags( $amount_html ) ) . "\n\n";

echo esc_html__( 'Pay now:', 'smart-payment-recovery' ) . ' ' . esc_url_raw( $pay_url ) . "\n\n";

if ( '' !== $wcspr_update_url ) {
	echo esc_html__( 'Update payment method:', 'smart-payment-recovery' ) . ' ' . esc_url_raw( $wcspr_update_url ) . "\n\n";
}

echo esc_html__( 'If you have any questions, please contact the store.', 'smart-payment-recovery' ) . "\n\n";

if ( '' !== $wcspr_extra ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $wcspr_extra ) ) ) . "\n\n";
}
