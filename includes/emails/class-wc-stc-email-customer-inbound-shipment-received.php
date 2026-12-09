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
	 * Informs the customer that the items sent in (e.g. a device for repair) were received and checked by the shop.
	 *
	 * @class    WC_STC_Email_Customer_Inbound_Shipment_Received
	 * @package  Vendidero/Shiptastic/Emails
	 * @extends  WC_STC_Email_Customer_Inbound_Shipment
	 */
	class WC_STC_Email_Customer_Inbound_Shipment_Received extends WC_STC_Email_Customer_Inbound_Shipment {

		protected function setup_email() {
			$this->id             = 'customer_inbound_shipment_received';
			$this->title          = _x( 'Items received', 'shipments', 'shiptastic-for-woocommerce' );
			$this->description    = _x( 'Informs customers that the items they sent in (e.g. a device for repair) were received and checked by the shop.', 'shipments', 'shiptastic-for-woocommerce' );
			$this->template_html  = 'emails/customer-inbound-shipment-received.php';
			$this->template_plain = 'emails/plain/customer-inbound-shipment-received.php';
		}

		/**
		 * Sent once the shop checked the items (not on the carrier's delivery), parcels dropped off in person included.
		 */
		protected function register_triggers() {
			add_action( 'woocommerce_shiptastic_inbound_shipment_status_delivered_to_checked_notification', array( $this, 'trigger' ), 10 );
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
