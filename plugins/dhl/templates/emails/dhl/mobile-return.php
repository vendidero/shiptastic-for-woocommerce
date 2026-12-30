<?php
/**
 * Email DHL mobile return: the return ID (RET number) to be entered in case the QR code cannot be scanned,
 * the link to the Post & DHL app and the validity of the QR code.
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/dhl/mobile-return.php.
 *
 * @package Shiptastic/DHL/Templates/Emails
 * @version 1.0.0
 *
 * @var \Vendidero\Shiptastic\DHL\Label\DHLReturn $label
 */
defined( 'ABSPATH' ) || exit;

$valid_until = $label->get_qr_valid_until();
?>
<div class="dhl-mobile-return" style="margin-bottom: 40px;">
	<p><?php echo esc_html_x( 'Show the attached QR code at a DHL Packstation or post office, the return label is printed there.', 'dhl', 'shiptastic-integration-for-dhl' ); ?></p>
	<p>
		<?php echo esc_html_x( 'Return ID (in case the QR code cannot be scanned):', 'dhl', 'shiptastic-integration-for-dhl' ); ?> <strong><?php echo esc_html( $label->get_return_id() ); ?></strong>
		<?php if ( $valid_until ) : ?>
			<br/><?php printf( esc_html_x( 'The QR code is valid until %s.', 'dhl', 'shiptastic-integration-for-dhl' ), esc_html( wc_format_datetime( $valid_until ) ) ); ?>
		<?php endif; ?>
	</p>
	<?php if ( $label->get_qr_link() ) : ?>
		<p><a href="<?php echo esc_url( $label->get_qr_link() ); ?>"><?php echo esc_html_x( 'Add the QR code to the Post & DHL app', 'dhl', 'shiptastic-integration-for-dhl' ); ?></a></p>
	<?php endif; ?>
</div>
