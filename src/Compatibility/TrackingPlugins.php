<?php

namespace Vendidero\Shiptastic\Compatibility;

use Vendidero\Shiptastic\Interfaces\Compatibility;
use Vendidero\Shiptastic\Tracking\ExternalTracking;
use Vendidero\Shiptastic\Tracking\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Tracking numbers added by label tools and tracking plugins are attached to the order's shipments (which are created
 * if needed) and marked shipped:
 *
 * - Advanced Shipment Tracking (zorem), incl. its REST API and CSV import
 * - WooCommerce Shipping (labels purchased within WooCommerce)
 * - ShipStation (ship notifications, incl. the items shipped)
 *
 * WooCommerce Shipment Tracking is handled separately (see ShipmentTracking).
 */
class TrackingPlugins implements Compatibility {

	public static function is_active() {
		return true;
	}

	public static function init() {
		// Advanced Shipment Tracking: fires after a tracking item has been added (admin, REST API, CSV import).
		add_action( 'update_order_status_after_adding_tracking', array( __CLASS__, 'on_ast_tracking_added' ), 10, 2 );

		// WooCommerce Shipping (in case WooCommerce Shipment Tracking is not installed).
		add_filter( 'wcshipping_tracking_before_add_tracking_items', array( __CLASS__, 'on_wcshipping_tracking_added' ), 10, 3 );

		// ShipStation
		add_action( 'woocommerce_shipstation_shipnotify', array( __CLASS__, 'on_shipstation_shipnotify' ), 10, 2 );
	}

	protected static function is_enabled( $source ) {
		return apply_filters( 'woocommerce_shiptastic_sync_external_tracking', true, $source );
	}

	/**
	 * @param mixed $status_shipped
	 * @param \WC_Order $order
	 */
	public static function on_ast_tracking_added( $status_shipped, $order ) {
		if ( ! self::is_enabled( 'advanced-shipment-tracking' ) || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		// Tracking numbers known already are skipped.
		foreach ( self::get_tracking_items( $order ) as $tracking_item ) {
			ShipmentTracking::transfer_tracking_to_shipment( $tracking_item, $order->get_id(), array( 'source' => 'advanced-shipment-tracking' ) );
		}

		Migration::sync_order( $order->get_id() );
	}

	/**
	 * @param array $tracking_items
	 * @param array $tracking_item
	 * @param int $order_id
	 *
	 * @return array
	 */
	public static function on_wcshipping_tracking_added( $tracking_items, $tracking_item, $order_id ) {
		if ( self::is_enabled( 'woocommerce-shipping' ) && is_array( $tracking_item ) ) {
			ShipmentTracking::transfer_tracking_to_shipment( $tracking_item, $order_id, array( 'source' => 'woocommerce-shipping' ) );
			Migration::sync_order( $order_id );
		}

		return $tracking_items;
	}

	/**
	 * @param \WC_Order $order
	 * @param array $data tracking_number, carrier, ship_date (timestamp), xml (raw request body)
	 */
	public static function on_shipstation_shipnotify( $order, $data ) {
		if ( ! self::is_enabled( 'shipstation' ) || ! is_a( $order, 'WC_Order' ) || ! is_array( $data ) || empty( $data['tracking_number'] ) ) {
			return;
		}

		ExternalTracking::add(
			$order,
			$data['tracking_number'],
			array(
				'provider'     => isset( $data['carrier'] ) ? $data['carrier'] : '',
				'date_shipped' => ! empty( $data['ship_date'] ) ? absint( $data['ship_date'] ) : null,
				'items'        => self::get_shipstation_items( isset( $data['xml'] ) ? $data['xml'] : '' ),
				'source'       => 'shipstation',
			)
		);
	}

	/**
	 * @param string $xml The ship notification sent by ShipStation.
	 *
	 * @return array order item id => quantity
	 */
	public static function get_shipstation_items( $xml ) {
		$items = array();

		// Entities/doctypes are not supported (XXE).
		if ( ! is_string( $xml ) || '' === trim( $xml ) || ! function_exists( 'simplexml_load_string' ) || false !== stripos( $xml, '<!DOCTYPE' ) || false !== stripos( $xml, '<!ENTITY' ) ) {
			return $items;
		}

		$previous = libxml_use_internal_errors( true );
		$parsed   = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET );

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( $parsed && isset( $parsed->Items->Item ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			foreach ( $parsed->Items->Item as $item ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$item_id  = absint( (string) $item->LineItemID ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$quantity = absint( (string) $item->Quantity ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

				if ( $item_id > 0 && $quantity > 0 ) {
					$items[ $item_id ] = ( isset( $items[ $item_id ] ) ? $items[ $item_id ] : 0 ) + $quantity;
				}
			}
		}

		return $items;
	}

	/**
	 * @param \WC_Order $order
	 *
	 * @return array Tracking items stored by WooCommerce Shipment Tracking, Advanced Shipment Tracking or WooCommerce Shipping.
	 */
	public static function get_tracking_items( $order ) {
		$tracking_items = $order->get_meta( '_wc_shipment_tracking_items', true );

		// WooCommerce Shipping fixes erroneously stored data via filter, the (rare) JSON format is supported too.
		if ( is_string( $tracking_items ) && '' !== $tracking_items ) {
			$decoded        = json_decode( $tracking_items, true );
			$tracking_items = is_array( $decoded ) ? $decoded : maybe_unserialize( $tracking_items );
		}

		if ( ! is_array( $tracking_items ) ) {
			return array();
		}

		$tracking_items = array_values(
			array_filter(
				$tracking_items,
				function ( $item ) {
					return is_array( $item ) && ! empty( $item['tracking_number'] );
				}
			)
		);

		// Oldest first.
		usort(
			$tracking_items,
			function ( $a, $b ) {
				$a = isset( $a['date_shipped'] ) && is_numeric( $a['date_shipped'] ) ? (int) $a['date_shipped'] : 0;
				$b = isset( $b['date_shipped'] ) && is_numeric( $b['date_shipped'] ) ? (int) $b['date_shipped'] : 0;

				if ( $a === $b ) {
					return 0;
				}

				return $a < $b ? -1 : 1;
			}
		);

		return $tracking_items;
	}
}
