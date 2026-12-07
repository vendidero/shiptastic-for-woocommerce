<?php

namespace Vendidero\Shiptastic\Admin;

use Vendidero\Shiptastic\Admin\OrderShipments\Editor;
use Vendidero\Shiptastic\Ajax;
use Vendidero\Shiptastic\Order;

defined( 'ABSPATH' ) || exit;

/**
 * WC_Meta_Box_Order_Items Class.
 */
class MetaBox {

	/**
	 * @param Order $order
	 */
	public static function refresh_shipments( &$order ) {
		foreach ( $order->get_shipments() as $shipment ) {
			$id    = $shipment->get_id();
			$props = array();

			/**
			 * Do not save/sync shipment in case form data is missing.
			 */
			if ( ! isset( $_POST['shipment_status'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}

			// Update items
			self::refresh_shipment_items( $order, $shipment );

			// Do only update props if they exist
			if ( isset( $_POST['shipment_weight'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$props['weight'] = wc_clean( wp_unslash( $_POST['shipment_weight'][ $id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}

			if ( isset( $_POST['shipment_length'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$props['length'] = wc_clean( wp_unslash( $_POST['shipment_length'][ $id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}

			if ( isset( $_POST['shipment_width'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$props['width'] = wc_clean( wp_unslash( $_POST['shipment_width'][ $id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}

			if ( isset( $_POST['shipment_height'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$props['height'] = wc_clean( wp_unslash( $_POST['shipment_height'][ $id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}

			if ( isset( $_POST['shipment_shipping_method'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$props['shipping_method'] = wc_clean( wp_unslash( $_POST['shipment_shipping_method'][ $id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}

			if ( isset( $_POST['shipment_tracking_id'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$props['tracking_id'] = wc_clean( wp_unslash( $_POST['shipment_tracking_id'][ $id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}

			if ( isset( $_POST['shipment_packaging_id'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$props['packaging_id'] = wc_clean( wp_unslash( $_POST['shipment_packaging_id'][ $id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}

			if ( isset( $_POST['shipment_return_costs'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$props['return_costs'] = wc_clean( wp_unslash( $_POST['shipment_return_costs'][ $id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}

			if ( isset( $_POST['shipment_shipping_provider'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$provider  = wc_clean( wp_unslash( $_POST['shipment_shipping_provider'][ $id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$providers = wc_stc_get_shipping_providers();

				if ( empty( $provider ) || array_key_exists( $provider, $providers ) ) {
					$props['shipping_provider'] = $provider;
				}
			}

			$new_status = isset( $_POST['shipment_status'][ $id ] ) ? wc_clean( wp_unslash( $_POST['shipment_status'][ $id ] ) ) : 'draft'; // phpcs:ignore WordPress.Security.NonceVerification.Missing

			// Sync the shipment - make sure gets refresh on status switch (e.g. from shipped to processing)
			if ( $shipment->is_editable() || in_array( $new_status, wc_stc_get_shipment_editable_statuses(), true ) ) {
				$shipment->sync( $props );
			}
		}
	}

	/**
	 * @param Order $order
	 * @param bool $shipment
	 */
	public static function refresh_shipment_items( &$order, &$shipment = false ) {
		$shipments = $shipment ? array( $shipment ) : $order->get_shipments();

		foreach ( $shipments as $shipment ) {
			$id = $shipment->get_id();

			if ( ! $shipment->is_editable() ) {
				continue;
			}

			// Update items
			foreach ( $shipment->get_items() as $item ) {
				$item_id = $item->get_id();
				$props   = array();

				/**
				 * Do not save/sync shipment item in case form data is missing.
				 */
				if ( ! isset( $_POST['shipment_item'][ $id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
					continue;
				}

				// Set quantity to 1 by default
				if ( $shipment->is_editable() ) {
					$props['quantity'] = 1;
				}

				if ( isset( $_POST['shipment_item'][ $id ]['quantity'][ $item_id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
					$props['quantity'] = absint( wp_unslash( $_POST['shipment_item'][ $id ]['quantity'][ $item_id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
				}

				if ( isset( $_POST['shipment_item'][ $id ]['return_reason_code'][ $item_id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
					$props['return_reason_code'] = wc_clean( wp_unslash( $_POST['shipment_item'][ $id ]['return_reason_code'][ $item_id ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
				}

				$item->sync( $props );
			}
		}
	}

	/**
	 * @param Order $order
	 */
	public static function refresh_status( &$order ) {
		foreach ( $order->get_shipments() as $shipment ) {
			$id     = $shipment->get_id();
			$status = isset( $_POST['shipment_status'][ $id ] ) ? wc_clean( wp_unslash( $_POST['shipment_status'][ $id ] ) ) : 'draft'; // phpcs:ignore WordPress.Security.NonceVerification.Missing

			if ( ! wc_stc_is_shipment_status( $status ) ) {
				$status = 'draft';
			}

			$shipment->set_status( $status );
		}
	}

	protected static function init_order_object( $post ) {
		if ( is_callable( array( '\Automattic\WooCommerce\Utilities\OrderUtil', 'init_theorder_object' ) ) ) {
			\Automattic\WooCommerce\Utilities\OrderUtil::init_theorder_object( $post );
		} else {
			global $post, $thepostid, $theorder;

			if ( ! is_int( $thepostid ) ) {
				$thepostid = $post->ID;
			}

			if ( ! is_object( $theorder ) ) {
				$theorder = wc_get_order( $thepostid );
			}
		}
	}

	/**
	 * Output the metabox.
	 *
	 * @param \WP_Post $post
	 */
	public static function output( $post ) {
		global $theorder;

		self::init_order_object( $post );

		\Vendidero\Shiptastic\Admin\OrderShipments\App::render( $theorder );
	}

	/**
	 * Saving the order: applies the unsaved changes of the order shipments app (hidden input stc_order_shipments:
	 * changes + version, moves of items not sent yet, e.g. a new shipment put together) and syncs the editable shipments
	 * with the (changed) order. Changes based on an outdated version (shipments changed meanwhile) are discarded, moves
	 * are validated on their own (available units).
	 *
	 * @param int $order_id
	 */
	/**
	 * Order ids => whether the changes posted are based on the current version of the shipments, checked before the
	 * order (and its items) is saved: saving the order syncs the shipments with it (e.g. removes empty shipments),
	 * which changes their version without conflicting with the changes made within the app.
	 *
	 * @var bool[]
	 */
	protected static $versions_checked = array();

	/**
	 * @param int $order_id
	 */
	public static function check_version( $order_id ) {
		$order_shipment = wc_stc_get_shipment_order( $order_id );
		$posted         = isset( $_POST['stc_order_shipments'] ) ? json_decode( wp_unslash( $_POST['stc_order_shipments'] ), true ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( $order_shipment && is_array( $posted ) && isset( $posted['version'] ) ) {
			self::$versions_checked[ $order_shipment->get_id() ] = Editor::get_version( $order_shipment ) === (string) $posted['version'];
		}
	}

	public static function save( $order_id ) {
		$order_shipment = wc_stc_get_shipment_order( $order_id );

		if ( ! $order_shipment ) {
			return;
		}

		$posted    = isset( $_POST['stc_order_shipments'] ) ? json_decode( wp_unslash( $_POST['stc_order_shipments'] ), true ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$changes   = is_array( $posted ) && isset( $posted['changes'] ) ? Editor::parse_changes( $posted['changes'] ) : array();
		$moves     = is_array( $posted ) && isset( $posted['moves'] ) ? Editor::parse_moves( $posted['moves'] ) : array();
		$validated = false;

		if ( ! empty( $changes ) ) {
			$version = isset( $posted['version'] ) ? (string) $posted['version'] : '';

			$is_current = isset( self::$versions_checked[ $order_shipment->get_id() ] ) ? self::$versions_checked[ $order_shipment->get_id() ] : Editor::get_version( $order_shipment ) === $version;

			if ( $is_current ) {
				$result = Editor::apply( $order_shipment, $changes, array( 'validate' => 'shipments' ) );

				if ( ! is_wp_error( $result ) ) {
					$validated = true;
				} else {
					self::add_error( $result->get_error_message() );
				}
			} else {
				self::add_error( _x( 'The shipments have been changed meanwhile, your changes to the shipments have not been saved.', 'shipments', 'shiptastic-for-woocommerce' ) );
			}
		}

		if ( ! $validated ) {
			$order_shipment->validate_shipments();
		}

		if ( ! empty( $moves ) ) {
			$result = Editor::move_items( $order_shipment, $moves );

			if ( is_wp_error( $result ) ) {
				self::add_error( $result->get_error_message() );
			}

			$order_shipment->save();
		}
	}

	protected static function add_error( $message ) {
		if ( is_callable( array( '\WC_Admin_Meta_Boxes', 'add_error' ) ) ) {
			\WC_Admin_Meta_Boxes::add_error( $message );
		}
	}
}
