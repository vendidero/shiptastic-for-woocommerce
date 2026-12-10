<?php
/**
 * Customer inbound shipment received
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/customer-inbound-shipment-received.php.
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
 * @var string   $outcome received|rejected|not_returned
 * @var string[] $item_lines
 * @var array[]  $decision_lists Decisions the customer is informed about (title, lines).
 */
defined( 'ABSPATH' ) || exit;

/*
 * @hooked WC_Emails::email_header() Output the email header
 */
do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<?php /* translators: %s: Customer first name */ ?>
	<p><?php printf( esc_html_x( 'Hi %s,', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) ); ?></p>

<?php if ( isset( $outcome ) && in_array( $outcome, array( 'rejected', 'not_returned' ), true ) ) : ?>
	<p><?php echo esc_html( 'rejected' === $outcome ? _x( 'We received the items you sent in and checked them. Unfortunately, we could not accept the following items. We will contact you about them:', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'The following items have not arrived:', 'shipments', 'shiptastic-for-woocommerce' ) ); ?></p>
	<ul>
		<?php foreach ( $item_lines as $line ) : ?>
			<li><?php echo esc_html( $line ); ?></li>
		<?php endforeach; ?>
	</ul>
<?php else : ?>
	<p><?php echo esc_html_x( 'We have received the items you sent in. We will keep you updated about the next steps.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>

	<?php foreach ( ( isset( $decision_lists ) ? $decision_lists : array() ) as $decision_list ) : ?>
		<p><?php echo esc_html( $decision_list['title'] ); ?></p>
		<ul>
			<?php foreach ( $decision_list['lines'] as $line ) : ?>
				<li><?php echo esc_html( $line ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endforeach; ?>
<?php endif; ?>
<?php

/*
 * Output Email details for a Shipment.
 *
 * @hooked \Vendidero\Shiptastic\Emails::email_inbound_instructions() Adds instructions on how to send in the items.
 * @hooked \Vendidero\Shiptastic\Emails::email_address() Adds the address to send the items to.
 * @hooked \Vendidero\Shiptastic\Emails::email_details() Adds shipment table.
 */
do_action( 'woocommerce_shiptastic_email_shipment_details', $shipment, $sent_to_admin, $plain_text, $email );

/**
 * Show user-defined additional content - this is set in each email's settings.
 */
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

/*
 * @hooked WC_Emails::email_footer() Output the email footer
 */
do_action( 'woocommerce_email_footer', $email );
