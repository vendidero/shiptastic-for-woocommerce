<?php
/**
 * Instructions on how to send in items (inbound shipment, plain text)
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/plain/email-inbound-shipment-instructions.php.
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

$instructions = wc_stc_get_inbound_shipment_instructions( $shipment );

if ( $instructions ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $instructions ) ) ) . "\n\n";
}

if ( $shipment->has_label() ) {
	echo esc_html_x( 'Please print the attached label and stick it onto your parcel.', 'shipments', 'shiptastic-for-woocommerce' ) . "\n\n";
}
