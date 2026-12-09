<?php
/**
 * Class WC_STC_Email_Customer_Inbound_Shipment file.
 *
 * @package Vendidero/Shiptastic/Emails
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\InboundShipment;

if ( ! class_exists( 'WC_STC_Email_Customer_Inbound_Shipment', false ) ) :

	/**
	 * Asks the customer to send in the items of an order (e.g. a device for repair, an item sold to the shop),
	 * along with the label (attached) and the address to send the items to.
	 *
	 * Sent as soon as the label of the inbound shipment was created (ready for shipping) or, for inbound shipments
	 * without labels (e.g. self-arranged), once the inbound shipment is processing.
	 *
	 * @class    WC_STC_Email_Customer_Inbound_Shipment
	 * @package  Vendidero/Shiptastic/Emails
	 * @extends  WC_Email
	 */
	class WC_STC_Email_Customer_Inbound_Shipment extends WC_Email {

		/**
		 * @var InboundShipment|bool
		 */
		public $shipment;

		/**
		 * @var \Vendidero\Shiptastic\EmailLocale
		 */
		public $helper = null;

		public function __construct() {
			$this->customer_email = true;
			$this->template_base  = Package::get_path() . '/templates/';

			$this->setup_email();

			$this->helper       = wc_stc_get_email_locale_helper( $this );
			$this->placeholders = array(
				'{site_title}'      => $this->get_blogname(),
				'{shipment_number}' => '',
				'{order_number}'    => '',
				'{order_date}'      => '',
				'{date_sent}'       => '',
			);

			$this->register_triggers();

			parent::__construct();
		}

		protected function setup_email() {
			$this->id             = 'customer_inbound_shipment';
			$this->title          = _x( 'Send in items', 'shipments', 'shiptastic-for-woocommerce' );
			$this->description    = _x( 'Asks customers to send in the items of their order (e.g. a device for repair) along with the label as soon as the inbound shipment is ready for shipping.', 'shipments', 'shiptastic-for-woocommerce' );
			$this->template_html  = 'emails/customer-inbound-shipment.php';
			$this->template_plain = 'emails/plain/customer-inbound-shipment.php';
		}

		protected function register_triggers() {
			foreach ( array( 'draft', 'processing' ) as $from ) {
				add_action( "woocommerce_shiptastic_inbound_shipment_status_{$from}_to_ready-for-shipping_notification", array( $this, 'trigger' ), 10 );
			}

			// Inbound shipments without labels (e.g. self-arranged, providers without labels).
			add_action( 'woocommerce_shiptastic_inbound_shipment_status_draft_to_processing_notification', array( $this, 'maybe_trigger_without_label' ), 10 );
		}

		/**
		 * @param int $shipment_id
		 */
		public function maybe_trigger_without_label( $shipment_id ) {
			$shipment = wc_stc_get_shipment( $shipment_id );

			if ( $shipment && 'inbound' === $shipment->get_type() && ( $shipment->is_self_arranged() || ! $shipment->supports_label() ) ) {
				$this->trigger( $shipment_id );
			}
		}

		public function get_default_subject() {
			return _x( 'Please send in your items for order {order_number}', 'shipments', 'shiptastic-for-woocommerce' );
		}

		public function get_default_heading() {
			return _x( 'Please send in your items', 'shipments', 'shiptastic-for-woocommerce' );
		}

		public function setup_locale() {
			parent::setup_locale();

			$this->helper->setup_locale();
		}

		public function restore_locale() {
			parent::restore_locale();

			$this->helper->restore_locale();
		}

		/**
		 * @param int $shipment_id Shipment ID.
		 */
		public function trigger( $shipment_id ) {
			$this->setup_locale();

			$this->shipment = wc_stc_get_shipment( $shipment_id );

			if ( ! $this->shipment || 'inbound' !== $this->shipment->get_type() ) {
				$this->restore_locale();
				return;
			}

			$this->placeholders['{shipment_number}'] = $this->shipment->get_shipment_number();

			if ( $order = $this->shipment->get_order() ) {
				$this->object    = $order;
				$this->recipient = $order->get_billing_email();

				$this->helper->setup_email_locale();

				$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
				$this->placeholders['{order_number}'] = $order->get_order_number();

				if ( $this->shipment->get_date_sent() ) {
					$this->placeholders['{date_sent}'] = wc_format_datetime( $this->shipment->get_date_sent() );
				}
			}

			if ( $this->is_enabled() && $this->get_recipient() ) {
				$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}

			$this->helper->restore_email_locale();
			$this->restore_locale();
		}

		public function get_additional_content() {
			if ( method_exists( get_parent_class( $this ), 'get_additional_content' ) ) {
				return parent::get_additional_content();
			}

			return '';
		}

		protected function get_template_args( $plain_text ) {
			return array(
				'shipment'           => $this->shipment,
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => $plain_text,
				'email'              => $this,
			);
		}

		public function get_content_html() {
			return wc_get_template_html( $this->template_html, $this->get_template_args( false ) );
		}

		public function get_content_plain() {
			return wc_get_template_html( $this->template_plain, $this->get_template_args( true ) );
		}

		/**
		 * The label of the inbound shipment, to be printed by the customer.
		 *
		 * @return array
		 */
		public function get_attachments() {
			$attachments = array();

			if ( $this->shipment && $this->shipment->has_label() && ! $this->shipment->has_status( 'delivered' ) ) {
				$label = $this->shipment->get_label();

				if ( $file = $label->get_file() ) {
					$attachments[] = $file;
				}
			}

			return apply_filters( 'woocommerce_email_attachments', $attachments, $this->id, $this->object, $this );
		}

		public function get_default_additional_content() {
			return '';
		}
	}

endif;

return new WC_STC_Email_Customer_Inbound_Shipment();
