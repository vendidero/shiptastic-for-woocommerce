<?php

namespace Vendidero\Shiptastic\Warehouse;

defined( 'ABSPATH' ) || exit;

/**
 * Multi-warehouse products (version 2), runs once:
 *
 * - Warehouse groups are removed: grouped warehouses take over their group's (custom) sender address, shipments and
 *   queue items located at a group point to its first warehouse.
 * - The "Main warehouse" (shipper address) becomes the default warehouse: it replaces the former default location
 *   (products without warehouse). It is sorted last, so products assigned to a warehouse keep shipping from it.
 * - Products: `_warehouse_name` + `_warehouse_location` become warehouse entries (`_stc_warehouses`).
 */
class Migration {

	const OPTION = 'woocommerce_shiptastic_warehouses_version';

	const VERSION = 2;

	public static function maybe_migrate() {
		if ( (int) get_option( self::OPTION, 0 ) >= self::VERSION ) {
			return;
		}

		// Prevent parallel runs. A run failing (e.g. a timeout) is retried once the lock expired.
		if ( get_transient( 'woocommerce_shiptastic_warehouses_migrating' ) ) {
			return;
		}

		set_transient( 'woocommerce_shiptastic_warehouses_migrating', 1, 10 * MINUTE_IN_SECONDS );

		self::migrate();

		update_option( self::OPTION, self::VERSION );
		delete_transient( 'woocommerce_shiptastic_warehouses_migrating' );
	}

