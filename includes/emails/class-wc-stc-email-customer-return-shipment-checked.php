<?php
/**
 * Class WC_STC_Email_Customer_Return_Shipment_Checked file.
 *
 * @package Vendidero/Shiptastic/Emails
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\ReturnShipment;

if ( ! class_exists( 'WC_STC_Email_Customer_Return_Shipment_Checked', false ) ) :

	/**
	 * Informs the customer that the return was received and checked by the shop (receiving): the items accepted, items
	 * not accepted or still expected and the refund (refunded, in progress or following).
	 *
	 * Replaces the "return delivered" email in case the return is checked right away (e.g. handed over in person).
	 *
	 * @class    WC_STC_Email_Customer_Return_Shipment_Checked
	 * @package  Vendidero/Shiptastic/Emails
	 * @extends  WC_Email
	 */
	class WC_STC_Email_Customer_Return_Shipment_Checked extends WC_Email {

		/**
		 * @var ReturnShipment|bool
		 */
		public $shipment;

		/**
		 * @var \Vendidero\Shiptastic\EmailLocale
		 */
		public $helper = null;

		public function __construct() {
			$this->customer_email = true;
			$this->id             = 'customer_return_shipment_checked';
			$this->title          = _x( 'Order return checked', 'shipments', 'shiptastic-for-woocommerce' );
			$this->description    = _x( 'Sent to the customer once a return was received and checked (receiving), incl. the items accepted and the refund.', 'shipments', 'shiptastic-for-woocommerce' );
			$this->template_html  = 'emails/customer-return-shipment-checked.php';
			$this->template_plain = 'emails/plain/customer-return-shipment-checked.php';
			$this->template_base  = Package::get_path() . '/templates/';
			$this->helper         = wc_stc_get_email_locale_helper( $this );

			$this->placeholders = array(
				'{site_title}'      => $this->get_blogname(),
				'{shipment_number}' => '',
				'{order_number}'    => '',
				'{order_date}'      => '',
			);

			foreach ( array( 'delivered', 'on-hold' ) as $from ) {
				add_action( "woocommerce_shiptastic_return_shipment_status_{$from}_to_checked_notification", array( $this, 'trigger' ), 20 );
			}

			// Decided on as a whole: rejected or not returned (incl. closed after the deadline).
			foreach ( array( 'draft', 'requested', 'processing', 'ready-for-shipping', 'shipped', 'delivered', 'on-hold' ) as $from ) {
				add_action( "woocommerce_shiptastic_return_shipment_status_{$from}_to_rejected_notification", array( $this, 'trigger' ), 20 );
			}

			parent::__construct();
		}

		public function get_default_subject() {
			return _x( 'We checked your return to order {order_number}', 'shipments', 'shiptastic-for-woocommerce' );
		}

		public function get_default_heading() {
			return _x( 'Your return has been checked', 'shipments', 'shiptastic-for-woocommerce' );
		}

		/**
		 * Subject and heading of returns rejected or not returned as a whole (e.g. closed after the deadline): nothing
		 * was checked, the settings (checked returns) do not apply.
		 *
		 * @param string $type subject|heading
		 *
		 * @return string
		 */
		protected function get_outcome_text( $type ) {
			$texts   = array(
				'rejected'     => array(
					'subject' => _x( 'Your return to order {order_number} could not be accepted', 'shipments', 'shiptastic-for-woocommerce' ),
					'heading' => _x( 'Your return could not be accepted', 'shipments', 'shiptastic-for-woocommerce' ),
				),
				'not_returned' => array(
					'subject' => _x( 'Items of your return to order {order_number} have not arrived', 'shipments', 'shiptastic-for-woocommerce' ),
					'heading' => _x( 'Items of your return have not arrived', 'shipments', 'shiptastic-for-woocommerce' ),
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

			if ( ! $this->shipment || ! self::is_receiving_outcome( $this->shipment ) ) {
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
		 * The outcome of receiving the email informs about: checked, rejected or not returned (as a whole).
		 *
		 * @return string checked|rejected|not_returned
		 */
		public function get_outcome() {
			if ( $this->shipment && $this->shipment->has_status( 'rejected' ) ) {
				return 'not_returned' === $this->shipment->get_meta( '_resolution', true ) ? 'not_returned' : 'rejected';
			}

			return 'checked';
		}

		/**
		 * Whether the email informs about the shipment: checked within receiving (not by linking a refund or the
		 * "checked" action: the delivered email informs the customer then) or decided on as a whole. Parts split
		 * as rejected while deciding are part of the email of their return.
		 *
		 * @param \Vendidero\Shiptastic\Shipment $shipment
		 *
		 * @return bool
		 */
		public static function is_receiving_outcome( $shipment ) {
			if ( ! $shipment || 'return' !== $shipment->get_type() ) {
				return false;
			}

			if ( $shipment->has_status( 'rejected' ) ) {
				$resolution = $shipment->get_meta( '_resolution', true );

				if ( 'not_returned' === $resolution ) {
					return true;
				}

				return 'rejected' === $resolution && 'rejected' !== $shipment->get_meta( '_split_reason', true );
			}

			return ! empty( \Vendidero\Shiptastic\Receiving::get_check_data( $shipment )['items'] );
		}

		/**
		 * @return string[] Items of the return (rejected or not returned as a whole).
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

		/**
		 * Parts split from the return while checking/deciding: rejected or still expected items.
		 *
		 * @param string $status rejected|expected
		 *
		 * @return array lines (quantity × name)
		 */
		public function get_split_lines( $status ) {
			return \Vendidero\Shiptastic\Receiving::get_split_lines( $this->shipment, $status );
		}

		/**
		 * @return string Refunded, in progress or following.
		 */
		public function get_refund_text() {
			if ( ! $this->shipment || ! is_a( $this->shipment, '\Vendidero\Shiptastic\ReturnShipment' ) || 'checked' !== $this->get_outcome() ) {
				return '';
			}

			if ( $refund = $this->shipment->get_refund_order() ) {
				/* translators: %s amount */
				return sprintf( _x( 'We refunded %s.', 'shipments', 'shiptastic-for-woocommerce' ), \Vendidero\Shiptastic\Receiving::format_price( $this->shipment, $refund->get_amount() ) );
			}

			if ( ! $this->shipment->needs_refund() ) {
				return '';
			}

			if ( \Vendidero\Shiptastic\Receiving::is_auto_refund_scheduled( $this->shipment ) ) {
				return _x( 'Your refund is being processed. You will receive a separate confirmation.', 'shipments', 'shiptastic-for-woocommerce' );
			}

			return _x( 'We will process your refund shortly.', 'shipments', 'shiptastic-for-woocommerce' );
		}

		/**
		 * @return array[] see Receiving::get_customer_decision_lists()
		 */
		public function get_decision_lists() {
			return \Vendidero\Shiptastic\Receiving::get_customer_decision_lists( $this->shipment );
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
				'refund_text'        => $this->get_refund_text(),
				'rejected_lines'     => $this->get_split_lines( 'rejected' ),
				'expected_lines'     => $this->get_split_lines( 'expected' ),
				'outcome'            => $this->get_outcome(),
				'item_lines'         => $this->get_item_lines(),
				'not_returned_lines' => $this->shipment ? array_values( array_filter( (array) $this->shipment->get_meta( '_not_returned_items', true ) ) ) : array(),
				'deduction_lines'    => $this->shipment && $this->shipment->get_id() ? \Vendidero\Shiptastic\Receiving::get_deduction_lines( $this->shipment ) : array(),
				'send_back_lines'    => $this->shipment ? \Vendidero\Shiptastic\Receiving::get_unexpected_lines( $this->shipment, 'send_back' ) : array(),
				// All decisions the customer is informed about (incl. the lists above), see Receiving::get_customer_decision_lists().
				'decision_lists'     => $this->get_decision_lists(),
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

return new WC_STC_Email_Customer_Return_Shipment_Checked();
