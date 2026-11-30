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
 *   (`_stc_warehouse_reduced`: the order item it belongs to and the WooCommerce reduction synced). The warehouse stock
 *   is updated atomically and may become negative (read as 0: the rest came from the default warehouse).
 */
class Orders {

	const ITEM_META = '_stc_warehouse';

	const REDUCED_META = '_stc_warehouse_reduced';

	public static function init() {
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'store_checkout_warehouse' ), 10, 4 );
		add_action( 'woocommerce_after_order_item_object_save', array( __CLASS__, 'sync_item_stock' ), 10 );
		add_action( 'woocommerce_shiptastic_warehouse_deleted', array( Stock::class, 'delete_warehouse_stock' ), 10, 2 );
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
	 * Adjusts the tracked stock of an additional warehouse atomically (the default warehouse's stock is derived).
	 *
	 * @param \WC_Product $product
	 * @param string $warehouse_name
	 * @param int|float $change
	 */
	protected static function adjust_stock( $product, $warehouse_name, $change ) {
		$stock_product = Stock::get_stock_product( $product );
		$warehouse     = Helper::get_warehouse_by_name( $warehouse_name );

		if ( ! $stock_product || ! $warehouse || $warehouse->is_default() || 0.0 === (float) $change ) {
			return;
		}

		Stock::update_stock( $stock_product->get_id(), $warehouse_name, $change );

		// A default warehouse switch prepares the product's new state: prepare it again.
		DefaultSwitch::on_product_save( wc_get_product( $stock_product->get_id() ) );
	}

	/**
	 * WooCommerce's reduction synced to the warehouse for an order item so far.
	 *
	 * Records copied from another order item: kept in case WooCommerce's record was copied along (a clone, e.g. a
	 * duplicated order - WooCommerce treats it as reduced as well), dropped otherwise (e.g. subscription renewals
	 * copying the item meta without WooCommerce's record).
	 *
	 * @param \WC_Order_Item_Product $item
	 * @param float|null $target WooCommerce's reduction (`_reduced_stock`).
	 *
	 * @return float
	 */
	public static function get_reduced( $item, $target = null ) {
		$record = $item->get_meta( self::REDUCED_META, true );

		if ( is_array( $record ) ) {
			$reduced = isset( $record['reduced'] ) ? (float) $record['reduced'] : 0.0;
			$is_own  = isset( $record['item_id'] ) && absint( $record['item_id'] ) === $item->get_id();

			return ( $is_own || ( ! is_null( $target ) && $target === $reduced ) ) ? $reduced : 0.0;
		}

		// Plain value (earlier records).
		return is_numeric( $record ) ? (float) $record : 0.0;
	}

	/**
	 * The warehouse stock follows WooCommerce's stock record of the order item (`_reduced_stock`): the difference to
	 * what was synced so far is applied to the line's warehouse.
	 *
	 * @param \WC_Order_Item $item
	 */
	public static function sync_item_stock( $item ) {
		// Refund line items (clones of the refunded line) do not hold stock.
		if ( self::$syncing || ! is_a( $item, 'WC_Order_Item_Product' ) || ! $item->get_id() || $item->get_meta( '_refunded_item_id', true ) ) {
			return;
		}

		// WooCommerce may record a negative value (a line with restocked refunds removed): nothing is reduced then.
		$target  = max( 0.0, (float) wc_stock_amount( $item->get_meta( '_reduced_stock', true ) ) );
		$reduced = self::get_reduced( $item, $target );
		$raw     = $item->get_meta( self::REDUCED_META, true );

		if ( $target === $reduced || ! ( $product = $item->get_product() ) ) {
			// Records copied from other order items: dropped (nothing reduced) or adopted (clones).
			if ( is_array( $raw ) && ( ! isset( $raw['item_id'] ) || absint( $raw['item_id'] ) !== $item->get_id() ) ) {
				if ( $target > 0 ) {
					$item->update_meta_data(
						self::REDUCED_META,
						array(
							'item_id' => $item->get_id(),
							'reduced' => $reduced,
						)
					);
				} else {
					$item->delete_meta_data( self::REDUCED_META );
				}

				self::save_item( $item );
			}

			return;
		}

		// The warehouse the stock was reduced in, the line's warehouse for the first reduction.
		$name = $reduced > 0 ? (string) $item->get_meta( self::ITEM_META, true ) : '';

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

		self::adjust_stock( $product, $name, $reduced - $target );

		$item->update_meta_data( self::ITEM_META, $name );

		if ( $target > 0 ) {
			$item->update_meta_data(
				self::REDUCED_META,
				array(
					'item_id' => $item->get_id(),
					'reduced' => $target,
				)
			);
		} else {
			$item->delete_meta_data( self::REDUCED_META );
		}

		self::save_item( $item );
	}

	/**
	 * @param \WC_Order_Item_Product $item
	 */
	protected static function save_item( $item ) {
		self::$syncing = true;

		try {
			$item->save();
		} finally {
			self::$syncing = false;
		}
	}
}
