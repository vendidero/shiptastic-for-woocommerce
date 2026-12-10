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
		 * Sent once the shop checked the items (not on the carrier's delivery), parcels dropped off in person included,
		 * or decided on them as a whole (rejected, not sent in).
		 */
		protected function register_triggers() {
			foreach ( array( 'delivered', 'on-hold' ) as $from ) {
				add_action( "woocommerce_shiptastic_inbound_shipment_status_{$from}_to_checked_notification", array( $this, 'trigger' ), 10 );
			}

			foreach ( array( 'draft', 'processing', 'ready-for-shipping', 'shipped', 'delivered', 'on-hold' ) as $from ) {
				add_action( "woocommerce_shiptastic_inbound_shipment_status_{$from}_to_rejected_notification", array( $this, 'trigger_rejected' ), 10 );
			}
		}

		/**
		 * Rejected or not sent in as a whole within receiving. Parts split as rejected are part of the email of the
		 * shipment they were split from.
		 *
		 * @param int $shipment_id
		 */
		public function trigger_rejected( $shipment_id ) {
			$shipment = wc_stc_get_shipment( $shipment_id );

			if ( ! $shipment || ! in_array( $shipment->get_meta( '_resolution', true ), array( 'rejected', 'not_returned' ), true ) || 'rejected' === $shipment->get_meta( '_split_reason', true ) ) {
				return;
			}

			$this->trigger( $shipment_id );
		}

		/**
		 * @return string received|rejected|not_returned
		 */
		public function get_outcome() {
			if ( $this->shipment && $this->shipment->has_status( 'rejected' ) ) {
				return 'not_returned' === $this->shipment->get_meta( '_resolution', true ) ? 'not_returned' : 'rejected';
			}

			return 'received';
		}

		public function get_default_subject() {
			return _x( 'We received your items for order {order_number}', 'shipments', 'shiptastic-for-woocommerce' );
		}

		public function get_default_heading() {
			return _x( 'Your items have been received', 'shipments', 'shiptastic-for-woocommerce' );
		}

		/**
		 * Subject and heading of shipments rejected or not sent in as a whole: the settings (received) do not apply.
		 *
		 * @param string $type subject|heading
		 *
		 * @return string
		 */
		protected function get_outcome_text( $type ) {
			$texts   = array(
				'rejected'     => array(
					'subject' => _x( 'We could not accept your items for order {order_number}', 'shipments', 'shiptastic-for-woocommerce' ),
					'heading' => _x( 'Your items could not be accepted', 'shipments', 'shiptastic-for-woocommerce' ),
				),
				'not_returned' => array(
					'subject' => _x( 'Your items for order {order_number} have not arrived', 'shipments', 'shiptastic-for-woocommerce' ),
					'heading' => _x( 'Your items have not arrived', 'shipments', 'shiptastic-for-woocommerce' ),
				),
			);
			$outcome = $this->get_outcome();

			return isset( $texts[ $outcome ] ) ? $texts[ $outcome ][ $type ] : '';
		}

		public function get_subject() {
			if ( $text = $this->get_outcome_text( 'subject' ) ) {
				return apply_filters( 'woocommerce_email_subject_' . $this->id, $this->format_string( $text ), $this->object, $this );
			}

			return parent::get_subject();
		}

		public function get_heading() {
			if ( $text = $this->get_outcome_text( 'heading' ) ) {
				return apply_filters( 'woocommerce_email_heading_' . $this->id, $this->format_string( $text ), $this->object, $this );
			}

			return parent::get_heading();
		}

		/**
		 * @return string[] Items of the shipment (rejected or not sent in as a whole).
		 */
		public function get_item_lines() {
			$lines = array();

			if ( $this->shipment ) {
				foreach ( $this->shipment->get_items() as $item ) {
					$lines[] = sprintf( '%1$d × %2$s', $item->get_quantity(), wp_strip_all_tags( $item->get_name() ) );
				}
			}

			return $lines;
		}

		protected function get_template_args( $plain_text ) {
			return array_merge(
				parent::get_template_args( $plain_text ),
				array(
					'outcome'        => $this->get_outcome(),
					'item_lines'     => $this->get_item_lines(),
					// Decisions of the check the customer is informed about, see Receiving::get_customer_decision_lists().
					'decision_lists' => $this->shipment ? \Vendidero\Shiptastic\Receiving::get_customer_decision_lists( $this->shipment ) : array(),
				)
			);
		}

		public function get_attachments() {
			return apply_filters( 'woocommerce_email_attachments', array(), $this->id, $this->object, $this );
		}
	}

endif;

return new WC_STC_Email_Customer_Inbound_Shipment_Received();
