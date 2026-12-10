<?php
/**
 * Customer return shipment reminder: items still missing from the return.
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/customer-return-shipment-reminder.php.
 *
 * HOWEVER, on occasion Shiptastic will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @package Shiptastic/Templates/Emails
 * @version 6.0.0
 *
 * @var string[] $missing_lines
 * @var string   $close_date
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<?php /* translators: %s: Customer first name */ ?>
<p><?php printf( esc_html_x( 'Hi %s,', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) ); ?></p>

<p><?php echo esc_html_x( 'Thank you for your return. The following items were not part of your parcel and have not arrived yet:', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>

<ul>
	<?php foreach ( $missing_lines as $line ) : ?>
		<li><?php echo esc_html( $line ); ?></li>
	<?php endforeach; ?>
</ul>

<?php if ( ! empty( $close_date ) ) : ?>
	<?php /* translators: %s date */ ?>
	<p><?php printf( esc_html_x( 'In case you still want to return them, please send them to us by %s. Items not arrived by then are not refunded.', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $close_date ) ); ?></p>
<?php else : ?>
	<p><?php echo esc_html_x( 'In case you still want to return them, please send them to us. Items not returned are not refunded.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
<?php endif; ?>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
