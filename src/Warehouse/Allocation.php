<?php

namespace Vendidero\Shiptastic\Warehouse;

defined( 'ABSPATH' ) || exit;

/**
 * Chooses the warehouse an order line ships from: the product's warehouses serving the destination's shipping zone, by
 * priority. The first having the line's full quantity ships the line, otherwise the highest-priority one (the rest is a
 * backorder). Lines are never split across warehouses. In case no warehouse serves the zone: the default warehouse (or,
 * for products not living in the default warehouse, their highest-priority warehouse).
 */
class Allocation {

	/**
	 * @param array $destination country, state, postcode, city (WooCommerce package destination).
	 *
	 * @return int|null The shipping zone, null in case the destination is unknown.
	 */
	public static function get_zone_id( $destination ) {
		$destination = is_array( $destination ) ? $destination : array();

		if ( empty( $destination['country'] ) || ! class_exists( 'WC_Shipping_Zones' ) ) {
			return null;
		}

		$zone = \WC_Shipping_Zones::get_zone_matching_package(
			array(
				'destination' => wp_parse_args(
					$destination,
					array(
						'country'  => '',
						'state'    => '',
						'postcode' => '',
						'city'     => '',
					)
				),
			)
		);

		return $zone ? absint( $zone->get_id() ) : 0;
	}

	/**
	 * @param \WC_Product $product
	 * @param int|null $zone_id
	 *
	 * @return \Vendidero\Shiptastic\Warehouse[] The product's warehouses serving the zone, by priority.
	 */
	public static function get_candidates( $product, $zone_id = null ) {
		return array_values(
			array_filter(
				Helper::get_product_warehouses( $product ),
				function ( $warehouse ) use ( $zone_id ) {
					return $warehouse->serves_zone( $zone_id );
				}
			)
		);
	}

	/**
	 * @param \WC_Product $product
	 * @param int|float $quantity
	 * @param int|null $zone_id Null: unknown destination.
	 *
	 * @return string The warehouse name, empty in case there is no warehouse at all.
	 */
	public static function get_warehouse_name( $product, $quantity = 1, $zone_id = null ) {
		$candidates = $product ? self::get_candidates( $product, $zone_id ) : array();
		$chosen     = null;

		foreach ( $candidates as $warehouse ) {
			if ( Stock::is_available( $product, $warehouse, $quantity ) ) {
				$chosen = $warehouse;
				break;
			}
		}

		if ( ! $chosen && ! empty( $candidates ) ) {
			$chosen = $candidates[0];
		}

		if ( ! $chosen && $product ) {
			$own    = array_values( Helper::get_product_warehouses( $product ) );
			$chosen = ! empty( $own ) && ! $own[0]->is_default() && ! wc_shiptastic_get_product( $product )->is_in_default_warehouse() ? $own[0] : null;
		}

		if ( ! $chosen ) {
			$chosen = Helper::get_default_warehouse();
		}

		/**
		 * Filter the warehouse an order line (product, quantity) ships from.
		 *
		 * @param string $name
		 * @param \WC_Product $product
		 * @param int|float $quantity
		 * @param int|null $zone_id
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_allocate_warehouse', $chosen ? $chosen->get_name() : '', $product, $quantity, $zone_id );
	}
}
