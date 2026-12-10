<?php
/**
 * Receiving incoming parcels (returns, inbound shipments): finding the expected shipment, checking its items, splitting
 * missing units into a still expected shipment, putting shipments on hold (a decision is needed) and resolving them.
 *
 * The warehouse records facts (check), the shop decides on shipments on hold (resolve, wp-admin).
 *
 * @package Vendidero/Shiptastic
 */
namespace Vendidero\Shiptastic;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Receiving {

	/**
	 * Whether units are restocked by receiving right now (no adjustment of WooCommerce's refund restocks).
	 *
	 * @var bool
	 */
	protected static $restocking = false;

	public static function init() {
		add_filter( 'woocommerce_can_restock_refunded_items', array( __CLASS__, 'adjust_refund_restock' ), 10, 3 );

		// Before the notification emails of the transition (the "return checked" email mentions the refund in progress).
		add_action( 'woocommerce_shiptastic_return_shipment_status_checked', array( __CLASS__, 'maybe_schedule_auto_refund' ), 5, 2 );
		add_action( 'woocommerce_shiptastic_receiving_auto_refund', array( __CLASS__, 'auto_refund' ), 10, 1 );

		// Reminders and closing still expected parts after a deadline (settings).
		add_action( 'init', array( __CLASS__, 'maybe_schedule_daily' ), 20 );
		add_action( 'woocommerce_shiptastic_receiving_daily', array( __CLASS__, 'process_overdue' ) );

		if ( isset( $_GET['action'] ) && 'wc-stc-check-photo' === $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			add_action( 'init', array( __CLASS__, 'serve_photo' ) );
		}
	}

	/**
	 * Days after which customers are reminded of still expected items (parts split from a checked shipment), 0: never.
	 *
	 * @return int
	 */
	public static function get_reminder_days() {
		return absint( get_option( 'woocommerce_shiptastic_receiving_reminder_days', 0 ) );
	}

	/**
	 * Days after the reminder (or the split, without reminders) after which still expected items are marked as not
	 * returned automatically, 0: never.
	 *
	 * @return int
	 */
	public static function get_close_days() {
		return absint( get_option( 'woocommerce_shiptastic_receiving_close_days', 0 ) );
	}

