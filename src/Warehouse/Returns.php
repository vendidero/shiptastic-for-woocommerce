<?php

namespace Vendidero\Shiptastic\Warehouse;

defined( 'ABSPATH' ) || exit;

/**
 * Where returns go: by default your return address (also for dropship: returns come back to you, not the supplier).
 * Warehouses may receive their returns themselves (e.g. a 3PL handling returns): returns of items shipped from such a
 * warehouse are addressed to it, in case all items of the return come from it (mixed returns: your return address).
 */
class Returns {

	/**
	 * @var \Vendidero\Shiptastic\Shipment[] Shipments labels are currently prepared/created for (nested calls).
	 */
	protected static $label_shipments = array();

	public static function init() {
		add_action( 'woocommerce_shiptastic_return_shipment_items_synced', array( __CLASS__, 'apply_return_address' ), 10, 2 );
		add_filter( 'woocommerce_shiptastic_shipping_provider_address_data', array( __CLASS__, 'filter_label_return_address' ), 10, 2 );
	}

	/**
	 * Runs a callback (label form, label creation) with a shipment as label context: carriers read the return address
	 * printed on labels (e.g. DHL inlay returns) from their provider settings, without the shipment.
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 * @param callable $callback
	 *
	 * @return mixed
	 */
	public static function with_label_shipment( $shipment, $callback ) {
		self::$label_shipments[] = $shipment;

		try {
			return call_user_func( $callback );
		} finally {
			array_pop( self::$label_shipments );
		}
	}

	/**
	 * @return \Vendidero\Shiptastic\Shipment|null
	 */
	public static function get_label_shipment() {
		return empty( self::$label_shipments ) ? null : end( self::$label_shipments );
	}

	/**
	 * The warehouse returns of a shipment go to: outbound shipments from a warehouse receiving its returns, return
	 * shipments of items from such a warehouse.
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return \Vendidero\Shiptastic\Warehouse|null Null: your return address.
	 */
	public static function get_shipment_return_warehouse( $shipment ) {
		if ( 'return' === $shipment->get_type() ) {
			return self::get_return_warehouse( $shipment, $shipment->get_order_shipment() );
		}

		$warehouse = $shipment->get_location_instance();

		return $warehouse && $warehouse->get_returns_to_warehouse() && $warehouse->has_address() ? $warehouse : null;
	}

	/**
	 * The return address of the provider (printed on labels) while a label is prepared/created for a shipment whose
	 * returns go to its warehouse.
	 *
	 * @param array $address_data
	 * @param string $address_type
	 *
	 * @return array
	 */
	public static function filter_label_return_address( $address_data, $address_type ) {
		$shipment = 'return' === $address_type ? self::get_label_shipment() : null;

		if ( $shipment && ( $warehouse = self::get_shipment_return_warehouse( $shipment ) ) ) {
			// Fields the warehouse leaves empty (e.g. phone) keep your return address's values.
			$address_data = array_merge(
				$address_data,
				array_filter(
					array_intersect_key( $warehouse->get_sender_address(), $address_data ),
					function ( $value ) {
						return null !== $value && '' !== $value;
					}
				)
			);
		}

		return $address_data;
	}

	/**
	 * @param \Vendidero\Shiptastic\ReturnShipment $return_shipment
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 *
	 * @return \Vendidero\Shiptastic\Warehouse|null The warehouse receiving the return, null for your return address.
	 */
	public static function get_return_warehouse( $return_shipment, $order_shipment ) {
		$order      = $order_shipment ? $order_shipment->get_order() : null;
		$warehouses = array();

		if ( ! $order ) {
			return null;
		}

		foreach ( $return_shipment->get_items() as $item ) {
			if ( $item->get_item_parent_id() > 0 ) {
				continue;
			}

			// The warehouses the item was shipped from, its allocated warehouse otherwise.
			$shipped_from = array();

			foreach ( $order_shipment->get_simple_shipments() as $shipment ) {
				if ( $shipment->is_shipped() && $shipment->get_item_by_order_item_id( $item->get_order_item_id() ) && ( $location = Helper::get_location( $shipment->get_location() ) ) ) {
					$shipped_from[ $location->get_name() ] = true;
				}
			}

			if ( empty( $shipped_from ) ) {
				$order_item = $order->get_item( $item->get_order_item_id() );

				if ( $order_item && is_a( $order_item, 'WC_Order_Item_Product' ) ) {
					$shipped_from[ Orders::get_item_warehouse_name( $order_item, $order ) ] = true;
				}
			}

			$warehouses = array_merge( $warehouses, $shipped_from );
		}

		if ( 1 !== count( $warehouses ) ) {
			return null;
		}

		$warehouse = Helper::get_warehouse_by_name( (string) key( $warehouses ) );

		return $warehouse && $warehouse->get_returns_to_warehouse() && $warehouse->has_address() ? $warehouse : null;
	}

	/**
	 * @param \Vendidero\Shiptastic\ReturnShipment $return_shipment
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 */
	public static function apply_return_address( $return_shipment, $order_shipment ) {
		$warehouse = self::get_return_warehouse( $return_shipment, $order_shipment );
		$address   = wc_stc_get_shipment_return_address( $order_shipment );

		if ( $warehouse ) {
			$address = array_intersect_key( array_merge( $address, $warehouse->get_sender_address() ), $address );
		}

		/**
		 * Filter the address a return shipment is sent to.
		 *
		 * @param array $address
		 * @param \Vendidero\Shiptastic\ReturnShipment $return_shipment
		 * @param \Vendidero\Shiptastic\Warehouse|null $warehouse The warehouse receiving the return (null: your return address).
		 *
		 * @package Vendidero/Shiptastic
		 */
		$address = apply_filters( 'woocommerce_shiptastic_return_shipment_warehouse_address', $address, $return_shipment, $warehouse );

		$return_shipment->set_address( $address );
		$return_shipment->set_country( isset( $address['country'] ) ? $address['country'] : '' );
	}
}
