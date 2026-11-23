<?php
/**
 * Warehouse hand-off (external fulfillment, dropship), plain text.
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/plain/warehouse-handoff.php.
 *
 * @package Shiptastic/Templates/Emails/Plain
 * @version 1.0.0
 *
 * @var \Vendidero\Shiptastic\Shipment $shipment
 * @var \Vendidero\Shiptastic\Warehouse $warehouse
 * @var WC_Order $order
 * @var string $report_url
 */
defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ( $warehouse->is_dropship() ) {
	/* translators: 1: order number 2: shipment number */
	printf( esc_html_x( 'Please ship the following items of order #%1$s (shipment %2$s) directly to our customer.', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_order_number() ), esc_html( $shipment->get_shipment_number() ) );
} else {
	/* translators: 1: order number 2: shipment number */
	printf( esc_html_x( 'Please pick, pack and ship the following items of order #%1$s (shipment %2$s).', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_order_number() ), esc_html( $shipment->get_shipment_number() ) );
}

echo "\n" . esc_html_x( 'Once shipped, please report the tracking number here:', 'shipments', 'shiptastic-for-woocommerce' ) . ' ' . esc_url_raw( $report_url ) . "\n\n";

/* This hook is documented in templates/emails/customer-shipment.php */
do_action( 'woocommerce_shiptastic_email_shipment_details', $shipment, $sent_to_admin, $plain_text, $email );

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo "\n----------------------------------------\n\n";

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
