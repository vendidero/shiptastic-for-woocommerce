<?php
/**
 * Customer return shipment reminder (plain text).
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/plain/customer-return-shipment-reminder.php.
 *
 * @package Shiptastic/Templates/Emails/Plain
 * @version 6.0.0
 *
 * @var string[] $missing_lines
 * @var string   $close_date
 */
defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

/* translators: %s: Customer first name */
echo sprintf( esc_html_x( 'Hi %s,', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) ) . "\n\n";
echo esc_html_x( 'Thank you for your return. The following items were not part of your parcel and have not arrived yet:', 'shipments', 'shiptastic-for-woocommerce' ) . "\n";
echo ! empty( $missing_lines ) ? '- ' . esc_html( implode( "\n- ", $missing_lines ) ) . "\n\n" : "\n";

if ( ! empty( $close_date ) ) {
	/* translators: %s date */
	echo sprintf( esc_html_x( 'In case you still want to return them, please send them to us by %s. Items not arrived by then are not refunded.', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $close_date ) ) . "\n\n";
} else {
	echo esc_html_x( 'In case you still want to return them, please send them to us. Items not returned are not refunded.', 'shipments', 'shiptastic-for-woocommerce' ) . "\n\n";
}

echo "\n----------------------------------------\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
