<?php

namespace Vendidero\Shiptastic;

use WC_DateTime;

defined( 'ABSPATH' ) || exit;

class Emails {

	public static function init() {
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'register_emails' ), 20 );
		add_filter( 'woocommerce_email_actions', array( __CLASS__, 'register_email_notifications' ), 10, 1 );

		add_action( 'init', array( __CLASS__, 'email_hooks' ), 10 );

		add_filter( 'woocommerce_template_directory', array( __CLASS__, 'set_woocommerce_template_dir' ), 10, 2 );

		// Attach shipments to order notifications
		add_action( 'woocommerce_email_order_details', array( __CLASS__, 'attach_shipments_data' ), 30, 4 );

		add_action(
			'woocommerce_prepare_email_for_preview',
			function ( $email_instance ) {
				try {
					$classname = strtolower( get_class( $email_instance ) );
				} catch ( \Exception $e ) {
					$classname = '';
				}

				if ( 'wc_stc_' === substr( $classname, 0, 7 ) ) {
					if ( strstr( $classname, '_inbound' ) ) {
						$email_instance->shipment = new \Vendidero\Shiptastic\Admin\Preview\InboundShipment();

						if ( is_a( $email_instance, 'WC_STC_Email_Customer_Inbound_Shipment_Received' ) ) {
							$email_instance->shipment->set_status( 'delivered' );
						}
					} elseif ( strstr( $classname, '_return' ) ) {
						$email_instance->shipment = new \Vendidero\Shiptastic\Admin\Preview\ReturnShipment();

						if ( is_a( $email_instance, 'WC_STC_Email_Customer_Return_Shipment_Checked' ) ) {
							$email_instance->shipment->set_status( 'checked' );
						}

						if ( is_a( $email_instance, 'WC_STC_Email_Customer_Return_Shipment_Rejected' ) ) {
							$email_instance->shipment->set_status( 'rejected' );
							$email_instance->shipment->set_request_rejection_reason( _x( 'A custom rejection reason.', 'shipments-email-preview-rejection-reason', 'shiptastic-for-woocommerce' ) );
						}
					} else {
						$email_instance->shipment = new \Vendidero\Shiptastic\Admin\Preview\Shipment();
					}
				}

				return $email_instance;
			}
		);

		add_filter(
			'woocommerce_email_preview_placeholders',
			function ( $placeholders, $email_type ) {
				$email_type = strtolower( $email_type );

				if ( 'wc_stc_' === substr( $email_type, 0, 7 ) ) {
					$placeholders['{shipment_number}']      = '1234';
					$placeholders['{current_shipment_num}'] = '1';
					$placeholders['{total_shipments}']      = '1';
					$placeholders['{date_sent}']            = wc_format_datetime( new \WC_DateTime( '@' . time() ) );
				}

				return $placeholders;
			},
			10,
			2
		);
	}

	public static function prevent_notifications( $email_id = 'customer_shipment' ) {
		add_filter( "woocommerce_email_enabled_{$email_id}", '__return_false', 99999 );

		if ( 'customer_shipment' === $email_id ) {
			add_filter( 'woocommerce_email_enabled_customer_partial_shipment', '__return_false', 99999 );
		}
	}

	public static function reset_notifications( $email_id = '' ) {
		remove_filter( "woocommerce_email_enabled_{$email_id}", '__return_false', 99999 );

		if ( 'customer_shipment' === $email_id ) {
			remove_filter( 'woocommerce_email_enabled_customer_partial_shipment', '__return_false', 99999 );
		}
	}

	public static function attach_shipments_data( $order, $sent_to_admin, $plain_text, $email = false ) {
		if ( $email && ( apply_filters( 'woocommerce_shiptastic_embed_shipment_details_in_notification', ( 'customer_completed_order' === $email->id ), $email ) ) ) {
			if ( $shipments_order = wc_stc_get_shipment_order( $order ) ) {
				$template = $plain_text ? 'plain/email-order-shipments.php' : 'email-order-shipments.php';

				wc_get_template(
					'emails/' . $template,
					array(
						'shipments'     => $shipments_order->get_simple_shipments( true ),
						'sent_to_admin' => $sent_to_admin,
						'plain_text'    => $plain_text,
						'email'         => $email,
					)
				);
			}
		}
	}

	public static function set_woocommerce_template_dir( $dir, $template ) {
		if ( file_exists( Package::get_path() . '/templates/' . $template ) ) {
			return untrailingslashit( Package::get_template_path() );
		}

		return $dir;
	}

	public static function get_emails() {
		return array(
			'WC_STC_Email_Customer_Shipment'           => 'customer_shipment',
			'WC_STC_Email_Customer_Shipment_Deleted'   => 'customer_shipment_deleted',
			'WC_STC_Email_Customer_Return_Shipment'    => 'customer_return_shipment',
			'WC_STC_Email_Customer_Return_Shipment_Rejected' => 'customer_return_shipment_rejected',
			'WC_STC_Email_Customer_Return_Shipment_Delivered' => 'customer_return_shipment_delivered',
			'WC_STC_Email_Customer_Return_Shipment_Checked' => 'customer_return_shipment_checked',
			'WC_STC_Email_Customer_Return_Shipment_Reminder' => 'customer_return_shipment_reminder',
			'WC_STC_Email_Customer_Guest_Return_Shipment_Request' => 'customer_guest_return_shipment_request',
			'WC_STC_Email_New_Return_Shipment_Request' => 'new_return_shipment_request',
			'WC_STC_Email_Customer_Inbound_Shipment'   => 'customer_inbound_shipment',
			'WC_STC_Email_Customer_Inbound_Shipment_Received' => 'customer_inbound_shipment_received',
			'WC_STC_Email_Warehouse_Handoff'           => 'warehouse_handoff',
		);
	}

	public static function register_emails( $emails ) {
		foreach ( self::get_emails() as $email_class => $id ) {
			$emails[ $email_class ] = include Package::get_path() . '/includes/emails/class-wc-stc-email-' . str_replace( '_', '-', $id ) . '.php';
		}

		return $emails;
	}

	public static function email_hooks() {
		add_action( 'woocommerce_shiptastic_email_shipment_details', array( __CLASS__, 'email_return_instructions' ), 5, 4 );
		add_action( 'woocommerce_shiptastic_email_shipment_details', array( __CLASS__, 'email_inbound_instructions' ), 5, 4 );
		add_action( 'woocommerce_shiptastic_email_shipment_details', array( __CLASS__, 'email_return_costs' ), 10, 4 );
		add_action( 'woocommerce_shiptastic_email_shipment_details', array( __CLASS__, 'email_tracking' ), 10, 4 );
		add_action( 'woocommerce_shiptastic_email_shipment_details', array( __CLASS__, 'email_address' ), 20, 4 );
		add_action( 'woocommerce_shiptastic_email_shipment_details', array( __CLASS__, 'email_details' ), 30, 4 );
	}

	public static function get_email_notification_hooks() {
		return array(
			'woocommerce_shiptastic_shipment_status_draft_to_processing',
			'woocommerce_shiptastic_shipment_status_draft_to_ready-for-shipping',
			'woocommerce_shiptastic_shipment_status_draft_to_shipped',
			'woocommerce_shiptastic_shipment_status_draft_to_delivered',
			'woocommerce_shiptastic_shipment_status_processing_to_ready-for-shipping',
			'woocommerce_shiptastic_shipment_status_processing_to_shipped',
			'woocommerce_shiptastic_shipment_status_processing_to_delivered',
			'woocommerce_shiptastic_shipment_status_ready-for-shipping_to_shipped',
			'woocommerce_shiptastic_shipment_status_ready-for-shipping_to_delivered',
			'woocommerce_shiptastic_shipment_status_shipped_to_delivered',
			'woocommerce_shiptastic_return_shipment_status_draft_to_processing',
			'woocommerce_shiptastic_return_shipment_status_draft_to_ready-for-shipping',
			'woocommerce_shiptastic_return_shipment_status_draft_to_shipped',
			'woocommerce_shiptastic_return_shipment_status_draft_to_delivered',
			'woocommerce_shiptastic_return_shipment_status_draft_to_requested',
			'woocommerce_shiptastic_return_shipment_status_requested_to_rejected',
			'woocommerce_shiptastic_return_shipment_status_processing_to_ready-for-shipping',
			'woocommerce_shiptastic_return_shipment_status_processing_to_shipped',
			'woocommerce_shiptastic_return_shipment_status_processing_to_delivered',
			'woocommerce_shiptastic_return_shipment_status_ready-for-shipping_to_shipped',
			'woocommerce_shiptastic_return_shipment_status_ready-for-shipping_to_delivered',
			'woocommerce_shiptastic_return_shipment_status_shipped_to_delivered',
			'woocommerce_shiptastic_return_shipment_status_requested_to_processing',
			'woocommerce_shiptastic_return_shipment_status_rejected_to_processing',
			'woocommerce_shiptastic_return_shipment_status_requested_to_ready-for-shipping',
			'woocommerce_shiptastic_return_shipment_status_requested_to_shipped',
			'woocommerce_shiptastic_return_shipment_status_delivered_to_checked',
			'woocommerce_shiptastic_return_shipment_status_on-hold_to_checked',
			// Decided on as a whole: rejected or not returned (receiving), see WC_STC_Email_Customer_Return_Shipment_Checked.
			'woocommerce_shiptastic_return_shipment_status_draft_to_rejected',
			'woocommerce_shiptastic_return_shipment_status_processing_to_rejected',
			'woocommerce_shiptastic_return_shipment_status_ready-for-shipping_to_rejected',
			'woocommerce_shiptastic_return_shipment_status_shipped_to_rejected',
			'woocommerce_shiptastic_return_shipment_status_delivered_to_rejected',
			'woocommerce_shiptastic_return_shipment_status_on-hold_to_rejected',
			'woocommerce_shiptastic_inbound_shipment_status_draft_to_processing',
			'woocommerce_shiptastic_inbound_shipment_status_draft_to_ready-for-shipping',
			'woocommerce_shiptastic_inbound_shipment_status_processing_to_ready-for-shipping',
			'woocommerce_shiptastic_inbound_shipment_status_delivered_to_checked',
			'woocommerce_shiptastic_inbound_shipment_status_on-hold_to_checked',
			// Decided on as a whole: rejected or not sent in (receiving), see WC_STC_Email_Customer_Inbound_Shipment_Received.
			'woocommerce_shiptastic_inbound_shipment_status_draft_to_rejected',
			'woocommerce_shiptastic_inbound_shipment_status_processing_to_rejected',
			'woocommerce_shiptastic_inbound_shipment_status_ready-for-shipping_to_rejected',
			'woocommerce_shiptastic_inbound_shipment_status_shipped_to_rejected',
			'woocommerce_shiptastic_inbound_shipment_status_delivered_to_rejected',
			'woocommerce_shiptastic_inbound_shipment_status_on-hold_to_rejected',
		);
	}

	public static function register_email_notifications( $actions ) {
		$actions = array_merge( $actions, self::get_email_notification_hooks() );

		return $actions;
	}

	/**
	 * @param Shipment $shipment
	 * @param bool $sent_to_admin
	 * @param bool $plain_text
	 * @param string $email
	 */
	public static function email_return_costs( $shipment, $sent_to_admin = false, $plain_text = false, $email = '' ) {
		if ( 'return' !== $shipment->get_type() || $shipment->has_status( 'deleted' ) || $shipment->has_status( 'delivered' ) || $shipment->has_status( 'rejected' ) ) {
			return;
		}

		if ( $plain_text ) {
			wc_get_template(
				'emails/plain/email-return-shipment-costs.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		} else {
			wc_get_template(
				'emails/email-return-shipment-costs.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		}
	}

	/**
	 * Instructions on how to send in the items of an inbound shipment (e.g. a device for repair).
	 *
	 * @param Shipment $shipment
	 * @param bool $sent_to_admin
	 * @param bool $plain_text
	 * @param string $email
	 */
	public static function email_inbound_instructions( $shipment, $sent_to_admin = false, $plain_text = false, $email = '' ) {
		if ( 'inbound' !== $shipment->get_type() || $shipment->has_status( array( 'delivered', 'deleted' ) ) ) {
			return;
		}

		wc_get_template(
			$plain_text ? 'emails/plain/email-inbound-shipment-instructions.php' : 'emails/email-inbound-shipment-instructions.php',
			array(
				'shipment'      => $shipment,
				'sent_to_admin' => $sent_to_admin,
				'plain_text'    => $plain_text,
				'email'         => $email,
			)
		);
	}

	/**
	 * @param Shipment $shipment
	 * @param bool $sent_to_admin
	 * @param bool $plain_text
	 * @param string $email
	 */
	public static function email_return_instructions( $shipment, $sent_to_admin = false, $plain_text = false, $email = '' ) {
		if ( 'return' !== $shipment->get_type() || $shipment->has_status( 'delivered' ) || $shipment->has_status( 'deleted' ) || $shipment->has_status( 'rejected' ) || is_a( $email, 'WC_STC_Email_New_Return_Shipment_Request' ) ) {
			return;
		}

		if ( $plain_text ) {
			wc_get_template(
				'emails/plain/email-return-shipment-instructions.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		} else {
			wc_get_template(
				'emails/email-return-shipment-instructions.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		}
	}

	/**
	 * @param Shipment $shipment
	 * @param bool $sent_to_admin
	 * @param bool $plain_text
	 * @param string $email
	 */
	public static function email_tracking( $shipment, $sent_to_admin = false, $plain_text = false, $email = '' ) {
		// Do only include shipment tracking if estimated delivery date or tracking instruction or tracking url exists
		// Do not show tracking for returns
		if ( ! $shipment->has_tracking() || $shipment->has_status( 'delivered' ) || $shipment->has_status( 'deleted' ) || $shipment->is_incoming() ) {
			return;
		}

		if ( $plain_text ) {
			wc_get_template(
				'emails/plain/email-shipment-tracking.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		} else {
			wc_get_template(
				'emails/email-shipment-tracking.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		}
	}

	/**
	 * @param Shipment $shipment
	 * @param bool $sent_to_admin
	 * @param bool $plain_text
	 * @param string $email
	 */
	public static function email_address( $shipment, $sent_to_admin = false, $plain_text = false, $email = '' ) {
		if ( is_a( $shipment, 'Vendidero\Shiptastic\ReturnShipment' ) ) {
			if ( $shipment->hide_return_address() ) {
				return;
			}
		}

		if ( 'deleted' === $shipment->get_status() || 'rejected' === $shipment->get_status() ) {
			return;
		}

		if ( apply_filters( 'woocommerce_shiptastic_hide_shipment_address_in_email', false, $email, $shipment, $sent_to_admin ) ) {
			return;
		}

		if ( $plain_text ) {
			wc_get_template(
				'emails/plain/email-shipment-address.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		} else {
			wc_get_template(
				'emails/email-shipment-address.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		}
	}

	/**
	 * Show the order details table
	 *
	 * @param \WC_Order $order         Order instance.
	 * @param bool      $sent_to_admin If should sent to admin.
	 * @param bool      $plain_text    If is plain text email.
	 * @param string    $email         Email address.
	 */
	public static function email_details( $shipment, $sent_to_admin = false, $plain_text = false, $email = '' ) {
		if ( $plain_text ) {
			wc_get_template(
				'emails/plain/email-shipment-details.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		} else {
			wc_get_template(
				'emails/email-shipment-details.php',
				array(
					'shipment'      => $shipment,
					'sent_to_admin' => $sent_to_admin,
					'plain_text'    => $plain_text,
					'email'         => $email,
				)
			);
		}
	}
}
