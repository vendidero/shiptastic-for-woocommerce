<?php
/**
 * Warehouse hand-off (external fulfillment, dropship).
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/warehouse-handoff.php.
 *
 * @package Shiptastic/Templates/Emails
 * @version 1.0.0
 *
 * @var \Vendidero\Shiptastic\Shipment $shipment
 * @var \Vendidero\Shiptastic\Warehouse $warehouse
 * @var WC_Order $order
 * @var string $report_url
 */
defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p>
	<?php
	if ( $warehouse->is_dropship() ) {
		/* translators: 1: order number 2: shipment number */
		printf( esc_html_x( 'Please ship the following items of order #%1$s (shipment %2$s) directly to our customer.', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_order_number() ), esc_html( $shipment->get_shipment_number() ) );
	} else {
		/* translators: 1: order number 2: shipment number */
		printf( esc_html_x( 'Please pick, pack and ship the following items of order #%1$s (shipment %2$s).', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_order_number() ), esc_html( $shipment->get_shipment_number() ) );
	}
	?>
</p>
<p><?php echo esc_html_x( 'Once shipped, please report the tracking number here:', 'shipments', 'shiptastic-for-woocommerce' ); ?> <a href="<?php echo esc_url( $report_url ); ?>"><?php echo esc_html_x( 'Report shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?></a></p>

<?php
/* This hook is documented in templates/emails/customer-shipment.php */
do_action( 'woocommerce_shiptastic_email_shipment_details', $shipment, $sent_to_admin, $plain_text, $email );

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
