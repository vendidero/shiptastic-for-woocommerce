<?php
/**
 * Customer return shipment checked (plain text), see emails/customer-return-shipment-checked.php.
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/plain/customer-return-shipment-checked.php.
 *
 * @package Shiptastic/Templates/Emails/Plain
 * @version 6.0.0
 *
 * @var string   $outcome checked|rejected|not_returned
 * @var string[] $item_lines
 * @var string[] $rejected_lines
 * @var string[] $expected_lines
 * @var string[] $not_returned_lines
 * @var string[] $send_back_lines
 * @var string[] $deduction_lines
 * @var string   $refund_text
 */
defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

/* translators: %s: Customer first name */
echo sprintf( esc_html_x( 'Hi %s,', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) ) . "\n\n";

if ( 'rejected' === $outcome || 'not_returned' === $outcome ) {
	echo esc_html( 'rejected' === $outcome ? _x( 'We received your return and checked the items. Unfortunately, we could not accept the following items. We will contact you about them:', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'The following items of your return have not arrived. They are not refunded:', 'shipments', 'shiptastic-for-woocommerce' ) ) . "\n";
	echo ! empty( $item_lines ) ? '- ' . esc_html( implode( "\n- ", $item_lines ) ) . "\n\n" : "\n";
} else {
	echo esc_html_x( 'Thank you! We received your return and checked the items. You will find the items we accepted below.', 'shipments', 'shiptastic-for-woocommerce' ) . "\n\n";

	if ( ! empty( $refund_text ) ) {
		echo esc_html( $refund_text ) . "\n\n";
	}

	foreach ( $decision_lists as $decision_list ) {
		echo esc_html( $decision_list['title'] ) . "\n";
		echo '- ' . esc_html( implode( "\n- ", $decision_list['lines'] ) ) . "\n\n";
	}

	do_action( 'woocommerce_shiptastic_email_shipment_details', $shipment, $sent_to_admin, $plain_text, $email );
}

echo "\n\n----------------------------------------\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
