<?php
/**
 * Class WC_STC_Email_Warehouse_Handoff file.
 *
 * @package Vendidero/Shiptastic/Emails
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Vendidero\Shiptastic\Package;

if ( ! class_exists( 'WC_STC_Email_Warehouse_Handoff', false ) ) :

	/**
	 * Hands a shipment off to an external fulfillment (e.g. a 3PL) or dropship (supplier) warehouse: items and
	 * shipping address, sent to the warehouse's hand-off recipients, see \Vendidero\Shiptastic\Warehouse\Handoff.
	 *
	 * @class    WC_STC_Email_Warehouse_Handoff
	 * @version  1.0.0
	 * @package  Vendidero/Shiptastic/Emails
	 * @extends  WC_Email
	 */
	class WC_STC_Email_Warehouse_Handoff extends WC_Email {

		/**
		 * @var \Vendidero\Shiptastic\Shipment|null
		 */
		public $shipment = null;

		/**
		 * @var \Vendidero\Shiptastic\Warehouse|null
		 */
		public $warehouse = null;

		public function __construct() {
			$this->id             = 'warehouse_handoff';
			$this->title          = _x( 'Warehouse hand-off', 'shipments', 'shiptastic-for-woocommerce' );
			$this->description    = _x( 'Sent to external fulfillment and dropship warehouses (the recipients of the warehouse settings): the shipment\'s items and the shipping address.', 'shipments', 'shiptastic-for-woocommerce' );
			$this->template_html  = 'emails/warehouse-handoff.php';
			$this->template_plain = 'emails/plain/warehouse-handoff.php';
			$this->template_base  = Package::get_path() . '/templates/';
			$this->placeholders   = array(
				'{order_number}'    => '',
				'{shipment_number}' => '',
				'{warehouse}'       => '',
			);

			parent::__construct();

			// Recipients are set per warehouse.
			$this->manual = false;
		}

		public function get_default_subject() {
			return _x( '[{site_title}]: Please ship order #{order_number} (shipment {shipment_number})', 'shipments', 'shiptastic-for-woocommerce' );
		}

		public function get_default_heading() {
			return _x( 'Order #{order_number} to ship', 'shipments', 'shiptastic-for-woocommerce' );
		}

		/**
		 * @param \Vendidero\Shiptastic\Shipment $shipment
		 * @param \Vendidero\Shiptastic\Warehouse $warehouse
		 *
		 * @return bool
		 */
		public function trigger( $shipment, $warehouse ) {
			$this->shipment  = $shipment;
			$this->warehouse = $warehouse;
			$this->object    = $shipment ? $shipment->get_order() : null;

			if ( ! $this->shipment || ! $this->warehouse || ! $this->object ) {
				return false;
			}

			$this->setup_locale();

			$this->placeholders['{order_number}']    = $this->object->get_order_number();
			$this->placeholders['{shipment_number}'] = $this->shipment->get_shipment_number();
			$this->placeholders['{warehouse}']       = $this->warehouse->get_title();

			$sent = false;

			if ( $this->is_enabled() && $this->warehouse->get_handoff_recipients() ) {
				$sent = $this->send( $this->warehouse->get_handoff_recipients(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}

			$this->restore_locale();

			return (bool) $sent;
		}

		protected function get_template_args( $plain_text ) {
			return array(
				'shipment'           => $this->shipment,
				'warehouse'          => $this->warehouse,
				'order'              => $this->object,
				// Reporting the shipment shipped (tracking number), no login needed.
				'report_url'         => \Vendidero\Shiptastic\Warehouse\Handoff::get_report_url( $this->shipment ),
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => true,
				'plain_text'         => $plain_text,
				'email'              => $this,
			);
		}

		public function get_content_html() {
			return wc_get_template_html( $this->template_html, $this->get_template_args( false ), '', $this->template_base );
		}

		public function get_content_plain() {
			return wc_get_template_html( $this->template_plain, $this->get_template_args( true ), '', $this->template_base );
		}

		public function get_default_additional_content() {
			return '';
		}

		/**
		 * The recipients are set per warehouse: no recipient setting.
		 */
		public function init_form_fields() {
			parent::init_form_fields();
			unset( $this->form_fields['recipient'] );
		}
	}

endif;

return new WC_STC_Email_Warehouse_Handoff();