	public static function maybe_schedule_daily() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ( self::get_reminder_days() <= 0 && self::get_close_days() <= 0 ) ) {
			return;
		}

		if ( ! as_has_scheduled_action( 'woocommerce_shiptastic_receiving_daily', array(), 'woocommerce-shiptastic' ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, 'woocommerce_shiptastic_receiving_daily', array(), 'woocommerce-shiptastic' );
		}
	}

	/**
	 * Still expected parts (split from a checked shipment, missing units) waiting longer than the deadlines: reminds the
	 * customer and marks them as not returned afterwards.
	 */
	public static function process_overdue() {
		$reminder_days = self::reminder_email_enabled() ? self::get_reminder_days() : 0;
		$close_days    = self::get_close_days();

		if ( $reminder_days <= 0 && $close_days <= 0 ) {
			return;
		}

		$meta_query = array(
			array(
				'key'     => '_split_from',
				'compare' => 'EXISTS',
			),
		);

		// Parts reminded already stay expected in case they are not closed: never fill the batch with them.
		if ( $close_days <= 0 ) {
			$meta_query[] = array(
				'key'     => '_reminder_sent',
				'compare' => 'NOT EXISTS',
			);
		}

		$shipments = wc_stc_get_shipments(
			array(
				// Reminders are sent for returns only, see below.
				'type'       => $close_days > 0 ? self::get_incoming_types() : array( 'return' ),
				'status'     => self::get_expected_statuses(),
				'limit'      => 100,
				'orderby'    => 'date_created',
				'order'      => 'ASC',
				'meta_query' => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);

		foreach ( $shipments as $shipment ) {
			$created  = $shipment->get_date_created() ? $shipment->get_date_created()->getTimestamp() : time();
			$reminded = absint( $shipment->get_meta( '_reminder_sent', true ) );
			$waiting  = ( time() - $created ) / DAY_IN_SECONDS;
			// The reminder email addresses returns: other incoming shipments (inbound) are closed without reminder.
			$remind = $reminder_days > 0 && 'return' === $shipment->get_type();

			if ( $close_days > 0 && ( ( ! $remind && ! $reminded && $waiting >= $close_days ) || ( $reminded && ( time() - $reminded ) / DAY_IN_SECONDS >= $close_days ) ) ) {
				self::mark_not_returned( $shipment, '', true );
			} elseif ( $remind && ! $reminded && $waiting >= $reminder_days ) {
				$shipment->update_meta_data( '_reminder_sent', time() );
				$shipment->save();

				/**
				 * Reminds the customer of still expected items (see the email "Return items missing").
				 *
				 * @param int      $shipment_id
				 * @param Shipment $shipment
				 *
				 * @package Vendidero/Shiptastic
				 */
				do_action( 'woocommerce_shiptastic_receiving_send_reminder', $shipment->get_id(), $shipment );
			}
		}
	}

	/**
	 * Whether the customer is reminded of still expected items (email enabled). Without reminders, the closing deadline
	 * starts with the part (see process_overdue()).
	 *
	 * @return bool
	 */
	public static function reminder_email_enabled() {
		$mailer = function_exists( 'WC' ) ? WC()->mailer() : false;
		$emails = $mailer ? $mailer->get_emails() : array();

		return isset( $emails['WC_STC_Email_Customer_Return_Shipment_Reminder'] ) && $emails['WC_STC_Email_Customer_Return_Shipment_Reminder']->is_enabled();
	}

	/**
	 * The date still expected items are marked as not returned (closing deadline), if any.
	 *
	 * @param Shipment $shipment
	 *
	 * @return \WC_DateTime|null
	 */
	public static function get_close_date( $shipment ) {
		$close_days = self::get_close_days();

		if ( $close_days <= 0 ) {
			return null;
		}

		$base = absint( $shipment->get_meta( '_reminder_sent', true ) );

		if ( ! $base ) {
			$base = $shipment->get_date_created() ? $shipment->get_date_created()->getTimestamp() : time();
		}

		return new \WC_DateTime( '@' . ( $base + $close_days * DAY_IN_SECONDS ) );
	}

	/**
	 * Removes units of an incoming shipment the customer keeps (not returned): not refunded, returnable again.
	 *
	 * @param Shipment $shipment
	 * @param array    $quantities shipment item id => units
	 */
	protected static function remove_units( $shipment, $quantities ) {
		$lines = array();

		foreach ( $quantities as $item_id => $quantity ) {
			if ( $item = $shipment->get_item( $item_id ) ) {
				$lines[] = sprintf( '%1$d × %2$s', min( $quantity, $item->get_quantity() ), wp_strip_all_tags( $item->get_name() ) );

				if ( $quantity >= $item->get_quantity() ) {
					$shipment->remove_item( $item_id );
				} else {
					$item->sync( array( 'quantity' => $item->get_quantity() - $quantity ) );
					$item->save();
				}
			}
		}

		// Shown to the customer (email "Return checked").
		if ( ! empty( $lines ) ) {
			$shipment->update_meta_data( '_not_returned_items', array_merge( array_filter( (array) $shipment->get_meta( '_not_returned_items', true ) ), $lines ) );
		}

		$shipment->save();

		if ( ! empty( $lines ) && ( $order = $shipment->get_order() ) ) {
			/* translators: 1: items 2: shipment number */
			$order->add_order_note( sprintf( _x( '%1$s of #%2$s were marked as not returned.', 'shipments', 'shiptastic-for-woocommerce' ), implode( ', ', $lines ), $shipment->get_shipment_number() ) );
		}
	}

	/**
	 * Marks a still expected shipment (e.g. the missing units of a return) as not returned: the customer keeps the
	 * items, nothing is refunded, the items are returnable again.
	 *
	 * @param Shipment $shipment
	 * @param string   $note
	 * @param bool     $automatically Closed after the deadline (setting).
	 *
	 * @return bool|WP_Error
	 */
	public static function mark_not_returned( $shipment, $note = '', $automatically = false ) {
		// Expected or arrived without the items (e.g. an empty parcel).
		if ( ! $shipment || ! $shipment->is_incoming() || ! in_array( $shipment->get_status(), array_merge( self::get_expected_statuses(), array( 'draft', 'delivered' ) ), true ) ) {
			return new WP_Error( 'receiving_not_returned', _x( 'Only expected shipments can be marked as not returned.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( is_callable( array( $shipment, 'set_refund_waived' ) ) ) {
			$shipment->set_refund_waived( _x( 'Items not returned.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$shipment->update_meta_data( '_resolution', 'not_returned' );
		$shipment->update_meta_data( '_resolved_by', $automatically ? 0 : get_current_user_id() );

		if ( '' !== $note ) {
			$shipment->update_meta_data( '_resolve_note', wp_strip_all_tags( $note ) );
		}

		$shipment->set_status( 'rejected' );
		$shipment->save();

		if ( $order = $shipment->get_order() ) {
			$order->add_order_note(
				$automatically
					/* translators: %s shipment number */
					? sprintf( _x( 'The items of #%s were not returned in time and were marked as not returned automatically.', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_shipment_number() )
					/* translators: %s shipment number */
					: sprintf( _x( 'The items of #%s were marked as not returned.', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_shipment_number() )
			);
		}

		do_action( 'woocommerce_shiptastic_shipment_not_returned', $shipment, $automatically );

		return true;
	}

	/**
	 * Image types accepted as photos of checks (e.g. damages).
	 *
	 * @return array extension => mime type
	 */
	public static function get_photo_types() {
		return array(
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
		);
	}

	/**
	 * Photos of the check (e.g. damages), stored within the protected upload directory of Shiptastic.
	 *
	 * @param Shipment $shipment
	 *
	 * @return array key, url (download, logged in users able to edit orders), name, date
	 */
	public static function get_photos( $shipment ) {
		$photos = array();

		foreach ( array_filter( (array) $shipment->get_meta( '_check_photos', true ), 'is_array' ) as $photo ) {
			if ( empty( $photo['key'] ) ) {
				continue;
			}

			$photos[] = array(
				'key'   => $photo['key'],
				'issue' => isset( $photo['issue'] ) ? $photo['issue'] : '',
				'url'   => self::get_photo_url( $shipment, $photo['key'] ),
				'name'  => isset( $photo['name'] ) ? $photo['name'] : '',
				'date'  => ! empty( $photo['date'] ) ? wc_format_datetime( new \WC_DateTime( '@' . absint( $photo['date'] ) ) ) : '',
			);
		}

		return $photos;
	}

	public static function get_photo_url( $shipment, $key ) {
		return esc_url_raw(
			add_query_arg(
				array(
					'action'      => 'wc-stc-check-photo',
					'shipment_id' => $shipment->get_id(),
					'photo'       => $key,
					'_wpnonce'    => wp_create_nonce( 'wc-stc-check-photo' ),
				),
				admin_url( 'admin.php' )
			)
		);
	}

	/**
	 * Adds a photo (uploaded file) to the check of a shipment.
	 *
	 * @param Shipment $shipment
	 * @param array    $file Uploaded file (tmp_name, name, size).
	 *
	 * @return array|WP_Error The photo (see get_photos()).
	 */
	public static function add_photo( $shipment, $file, $issue = '', $key = '' ) {
		$max_size = (int) apply_filters( 'woocommerce_shiptastic_receiving_photo_max_size', 10 * MB_IN_BYTES );
		// Keys chosen by the app (photos taken offline, uploaded once online): uploading again returns the photo.
		$key = preg_match( '/^[a-z0-9]{8,32}$/', (string) $key ) ? (string) $key : '';

		if ( $key ) {
			foreach ( self::get_photos( $shipment ) as $photo ) {
				if ( $photo['key'] === $key ) {
					return $photo;
				}
			}
		}

		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'receiving_photo', _x( 'The photo could not be uploaded.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! empty( $file['size'] ) && $file['size'] > $max_size ) {
			return new WP_Error( 'receiving_photo', _x( 'The photo is too large.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		/**
		 * Filter the maximum number of photos per shipment.
		 *
		 * @param int      $max_photos
		 * @param Shipment $shipment
		 *
		 * @package Vendidero/Shiptastic
		 */
		$max_photos = (int) apply_filters( 'woocommerce_shiptastic_receiving_max_photos', 30, $shipment );

		if ( count( array_filter( (array) $shipment->get_meta( '_check_photos', true ), 'is_array' ) ) >= $max_photos ) {
			return new WP_Error( 'receiving_photo', _x( 'No more photos can be added to this parcel.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$check = wp_check_filetype_and_ext( $file['tmp_name'], isset( $file['name'] ) ? $file['name'] : 'photo.jpg', self::get_photo_types() );

		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			return new WP_Error( 'receiving_photo', _x( 'Please upload a JPEG, PNG or WebP image.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$key      = $key ? $key : strtolower( wp_generate_password( 12, false ) );
		$filename = sprintf( 'check-%1$d-%2$s.%3$s', $shipment->get_id(), $key, $check['ext'] );
		$bits     = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$path     = wc_shiptastic_upload_data( $filename, $bits, true, false );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$photos   = array_values( array_filter( (array) $shipment->get_meta( '_check_photos', true ) ) );
		$photos[] = array(
			'key'   => $key,
			'path'  => $path,
			'name'  => sanitize_file_name( isset( $file['name'] ) ? $file['name'] : $filename ),
			'type'  => $check['type'],
			'date'  => time(),
			'user'  => get_current_user_id(),
			// The issue (e.g. damaged unit) the photo belongs to, empty for photos of the whole parcel.
			'issue' => sanitize_key( $issue ),
		);

		$shipment->update_meta_data( '_check_photos', $photos );
		$shipment->save();

		foreach ( self::get_photos( $shipment ) as $photo ) {
			if ( $photo['key'] === $key ) {
				return $photo;
			}
		}

		return new WP_Error( 'receiving_photo', _x( 'The photo could not be uploaded.', 'shipments', 'shiptastic-for-woocommerce' ) );
	}

	/**
	 * @param Shipment $shipment
	 * @param string   $key
	 *
	 * @return bool
	 */
	public static function delete_photo( $shipment, $key ) {
		$photos  = (array) $shipment->get_meta( '_check_photos', true );
		$deleted = false;

		foreach ( $photos as $index => $photo ) {
			if ( isset( $photo['key'] ) && $photo['key'] === $key ) {
				$file = Package::get_file_by_path( $photo['path'] );

				if ( $file && file_exists( $file ) ) {
					wp_delete_file( $file );
				}

				unset( $photos[ $index ] );
				$deleted = true;
			}
		}

		if ( $deleted ) {
			$shipment->update_meta_data( '_check_photos', array_values( $photos ) );
			$shipment->save();
		}

		return $deleted;
	}

	/**
	 * Deletes the files of all photos of a shipment's check, e.g. when the shipment is deleted. The references
	 * (meta) are left untouched.
	 *
	 * @param Shipment $shipment
	 *
	 * @return int Number of files deleted.
	 */
	public static function delete_photo_files( $shipment ) {
		$deleted = 0;

		foreach ( array_filter( (array) $shipment->get_meta( '_check_photos', true ), 'is_array' ) as $photo ) {
			$file = ! empty( $photo['path'] ) ? Package::get_file_by_path( $photo['path'] ) : false;

			if ( $file && file_exists( $file ) ) {
				wp_delete_file( $file );
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Serves a photo of a check (users able to edit orders only).
	 */
	public static function serve_photo() {
		if ( ! isset( $_GET['_wpnonce'], $_GET['shipment_id'], $_GET['photo'] ) || ! wp_verify_nonce( wc_clean( wp_unslash( $_GET['_wpnonce'] ) ), 'wc-stc-check-photo' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		$shipment = wc_stc_get_shipment( absint( $_GET['shipment_id'] ) );
		$key      = sanitize_key( wp_unslash( $_GET['photo'] ) );

		if ( ! $shipment ) {
			return;
		}

		foreach ( (array) $shipment->get_meta( '_check_photos', true ) as $photo ) {
			if ( isset( $photo['key'] ) && $photo['key'] === $key ) {
				$file = Package::get_file_by_path( $photo['path'] );
				$type = isset( $photo['type'] ) && in_array( $photo['type'], self::get_photo_types(), true ) ? $photo['type'] : 'image/jpeg';

				if ( $file && file_exists( $file ) ) {
					wc_nocache_headers();
					header( 'X-Robots-Tag: noindex, nofollow', true );
					header( 'X-Content-Type-Options: nosniff', true );
					header( 'Content-Type: ' . $type );
					header( 'Content-Disposition: inline; filename="' . sanitize_file_name( $photo['name'] ) . '"' );
					header( 'Content-Length: ' . filesize( $file ) );
					readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
					exit;
				}
			}
		}
	}

	/**
	 * Whether checked returns are refunded automatically (setting), via the payment gateway only.
	 *
	 * @return bool
	 */
	public static function auto_refund_enabled() {
		return 'yes' === get_option( 'woocommerce_shiptastic_receiving_auto_refund', 'no' );
	}

	/**
	 * Whether a checked return is refunded automatically: checked within receiving (not by linking a refund), needs a
	 * refund, the payment gateway refunds automatically and the amount is within the limit (setting).
	 *
	 * @param ReturnShipment $shipment
	 *
	 * @return bool
	 */
	public static function is_auto_refundable( $shipment ) {
		$refundable = false;

		if ( self::auto_refund_enabled() && is_a( $shipment, '\Vendidero\Shiptastic\ReturnShipment' ) && $shipment->needs_refund() && ! empty( self::get_check_data( $shipment )['items'] ) ) {
			$order   = $shipment->get_order();
			$gateway = $order ? wc_get_payment_gateway_by_order( $order ) : false;

			if ( $gateway && $gateway->can_refund_order( $order ) ) {
				$preview = $shipment->get_refund_preview();
				$max     = (float) wc_format_decimal( get_option( 'woocommerce_shiptastic_receiving_auto_refund_max', '' ) );

				$refundable = ! is_wp_error( $preview ) && $preview['total'] > 0 && ( $max <= 0 || $preview['total'] <= $max );
			}
		}

		/**
		 * Filter whether a checked return is refunded automatically.
		 *
		 * @param bool           $refundable
		 * @param ReturnShipment $shipment
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (bool) apply_filters( 'woocommerce_shiptastic_receiving_is_auto_refundable', $refundable, $shipment );
	}

	/**
	 * @param int            $shipment_id
	 * @param ReturnShipment $shipment
	 */
	public static function maybe_schedule_auto_refund( $shipment_id, $shipment ) {
		if ( ! self::is_auto_refundable( $shipment ) || self::is_auto_refund_scheduled( $shipment ) ) {
			return;
		}

		$shipment->update_meta_data( '_auto_refund_scheduled', time() );
		$shipment->delete_meta_data( '_auto_refund_error' );
		$shipment->save_meta_data();

		// In the background: gateway requests do not keep the warehouse waiting.
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'woocommerce_shiptastic_receiving_auto_refund', array( $shipment->get_id() ), 'woocommerce-shiptastic' );
		} else {
			self::auto_refund( $shipment->get_id() );
		}
	}

	/**
	 * @param ReturnShipment $shipment
	 *
	 * @return bool
	 */
	public static function is_auto_refund_scheduled( $shipment ) {
		return $shipment && $shipment->get_meta( '_auto_refund_scheduled', true ) && ! $shipment->get_refund_order_id();
	}

	/**
	 * Refunds a checked return (Action Scheduler). Failures are noted within the order, the return still needs a refund.
	 *
	 * @param int $shipment_id
	 */
	public static function auto_refund( $shipment_id ) {
		$shipment = wc_stc_get_shipment( $shipment_id );

		if ( ! $shipment || 'return' !== $shipment->get_type() ) {
			return;
		}

		// Conditions may have changed since scheduling (e.g. setting turned off, limit lowered, refunded manually).
		if ( ! self::is_auto_refundable( $shipment ) ) {
			$shipment->delete_meta_data( '_auto_refund_scheduled' );
			$shipment->save_meta_data();

			return;
		}

		$result = $shipment->needs_refund() ? $shipment->create_refund(
			array(
				// Retries never refund twice.
				'request_key'    => 'auto-' . $shipment->get_id(),
				'refund_payment' => true,
				'restock_items'  => true,
			)
		) : null;

		$shipment = wc_stc_get_shipment( $shipment_id );
		$shipment->delete_meta_data( '_auto_refund_scheduled' );

		if ( is_wp_error( $result ) ) {
			$shipment->update_meta_data( '_auto_refund_error', $result->get_error_message() );

			if ( $order = $shipment->get_order() ) {
				/* translators: 1: return number 2: error message */
				$order->add_order_note( sprintf( _x( 'The automatic refund of return #%1$s failed: %2$s Please refund it manually.', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_shipment_number(), $result->get_error_message() ) );
			}
		}

		$shipment->save_meta_data();
	}

	/**
	 * Restocks units of an order item (e.g. checked as OK) via WooCommerce (keeps `_reduced_stock` and
	 * `_restock_refunded_items` of the order item up to date). Units restocked before being refunded are recorded
	 * (`_stc_restocked_before_refund`) so that refunds of WooCommerce restocking items do not restock them again.
	 *
	 * @param \WC_Order      $order
	 * @param \WC_Order_Item $order_item
	 * @param int            $quantity
	 * @param bool           $before_refund
	 */
	public static function restock_order_item( $order, $order_item, $quantity, $before_refund = true ) {
		self::$restocking = true;
		wc_restock_refunded_items( $order, array( $order_item->get_id() => array( 'qty' => $quantity ) ) );
		self::$restocking = false;

		if ( $before_refund ) {
			$order_item = $order->get_item( $order_item->get_id() );
			$order_item->update_meta_data( '_stc_restocked_before_refund', absint( $order_item->get_meta( '_stc_restocked_before_refund', true ) ) + $quantity );
			$order_item->save();
		}
	}

	/**
	 * Units of order items restocked before are covered by a refund now (e.g. the return was refunded): reduces the
	 * units restocked before refunding.
	 *
	 * @param int   $order_id
	 * @param array $quantities order item id => refunded quantity
	 */
	public static function consume_restocked_units( $order_id, $quantities ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		foreach ( $quantities as $order_item_id => $quantity ) {
			$order_item = $order->get_item( $order_item_id );
			$restocked  = $order_item ? absint( $order_item->get_meta( '_stc_restocked_before_refund', true ) ) : 0;

			if ( $restocked > 0 ) {
				$order_item->update_meta_data( '_stc_restocked_before_refund', max( 0, $restocked - absint( $quantity ) ) );
				$order_item->save();
			}
		}
	}

	/**
	 * Refunds of WooCommerce restocking items (e.g. the refund dialog of the order): units restocked when checking the
	 * return are not restocked again. Restocks the other units and prevents WooCommerce's restock.
	 *
	 * @param bool      $can_restock
	 * @param \WC_Order $order
	 * @param array     $refunded_line_items
	 *
	 * @return bool
	 */
	public static function adjust_refund_restock( $can_restock, $order, $refunded_line_items ) {
		if ( ! $can_restock || self::$restocking || ! is_a( $order, 'WC_Order' ) ) {
			return $can_restock;
		}

		$adjusted = false;
		$lines    = array();

		foreach ( (array) $refunded_line_items as $order_item_id => $line ) {
			$order_item = $order->get_item( $order_item_id );
			$quantity   = isset( $line['qty'] ) ? absint( $line['qty'] ) : 0;
			$restocked  = $order_item ? absint( $order_item->get_meta( '_stc_restocked_before_refund', true ) ) : 0;

			if ( $restocked > 0 && $quantity > 0 ) {
				$covered  = min( $restocked, $quantity );
				$quantity = $quantity - $covered;
				$adjusted = true;

				$order_item->update_meta_data( '_stc_restocked_before_refund', $restocked - $covered );
				$order_item->save();
			}

			if ( $quantity > 0 ) {
				$lines[ $order_item_id ] = array_merge( (array) $line, array( 'qty' => $quantity ) );
			}
		}

		if ( ! $adjusted ) {
			return $can_restock;
		}

		if ( ! empty( $lines ) ) {
			self::$restocking = true;
			wc_restock_refunded_items( $order, $lines );
			self::$restocking = false;
		}

		return false;
	}

	/**
	 * Statuses of incoming shipments which are expected (not yet arrived).
	 *
	 * @return string[]
	 */
	public static function get_expected_statuses() {
		return apply_filters( 'woocommerce_shiptastic_receiving_expected_statuses', array( 'requested', 'processing', 'ready-for-shipping', 'shipped' ) );
	}

	/**
	 * Statuses of incoming shipments which may be checked.
	 *
	 * @return string[]
	 */
	public static function get_checkable_statuses() {
		return array_merge( self::get_expected_statuses(), array( 'draft', 'delivered', 'on-hold' ) );
	}

	/**
	 * Reasons for putting a shipment on hold.
	 *
	 * @return array
	 */
	public static function get_hold_reasons() {
		return apply_filters(
			'woocommerce_shiptastic_receiving_hold_reasons',
			array(
				'damaged'    => _x( 'Damaged items', 'shipments', 'shiptastic-for-woocommerce' ),
				'missing'    => _x( 'Missing items', 'shipments', 'shiptastic-for-woocommerce' ),
				'unexpected' => _x( 'Unexpected items', 'shipments', 'shiptastic-for-woocommerce' ),
				'other'      => _x( 'Other', 'shipments', 'shiptastic-for-woocommerce' ),
			)
		);
	}

	public static function get_hold_reason_title( $reason ) {
		$reasons = self::get_hold_reasons();

		return isset( $reasons[ $reason ] ) ? $reasons[ $reason ] : $reasons['other'];
	}

	/**
	 * Whether OK units of returns are restocked when checking (setting).
	 *
	 * @return bool
	 */
	public static function restock_by_default() {
		return 'yes' === get_option( 'woocommerce_shiptastic_receiving_restock', 'yes' );
	}

	/**
	 * Whether the current user may refund via the payment gateway within the fulfillment app.
	 *
	 * @return bool
	 */
	public static function current_user_can_refund() {
		return (bool) apply_filters( 'woocommerce_shiptastic_receiving_user_can_refund', current_user_can( 'manage_woocommerce' ) );
	}

	/**
	 * Incoming shipments by receiving state: expected, arrived (delivered, needs check), on hold.
	 *
	 * @param string $list_type expected|arrived|on_hold
	 * @param array  $args
	 *
	 * @return Shipment[]
	 */
	public static function get_shipments( $list_type = 'expected', $args = array() ) {
		$statuses = array(
			'expected' => self::get_expected_statuses(),
			'arrived'  => array( 'delivered' ),
			'on_hold'  => array( 'on-hold' ),
		);

		$args = wp_parse_args(
			$args,
			array(
				'limit'   => 50,
				'orderby' => 'date_created',
				// Arrived/on hold: oldest first (first in, first out), expected: newest first.
				'order'   => 'expected' === $list_type ? 'DESC' : 'ASC',
			)
		);

		/*
		 * Delivered shipments from before receiving was available were processed already (delivered meant received):
		 * the arrived list starts 30 days before the first use.
		 */
		if ( 'arrived' === $list_type && ! isset( $args['date_query'] ) ) {
			$args['date_query'] = array(
				array(
					'after'     => gmdate( 'Y-m-d H:i:s', self::get_start_timestamp() - 30 * DAY_IN_SECONDS ),
					'inclusive' => true,
				),
			);
		}

		return wc_stc_get_shipments(
			array_merge(
				$args,
				array(
					'type'   => self::get_incoming_types(),
					'status' => isset( $statuses[ $list_type ] ) ? $statuses[ $list_type ] : $statuses['expected'],
				)
			)
		);
	}

	/**
	 * When receiving was used first (set on first use).
	 *
	 * @return int
	 */
	public static function get_start_timestamp() {
		$since = absint( get_option( 'woocommerce_shiptastic_receiving_since', 0 ) );

		if ( ! $since ) {
			$since = time();
			update_option( 'woocommerce_shiptastic_receiving_since', $since, false );
		}

		return $since;
	}

	/**
	 * @return string[]
	 */
	public static function get_incoming_types() {
		return array_values( array_filter( wc_stc_get_shipment_types(), 'wc_stc_shipment_is_incoming' ) );
	}

	/**
	 * Finds incoming shipments by a scanned or typed code: tracking number, shipment number, order number or name.
	 * Open parts split from a shipment (missing units) are found by the tracking number of their parent as well.
	 *
	 * @param string $code
	 *
	 * @return array shipments (Shipment[]), order (\WC_Order|null, order matched by its number)
	 */
	public static function find( $code ) {
		$code      = trim( wc_clean( $code ) );
		$shipments = array();
		$order     = null;
		$types     = self::get_incoming_types();

		if ( '' === $code ) {
			return array(
				'shipments' => array(),
				'order'     => null,
			);
		}

		$add = function ( $found ) use ( &$shipments, $types ) {
			foreach ( (array) $found as $shipment ) {
				if ( $shipment && in_array( $shipment->get_type(), $types, true ) && ! $shipment->has_status( array( 'deleted' ) ) ) {
					$shipments[ $shipment->get_id() ] = $shipment;
				}
			}
		};

		// Tracking number (label barcode), case-insensitive.
		$add(
			wc_stc_get_shipments(
				array(
					'tracking_id' => $code,
					'type'        => $types,
					'limit'       => 10,
				)
			)
		);

		// Shipment number.
		$number = preg_replace( '/[^0-9]/', '', $code );

		if ( '' !== $number && ( $shipment = wc_stc_get_shipment( absint( $number ) ) ) ) {
			$add( array( $shipment ) );
		}

		// Order number.
		$order_id = absint( apply_filters( 'woocommerce_shiptastic_receiving_order_id_by_number', '' !== $number ? absint( $number ) : 0, $code ) );

		if ( $order_id && ( $the_order = wc_get_order( $order_id ) ) && is_a( $the_order, 'WC_Order' ) ) {
			$order = $the_order;

			if ( $order_shipment = wc_stc_get_shipment_order( $order ) ) {
				$add( $order_shipment->get_shipments( array( 'type' => $types ) ) );
			}
		}

		// Name, address etc.
		if ( empty( $shipments ) && ! $order ) {
			$add(
				wc_stc_get_shipments(
					array(
						'search' => $code,
						'type'   => $types,
						'status' => self::get_checkable_statuses(),
						'limit'  => 20,
					)
				)
			);
		}

		// Open parts split from the shipments found (e.g. the customer reused the label of the first parcel).
		foreach ( $shipments as $shipment ) {
			$add(
				wc_stc_get_shipments(
					array(
						'type'       => $types,
						'order_id'   => $shipment->get_order_id(),
						'status'     => self::get_expected_statuses(),
						'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
							array(
								'key'   => '_split_from',
								'value' => $shipment->get_id(),
							),
						),
					)
				)
			);
		}

		return array(
			'shipments' => array_values( $shipments ),
			'order'     => $order,
		);
	}

	/**
	 * Whether the current user may decide on shipments on hold (accept, reject, refund anyway).
	 *
	 * @return bool
	 */
	public static function current_user_can_decide() {
		return (bool) apply_filters( 'woocommerce_shiptastic_receiving_user_can_decide', current_user_can( 'manage_woocommerce' ) );
	}

	/**
	 * Decisions available per issue type.
	 *
	 * @param string $type damaged|missing|unexpected
	 *
	 * @return array decision => title
	 */
	public static function get_decision_options( $type ) {
		$options = array(
			'damaged'    => array(
				'accept'         => _x( 'Accept, do not restock', 'shipments-receiving-decision', 'shiptastic-for-woocommerce' ),
				'accept_restock' => _x( 'Accept and restock', 'shipments-receiving-decision', 'shiptastic-for-woocommerce' ),
				'reject'         => _x( 'Reject (no refund)', 'shipments-receiving-decision', 'shiptastic-for-woocommerce' ),
			),
			'missing'    => array(
				'expected'     => _x( 'Still expected', 'shipments-receiving-decision', 'shiptastic-for-woocommerce' ),
				'not_returned' => _x( 'Not returned (no refund)', 'shipments-receiving-decision', 'shiptastic-for-woocommerce' ),
			),
			'unexpected' => array(
				'keep'        => _x( 'Keep or dispose', 'shipments-receiving-decision', 'shiptastic-for-woocommerce' ),
				'send_back'   => _x( 'Send back to the customer', 'shipments-receiving-decision', 'shiptastic-for-woocommerce' ),
				'other_order' => _x( 'Belongs to another order', 'shipments-receiving-decision', 'shiptastic-for-woocommerce' ),
			),
		);

		return isset( $options[ $type ] ) ? $options[ $type ] : array();
	}

	/**
	 * Default decision ("Accept all", lifting the hold): damaged units are accepted (refunded, not restocked), missing
	 * units stay expected.
	 *
	 * @param string $type
	 *
	 * @return string
	 */
	public static function get_default_decision( $type ) {
		$defaults = array(
			'damaged'    => 'accept',
			'missing'    => 'expected',
			'unexpected' => 'keep',
		);

		return isset( $defaults[ $type ] ) ? $defaults[ $type ] : '';
	}

	public static function get_issue_type_title( $type ) {
		$titles = array(
			'damaged'    => _x( 'Damaged', 'shipments-receiving-issue', 'shiptastic-for-woocommerce' ),
			'missing'    => _x( 'Missing', 'shipments-receiving-issue', 'shiptastic-for-woocommerce' ),
			'unexpected' => _x( 'Unexpected', 'shipments-receiving-issue', 'shiptastic-for-woocommerce' ),
		);

		return isset( $titles[ $type ] ) ? $titles[ $type ] : $type;
	}

	/**
	 * Issues of a check, one per unit (damaged, missing in case put on hold) and per unexpected item line, each with its
	 * own details (note, photos) and decision.
	 *
	 * @param Shipment $shipment
	 * @param array    $results shipment item id => ok, damaged, missing
	 * @param array    $unexpected name, quantity
	 * @param array    $details key, item_id, note (damaged units)
	 * @param bool     $missing_on_hold
	 *
	 * @return array
	 */
	protected static function build_issues( $shipment, $results, $unexpected, $details, $missing_on_hold ) {
		$issues = array();

		foreach ( $shipment->get_items() as $item ) {
			if ( ! isset( $results[ $item->get_id() ] ) ) {
				continue;
			}

			$provided = array_values(
				array_filter(
					$details,
					function ( $detail ) use ( $item ) {
						return isset( $detail['item_id'] ) && absint( $detail['item_id'] ) === $item->get_id();
					}
				)
			);

			$types = array( 'damaged' => $results[ $item->get_id() ]['damaged'] );

			if ( $missing_on_hold ) {
				$types['missing'] = $results[ $item->get_id() ]['missing'];
			}

			foreach ( $types as $type => $count ) {
				for ( $i = 0; $i < $count; $i++ ) {
					$detail   = 'damaged' === $type && isset( $provided[ $i ] ) ? (array) $provided[ $i ] : array();
					$key      = ! empty( $detail['key'] ) ? sanitize_key( $detail['key'] ) : '';
					$issues[] = array(
						'key'      => '' !== $key ? $key : strtolower( wp_generate_password( 10, false ) ),
						'type'     => $type,
						'item_id'  => $item->get_id(),
						'name'     => wp_strip_all_tags( $item->get_name() ),
						'quantity' => 1,
						'note'     => isset( $detail['note'] ) ? wp_strip_all_tags( $detail['note'] ) : '',
						'decision' => '',
					);
				}
			}
		}

		foreach ( $unexpected as $line ) {
			$issues[] = array(
				'key'      => ! empty( $line['key'] ) ? sanitize_key( $line['key'] ) : strtolower( wp_generate_password( 10, false ) ),
				'type'     => 'unexpected',
				'item_id'  => 0,
				'name'     => $line['name'],
				'quantity' => $line['quantity'],
				'note'     => '',
				'decision' => '',
			);
		}

		return $issues;
	}

	/**
	 * Issues of a shipment (see build_issues()) incl. their photos and decision options. Shipments checked before issues
	 * were stored are derived from the check results.
	 *
	 * @param Shipment $shipment
	 *
	 * @return array
	 */
	public static function get_issues( $shipment ) {
		$issues = $shipment->get_meta( '_check_issues', true );

		if ( ! is_array( $issues ) || empty( $issues ) ) {
			$results = array();

			foreach ( $shipment->get_items() as $item ) {
				$check = $item->get_meta( '_check', true );

				if ( is_array( $check ) ) {
					$results[ $item->get_id() ] = wp_parse_args(
						$check,
						array(
							'ok'      => 0,
							'damaged' => 0,
							'missing' => 0,
						)
					);
				}
			}

			$issues = self::build_issues( $shipment, $results, array_filter( (array) $shipment->get_meta( '_unexpected_items', true ), 'is_array' ), array(), 'missing' === $shipment->get_meta( '_hold_reason', true ) );
		}

		$photos = self::get_photos( $shipment );

		foreach ( $issues as $index => $issue ) {
			// Unexpected items decided as "noted" before the decisions keep, send back and other order existed.
			if ( 'unexpected' === $issue['type'] && isset( $issue['decision'] ) && 'noted' === $issue['decision'] ) {
				$issue['decision'] = 'keep';
			}

			$unit_total = ! empty( $issue['item_id'] ) && 'return' === $shipment->get_type() ? self::get_unit_total( $shipment, $issue['item_id'] ) : 0.0;

			$issues[ $index ] = array_merge(
				array(
					'deduction'   => 0,
					'other_order' => 0,
				),
				$issue,
				array(
					// The refundable amount of the unit (gross), shown next to the deduction.
					'unit_total'           => $unit_total,
					'unit_total_formatted' => $unit_total > 0 ? self::format_price( $shipment, $unit_total ) : '',
					'type_title'           => self::get_issue_type_title( $issue['type'] ),
					'options'              => self::get_decision_options( $issue['type'] ),
					'photos'               => array_values(
						array_filter(
							$photos,
							function ( $photo ) use ( $issue ) {
								return $photo['issue'] === $issue['key'];
							}
						)
					),
				)
			);
		}

		return array_values( $issues );
	}

	/**
	 * The refundable amount of one unit of a shipment item (gross, incl. taxes), e.g. to show it next to the deduction.
	 *
	 * @param Shipment $shipment
	 * @param int      $item_id
	 *
	 * @return float
	 */
	public static function get_unit_total( $shipment, $item_id ) {
		$item  = $shipment->get_item( $item_id );
		$order = $shipment->get_order();

		if ( ! $item || ! $order || ! ( $order_item = $order->get_item( $item->get_order_item_id() ) ) || $order_item->get_quantity() <= 0 ) {
			return 0.0;
		}

		return (float) wc_format_decimal( ( (float) $order_item->get_total() + (float) $order_item->get_total_tax() ) / $order_item->get_quantity(), wc_get_price_decimals() );
	}

	/**
	 * @param Shipment $shipment
	 * @param float    $amount
	 *
	 * @return string Plain text price in the order's currency (e.g. 20,00 €).
	 */
	public static function format_price( $shipment, $amount ) {
		$order = $shipment->get_order();

		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order ? $order->get_currency() : get_woocommerce_currency() ) ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}

	/**
	 * The shop's price format for amounts calculated in the browser (e.g. the refund of a unit after a deduction).
	 *
	 * @param Shipment|null $shipment
	 *
	 * @return array decimals, decimal (separator), thousand (separator), format (%1$s amount, %2$s symbol), symbol
	 */
	public static function get_price_format( $shipment = null ) {
		return array(
			'decimals' => wc_get_price_decimals(),
			'decimal'  => wc_get_price_decimal_separator(),
			'thousand' => wc_get_price_thousand_separator(),
			'format'   => html_entity_decode( get_woocommerce_price_format(), ENT_QUOTES, get_bloginfo( 'charset' ) ),
			'symbol'   => $shipment ? self::get_currency_symbol( $shipment ) : html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, get_bloginfo( 'charset' ) ),
		);
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return string The currency symbol of the order (amount fields).
	 */
	public static function get_currency_symbol( $shipment ) {
		$order = $shipment->get_order();

		return html_entity_decode( get_woocommerce_currency_symbol( $order ? $order->get_currency() : '' ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}

	/**
	 * Parts split from a shipment while checking/deciding: rejected or still expected units.
	 *
	 * @param Shipment $shipment
	 * @param string   $status rejected|expected
	 *
	 * @return string[] lines (quantity × name)
	 */
	public static function get_split_lines( $shipment, $status ) {
		$lines = array();

		if ( ! $shipment || ! $shipment->get_id() ) {
			return $lines;
		}

		$shipments = wc_stc_get_shipments(
			array(
				'type'       => $shipment->get_type(),
				'order_id'   => $shipment->get_order_id(),
				'status'     => 'rejected' === $status ? array( 'rejected' ) : self::get_expected_statuses(),
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => '_split_from',
						'value' => $shipment->get_id(),
					),
				),
			)
		);

		foreach ( $shipments as $split ) {
			foreach ( $split->get_items() as $item ) {
				$lines[] = sprintf( '%1$d × %2$s', $item->get_quantity(), wp_strip_all_tags( $item->get_name() ) );
			}
		}

		return $lines;
	}

	/**
	 * The decisions of a check the customer is informed about (emails): lists of lines with their introduction, e.g.
	 * deductions, rejected, not returned, still expected units and unexpected items sent back, kept or assigned to
	 * another order.
	 *
	 * @param Shipment $shipment
	 *
	 * @return array[] array( 'key' => string, 'title' => string, 'lines' => string[] ), non-empty lists only.
	 */
	public static function get_customer_decision_lists( $shipment ) {
		if ( ! $shipment ) {
			return array();
		}

		$is_return = 'return' === $shipment->get_type();
		// Email preview (WooCommerce): sample decisions instead of the ones of a stored shipment.
		$preview = 0 === strpos( get_class( $shipment ), 'Vendidero\\Shiptastic\\Admin\\Preview\\' );
		$lists   = array(
			'deduction'    => array(
				'title' => _x( 'We accepted the following items despite damages and deducted an amount from the refund:', 'shipments', 'shiptastic-for-woocommerce' ),
				'lines' => $is_return && $shipment->get_id() ? self::get_deduction_lines( $shipment ) : array(),
			),
			'rejected'     => array(
				'title' => _x( 'We could not accept the following items. We will contact you about them:', 'shipments', 'shiptastic-for-woocommerce' ),
				'lines' => self::get_split_lines( $shipment, 'rejected' ),
			),
			'not_returned' => array(
				'title' => $is_return ? _x( 'The following items were not part of your parcel and are not refunded:', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'The following items were not part of your parcel:', 'shipments', 'shiptastic-for-woocommerce' ),
				'lines' => array_values( array_filter( (array) $shipment->get_meta( '_not_returned_items', true ) ) ),
			),
			'expected'     => array(
				'title' => _x( 'The following items were not part of your parcel. In case you still send them, we will check them as soon as they arrive:', 'shipments', 'shiptastic-for-woocommerce' ),
				'lines' => self::get_split_lines( $shipment, 'expected' ),
			),
			'send_back'    => array(
				'title' => _x( 'Your parcel contained the following items which we did not expect. We will send them back to you:', 'shipments', 'shiptastic-for-woocommerce' ),
				'lines' => self::get_unexpected_lines( $shipment, 'send_back' ),
			),
			'other_order'  => array(
				'title' => _x( 'Your parcel contained the following items which belong to another order. We handle them together with that order:', 'shipments', 'shiptastic-for-woocommerce' ),
				'lines' => self::get_unexpected_lines( $shipment, 'other_order' ),
			),
			'keep'         => array(
				'title' => _x( 'Your parcel contained the following items which we did not expect. Please contact us in case you would like to get them back:', 'shipments', 'shiptastic-for-woocommerce' ),
				'lines' => self::get_unexpected_lines( $shipment, 'keep' ),
			),
		);

		if ( $preview ) {
			$samples = array(
				/* translators: %s amount */
				'deduction' => $is_return ? array( sprintf( _x( '%s for 1 × Sample product: sole detached', 'shipments-email-preview', 'shiptastic-for-woocommerce' ), self::format_price( $shipment, 10 ) ) ) : array(),
				'rejected'  => array( _x( '1 × Sample product (heavily damaged)', 'shipments-email-preview', 'shiptastic-for-woocommerce' ) ),
				'expected'  => array( _x( '1 × Another sample product', 'shipments-email-preview', 'shiptastic-for-woocommerce' ) ),
				'send_back' => array( _x( '1 × Item not part of the order', 'shipments-email-preview', 'shiptastic-for-woocommerce' ) ),
			);

			foreach ( $samples as $key => $lines ) {
				$lists[ $key ]['lines'] = $lines;
			}
		}

		$result = array();

		foreach ( $lists as $key => $list ) {
			if ( ! empty( $list['lines'] ) ) {
				$result[] = array_merge( array( 'key' => $key ), $list );
			}
		}

		/**
		 * Filter the decisions of a check the customer is informed about (emails).
		 *
		 * @param array[]  $result
		 * @param Shipment $shipment
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_receiving_customer_decision_lists', $result, $shipment );
	}

	/**
	 * Deductions of accepted damaged units with their reason (the unit's note), e.g. for the refund reason and the email.
	 *
	 * @param Shipment $shipment
	 *
	 * @return string[] e.g. "20,00 € for Running Shoe: sole detached"
	 */
	public static function get_deduction_lines( $shipment ) {
		$lines = array();

		foreach ( array_filter( (array) $shipment->get_meta( '_check_issues', true ), 'is_array' ) as $issue ) {
			if ( empty( $issue['deduction'] ) || ! in_array( isset( $issue['decision'] ) ? $issue['decision'] : '', array( 'accept', 'accept_restock' ), true ) ) {
				continue;
			}

			/* translators: 1: amount 2: item name */
			$line = sprintf( _x( '%1$s for %2$s', 'shipments-deduction', 'shiptastic-for-woocommerce' ), self::format_price( $shipment, (float) $issue['deduction'] ), $issue['name'] );

			if ( ! empty( $issue['note'] ) ) {
				$line .= ': ' . $issue['note'];
			}

			$lines[] = $line;
		}

		return $lines;
	}

	/**
	 * Deductions of accepted damaged units per shipment item (refund).
	 *
	 * @param Shipment $shipment
	 *
	 * @return array shipment item id => deduction (gross)
	 */
	public static function get_item_deductions( $shipment ) {
		$deductions = array();

		foreach ( array_filter( (array) $shipment->get_meta( '_check_issues', true ), 'is_array' ) as $issue ) {
			if ( ! empty( $issue['item_id'] ) && in_array( isset( $issue['decision'] ) ? $issue['decision'] : '', array( 'accept', 'accept_restock' ), true ) && ! empty( $issue['deduction'] ) ) {
				$deductions[ $issue['item_id'] ] = ( isset( $deductions[ $issue['item_id'] ] ) ? $deductions[ $issue['item_id'] ] : 0 ) + (float) $issue['deduction'];
			}
		}

		return $deductions;
	}

	/**
	 * Notes about unexpected items decided on: within the order (send back, other order) and within the other order the
	 * item belongs to.
	 *
	 * @param Shipment $shipment
	 * @param array    $issues
	 */
	protected static function note_unexpected_items( $shipment, $issues ) {
		$order = $shipment->get_order();

		foreach ( $issues as $issue ) {
			if ( 'unexpected' !== $issue['type'] || ! $order ) {
				continue;
			}

			$name = sprintf( '%1$dx %2$s', $issue['quantity'], $issue['name'] );

			if ( 'send_back' === $issue['decision'] ) {
				/* translators: 1: item 2: return number */
				$order->add_order_note( sprintf( _x( '%1$s arrived unexpectedly within return #%2$s: to be sent back to the customer.', 'shipments', 'shiptastic-for-woocommerce' ), $name, $shipment->get_shipment_number() ) );
			} elseif ( 'other_order' === $issue['decision'] && ( $other = wc_get_order( $issue['other_order'] ) ) ) {
				/* translators: 1: item 2: return number 3: other order number */
				$order->add_order_note( sprintf( _x( '%1$s arrived unexpectedly within return #%2$s: belongs to order #%3$s.', 'shipments', 'shiptastic-for-woocommerce' ), $name, $shipment->get_shipment_number(), $other->get_order_number() ) );
				/* translators: 1: item 2: return number 3: order number */
				$other->add_order_note( sprintf( _x( '%1$s of this order arrived within return #%2$s of order #%3$s.', 'shipments', 'shiptastic-for-woocommerce' ), $name, $shipment->get_shipment_number(), $order->get_order_number() ) );
			}
		}
	}

	/**
	 * Unexpected items decided on with a certain decision, e.g. to send back (email).
	 *
	 * @param Shipment $shipment
	 * @param string   $decision
	 *
	 * @return string[] quantity × name
	 */
	public static function get_unexpected_lines( $shipment, $decision ) {
		$lines = array();

		foreach ( self::get_issues( $shipment ) as $issue ) {
			if ( 'unexpected' === $issue['type'] && $decision === $issue['decision'] ) {
				$lines[] = sprintf( '%1$d × %2$s', $issue['quantity'], $issue['name'] );
			}
		}

		return $lines;
	}

	/**
	 * Decides on a shipment on hold per issue (unit): damaged units accepted (restocked or not, optionally with a
	 * deduction) or rejected, missing units still expected or not returned, unexpected items noted. Issues without a
	 * decision get the default one ("Accept all": the hold is lifted, the return is refunded as usual).
	 *
	 * @param Shipment $shipment
	 * @param array    $decisions issue key => array( decision, deduction, note )
	 * @param string   $note
	 *
	 * @return array|WP_Error see resolve()
	 */
	public static function resolve_issues( $shipment, $decisions = array(), $note = '' ) {
		if ( ! $shipment || ! $shipment->is_incoming() || ! $shipment->is_on_hold() ) {
			return new WP_Error( 'receiving_resolve', _x( 'This shipment is not on hold.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$prepared = self::prepare_decisions( $shipment, self::get_issues( $shipment ), $decisions, true );

		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		return self::apply_decisions( $shipment, $prepared, $note, true );
	}

	/**
	 * Validates decisions per issue (see resolve_issues()).
	 *
	 * @param Shipment $shipment
	 * @param array    $issues Issues (key, type, item_id, name, quantity, note).
	 * @param array    $decisions issue key => array( decision, deduction, other_order, note )
	 * @param bool     $use_defaults Issues without a decision get the default one ("Accept all").
	 *
	 * @return array|WP_Error issues (incl. decisions), quantities (shipment item id => reject, expected, not_returned),
	 *                        restock (shipment item id => units), complete (every issue decided)
	 */
	protected static function prepare_decisions( $shipment, $issues, $decisions, $use_defaults = true ) {
		$quantities = array();
		$restock    = array();
		$stored     = array();
		$complete   = true;

		foreach ( $issues as $issue ) {
			$options  = self::get_decision_options( $issue['type'] );
			$data     = isset( $decisions[ $issue['key'] ] ) ? (array) $decisions[ $issue['key'] ] : array();
			$decision = isset( $data['decision'] ) ? sanitize_key( $data['decision'] ) : '';

			if ( ! array_key_exists( $decision, $options ) ) {
				$decision = $use_defaults ? self::get_default_decision( $issue['type'] ) : '';
			}

			if ( '' === $decision ) {
				$complete = false;
			}

			$deduction   = in_array( $decision, array( 'accept', 'accept_restock' ), true ) ? max( 0.0, (float) wc_format_decimal( isset( $data['deduction'] ) ? $data['deduction'] : 0 ) ) : 0.0;
			$item_id     = absint( $issue['item_id'] );
			$other_order = 0;

			// Unexpected item belonging to another order (e.g. the customer mixed up two returns): the order must exist.
			if ( 'other_order' === $decision ) {
				$number    = isset( $data['other_order'] ) ? wc_clean( $data['other_order'] ) : '';
				$order_id  = absint( apply_filters( 'woocommerce_shiptastic_receiving_order_id_by_number', absint( $number ), $number ) );
				$the_order = $order_id ? wc_get_order( $order_id ) : false;

				if ( ! $the_order || ! is_a( $the_order, 'WC_Order' ) || $the_order->get_id() === $shipment->get_order_id() ) {
					/* translators: %s item name */
					return new WP_Error( 'receiving_other_order', sprintf( _x( 'Please enter the number of the other order %s belongs to.', 'shipments', 'shiptastic-for-woocommerce' ), $issue['name'] ) );
				}

				$other_order = $the_order->get_id();
			}

			if ( $item_id ) {
				if ( in_array( $decision, array( 'reject', 'expected', 'not_returned' ), true ) ) {
					$quantities[ $item_id ][ $decision ] = ( isset( $quantities[ $item_id ][ $decision ] ) ? $quantities[ $item_id ][ $decision ] : 0 ) + $issue['quantity'];
				} elseif ( 'accept_restock' === $decision ) {
					$restock[ $item_id ] = ( isset( $restock[ $item_id ] ) ? $restock[ $item_id ] : 0 ) + $issue['quantity'];
				}
			}

			$stored[] = array(
				'key'         => $issue['key'],
				'type'        => $issue['type'],
				'item_id'     => $item_id,
				'name'        => $issue['name'],
				'quantity'    => $issue['quantity'],
				'note'        => isset( $data['note'] ) && '' !== $data['note'] ? wp_strip_all_tags( $data['note'] ) : $issue['note'],
				'decision'    => $decision,
				'deduction'   => $deduction,
				'other_order' => $other_order,
				'decided_by'  => '' !== $decision ? get_current_user_id() : 0,
			);
		}

		return array(
			'issues'     => $stored,
			'quantities' => $quantities,
			'restock'    => $restock,
			'complete'   => $complete,
		);
	}

	/**
	 * Applies validated decisions (see prepare_decisions()): stores them, moves rejected/still expected units, removes
	 * units not returned, restocks units accepted and restocked and sets the final status.
	 *
	 * @param Shipment $shipment
	 * @param array    $prepared
	 * @param string   $note
	 * @param bool     $require_hold Decided on hold (true) or right while checking (false).
	 *
	 * @return array|WP_Error see resolve()
	 */
	protected static function apply_decisions( $shipment, $prepared, $note = '', $require_hold = true ) {
		self::note_unexpected_items( $shipment, $prepared['issues'] );

		$shipment->update_meta_data( '_check_issues', $prepared['issues'] );
		$shipment->save_meta_data();

		$result = self::resolve( $shipment, $prepared['quantities'], $note, $require_hold );

		if ( ! is_wp_error( $result ) && ! empty( $prepared['restock'] ) && 'return' === $shipment->get_type() ) {
			$fresh = wc_stc_get_shipment( $shipment->get_id() );

			if ( $fresh && is_callable( array( $fresh, 'restock_items' ) ) ) {
				// Units still part of the shipment only (rejected units were moved).
				$result['restock'] = $fresh->restock_items( $prepared['restock'] );
			}
		}

		return $result;
	}

	/**
	 * Checks an incoming shipment: records the units per item (OK, damaged, missing), splits missing units into a still
	 * expected shipment, restocks OK units (returns) and sets the status: checked (all OK) or on hold (damaged, unexpected
	 * items or a reason given).
	 *
	 * @param Shipment $shipment
	 * @param array    $args items (shipment item id => array( ok, damaged )), unexpected (array( name, quantity )), note,
	 *                       hold_reason, missing (expected|hold), restock (bool), received_with (note, inbound)
	 *
	 * @return array|WP_Error status, split (shipment id), restocked, skipped
	 */
	public static function check( $shipment, $args = array() ) {
		if ( ! $shipment || ! $shipment->is_incoming() ) {
			return new WP_Error( 'receiving_invalid', _x( 'This shipment cannot be checked.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		// The actual status: checked shipments count as delivered (has_status()).
		if ( ! in_array( $shipment->get_status(), self::get_checkable_statuses(), true ) ) {
			return new WP_Error(
				'receiving_checked',
				$shipment->is_checked() ? self::get_checked_text( $shipment ) : _x( 'This shipment cannot be checked.', 'shipments', 'shiptastic-for-woocommerce' ),
				// E.g. checked on another device meanwhile (checks made offline): a conflict.
				array( 'status' => 409 )
			);
		}

		$args = wp_parse_args(
			$args,
			array(
				'items'         => array(),
				'unexpected'    => array(),
				'note'          => '',
				'hold_reason'   => '',
				'missing'       => 'expected',
				'restock'       => self::restock_by_default(),
				'received_with' => '',
				// Details of damaged units (key, item_id, note), e.g. entered per unit within the app.
				'issues'        => array(),
				// Decisions made right while checking (issue key => decision, deduction, other_order), see prepare_decisions().
				'decisions'     => array(),
			)
		);

		$results      = array();
		$missing      = array();
		$not_returned = array();
		$ok           = array();
		$has_damage   = false;
		$can_decide   = self::current_user_can_decide();

		foreach ( $shipment->get_items() as $item ) {
			$data = isset( $args['items'][ $item->get_id() ] ) ? (array) $args['items'][ $item->get_id() ] : array();

			if ( empty( $args['items'] ) ) {
				$data = array( 'ok' => $item->get_quantity() );
			}

			$item_ok      = min( absint( isset( $data['ok'] ) ? $data['ok'] : 0 ), $item->get_quantity() );
			$item_damaged = min( absint( isset( $data['damaged'] ) ? $data['damaged'] : 0 ), $item->get_quantity() - $item_ok );
			$item_missing = $item->get_quantity() - $item_ok - $item_damaged;

			$results[ $item->get_id() ] = array(
				'ok'      => $item_ok,
				'damaged' => $item_damaged,
				'missing' => $item_missing,
			);

			if ( $item_ok > 0 ) {
				$ok[ $item->get_id() ] = $item_ok;
			}

			// Missing units: still expected (split) by default, not returned (the customer keeps them) as decided right away.
			if ( $item_missing > 0 ) {
				if ( $can_decide && isset( $data['missing_decision'] ) && 'not_returned' === $data['missing_decision'] ) {
					$not_returned[ $item->get_id() ] = $item_missing;
				} else {
					$missing[ $item->get_id() ] = $item_missing;
				}
			}

			if ( $item_damaged > 0 ) {
				$has_damage = true;
			}
		}

		$unexpected = array();

		foreach ( (array) $args['unexpected'] as $line ) {
			$name = isset( $line['name'] ) ? wc_clean( $line['name'] ) : '';

			if ( '' !== $name ) {
				$unexpected[] = array(
					'name'     => $name,
					'quantity' => max( 1, absint( isset( $line['quantity'] ) ? $line['quantity'] : 1 ) ),
					// Key of the issue (decided on right while checking).
					'key'      => isset( $line['key'] ) ? sanitize_key( $line['key'] ) : '',
				);
			}
		}

		$hold_reason   = sanitize_key( $args['hold_reason'] );
		$explicit_hold = '' !== $hold_reason;

		// None of the shipment's items arrived (all units missing).
		if ( empty( $ok ) && ! $has_damage ) {
			if ( empty( $unexpected ) ) {
				if ( empty( $not_returned ) ) {
					return new WP_Error( 'receiving_empty', _x( 'All items are missing: the shipment stays expected. Mark the missing items as not returned in case the customer keeps them.', 'shipments', 'shiptastic-for-woocommerce' ) );
				}

				// Not returned as a whole.
				if ( empty( $missing ) ) {
					$closed = self::mark_not_returned( $shipment, wp_strip_all_tags( $args['note'] ) );

					if ( is_wp_error( $closed ) ) {
						return $closed;
					}

					return array(
						'status'    => 'rejected',
						'split'     => 0,
						'restocked' => array(),
						'skipped'   => array(),
					);
				}

				// Partly not returned, the rest stays expected.
				self::remove_units( $shipment, $not_returned );

				return array(
					'status'    => wc_stc_get_shipment( $shipment->get_id() )->get_status(),
					'split'     => 0,
					'restocked' => array(),
					'skipped'   => array(),
				);
			}

			// Only items not part of the shipment arrived: on hold, the missing units stay part of the shipment.
			if ( ! $explicit_hold ) {
				$hold_reason = 'unexpected';
			}

			$args['missing'] = 'hold';
			$missing         = $missing + $not_returned;
			$not_returned    = array();
		}

		if ( '' === $hold_reason ) {
			if ( $has_damage ) {
				$hold_reason = 'damaged';
			} elseif ( ! empty( $unexpected ) ) {
				$hold_reason = 'unexpected';
			} elseif ( ! empty( $missing ) && 'hold' === $args['missing'] ) {
				$hold_reason = 'missing';
			}
		}

		$split = false;

		// Missing units stay expected: split into a shipment of their own.
		if ( ! empty( $missing ) && 'missing' !== $hold_reason && 'hold' !== $args['missing'] ) {
			$split = self::split( $shipment, $missing, 'shipped', 'expected' );

			if ( is_wp_error( $split ) ) {
				return $split;
			}
		}

		// Missing units the customer keeps: removed (returnable again, not refunded).
		if ( ! empty( $not_returned ) ) {
			self::remove_units( $shipment, $not_returned );
		}

		foreach ( $shipment->get_items() as $item ) {
			if ( isset( $results[ $item->get_id() ] ) ) {
				$item->update_meta_data( '_check', $results[ $item->get_id() ] );
				$item->save();
			}
		}

		$shipment->update_meta_data( '_checked_by', get_current_user_id() );
		$shipment->update_meta_data( '_date_checked', time() );
		$shipment->update_meta_data( '_check_note', wp_strip_all_tags( $args['note'] ) );
		$shipment->update_meta_data( '_unexpected_items', $unexpected );

		$issues  = self::build_issues( $shipment, $results, $unexpected, (array) $args['issues'], 'missing' === $hold_reason );
		$decided = false;

		/*
		 * Decisions made right while checking (admins/shop managers): in case every issue is decided on, the shipment is
		 * not put on hold.
		 */
		if ( ! $explicit_hold && ! empty( $issues ) && ! empty( $args['decisions'] ) && 'missing' !== $hold_reason && self::current_user_can_decide() ) {
			$prepared = self::prepare_decisions( $shipment, $issues, (array) $args['decisions'], false );

			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}

			if ( $prepared['complete'] ) {
				$decided     = $prepared;
				$issues      = $prepared['issues'];
				$hold_reason = '';
			}
		}

		$shipment->update_meta_data( '_check_issues', $issues );

		if ( '' !== $args['received_with'] ) {
			$shipment->update_meta_data( '_received_with', wp_strip_all_tags( $args['received_with'] ) );
		}

		// Requested returns are confirmed implicitly by checking them (requested to delivered to checked/on hold, no confirmation email).
		if ( $decided ) {
			// The decisions set the status (checked, rejected or still expected as a whole).
			$shipment->delete_meta_data( '_hold_reason' );
			$shipment->save();

			$applied = self::apply_decisions( $shipment, $decided, '', false );

			if ( is_wp_error( $applied ) ) {
				return $applied;
			}

			$shipment = wc_stc_get_shipment( $shipment->get_id() );
		} elseif ( '' !== $hold_reason ) {
			$shipment->update_meta_data( '_hold_reason', array_key_exists( $hold_reason, self::get_hold_reasons() ) ? $hold_reason : 'other' );
			$shipment->set_status( 'on-hold' );
			$shipment->save();
		} else {
			$shipment->delete_meta_data( '_hold_reason' );
			$shipment->set_status( 'checked' );
			$shipment->save();
		}

		$restock = array(
			'restocked' => array(),
			'skipped'   => array(),
		);

		if ( $args['restock'] && ! empty( $ok ) && is_callable( array( $shipment, 'restock_items' ) ) && 'return' === $shipment->get_type() ) {
			$restock = $shipment->restock_items( $ok );
		}

		/**
		 * Action that fires after an incoming shipment was checked (status checked or on hold).
		 *
		 * @param Shipment      $shipment The shipment.
		 * @param array         $results Units per item (ok, damaged, missing).
		 * @param Shipment|bool $split The still expected shipment containing missing units, if any.
		 *
		 * @package Vendidero/Shiptastic
		 */
		do_action( 'woocommerce_shiptastic_shipment_checked', $shipment, $results, $split );

		return array(
			'status'    => $shipment->get_status(),
			'split'     => $split ? $split->get_id() : 0,
			'restocked' => $restock['restocked'],
			'skipped'   => $restock['skipped'],
		);
	}

	/**
	 * Moves units of an incoming shipment into a new shipment of the same type (e.g. missing units still expected,
	 * rejected units). The new shipment references the original (`_split_from`), has no tracking/label and no return costs.
	 *
	 * @param Shipment $shipment
	 * @param array    $quantities shipment item id => quantity
	 * @param string   $status Status of the new shipment.
	 *
	 * @return Shipment|WP_Error
	 */
	public static function split( $shipment, $quantities, $status = 'shipped', $reason = '' ) {
		$order_shipment = $shipment->get_order_shipment();

		if ( ! $order_shipment ) {
			return new WP_Error( 'receiving_split', _x( 'Invalid order.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$order_items = array();

		foreach ( $quantities as $item_id => $quantity ) {
			$item     = $shipment->get_item( $item_id );
			$quantity = absint( $quantity );

			if ( ! $item || $quantity <= 0 ) {
				continue;
			}

			$quantity                                  = min( $quantity, $item->get_quantity() );
			$order_items[ $item->get_order_item_id() ] = ( isset( $order_items[ $item->get_order_item_id() ] ) ? $order_items[ $item->get_order_item_id() ] : 0 ) + $quantity;

			if ( $quantity >= $item->get_quantity() ) {
				$shipment->remove_item( $item->get_id() );
			} else {
				$item->sync( array( 'quantity' => $item->get_quantity() - $quantity ) );
				$item->save();
			}
		}

		if ( empty( $order_items ) ) {
			return new WP_Error( 'receiving_split', _x( 'There are no items to move.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$shipment->save();

		$props = array(
			'shipping_provider' => $shipment->get_shipping_provider(),
			'is_self_arranged'  => true,
		);

		if ( 'inbound' === $shipment->get_type() ) {
			$new = $order_shipment->create_inbound_shipment( $order_items, $props );
		} else {
			$new = wc_stc_create_return_shipment(
				$order_shipment,
				array(
					'items' => $order_items,
					'props' => $props,
				)
			);
		}

		if ( is_wp_error( $new ) ) {
			return $new;
		}

		// Created inbound shipments are part of the order already.
		if ( 'inbound' !== $shipment->get_type() ) {
			$order_shipment->add_shipment( $new );
		}

		if ( is_callable( array( $new, 'set_return_costs' ) ) ) {
			$new->set_return_costs( 0 );
		}

		$new->update_meta_data( '_split_from', $shipment->get_id() );

		// Why the part was split (e.g. rejected units, listed within the email of the original), known to the status hooks.
		if ( $reason ) {
			$new->update_meta_data( '_split_reason', sanitize_key( $reason ) );
		}

		if ( $reason = $shipment->get_meta( '_return_reason', true ) ) {
			$new->update_meta_data( '_return_reason', $reason );
		}

		$new->set_status( $status );
		$new->save();

		return $new;
	}

	/**
	 * Resolves a shipment on hold (wp-admin): per item units accepted, rejected (moved to a rejected shipment), still
	 * expected (moved to an expected shipment) or not returned (removed). The shipment is checked afterwards.
	 *
	 * @param Shipment $shipment
	 * @param array    $decisions shipment item id => array( reject, expected, not_returned ) (units, the rest is accepted)
	 * @param string   $note
	 *
	 * @return array|WP_Error status, rejected (shipment id), expected (shipment id)
	 */
	public static function resolve( $shipment, $decisions = array(), $note = '', $require_hold = true ) {
		if ( ! $shipment || ! $shipment->is_incoming() || ( $require_hold && ! $shipment->is_on_hold() ) ) {
			return new WP_Error( 'receiving_resolve', _x( 'This shipment is not on hold.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$moves     = array(
			'reject'   => array(),
			'expected' => array(),
		);
		$remove    = array();
		$remaining = 0;

		foreach ( $shipment->get_items() as $item ) {
			$data = isset( $decisions[ $item->get_id() ] ) ? (array) $decisions[ $item->get_id() ] : array();
			$left = $item->get_quantity();

			foreach ( array( 'reject', 'expected', 'not_returned' ) as $decision ) {
				$quantity = min( absint( isset( $data[ $decision ] ) ? $data[ $decision ] : 0 ), $left );

				if ( $quantity > 0 ) {
					if ( 'not_returned' === $decision ) {
						$remove[ $item->get_id() ] = $quantity;
					} else {
						$moves[ $decision ][ $item->get_id() ] = $quantity;
					}

					$left -= $quantity;
				}
			}

			$remaining += $left;
		}

		$result = array(
			'rejected' => 0,
			'expected' => 0,
		);

		/*
		 * Nothing accepted: the shipment itself keeps the units of one decision (rejected, still expected or not
		 * returned) instead of being emptied, the others are moved.
		 */
		$keep = '';

		if ( $remaining <= 0 ) {
			if ( ! empty( $moves['reject'] ) ) {
				$keep = 'reject';
			} elseif ( ! empty( $moves['expected'] ) ) {
				$keep = 'expected';
			} else {
				$keep = 'not_returned';
			}
		}

		foreach ( array(
			'expected' => 'shipped',
			'reject'   => 'rejected',
		) as $decision => $status ) {
			if ( ! empty( $moves[ $decision ] ) && $decision !== $keep ) {
				$new = self::split( $shipment, $moves[ $decision ], $status, 'reject' === $decision ? 'rejected' : 'expected' );

				if ( is_wp_error( $new ) ) {
					return $new;
				}

				if ( 'reject' === $decision ) {
					// Rejected after checking: the units are with the shop (finished, no refund).
					$new->update_meta_data( '_resolution', 'rejected' );

					if ( is_callable( array( $new, 'set_refund_waived' ) ) ) {
						$new->set_refund_waived( _x( 'Items rejected.', 'shipments', 'shiptastic-for-woocommerce' ) );
					}

					$new->save();
				}

				$result[ 'reject' === $decision ? 'rejected' : 'expected' ] = $new->get_id();
			}
		}

		if ( 'not_returned' !== $keep ) {
			foreach ( $remove as $item_id => $quantity ) {
				if ( $item = $shipment->get_item( $item_id ) ) {
					if ( $quantity >= $item->get_quantity() ) {
						$shipment->remove_item( $item_id );
					} else {
						$item->sync( array( 'quantity' => $item->get_quantity() - $quantity ) );
						$item->save();
					}
				}
			}
		}

		if ( '' !== $note ) {
			$shipment->update_meta_data( '_resolve_note', wp_strip_all_tags( $note ) );
		}

		$shipment->update_meta_data( '_resolved_by', get_current_user_id() );

		if ( 'expected' === $keep ) {
			// Still expected as a whole (e.g. the parcel contained something else).
			$shipment->set_status( 'shipped' );
		} elseif ( '' !== $keep ) {
			// Rejected or not returned as a whole: nothing to refund.
			if ( is_callable( array( $shipment, 'set_refund_waived' ) ) ) {
				$shipment->set_refund_waived( 'reject' === $keep ? _x( 'Items rejected.', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'Items not returned.', 'shipments', 'shiptastic-for-woocommerce' ) );
			}

			$shipment->update_meta_data( '_resolution', 'reject' === $keep ? 'rejected' : 'not_returned' );
			$shipment->set_status( 'rejected' );
		} else {
			$shipment->set_status( 'checked' );
		}

		$shipment->save();

		$result['status'] = $shipment->get_status();

		do_action( 'woocommerce_shiptastic_shipment_resolved', $shipment, $decisions, $result );

		return $result;
	}

	/**
	 * Creates a return for items of an order which arrived without a prepared return (e.g. the order number within the
	 * parcel). The return is created as delivered (arrived) and checked afterwards.
	 *
	 * @param \WC_Order $order
	 * @param array     $items order item id => quantity (default: all returnable items)
	 *
	 * @return ReturnShipment|WP_Error
	 */
	public static function create_return( $order, $items = array() ) {
		$order_shipment = wc_stc_get_shipment_order( $order );

		if ( ! $order_shipment ) {
			return new WP_Error( 'receiving_order', _x( 'Invalid order.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$return = wc_stc_create_return_shipment(
			$order_shipment,
			array(
				'items' => array_map( 'absint', (array) $items ),
				'props' => array(
					'is_self_arranged' => true,
				),
			)
		);

		if ( is_wp_error( $return ) ) {
			return $return;
		}

		$return->set_status( 'delivered' );
		$return->save();

		return $return;
	}

	/**
	 * Check results of a shipment, e.g. for the order shipments app.
	 *
	 * @param Shipment $shipment
	 *
	 * @return array
	 */
	public static function get_check_data( $shipment ) {
		$items = array();

		foreach ( $shipment->get_items() as $item ) {
			$check = $item->get_meta( '_check', true );

			if ( is_array( $check ) ) {
				$items[ $item->get_id() ] = array_merge(
					array(
						'ok'      => 0,
						'damaged' => 0,
						'missing' => 0,
					),
					$check,
					array( 'restocked' => absint( $item->get_meta( '_restocked_qty', true ) ) )
				);
			}
		}

		$date_checked = absint( $shipment->get_meta( '_date_checked', true ) );
		$user         = get_userdata( absint( $shipment->get_meta( '_checked_by', true ) ) );
		$hold_reason  = (string) $shipment->get_meta( '_hold_reason', true );

		return array(
			'items'         => $items,
			'note'          => (string) $shipment->get_meta( '_check_note', true ),
			'received_with' => (string) $shipment->get_meta( '_received_with', true ),
			'unexpected'    => array_values( array_filter( (array) $shipment->get_meta( '_unexpected_items', true ), 'is_array' ) ),
			'checked_by'    => $user ? $user->display_name : '',
			'date_checked'  => $date_checked ? wc_format_datetime( new \WC_DateTime( '@' . $date_checked ) ) . ' ' . wc_format_datetime( new \WC_DateTime( '@' . $date_checked ), wc_time_format() ) : '',
			'hold_reason'   => $hold_reason,
			'hold_title'    => $hold_reason ? self::get_hold_reason_title( $hold_reason ) : '',
			'split_from'    => absint( $shipment->get_meta( '_split_from', true ) ),
			'auto_refund'   => self::is_auto_refund_scheduled( $shipment ),
			'refund_error'  => (string) $shipment->get_meta( '_auto_refund_error', true ),
			'photos'        => self::get_photos( $shipment ),
			'issues'        => $shipment->is_incoming() ? self::get_issues( $shipment ) : array(),
		);
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return string
	 */
	public static function get_checked_text( $shipment ) {
		$data = self::get_check_data( $shipment );

		if ( $data['date_checked'] && $data['checked_by'] ) {
			/* translators: 1: date 2: user name */
			return sprintf( _x( 'Already checked on %1$s by %2$s.', 'shipments', 'shiptastic-for-woocommerce' ), $data['date_checked'], $data['checked_by'] );
		}

		return _x( 'This shipment was checked already.', 'shipments', 'shiptastic-for-woocommerce' );
	}
}
