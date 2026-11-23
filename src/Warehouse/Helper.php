<?php

namespace Vendidero\Shiptastic\Warehouse;

use Vendidero\Shiptastic\DataStores\Warehouse;

defined( 'ABSPATH' ) || exit;

class Helper {

	protected static $warehouses = null;

	protected static $warehouses_lookup = null;

	/**
	 * @return \Vendidero\Shiptastic\Warehouse[]
	 */
	public static function get_all_warehouses() {
		if ( is_null( self::$warehouses ) ) {
			self::$warehouses        = array();
			self::$warehouses_lookup = array();

			try {
				foreach ( Warehouse::get_all_warehouses() as $key => $warehouse ) {
					if ( $the_warehouse = wc_stc_get_warehouse( $warehouse ) ) {
						self::$warehouses[ $key ]                              = $the_warehouse;
						self::$warehouses_lookup[ $the_warehouse->get_name() ] = $key;
					}
				}
			} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			}
		}

		return self::$warehouses;
	}

	/**
	 * @param $args
	 *
	 * @return \Vendidero\Shiptastic\Warehouse[]
	 */
	public static function get_warehouse_list( $args = array() ) {
		$the_list  = self::get_all_warehouses();
		$all_types = array_keys( wc_stc_get_warehouse_types() );
		$args      = wp_parse_args(
			$args,
			array(
				'type' => $all_types,
			)
		);

		if ( ! is_array( $args['type'] ) ) {
			$args['type'] = array_filter( array( $args['type'] ) );
		}

		$types = array_filter( wc_clean( $args['type'] ) );
		$types = empty( $types ) ? $all_types : $types;

		foreach ( $the_list as $key => $warehouse ) {
			if ( ! in_array( $warehouse->get_type(), $types, true ) ) {
				unset( $the_list[ $key ] );
				continue;
			}
		}

		return array_values( $the_list );
	}

	public static function clear_cache() {
		self::$warehouses        = null;
		self::$warehouses_lookup = null;
	}

	/**
	 * @param string $name
	 *
	 * @return \Vendidero\Shiptastic\Warehouse|null
	 */
	public static function get_warehouse_by_name( $name ) {
		if ( '' === $name || null === $name ) {
			return null;
		}

		self::get_all_warehouses();

		if ( array_key_exists( $name, self::$warehouses_lookup ) ) {
			return self::$warehouses[ self::$warehouses_lookup[ $name ] ];
		}

		return null;
	}

	const DEFAULT_OPTION = 'woocommerce_shiptastic_default_warehouse';

	/**
	 * The default warehouse (setting, the first warehouse otherwise): holds the product stock not assigned to other
	 * warehouses and ships everything without a warehouse (location `''`).
	 *
	 * @return \Vendidero\Shiptastic\Warehouse|null
	 */
	public static function get_default_warehouse() {
		$warehouse = self::get_warehouse_by_name( (string) get_option( self::DEFAULT_OPTION, '' ) );

		if ( ! $warehouse ) {
			$list      = self::get_warehouse_list();
			$warehouse = empty( $list ) ? null : $list[0];
		}

		return $warehouse;
	}

	/**
	 * @param string $name
	 */
	public static function set_default_warehouse( $name ) {
		if ( self::get_warehouse_by_name( $name ) ) {
			update_option( self::DEFAULT_OPTION, $name );
		}
	}

	/**
	 * Creates the default warehouse ("Main warehouse", shipper address) in case there is none.
	 *
	 * @return \Vendidero\Shiptastic\Warehouse|null
	 */
	public static function maybe_create_default_warehouse() {
		if ( $default = self::get_default_warehouse() ) {
			if ( ! get_option( self::DEFAULT_OPTION ) ) {
				update_option( self::DEFAULT_OPTION, $default->get_name() );
			}

			return $default;
		}

		$warehouse = new \Vendidero\Shiptastic\Warehouse();
		$warehouse->set_props(
			array(
				'title' => _x( 'Main warehouse', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'  => 'self',
				'order' => 0,
			)
		);
		$warehouse->save();
		self::clear_cache();

		if ( ! $warehouse->get_id() ) {
			return null;
		}

		update_option( self::DEFAULT_OPTION, $warehouse->get_name() );

		return wc_stc_get_warehouse( $warehouse->get_id() );
	}

	/**
	 * @param array $args
	 *
	 * @return \Vendidero\Shiptastic\Warehouse[]
	 */
	public static function get_group_list( $args = array() ) {
		return array();
	}

	/**
	 * The location (warehouse) of a location name: the warehouse, the default warehouse for `''` or unknown names.
	 *
	 * @param string $warehouse_name
	 *
	 * @return \Vendidero\Shiptastic\Warehouse|null
	 */
	public static function get_location_by_warehouse_name( $warehouse_name ) {
		$warehouse = self::get_warehouse_by_name( $warehouse_name );

		return $warehouse ? $warehouse : self::get_default_warehouse();
	}

	/**
	 * The location (warehouse) by its name, see get_location_by_warehouse_name().
	 *
	 * @param string $location_name
	 *
	 * @return \Vendidero\Shiptastic\Warehouse|null
	 */
	public static function get_location( $location_name ) {
		return self::get_location_by_warehouse_name( $location_name );
	}

	/**
	 * The location name (key) of a warehouse name: `''` for the default warehouse or unknown warehouses.
	 *
	 * @param string $warehouse_name
	 *
	 * @return string
	 */
	public static function get_location_name( $warehouse_name ) {
		$warehouse = self::get_warehouse_by_name( $warehouse_name );

		return $warehouse ? $warehouse->get_location_name() : '';
	}

	/**
	 * The warehouses a product lives in: the default warehouse plus the product's additional warehouses, by priority.
	 *
	 * @param \WC_Product|\Vendidero\Shiptastic\Product|int $product
	 *
	 * @return \Vendidero\Shiptastic\Warehouse[] name => warehouse
	 */
	public static function get_product_warehouses( $product ) {
		$s_product = is_a( $product, '\Vendidero\Shiptastic\Product' ) ? $product : ( $product ? wc_shiptastic_get_product( $product ) : null );
		$names     = ( $s_product && $s_product->get_product() ) ? array_keys( $s_product->get_warehouses() ) : array();
		$default   = self::get_default_warehouse();
		$list      = array();

		// Products may leave the default warehouse (stored in other warehouses only).
		$in_default = ! $s_product || ! $s_product->get_product() || $s_product->is_in_default_warehouse();

		foreach ( self::get_warehouse_list() as $warehouse ) {
			$is_default = $default && $default->get_name() === $warehouse->get_name();

			if ( ( $is_default && $in_default ) || ( ! $is_default && in_array( $warehouse->get_name(), $names, true ) ) ) {
				$list[ $warehouse->get_name() ] = $warehouse;
			}
		}

		/**
		 * Filter the warehouses a product lives in (by priority).
		 *
		 * @param \Vendidero\Shiptastic\Warehouse[] $list name => warehouse
		 * @param \Vendidero\Shiptastic\Product|null $s_product
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_product_warehouses', $list, $s_product );
	}

	/**
	 * The warehouse a product's inner boxes (Shiptastic Pro) are stored in: the product's first internal fulfillment
	 * warehouse (by priority). Box storage locations refer to this warehouse.
	 *
	 * @param \WC_Product|\Vendidero\Shiptastic\Product|int $product
	 *
	 * @return string
	 */
	public static function get_product_box_warehouse_name( $product ) {
		foreach ( self::get_product_warehouses( $product ) as $name => $warehouse ) {
			if ( $warehouse->is_internal() ) {
				return $name;
			}
		}

		return '';
	}

	/**
	 * The warehouse a product ships from without a known destination/quantity: the highest-priority warehouse having
	 * stock (see Allocation).
	 *
	 * @param \WC_Product|\Vendidero\Shiptastic\Product|int $product
	 *
	 * @return string
	 */
	public static function get_product_warehouse_name( $product ) {
		$s_product = is_a( $product, '\Vendidero\Shiptastic\Product' ) ? $product : ( $product ? wc_shiptastic_get_product( $product ) : null );
		$name      = ( $s_product && $s_product->get_product() ) ? Allocation::get_warehouse_name( $s_product->get_product(), 1 ) : '';

		return apply_filters( 'woocommerce_shiptastic_product_warehouse_name', $name, $s_product );
	}

	/**
	 * The location a product ships from (without a known destination), `''` for the default warehouse.
	 *
	 * @param \WC_Product|\Vendidero\Shiptastic\Product|int $product
	 *
	 * @return string
	 */
	public static function get_product_location_name( $product ) {
		$location_name = self::get_location_name( self::get_product_warehouse_name( $product ) );

		/**
		 * Filter to adjust the location (warehouse name, `''` for the default warehouse) a product is shipped from.
		 *
		 * @param string $location_name The location name.
		 * @param \WC_Product|\Vendidero\Shiptastic\Product|int $product The product.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_product_location_name', $location_name, $product );
	}
}
