<?php
/**
 * Customer return shipment checked (receiving): the outcome of the check incl. the decisions of the shop - items
 * accepted (with deductions), rejected, still expected, not returned, sent back and the refund. Returns rejected or not
 * returned as a whole list their items only.
 *
 * This template can be overridden by copying it to yourtheme/shiptastic/emails/customer-return-shipment-checked.php.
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
 * @var string   $outcome checked|rejected|not_returned
 * @var string[] $item_lines
 * @var string[] $rejected_lines
 * @var string[] $expected_lines
 * @var string[] $not_returned_lines
 * @var string[] $send_back_lines
 * @var string[] $deduction_lines
 * @var array[]  $decision_lists Decisions the customer is informed about (title, lines), see Receiving::get_customer_decision_lists().
 * @var string   $refund_text
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<?php /* translators: %s: Customer first name */ ?>
<p><?php printf( esc_html_x( 'Hi %s,', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) ); ?></p>

<?php if ( 'rejected' === $outcome ) : ?>
	<p><?php echo esc_html_x( 'We received your return and checked the items. Unfortunately, we could not accept the following items. We will contact you about them:', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
	<ul>
		<?php foreach ( $item_lines as $line ) : ?>
			<li><?php echo esc_html( $line ); ?></li>
		<?php endforeach; ?>
	</ul>
<?php elseif ( 'not_returned' === $outcome ) : ?>
	<p><?php echo esc_html_x( 'The following items of your return have not arrived. They are not refunded:', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
	<ul>
		<?php foreach ( $item_lines as $line ) : ?>
			<li><?php echo esc_html( $line ); ?></li>
		<?php endforeach; ?>
	</ul>
<?php else : ?>
	<p><?php echo esc_html_x( 'Thank you! We received your return and checked the items. You will find the items we accepted below.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>

	<?php if ( ! empty( $refund_text ) ) : ?>
		<p><strong><?php echo esc_html( $refund_text ); ?></strong></p>
	<?php endif; ?>

	<?php foreach ( $decision_lists as $decision_list ) : ?>
		<p><?php echo esc_html( $decision_list['title'] ); ?></p>
		<ul>
			<?php foreach ( $decision_list['lines'] as $line ) : ?>
				<li><?php echo esc_html( $line ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endforeach; ?>

	<?php
	/**
	 * @hooked \Vendidero\Shiptastic\Emails::email_details() Adds shipment table.
	 */
	do_action( 'woocommerce_shiptastic_email_shipment_details', $shipment, $sent_to_admin, $plain_text, $email );
	?>
<?php endif; ?>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
