<?php

namespace Vendidero\Shiptastic\Warehouse;

use Vendidero\Shiptastic\Product;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes a product's warehouse entries for the REST API and the product CSV import (see Product::get_warehouses()).
 */
class ProductData {

	/**
	 * The warehouses the product lives in (by priority) with their effective stock (the default warehouse's share of
	 * the WooCommerce stock left, null: not tracked or stock not managed) and storage location (variations inherit
	 * their parent's locations). The same shape is accepted by set_entries().
	 *
	 * @param \WC_Product $product
	 *
	 * @return array[] name, title, default, stock, location
	 */
	public static function get_entries( $product ) {
		$s_product = wc_shiptastic_get_product( $product );
		$default   = Helper::get_default_warehouse();
		$entries   = array();

		if ( ! $s_product ) {
			return $entries;
		}

		foreach ( Helper::get_product_warehouses( $s_product ) as $name => $warehouse ) {
			$entries[] = array(
				'name'     => $name,
				'title'    => $warehouse->get_title(),
				'default'  => $default && $default->get_name() === $name,
				'stock'    => Stock::get_stock( $product, $warehouse ),
				'location' => $s_product->get_warehouse_location( 'view', $name ),
			);
		}

		return $entries;
	}

	/**
	 * Replaces the product's warehouse entries.
	 *
	 * Products: the listed warehouses are the ones the product lives in. The default warehouse is part of it in case
	 * listed or in case no other warehouse is listed, its stock is ignored (the WooCommerce stock is the total).
	 * Variations: entries override the parent's stock/location within a warehouse (membership follows the parent).
	 *
	 * @param \WC_Product $product
	 * @param array $entries list of name, stock (int|null|''), location
	 *
	 * @return true|WP_Error
	 */
	public static function set_entries( $product, $entries ) {
		$s_product  = wc_shiptastic_get_product( $product );
		$default    = Helper::get_default_warehouse();
		$parent     = $product->get_parent_id() ? wc_shiptastic_get_product( $product->get_parent_id() ) : null;
		$warehouses = array();

		if ( ! $s_product ) {
			return true;
		}

		if ( ! is_array( $entries ) ) {
			return new WP_Error( 'stc_invalid_warehouses', _x( 'Warehouses need to be a list of warehouse entries.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		foreach ( $entries as $entry ) {
			$entry = is_array( $entry ) ? $entry : array();
			$name  = isset( $entry['name'] ) ? wc_clean( (string) $entry['name'] ) : '';

			if ( '' === $name || ! ( $warehouse = Helper::get_warehouse_by_name( $name ) ) ) {
				/* translators: %s: warehouse name */
				return new WP_Error( 'stc_invalid_warehouse', sprintf( _x( 'The warehouse "%s" does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), $name ) );
			}

			// Variations live in the warehouses of their parent.
			if ( $parent && ! array_key_exists( $name, Helper::get_product_warehouses( $parent ) ) ) {
				/* translators: %s: warehouse title */
				return new WP_Error( 'stc_invalid_warehouse', sprintf( _x( 'The parent product does not live in the warehouse "%s".', 'shipments', 'shiptastic-for-woocommerce' ), $warehouse->get_title() ) );
			}

			$is_default = $default && $default->get_name() === $name;
			$location   = isset( $entry['location'] ) ? wc_clean( (string) $entry['location'] ) : '';
			$stock      = isset( $entry['stock'] ) && '' !== $entry['stock'] && ! $is_default ? $entry['stock'] : null;

			if ( ! is_null( $stock ) && ! is_numeric( $stock ) ) {
				/* translators: 1: warehouse title 2: stock */
				return new WP_Error( 'stc_invalid_warehouse_stock', sprintf( _x( '%1$s: the stock "%2$s" is not a number.', 'shipments', 'shiptastic-for-woocommerce' ), $warehouse->get_title(), $stock ) );
			}

			// Variations inherit their parent's location.
			if ( $parent && '' !== $location && $parent->get_warehouse_location( 'edit', $name ) === LocationSchema::normalize_code( $location ) ) {
				$location = '';
			}

			if ( '' !== $location && ! $warehouse->is_internal() ) {
				/* translators: %s: warehouse title */
				return new WP_Error( 'stc_invalid_warehouse_location', sprintf( _x( '%s: storage locations are only available for internal fulfillment warehouses.', 'shipments', 'shiptastic-for-woocommerce' ), $warehouse->get_title() ) );
			}

			if ( '' !== $location ) {
				$valid = $warehouse->validate_location_code( $location );

				if ( is_wp_error( $valid ) ) {
					return new WP_Error( 'stc_invalid_warehouse_location', $warehouse->get_title() . ': ' . $valid->get_error_message() );
				}
			}

			$warehouses[ $name ] = array(
				'stock'    => $stock,
				'location' => $location,
			);
		}

		if ( $product->get_parent_id() ) {
			// Variations store overrides only.
			$warehouses = array_filter(
				Product::sanitize_warehouses( $warehouses ),
				function ( $entry ) {
					return ! is_null( $entry['stock'] ) || '' !== $entry['location'];
				}
			);

			$s_product->set_warehouses( $warehouses );

			return true;
		}

		$others     = $default ? array_diff_key( $warehouses, array( $default->get_name() => true ) ) : $warehouses;
		$in_default = ! $default || isset( $warehouses[ $default->get_name() ] ) || empty( $others );

		$s_product->set_warehouses( $warehouses );
		$s_product->set_in_default_warehouse( $in_default );

		return true;
	}
}
