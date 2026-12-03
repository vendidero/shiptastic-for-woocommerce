<?php

namespace Vendidero\Shiptastic\Compatibility;

use Vendidero\Shiptastic\Interfaces\Compatibility;
use Vendidero\Shiptastic\ShippingProvider\Helper;
use Vendidero\Shiptastic\Tracking\ExternalTracking;
use Vendidero\Shiptastic\Tracking\Migration;

defined( 'ABSPATH' ) || exit;

class ShipmentTracking implements Compatibility {

	public static function is_active() {
		return function_exists( 'wc_st_add_tracking_number' );
	}

	public static function init() {
		add_filter(
			'wc_shipment_tracking_before_add_tracking_items',
			function ( $tracking_items, $tracking_item, $order_id ) {
				self::transfer_tracking_to_shipment( $tracking_item, $order_id );

				// The order counts as imported (incl. tracking numbers stored before).
				Migration::sync_order( $order_id );

				return $tracking_items;
			},
			10,
			3
		);

		add_filter(
			'wc_shipment_tracking_before_delete_tracking_items',
			function ( $tracking_items, $tracking_item, $order_id ) {
				self::remove_tracking_from_shipment( $tracking_item, $order_id );

				return $tracking_items;
			},
			10,
			3
		);
	}

	/**
	 * @param array $tracking_item A tracking item as stored by WooCommerce Shipment Tracking (_wc_shipment_tracking_items).
	 * @param int $order_id
	 * @param array $args Additional arguments passed to ExternalTracking::add().
	 *
	 * @return \Vendidero\Shiptastic\Shipment|\WP_Error|false
	 */
	public static function transfer_tracking_to_shipment( $tracking_item, $order_id, $args = array() ) {
		$tracking_item = wp_parse_args(
			$tracking_item,
			array(
				'tracking_number'          => '',
				'custom_tracking_provider' => '',
				'tracking_provider'        => '',
				'custom_tracking_link'     => '',
				'date_shipped'             => '',
				'products_list'            => array(),
			)
		);

		if ( empty( $tracking_item['tracking_number'] ) ) {
			return false;
		}

		$provider_title = $tracking_item['custom_tracking_provider'] ? $tracking_item['custom_tracking_provider'] : $tracking_item['tracking_provider'];
		$provider       = false;

		if ( ! empty( $provider_title ) ) {
			$provider = Helper::instance()->get_shipping_provider_by_title( $provider_title );
		}

		$provider = apply_filters( 'woocommerce_shiptastic_shipment_tracking_item_shipping_provider', $provider, $provider_title, $tracking_item );
		$items    = array();

		// Advanced Shipment Tracking (Pro): tracking per item.
		if ( is_array( $tracking_item['products_list'] ) ) {
			foreach ( $tracking_item['products_list'] as $product ) {
				$product = (array) $product;

				if ( ! empty( $product['item_id'] ) && ! empty( $product['qty'] ) ) {
					$items[ absint( $product['item_id'] ) ] = ( isset( $items[ absint( $product['item_id'] ) ] ) ? $items[ absint( $product['item_id'] ) ] : 0 ) + absint( $product['qty'] );
				}
			}
		}

		$args = wp_parse_args(
			$args,
			array(
				'provider'     => $provider ? $provider->get_name() : ( $tracking_item['tracking_provider'] ? $tracking_item['tracking_provider'] : $provider_title ),
				'title'        => $provider_title,
				'tracking_url' => $tracking_item['custom_tracking_link'],
				'items'        => $items,
				'source'       => 'shipment-tracking',
				'mark_shipped' => true,
			)
		);

		if ( ! empty( $tracking_item['date_shipped'] ) && is_numeric( $tracking_item['date_shipped'] ) && ! isset( $args['date_shipped'] ) ) {
			$args['date_shipped'] = absint( $tracking_item['date_shipped'] );
		}

		$shipment_order = wc_stc_get_shipment_order( $order_id );

		if ( ! $shipment_order ) {
			return false;
		}

		// Legacy filter: decides whether the shipment is marked shipped.
		$args['mark_shipped'] = (bool) apply_filters( 'woocommerce_shiptastic_shipment_tracking_mark_as_shipped', $args['mark_shipped'], $shipment_order->get_last_shipment_without_tracking(), $tracking_item );

		return ExternalTracking::add( $shipment_order->get_order(), $tracking_item['tracking_number'], $args );
	}

	public static function remove_tracking_from_shipment( $tracking_item, $order_id ) {
		$tracking_item = wp_parse_args(
			$tracking_item,
			array(
				'tracking_number' => '',
			)
		);

		if ( ! empty( $tracking_item['tracking_number'] ) ) {
			$shipments = wc_stc_get_shipments(
				array(
					'order_id'    => $order_id,
					'tracking_id' => $tracking_item['tracking_number'],
				)
			);

			if ( ! empty( $shipments ) ) {
				foreach ( $shipments as $shipment ) {
					$shipment->remove_tracking();
					$shipment->save();
				}
			}
		}
	}
}
