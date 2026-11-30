<?php

namespace Vendidero\Shiptastic\Warehouse;

use Vendidero\Shiptastic\Warehouse;

defined( 'ABSPATH' ) || exit;

/**
 * Stock per warehouse. WooCommerce's stock is the total across all warehouses: additional warehouses may track their
 * own stock (product warehouse entries), the default warehouse holds the rest (total minus the tracked stock of the
 * other warehouses, never below 0). Products not managing stock and warehouses not tracking stock count as available.
 */
class Stock {

	/**
	 * @var array Stock product id => quantity already deducted from WooCommerce's stock but not yet allocated to a
	 *            warehouse (allocating an order line right after WooCommerce reduced the stock).
	 */
	protected static $unallocated = array();

	/**
	 * @var array Stock product id => warehouse name => quantity claimed by other lines being allocated at the same time
	 *            (e.g. the lines of a cart), not available anymore.
	 */
	protected static $reserved = array();

	/**
	 * Runs a callback while quantities count as claimed already (see $reserved).
	 *
	 * @param array $reserved Stock product id => warehouse name => quantity
	 * @param callable $callback
	 *
	 * @return mixed
	 */
	public static function with_reserved( $reserved, $callback ) {
		$previous       = self::$reserved;
		self::$reserved = $reserved;

		try {
			return call_user_func( $callback );
		} finally {
			self::$reserved = $previous;
		}
	}

	/**
	 * Runs a callback while a quantity is counted as still available (see $unallocated).
	 *
	 * @param \WC_Product $product
	 * @param int|float $quantity
	 * @param callable $callback
	 *
	 * @return mixed
	 */
	public static function with_unallocated( $product, $quantity, $callback ) {
		$stock_product = self::get_stock_product( $product );
		$id            = $stock_product ? $stock_product->get_id() : 0;

		if ( $id ) {
			self::$unallocated[ $id ] = ( isset( self::$unallocated[ $id ] ) ? self::$unallocated[ $id ] : 0 ) + $quantity;
		}

		try {
			return call_user_func( $callback );
		} finally {
			if ( $id ) {
				self::$unallocated[ $id ] -= $quantity;

				if ( self::$unallocated[ $id ] <= 0 ) {
					unset( self::$unallocated[ $id ] );
				}
			}
		}
	}

	/**
	 * The product holding the stock (variations may inherit the stock management of their parent).
	 *
	 * @param \WC_Product $product
	 *
	 * @return \WC_Product|null Null in case the stock is not managed.
	 */
	public static function get_stock_product( $product ) {
		if ( ! $product || ! $product->managing_stock() ) {
			return null;
		}

		$managed_by = $product->get_stock_managed_by_id();

		return $managed_by === $product->get_id() ? $product : wc_get_product( $managed_by );
	}

	/**
	 * The tracked stock of the product's additional warehouses (existing warehouses only).
	 *
	 * @param \WC_Product $stock_product
	 *
	 * @return int[] warehouse name => stock
	 */
	public static function get_tracked_stock( $stock_product ) {
		$default = Helper::get_default_warehouse();
		$stocks  = array();

		foreach ( wc_shiptastic_get_product( $stock_product )->get_warehouses() as $name => $entry ) {
			if ( is_null( $entry['stock'] ) || ( $default && $default->get_name() === $name ) || ! Helper::get_warehouse_by_name( $name ) ) {
				continue;
			}

			// A warehouse shipped more than it held (e.g. allocated at checkout): the rest came from the default warehouse.
			$stocks[ $name ] = max( 0, (int) $entry['stock'] );
		}

		return $stocks;
	}

	/**
	 * Changes the tracked stock of a product within a warehouse atomically (a relative update of its stock row, the
	 * way WooCommerce updates `_stock`): parallel orders do not overwrite each other. Warehouses not tracking the
	 * product's stock (no stock row) are left alone. The stock may become negative (read as 0, see get_tracked_stock()).
	 *
	 * @param int $product_id The product holding the stock (see get_stock_product()).
	 * @param string $warehouse_name
	 * @param int|float $change
	 *
	 * @return bool Whether the warehouse tracks the stock (and was updated).
	 */
	public static function update_stock( $product_id, $warehouse_name, $change ) {
		global $wpdb;

		$product_id = absint( $product_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + %f WHERE post_id = %d AND meta_key = %s",
				wc_stock_amount( $change ),
				$product_id,
				\Vendidero\Shiptastic\Product::get_stock_meta_key( $warehouse_name )
			)
		);

