<?php

namespace Vendidero\Shiptastic\Warehouse;

defined( 'ABSPATH' ) || exit;

/**
 * Warehouses of order lines and their stock:
 *
 * - Checkout: the warehouse a line was allocated to (its cart package) is stored on the order item (`_stc_warehouse`).
 * - Orders without (e.g. created within the admin/REST): allocated against the shipping address when needed, stored
 *   once the stock is reduced.
 * - Stock: WooCommerce reduces/restores the total and records it on the order item (`_reduced_stock`): placing,
 *   cancelling, editing quantities/removing lines within the admin, restocking refunded items. Whenever an order item
 *   is saved, the stock of its warehouse (additional warehouses tracking stock) follows that record
 *   (`_stc_warehouse_reduced` holds what was reduced there).
 */
class Orders {

	const ITEM_META = '_stc_warehouse';

	const REDUCED_META = '_stc_warehouse_reduced';

	public static function init() {
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'store_checkout_warehouse' ), 10, 4 );
		add_action( 'woocommerce_after_order_item_object_save', array( __CLASS__, 'sync_item_stock' ), 10 );
	}

	/**
	 * @var bool Prevents recursion while the order item's meta is saved.
	 */
	protected static $syncing = false;

	/**
	 * @param \WC_Order_Item_Product $item
	 * @param string $cart_item_key
	 * @param array $values
	 * @param \WC_Order $order
	 */
	public static function store_checkout_warehouse( $item, $cart_item_key, $values, $order ) {
		if ( ! function_exists( 'WC' ) || ! WC()->shipping() ) {
			return;
		}

		foreach ( WC()->shipping()->get_packages() as $package ) {
			if ( isset( $package['contents'][ $cart_item_key ] ) ) {
				$location  = isset( $package['location'] ) ? (string) $package['location'] : '';
				$warehouse = Helper::get_location_by_warehouse_name( $location );

				if ( $warehouse ) {
					$item->update_meta_data( self::ITEM_META, $warehouse->get_name() );
				}

				return;
			}
		}
	}

	/**
	 * The shipping zone of the order's shipping (billing) address.
	 *
	 * @param \WC_Order $order
	 *
	 * @return int|null
	 */
	public static function get_zone_id( $order ) {
		$address = $order->has_shipping_address() ? $order->get_address( 'shipping' ) : $order->get_address( 'billing' );

		return Allocation::get_zone_id(
			array(
				'country'  => isset( $address['country'] ) ? $address['country'] : '',
				'state'    => isset( $address['state'] ) ? $address['state'] : '',
				'postcode' => isset( $address['postcode'] ) ? $address['postcode'] : '',
				'city'     => isset( $address['city'] ) ? $address['city'] : '',
			)
		);
	}

	/**
	 * The warehouse an order line ships from: the stored one, allocated against the order's address otherwise.
	 *
	 * @param \WC_Order_Item_Product $item
	 * @param \WC_Order|null $order
	 *
	 * @return string Warehouse name.
	 */
	public static function get_item_warehouse_name( $item, $order = null ) {
		$name = (string) $item->get_meta( self::ITEM_META, true );

		if ( '' === $name || ! Helper::get_warehouse_by_name( $name ) ) {
			$order   = $order ? $order : $item->get_order();
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			$name    = $product ? Allocation::get_warehouse_name( $product, $item->get_quantity(), $order ? self::get_zone_id( $order ) : null ) : '';

			if ( '' === $name && ( $default = Helper::get_default_warehouse() ) ) {
				$name = $default->get_name();
			}
		}

		return $name;
	}

	/**
	 * @param \WC_Order_Item_Product $item
	 * @param \WC_Order|null $order
	 *
	 * @return string The location (`''` for the default warehouse).
	 */
	public static function get_item_location_name( $item, $order = null ) {
		return Helper::get_location_name( self::get_item_warehouse_name( $item, $order ) );
	}

	/**
	 * Adjusts the tracked stock of an additional warehouse (the default warehouse's stock is derived).
	 *
	 * @param \WC_Product $product
	 * @param string $warehouse_name
	 * @param int|float $change
	 */
	protected static function adjust_stock( $product, $warehouse_name, $change ) {
		$stock_product = Stock::get_stock_product( $product );
		$warehouse     = Helper::get_warehouse_by_name( $warehouse_name );

		if ( ! $stock_product || ! $warehouse || $warehouse->is_default() ) {
			return;
		}

		$s_product  = wc_shiptastic_get_product( $stock_product );
		$warehouses = $s_product->get_warehouses( 'edit' );

		if ( ! isset( $warehouses[ $warehouse_name ] ) || is_null( $warehouses[ $warehouse_name ]['stock'] ) ) {
			return;
		}

		$warehouses[ $warehouse_name ]['stock'] = max( 0, $warehouses[ $warehouse_name ]['stock'] + $change );
		$s_product->set_warehouses( $warehouses );
		$stock_product->save_meta_data();
	}

	/**
	 * The warehouse stock follows WooCommerce's stock record of the order item (`_reduced_stock`): the difference to
	 * what was reduced within the warehouse so far is applied.
	 *
	 * @param \WC_Order_Item $item
	 */
	public static function sync_item_stock( $item ) {
		if ( self::$syncing || ! is_a( $item, 'WC_Order_Item_Product' ) || ! $item->get_id() ) {
			return;
		}

		// WooCommerce may record a negative value (a line with restocked refunds removed): nothing is reduced then.
		$target  = max( 0.0, (float) wc_stock_amount( $item->get_meta( '_reduced_stock', true ) ) );
		$current = (float) $item->get_meta( self::REDUCED_META, true );

		if ( $target === $current || ! ( $product = $item->get_product() ) ) {
			return;
		}

		// The warehouse the stock was reduced in, the line's warehouse for the first reduction.
		$name = $current > 0 ? (string) $item->get_meta( self::ITEM_META, true ) : '';
		if ( '' === $name ) {
			// WooCommerce's stock was reduced already: count the line's quantity as available while allocating.
			$name = Stock::with_unallocated(
				$product,
				$target,
				function () use ( $item ) {
					return Orders::get_item_warehouse_name( $item );
				}
			);
		}

		self::adjust_stock( $product, $name, $current - $target );

		$item->update_meta_data( self::ITEM_META, $name );

		if ( $target > 0 ) {
			$item->update_meta_data( self::REDUCED_META, $target );
		} else {
			$item->delete_meta_data( self::REDUCED_META );
		}

		self::$syncing = true;

		try {
			$item->save();
		} finally {
			self::$syncing = false;
		}
	}
}
