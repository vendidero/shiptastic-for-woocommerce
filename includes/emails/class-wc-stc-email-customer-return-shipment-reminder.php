<?php
/**
 * Class WC_STC_Email_Customer_Return_Shipment_Reminder file.
 *
 * @package Vendidero/Shiptastic/Emails
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Receiving;

if ( ! class_exists( 'WC_STC_Email_Customer_Return_Shipment_Reminder', false ) ) :

	/**
	 * Reminds the customer of items still expected (missing within the parcel checked by the shop), incl. the date they
	 * are marked as not returned (settings of receiving).
	 *
	 * @class    WC_STC_Email_Customer_Return_Shipment_Reminder
	 * @package  Vendidero/Shiptastic/Emails
	 * @extends  WC_Email
	 */
	class WC_STC_Email_Customer_Return_Shipment_Reminder extends WC_Email {

		/**
		 * @var \Vendidero\Shiptastic\Shipment|bool
		 */
		public $shipment;

		/**
		 * @var \Vendidero\Shiptastic\EmailLocale
		 */
		public $helper = null;

		public function __construct() {
			$this->customer_email = true;
			$this->id             = 'customer_return_shipment_reminder';
			$this->title          = _x( 'Return items missing', 'shipments', 'shiptastic-for-woocommerce' );
			$this->description    = _x( 'Reminds customers of items still missing from their return (receiving), after the days set within the return settings.', 'shipments', 'shiptastic-for-woocommerce' );
			$this->template_html  = 'emails/customer-return-shipment-reminder.php';
			$this->template_plain = 'emails/plain/customer-return-shipment-reminder.php';
			$this->template_base  = Package::get_path() . '/templates/';
			$this->helper         = wc_stc_get_email_locale_helper( $this );

			$this->placeholders = array(
				'{site_title}'      => $this->get_blogname(),
				'{shipment_number}' => '',
				'{order_number}'    => '',
				'{order_date}'      => '',
			);

			add_action( 'woocommerce_shiptastic_receiving_send_reminder', array( $this, 'trigger' ), 10 );

			parent::__construct();
		}

		public function get_default_subject() {
			return _x( 'Items of your return to order {order_number} are still missing', 'shipments', 'shiptastic-for-woocommerce' );
		}

		public function get_default_heading() {
			return _x( 'We are still waiting for some items', 'shipments', 'shiptastic-for-woocommerce' );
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
		 * @param int $shipment_id
		 */
		public function trigger( $shipment_id ) {
			$this->setup_locale();

			$this->shipment = wc_stc_get_shipment( $shipment_id );

			// Reminders address returns (wording, refunds).
			if ( ! $this->shipment || 'return' !== $this->shipment->get_type() ) {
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
			}

			if ( $this->is_enabled() && $this->get_recipient() ) {
				$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}

			$this->helper->restore_email_locale();
			$this->restore_locale();
		}

		/**
		 * @return string[] quantity × name
		 */
		public function get_missing_lines() {
			$lines = array();

			if ( $this->shipment ) {
				foreach ( $this->shipment->get_items() as $item ) {
					$lines[] = sprintf( '%1$d × %2$s', $item->get_quantity(), wp_strip_all_tags( $item->get_name() ) );
				}
			}

			return $lines;
		}

		public function get_additional_content() {
			if ( method_exists( get_parent_class( $this ), 'get_additional_content' ) ) {
				return parent::get_additional_content();
			}

			return '';
		}

		protected function get_template_args( $plain_text ) {
			$is_preview = is_a( $this->shipment, '\Vendidero\Shiptastic\Admin\Preview\ReturnShipment' );
			$close_date = $this->shipment && $this->shipment->get_id() && ! $is_preview ? Receiving::get_close_date( $this->shipment ) : null;

			// Email preview: a sample deadline.
			if ( $is_preview ) {
				$close_date = new \WC_DateTime( '@' . ( time() + max( 14, Receiving::get_close_days() ) * DAY_IN_SECONDS ) );
			}

			return array(
				'shipment'           => $this->shipment,
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'missing_lines'      => $this->get_missing_lines(),
				'close_date'         => $close_date ? wc_format_datetime( $close_date ) : '',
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

		public function get_default_additional_content() {
			return '';
		}
	}

endif;

return new WC_STC_Email_Customer_Return_Shipment_Reminder();
