<?php
/**
 * Email DHL mobile return (plain text): the return ID (RET number) to be entered in case the QR code cannot be scanned,
 * the link to the Post & DHL app and the validity of the QR code.
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/plain/dhl/mobile-return.php.
 *
 * @package Shiptastic/DHL/Templates/Emails/Plain
 * @version 1.0.0
 *
 * @var \Vendidero\Shiptastic\DHL\Label\DHLReturn $label
 */
defined( 'ABSPATH' ) || exit;

$valid_until = $label->get_qr_valid_until();

echo esc_html_x( 'Show the attached QR code at a DHL Packstation or post office, the return label is printed there.', 'dhl', 'shiptastic-integration-for-dhl' ) . "\n";
echo esc_html_x( 'Return ID (in case the QR code cannot be scanned):', 'dhl', 'shiptastic-integration-for-dhl' ) . ' ' . esc_html( $label->get_return_id() ) . "\n";

if ( $valid_until ) {
	printf( esc_html_x( 'The QR code is valid until %s.', 'dhl', 'shiptastic-integration-for-dhl' ), esc_html( wc_format_datetime( $valid_until ) ) );
	echo "\n";
}

if ( $label->get_qr_link() ) {
	echo esc_html_x( 'Add the QR code to the Post & DHL app', 'dhl', 'shiptastic-integration-for-dhl' ) . ': ' . esc_url( $label->get_qr_link() ) . "\n";
}

echo "\n";