		wp_cache_delete( $product_id, 'post_meta' );

		// WooCommerce's object (meta) cache.
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'object_' . $product_id );
		}

		/**
		 * The tracked stock of a product within a warehouse changed (e.g. by an order).
		 *
		 * @param int $product_id
		 * @param string $warehouse_name
		 * @param int|float $change
		 *
		 * @package Vendidero/Shiptastic
		 */
		do_action( 'woocommerce_shiptastic_warehouse_stock_updated', $product_id, $warehouse_name, $change );

		return $updated > 0;
	}

	/**
	 * Removes the stock rows of a deleted warehouse.
	 *
	 * @param int $warehouse_id
	 * @param Warehouse $warehouse
	 */
	public static function delete_warehouse_stock( $warehouse_id, $warehouse ) {
		global $wpdb;

		if ( is_a( $warehouse, '\Vendidero\Shiptastic\Warehouse' ) && '' !== $warehouse->get_name() ) {
			$meta_key = \Vendidero\Shiptastic\Product::get_stock_meta_key( $warehouse->get_name() );
			$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", $meta_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => $meta_key ), array( '%s' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key

			foreach ( $ids as $id ) {
				wp_cache_delete( absint( $id ), 'post_meta' );

				if ( class_exists( 'WC_Cache_Helper' ) ) {
					\WC_Cache_Helper::invalidate_cache_group( 'object_' . absint( $id ) );
				}
			}
		}
	}

	/**
	 * @param \WC_Product $product
	 * @param Warehouse|string $warehouse
	 *
	 * @return int|null The stock within the warehouse, null: not tracked (available).
	 */
	public static function get_stock( $product, $warehouse ) {
		$warehouse     = is_a( $warehouse, '\Vendidero\Shiptastic\Warehouse' ) ? $warehouse : Helper::get_location_by_warehouse_name( $warehouse );
		$stock_product = self::get_stock_product( $product );
		$stock         = null;

		if ( $stock_product && $warehouse ) {
			$tracked = self::get_tracked_stock( $stock_product );

			if ( $warehouse->is_default() ) {
				// Products not living in the default warehouse: no stock there.
				$total = (int) $stock_product->get_stock_quantity() + ( isset( self::$unallocated[ $stock_product->get_id() ] ) ? self::$unallocated[ $stock_product->get_id() ] : 0 );
				$stock = wc_shiptastic_get_product( $product )->is_in_default_warehouse() ? max( 0, $total - array_sum( $tracked ) ) : 0;
			} elseif ( array_key_exists( $warehouse->get_name(), $tracked ) ) {
				$stock = $tracked[ $warehouse->get_name() ];
			}

			if ( ! is_null( $stock ) && isset( self::$reserved[ $stock_product->get_id() ][ $warehouse->get_name() ] ) ) {
				$stock = max( 0, $stock - self::$reserved[ $stock_product->get_id() ][ $warehouse->get_name() ] );
			}
		}

		/**
		 * Filter the stock of a product within a warehouse (null: not tracked).
		 *
		 * @param int|null $stock
		 * @param \WC_Product $product
		 * @param Warehouse|null $warehouse
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_warehouse_product_stock', $stock, $product, $warehouse );
	}

	/**
	 * @param \WC_Product $product
	 * @param Warehouse|string $warehouse
	 * @param int|float $quantity
	 *
	 * @return bool
	 */
	public static function is_available( $product, $warehouse, $quantity ) {
		$stock = self::get_stock( $product, $warehouse );

		return is_null( $stock ) || $stock >= $quantity;
	}

	/**
	 * Whether the tracked stock of the additional warehouses exceeds WooCommerce's (total) stock.
	 *
	 * @param \WC_Product $product
	 *
	 * @return bool
	 */
	public static function exceeds_total( $product ) {
		$stock_product = self::get_stock_product( $product );

		return $stock_product && array_sum( self::get_tracked_stock( $stock_product ) ) > (int) $stock_product->get_stock_quantity();
	}
}
