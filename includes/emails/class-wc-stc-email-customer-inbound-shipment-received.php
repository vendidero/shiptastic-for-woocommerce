<?php
/**
 * Class WC_STC_Email_Customer_Inbound_Shipment_Received file.
 *
 * @package Vendidero/Shiptastic/Emails
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! class_exists( 'WC_STC_Email_Customer_Inbound_Shipment', false ) ) {
	include_once __DIR__ . '/class-wc-stc-email-customer-inbound-shipment.php';
}

if ( ! class_exists( 'WC_STC_Email_Customer_Inbound_Shipment_Received', false ) ) :

	/**
	 * Informs the customer that the items sent in (e.g. a device for repair) were received.
	 *
	 * @class    WC_STC_Email_Customer_Inbound_Shipment_Received
	 * @package  Vendidero/Shiptastic/Emails
	 * @extends  WC_STC_Email_Customer_Inbound_Shipment
	 */
	class WC_STC_Email_Customer_Inbound_Shipment_Received extends WC_STC_Email_Customer_Inbound_Shipment {

		protected function setup_email() {
			$this->id             = 'customer_inbound_shipment_received';
			$this->title          = _x( 'Items received', 'shipments', 'shiptastic-for-woocommerce' );
			$this->description    = _x( 'Informs customers that the items they sent in (e.g. a device for repair) were received.', 'shipments', 'shiptastic-for-woocommerce' );
			$this->template_html  = 'emails/customer-inbound-shipment-received.php';
			$this->template_plain = 'emails/plain/customer-inbound-shipment-received.php';
		}

		/**
		 * Items dropped off in person are created as received (draft to delivered): no confirmation needed.
		 */
		protected function register_triggers() {
			foreach ( array( 'processing', 'ready-for-shipping', 'shipped' ) as $from ) {
				add_action( "woocommerce_shiptastic_inbound_shipment_status_{$from}_to_delivered_notification", array( $this, 'trigger' ), 10 );
			}
		}

		public function get_default_subject() {
			return _x( 'We received your items for order {order_number}', 'shipments', 'shiptastic-for-woocommerce' );
		}

		public function get_default_heading() {
			return _x( 'Your items have been received', 'shipments', 'shiptastic-for-woocommerce' );
		}

		public function get_attachments() {
			return apply_filters( 'woocommerce_email_attachments', array(), $this->id, $this->object, $this );
		}
	}

endif;

return new WC_STC_Email_Customer_Inbound_Shipment_Received();
