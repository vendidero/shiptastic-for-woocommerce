<?php
/**
 * Instructions on how to send in items (inbound shipment) within the customer account
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/shipment/shipment-inbound-instructions.php.
 *
 * HOWEVER, on occasion Shiptastic will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @package Shiptastic/Templates/Templates
 * @version 6.0.0
 */
defined( 'ABSPATH' ) || exit;

$instructions = wc_stc_get_inbound_shipment_instructions( $shipment );
?>
<div class="inbound-shipment-instructions">
	<?php if ( $instructions ) : ?>
		<?php echo wp_kses_post( wpautop( wptexturize( $instructions ) ) ); ?>
	<?php endif; ?>

	<?php if ( ! $shipment->hide_return_address() ) : ?>
		<h2><?php echo esc_html_x( 'Please send your items to', 'shipments', 'shiptastic-for-woocommerce' ); ?></h2>
		<address><?php echo wp_kses_post( $shipment->get_formatted_address() ); ?></address>
	<?php endif; ?>

	<?php if ( $label = $shipment->get_label() ) : ?>
		<p class="inbound-label-download-button-wrapper"><a class="woocommerce-button button btn<?php echo esc_attr( wc_stc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_stc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>" target="_blank" href="<?php echo esc_url( $label->get_download_url() ); ?>"><?php echo esc_html_x( 'Download label', 'shipments', 'shiptastic-for-woocommerce' ); ?></a></p>
	<?php endif; ?>
</div>
<?php
/**
 * This action is executed after printing the instructions on how to send in items.
 *
 * @param \Vendidero\Shiptastic\InboundShipment $shipment The shipment instance.
 *
 * @package Vendidero/Shiptastic
 */
do_action( 'woocommerce_shiptastic_inbound_shipment_after_instructions', $shipment );
