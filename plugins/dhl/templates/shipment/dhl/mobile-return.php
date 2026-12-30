<?php
/**
 * DHL mobile return within the customer account: the return ID (RET number) to be entered in case the QR code
 * cannot be scanned, the link to the Post & DHL app and the validity of the QR code.
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/shipment/dhl/mobile-return.php.
 *
 * @package Shiptastic/DHL/Templates
 * @version 1.0.0
 *
 * @var \Vendidero\Shiptastic\DHL\Label\DHLReturn $label
 */
defined( 'ABSPATH' ) || exit;

$valid_until = $label->get_qr_valid_until();
?>
<div class="dhl-mobile-return">
	<p><?php echo esc_html_x( 'Show the QR code at a DHL Packstation or post office, the return label is printed there.', 'dhl', 'shiptastic-integration-for-dhl' ); ?></p>
	<p>
		<?php echo esc_html_x( 'Return ID (in case the QR code cannot be scanned):', 'dhl', 'shiptastic-integration-for-dhl' ); ?> <strong><?php echo esc_html( $label->get_return_id() ); ?></strong>
		<?php if ( $valid_until ) : ?>
			<br/><?php printf( esc_html_x( 'The QR code is valid until %s.', 'dhl', 'shiptastic-integration-for-dhl' ), esc_html( wc_format_datetime( $valid_until ) ) ); ?>
		<?php endif; ?>
	</p>
	<?php if ( 'both' === $label->get_retoure_label_type() && $label->get_qr_code_file() ) : ?>
		<p><a class="woocommerce-button button btn<?php echo esc_attr( wc_stc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_stc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>" target="_blank" href="<?php echo esc_url( $label->get_download_url( array( 'type' => 'qr' ) ) ); ?>"><?php echo esc_html_x( 'Download QR code', 'dhl', 'shiptastic-integration-for-dhl' ); ?></a></p>
	<?php endif; ?>
	<?php if ( $label->get_qr_link() ) : ?>
		<p><a href="<?php echo esc_url( $label->get_qr_link() ); ?>" target="_blank"><?php echo esc_html_x( 'Add the QR code to the Post & DHL app', 'dhl', 'shiptastic-integration-for-dhl' ); ?></a></p>
	<?php endif; ?>
</div>
