<?php
/**
 *
 * @package Shiptastic/Functions
 * @version 3.3.0
 */
defined( 'ABSPATH' ) || exit;

/**
 * Get Warehouse.
 *
 * @param mixed $warehouse (default: false) Warehouse id/name to get or empty if new.
 *
 * @return \Vendidero\Shiptastic\Warehouse|bool
 */
function wc_stc_get_warehouse( $warehouse = false ) {
	return \Vendidero\Shiptastic\WarehouseFactory::get_warehouse( $warehouse );
}

function wc_stc_get_warehouse_types() {
	/*
	 * Internal fulfillment: picked and packed by your team (fulfillment app, pick lists, storage locations).
	 * External fulfillment (e.g. a 3PL) and dropship (the supplier ships): handed off by e-mail, not part of the
	 * fulfillment queue.
	 */
	$types = array(
		'self'     => _x( 'Internal fulfillment', 'shipments', 'shiptastic-for-woocommerce' ),
		'external' => _x( 'External fulfillment', 'shipments', 'shiptastic-for-woocommerce' ),
		'dropship' => _x( 'Dropship', 'shipments', 'shiptastic-for-woocommerce' ),
	);

	return apply_filters( 'woocommerce_shiptastic_warehouse_types', $types );
}

/**
 * @return \Vendidero\Shiptastic\Warehouse[] $warehouse_list
 */
function wc_stc_get_warehouse_list( $args = array() ) {
	return \Vendidero\Shiptastic\Warehouse\Helper::get_warehouse_list( $args );
}

function wc_stc_get_warehouse_select( $args = array() ) {
	$select = array();

	foreach ( wc_stc_get_warehouse_list( $args ) as $warehouse ) {
		$select[ $warehouse->get_name() ] = $warehouse->get_title();
	}

	return $select;
}

/**
 * @return \Vendidero\Shiptastic\Warehouse|null
 */
function wc_stc_get_default_warehouse() {
	return \Vendidero\Shiptastic\Warehouse\Helper::get_default_warehouse();
}

/**
 * Returns the location (warehouse name, empty string for the default warehouse) a product ships from without a known
 * destination. Packages and shipments are split by location.
 *
 * @param WC_Product|\Vendidero\Shiptastic\Product|int $product
 *
 * @return string
 */
function wc_stc_get_product_location_name( $product ) {
	return \Vendidero\Shiptastic\Warehouse\Helper::get_product_location_name( $product );
}

/**
 * Returns the name of the (existing) warehouse a product is stored in or an empty string.
 *
 * @param WC_Product|\Vendidero\Shiptastic\Product|int $product
 *
 * @return string
 */
function wc_stc_get_product_warehouse_name( $product ) {
	return \Vendidero\Shiptastic\Warehouse\Helper::get_product_warehouse_name( $product );
}

/**
 * Compatibility: warehouse groups were removed.
 *
 * @return \Vendidero\Shiptastic\Warehouse[]
 */
function wc_stc_get_warehouse_group_list( $args = array() ) {
	return array();
}

/**
 * Compatibility: warehouse groups were removed.
 *
 * @return array
 */
function wc_stc_get_warehouse_group_select() {
	return array();
}