	public static function migrate() {
		global $wpdb;

		$groups      = array();
		$group_first = array();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		foreach ( $wpdb->get_results( "SELECT warehouse_id, warehouse_name FROM {$wpdb->prefix}woocommerce_stc_warehouses WHERE warehouse_type = 'group'" ) as $row ) {
			$groups[ $row->warehouse_name ] = absint( $row->warehouse_id );
		}

		$had_warehouses = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_stc_warehouses WHERE warehouse_type != 'group'" ) > 0;
		$max_order      = (int) $wpdb->get_var( "SELECT MAX(warehouse_order) FROM {$wpdb->prefix}woocommerce_stc_warehouses" );

		// Grouped warehouses: the group's address, first warehouse per group (by order).
		$grouped = $wpdb->get_results( "SELECT w.warehouse_id, w.warehouse_name, m.meta_value AS group_name FROM {$wpdb->prefix}woocommerce_stc_warehouses w INNER JOIN {$wpdb->prefix}woocommerce_stc_warehousemeta m ON m.stc_warehouse_id = w.warehouse_id AND m.meta_key = '_group' WHERE w.warehouse_type != 'group' ORDER BY w.warehouse_order ASC, w.warehouse_id ASC" );

		foreach ( $grouped as $row ) {
			if ( ! isset( $groups[ $row->group_name ] ) ) {
				continue;
			}

			$group_id = $groups[ $row->group_name ];

			if ( ! isset( $group_first[ $row->group_name ] ) ) {
				$group_first[ $row->group_name ] = $row->warehouse_name;
			}

			if ( get_metadata( 'stc_warehouse', $group_id, '_override_address', true ) ) {
				update_metadata( 'stc_warehouse', $row->warehouse_id, '_override_address', get_metadata( 'stc_warehouse', $group_id, '_override_address', true ) );
				update_metadata( 'stc_warehouse', $row->warehouse_id, '_address', get_metadata( 'stc_warehouse', $group_id, '_address', true ) );
			}
		}

		foreach ( $groups as $group_name => $group_id ) {
			$target = isset( $group_first[ $group_name ] ) ? $group_first[ $group_name ] : '';

			$wpdb->update( $wpdb->stc_shipments, array( 'shipment_location' => $target ), array( 'shipment_location' => $group_name ) );

			if ( ! empty( $wpdb->stc_fulfillment_queue ) ) {
				$wpdb->update( $wpdb->stc_fulfillment_queue, array( 'queue_location' => $target ), array( 'queue_location' => $group_name ) );
			}

			$wpdb->delete( "{$wpdb->prefix}woocommerce_stc_warehousemeta", array( 'stc_warehouse_id' => $group_id ) );
			$wpdb->delete( "{$wpdb->prefix}woocommerce_stc_warehouses", array( 'warehouse_id' => $group_id ) );
		}

		$wpdb->delete( "{$wpdb->prefix}woocommerce_stc_warehousemeta", array( 'meta_key' => '_group' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		Helper::clear_cache();

		// The default warehouse: a new "Main warehouse" (the former default location), sorted after existing warehouses.
		$default = null;

		// A default warehouse created before (e.g. the option was removed): reuse it.
		$created = (int) $wpdb->get_var( "SELECT stc_warehouse_id FROM {$wpdb->prefix}woocommerce_stc_warehousemeta WHERE meta_key = '_created_as_default' ORDER BY stc_warehouse_id ASC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key

		if ( ! get_option( Helper::DEFAULT_OPTION ) && $created && ( $existing = wc_stc_get_warehouse( $created ) ) ) {
			update_option( Helper::DEFAULT_OPTION, $existing->get_name() );
		}

		if ( ! get_option( Helper::DEFAULT_OPTION ) ) {
			$default = new \Vendidero\Shiptastic\Warehouse();
			$default->set_props(
				array(
					'title' => _x( 'Main warehouse', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'  => 'self',
					'order' => $had_warehouses ? $max_order + 1 : 0,
				)
			);
			$default->save();
			Helper::clear_cache();

			if ( $default->get_id() ) {
				update_metadata( 'stc_warehouse', $default->get_id(), '_created_as_default', 'yes' );
				update_option( Helper::DEFAULT_OPTION, $default->get_name() );
			}
		}

		$default      = Helper::get_default_warehouse();
		$default_name = $default ? $default->get_name() : '';

		// Products and variations.
		$rows     = $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_warehouse_name', '_warehouse_location')" );
		$products = array();

		foreach ( $rows as $row ) {
			$products[ absint( $row->post_id ) ][ $row->meta_key ] = (string) $row->meta_value;
		}
		// phpcs:enable

		foreach ( $products as $product_id => $meta ) {
			$name     = isset( $meta['_warehouse_name'] ) ? $meta['_warehouse_name'] : '';
			$location = isset( $meta['_warehouse_location'] ) ? $meta['_warehouse_location'] : '';

			// A group was assigned: its first warehouse.
			if ( isset( $group_first[ $name ] ) ) {
				$name = $group_first[ $name ];
			}

			if ( '' === $name || ! Helper::get_warehouse_by_name( $name ) ) {
				$parent_id = wp_get_post_parent_id( $product_id );
				$parent    = $parent_id && isset( $products[ $parent_id ]['_warehouse_name'] ) ? $products[ $parent_id ]['_warehouse_name'] : '';
				$parent    = isset( $group_first[ $parent ] ) ? $group_first[ $parent ] : $parent;
				$name      = ( '' !== $parent && Helper::get_warehouse_by_name( $parent ) ) ? $parent : $default_name;
			}

			if ( '' !== $name ) {
				$warehouses = get_post_meta( $product_id, '_stc_warehouses', true );
				$warehouses = is_array( $warehouses ) ? $warehouses : array();

				$warehouses[ $name ] = array(
					'stock'    => isset( $warehouses[ $name ]['stock'] ) ? $warehouses[ $name ]['stock'] : null,
					'location' => '' !== $location ? $location : ( isset( $warehouses[ $name ]['location'] ) ? $warehouses[ $name ]['location'] : '' ),
				);

				update_post_meta( $product_id, '_stc_warehouses', \Vendidero\Shiptastic\Product::sanitize_warehouses( $warehouses ) );
			}

			delete_post_meta( $product_id, '_warehouse_name' );
			delete_post_meta( $product_id, '_warehouse_location' );
			wc_delete_product_transients( $product_id );
		}
	}
}
