<?php
/**
 * Customer inbound shipment received (plain text)
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/plain/customer-inbound-shipment-received.php.
 *
 * HOWEVER, on occasion Shiptastic will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @package Shiptastic/Templates/Emails/Plain
 * @version 6.0.0
 */
defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

/* translators: %s: Customer first name */
echo sprintf( esc_html_x( 'Hi %s,', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) ) . "\n\n";

if ( isset( $outcome ) && in_array( $outcome, array( 'rejected', 'not_returned' ), true ) ) {
	echo esc_html( 'rejected' === $outcome ? _x( 'We received the items you sent in and checked them. Unfortunately, we could not accept the following items. We will contact you about them:', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'The following items have not arrived:', 'shipments', 'shiptastic-for-woocommerce' ) ) . "\n";
	echo ! empty( $item_lines ) ? '- ' . esc_html( implode( "\n- ", $item_lines ) ) . "\n\n" : "\n";
} else {
	echo esc_html_x( 'We have received the items you sent in. We will keep you updated about the next steps.', 'shipments', 'shiptastic-for-woocommerce' ) . "\n\n";

	foreach ( ( isset( $decision_lists ) ? $decision_lists : array() ) as $decision_list ) {
		echo esc_html( $decision_list['title'] ) . "\n";
		echo '- ' . esc_html( implode( "\n- ", $decision_list['lines'] ) ) . "\n\n";
	}
}

/* This hook is documented in templates/emails/customer-inbound-shipment.php */
do_action( 'woocommerce_shiptastic_email_shipment_details', $shipment, $sent_to_admin, $plain_text, $email );

/**
 * Show user-defined additional content - this is set in each email's settings.
 */
if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo "\n----------------------------------------\n\n";

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
