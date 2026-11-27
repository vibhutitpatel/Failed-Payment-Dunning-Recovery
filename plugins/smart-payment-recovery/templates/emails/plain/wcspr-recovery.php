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

// Plain text: values are stripped of tags and of control characters other than new lines. They are not HTML-escaped,
// because the reader would then see entities. WooCommerce also strips tags from the whole body before it is sent.
$wcspr_plain = static function ( $value ): string {
	return (string) preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/', '', wp_strip_all_tags( (string) $value ) );
};

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text email, values go through $wcspr_plain() or esc_url_raw().

echo '= ' . $wcspr_plain( $email_heading ) . " =\n\n";

if ( ! empty( $is_test ) ) {
	echo esc_html__( 'This is a test email. Links point to the My Account page.', 'smart-payment-recovery' ) . "\n\n";
}

if ( 'final' === $template_key ) {
	echo esc_html__( 'This is a final reminder that a payment for your order is still outstanding.', 'smart-payment-recovery' ) . "\n\n";
} elseif ( 'reminder' === $template_key ) {
	echo esc_html__( 'This is a reminder that a payment for your order is still outstanding.', 'smart-payment-recovery' ) . "\n\n";
} else {
	echo esc_html__( 'We could not process the payment for your order.', 'smart-payment-recovery' ) . "\n\n";
}

// wc_price() returns HTML with entities such as &#36; and &euro;, so decode them after the tags are gone.
$wcspr_amount = html_entity_decode( $wcspr_plain( $amount_html ), ENT_QUOTES, get_bloginfo( 'charset' ) );

echo esc_html__( 'Order number:', 'smart-payment-recovery' ) . ' ' . $wcspr_plain( $order->get_order_number() ) . "\n";
echo esc_html__( 'Amount due:', 'smart-payment-recovery' ) . ' ' . $wcspr_plain( $wcspr_amount ) . "\n\n";

echo esc_html__( 'Pay now:', 'smart-payment-recovery' ) . ' ' . esc_url_raw( $pay_url ) . "\n\n";

if ( '' !== $wcspr_update_url ) {
	echo esc_html__( 'Update payment method:', 'smart-payment-recovery' ) . ' ' . esc_url_raw( $wcspr_update_url ) . "\n\n";
}

echo esc_html__( 'If you have any questions, please contact the store.', 'smart-payment-recovery' ) . "\n\n";

if ( '' !== $wcspr_extra ) {
	echo $wcspr_plain( $wcspr_extra ) . "\n\n";
}

// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
