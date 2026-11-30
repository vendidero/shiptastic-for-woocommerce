<?php

namespace Vendidero\Shiptastic\Warehouse;

defined( 'ABSPATH' ) || exit;

/**
 * Switching the default warehouse (opt-in, see set_default() otherwise) keeps every product's stock and warehouses:
 *
 * - The previous default warehouse becomes a regular warehouse: products living in it get an explicit entry, its
 *   derived share of the stock becomes its tracked stock.
 * - The new default warehouse's tracked stock is dropped: its share is derived from the WooCommerce stock from now on
 *   (the same amount, as long as the stock was consistent). Products live in it in case they had an entry for it.
 *
 * Products are prepared in the background (Action Scheduler, batches) while the previous default stays active: the new
 * state is stored next to the current one (`_stc_warehouses_next`, `_stc_exclude_default_next`) and recalculated
 * whenever a prepared product or its stock changes meanwhile. Once all products are prepared, the new state replaces
 * the current one at once and the new default warehouse becomes active.
 */
class DefaultSwitch {

	const OPTION = 'woocommerce_shiptastic_default_warehouse_switch';

	const HOOK = 'woocommerce_shiptastic_default_warehouse_switch';

	const GROUP = 'woocommerce-shiptastic-warehouses';

	const NEXT_META = '_stc_warehouses_next';

	const NEXT_EXCLUDE_META = '_stc_exclude_default_next';

	/**
	 * The previous default warehouse's stock after the switch (becomes its stock row).
	 */
	const NEXT_STOCK_META = '_stc_warehouse_stock_next';

	const BATCH_SIZE = 50;

	/**
	 * @var bool Prevents recalculating while the next state is written.
	 */
	protected static $preparing = false;

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'process_batch' ) );
		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'on_product_save' ), 20 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_product_save' ), 20 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_product_save' ), 20 );
	}

	/**
	 * @return array|null from, to (warehouse names), last_id, processed - null in case no switch is running.
	 */
	public static function get_running() {
		$switch = get_option( self::OPTION );

		return is_array( $switch ) && ! empty( $switch['to'] ) ? $switch : null;
	}

	public static function is_running() {
		return ! is_null( self::get_running() );
	}

	/**
	 * Starts switching the default warehouse (in the background). Without a current default (or without products) the
	 * new default is set right away.
	 *
	 * @param string $to Warehouse name.
	 *
	 * @return bool|\WP_Error True in case the switch started (or finished).
	 */
	public static function start( $to ) {
		$from      = Helper::get_default_warehouse();
		$warehouse = Helper::get_warehouse_by_name( $to );

		if ( ! $warehouse ) {
			return new \WP_Error( 'invalid_warehouse', _x( 'The warehouse does not exist.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( self::is_running() ) {
			return new \WP_Error( 'switch_running', _x( 'The default warehouse is being switched already.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $from || $from->get_name() === $to ) {
			Helper::set_default_warehouse( $to );
			return true;
		}

		update_option(
			self::OPTION,
			array(
				'from'      => $from->get_name(),
				'to'        => $to,
				'last_id'   => 0,
				'processed' => 0,
			),
			false
		);

		self::schedule();

		return true;
	}

	/**
	 * Changes the default warehouse right away (without keeping the products and stock of the previous default):
	 * products living in the previous default only move to the new default, the stock tracked for the new default is
	 * dropped (its share is derived).
	 *
	 * @param string $to Warehouse name.
	 *
	 * @return bool|\WP_Error
	 */
	public static function set_default( $to ) {
		global $wpdb;

		if ( ! Helper::get_warehouse_by_name( $to ) ) {
			return new \WP_Error( 'invalid_warehouse', _x( 'The warehouse does not exist.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( self::is_running() ) {
			return new \WP_Error( 'switch_running', _x( 'The default warehouse is being switched already.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$ids = array_map( 'absint', $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", \Vendidero\Shiptastic\Product::get_stock_meta_key( $to ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", \Vendidero\Shiptastic\Product::get_stock_meta_key( $to ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Helper::set_default_warehouse( $to );
		self::clear_product_caches( $ids );

		return true;
	}

	/**
	 * @param int[] $ids
	 */
	protected static function clear_product_caches( $ids ) {
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'post_meta' );
			clean_post_cache( $id );

			// WooCommerce's object (meta) cache.
			if ( class_exists( 'WC_Cache_Helper' ) ) {
				\WC_Cache_Helper::invalidate_cache_group( 'object_' . $id );
			}
		}

		Helper::clear_cache();
	}

	protected static function schedule() {
		if ( function_exists( 'WC' ) && WC()->queue() ) {
			if ( ! WC()->queue()->get_next( self::HOOK, array(), self::GROUP ) ) {
				WC()->queue()->schedule_single( time(), self::HOOK, array(), self::GROUP );
			}
		} else {
			self::process_batch();
		}
	}

	/**
	 * Prepares the next batch of products, finishes the switch once all products are prepared.
	 */
	public static function process_batch() {
		global $wpdb;

		$switch = self::get_running();

		if ( ! $switch ) {
			return;
		}

		// The warehouses involved were deleted meanwhile: cancel.
		if ( ! Helper::get_warehouse_by_name( $switch['from'] ) || ! Helper::get_warehouse_by_name( $switch['to'] ) ) {
			self::cancel();
			return;
		}

		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product', 'product_variation') AND ID > %d ORDER BY ID ASC LIMIT %d", absint( $switch['last_id'] ), self::BATCH_SIZE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		foreach ( $ids as $id ) {
			if ( $product = wc_get_product( $id ) ) {
				self::prepare( $product, $switch );
			}

			$switch['last_id'] = absint( $id );
			++$switch['processed'];
		}

		update_option( self::OPTION, $switch, false );

		if ( count( $ids ) < self::BATCH_SIZE ) {
			self::finish();
		} else {
			self::schedule();
		}
	}

	/**
	 * Stores the product's state after the switch.
	 *
	 * @param \WC_Product $product
	 * @param array $state The running switch, see get_running().
	 */
	public static function prepare( $product, $state ) {
		$s_product = wc_shiptastic_get_product( $product );

		if ( ! $s_product ) {
			return;
		}

		$from         = $state['from'];
		$to           = $state['to'];
		$is_variation = (bool) $product->get_parent_id();
		$entries      = $s_product->get_warehouses( 'edit' );
		$next         = $entries;
		$manages_own  = Stock::get_stock_product( $product ) && Stock::get_stock_product( $product )->get_id() === $product->get_id();
		$in_from      = $is_variation ? wc_shiptastic_get_product( $product->get_parent_id() ) && wc_shiptastic_get_product( $product->get_parent_id() )->is_in_default_warehouse() : $s_product->is_in_default_warehouse();

		// The previous default: an explicit entry holding its (derived) share as tracked stock.
		if ( $in_from ) {
			if ( ! $is_variation || $manages_own || isset( $next[ $from ] ) ) {
				$next[ $from ] = array(
					'stock'    => $manages_own ? Stock::get_stock( $product, $from ) : ( isset( $next[ $from ] ) ? $next[ $from ]['stock'] : null ),
					'location' => isset( $next[ $from ] ) ? $next[ $from ]['location'] : '',
				);
			}
		} else {
			unset( $next[ $from ] );
		}

		// The new default: its share is derived.
		if ( isset( $next[ $to ] ) ) {
			$next[ $to ]['stock'] = null;

			if ( $is_variation && '' === $next[ $to ]['location'] ) {
				unset( $next[ $to ] );
			}
		}

		self::$preparing = true;

		try {
			$locations = array();

			foreach ( \Vendidero\Shiptastic\Product::sanitize_warehouses( $next ) as $name => $entry ) {
				$locations[ $name ] = array( 'location' => $entry['location'] );
			}

			update_post_meta( $product->get_id(), self::NEXT_META, $locations );

			if ( isset( $next[ $from ] ) && ! is_null( $next[ $from ]['stock'] ) ) {
				update_post_meta( $product->get_id(), self::NEXT_STOCK_META, wc_stock_amount( $next[ $from ]['stock'] ) );
			} else {
				delete_post_meta( $product->get_id(), self::NEXT_STOCK_META );
			}

			// Products live in the new default warehouse in case they had an entry for it.
			if ( ! $is_variation ) {
				update_post_meta( $product->get_id(), self::NEXT_EXCLUDE_META, isset( $entries[ $to ] ) ? 'no' : 'yes' );
			}
		} finally {
			self::$preparing = false;
		}
	}

	/**
	 * Prepared products (and the products sharing their stock) changing meanwhile (e.g. stock reduced by an order,
	 * saved within the admin) are prepared again.
	 *
	 * @param \WC_Product $product
	 */
	public static function on_product_save( $product ) {
		if ( self::$preparing || ! is_a( $product, 'WC_Product' ) || ! ( $switch = self::get_running() ) ) {
			return;
		}

		$ids = array_merge( array( $product->get_id() ), $product->get_children() );

		if ( $product->get_parent_id() ) {
			$ids[] = $product->get_parent_id();
		}

		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			if ( $id <= absint( $switch['last_id'] ) && ( $the_product = ( $id === $product->get_id() ? $product : wc_get_product( $id ) ) ) ) {
				self::prepare( $the_product, $switch );
			}
		}
	}

	/**
	 * Replaces the current state with the prepared one and activates the new default warehouse.
	 */
	protected static function finish() {
		global $wpdb;

		$switch = self::get_running();

		if ( ! $switch ) {
			return;
		}

		$ids = array_map( 'absint', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s)", self::NEXT_META, self::NEXT_EXCLUDE_META, self::NEXT_STOCK_META ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE cur FROM {$wpdb->postmeta} AS cur INNER JOIN {$wpdb->postmeta} AS nxt ON nxt.post_id = cur.post_id AND nxt.meta_key = %s WHERE cur.meta_key = %s", self::NEXT_META, '_stc_warehouses' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = %s WHERE meta_key = %s", '_stc_warehouses', self::NEXT_META ) );
		// Stock rows: the new default's share is derived, the previous default's share becomes its stock row.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s)", \Vendidero\Shiptastic\Product::get_stock_meta_key( $switch['to'] ), \Vendidero\Shiptastic\Product::get_stock_meta_key( $switch['from'] ) ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = %s WHERE meta_key = %s", \Vendidero\Shiptastic\Product::get_stock_meta_key( $switch['from'] ), self::NEXT_STOCK_META ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", '_stc_exclude_default_warehouse' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = %s WHERE meta_key = %s AND meta_value = 'yes'", '_stc_exclude_default_warehouse', self::NEXT_EXCLUDE_META ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", self::NEXT_EXCLUDE_META ) );

		Helper::set_default_warehouse( $switch['to'] );
		delete_option( self::OPTION );
		// phpcs:enable

		self::clear_product_caches( $ids );

		/**
		 * The default warehouse was switched.
		 *
		 * @param string $to The new default warehouse (name).
		 * @param string $from The previous default warehouse (name).
		 *
		 * @package Vendidero/Shiptastic
		 */
		do_action( 'woocommerce_shiptastic_default_warehouse_switched', $switch['to'], $switch['from'] );
	}

	/**
	 * Cancels a running switch (the previous default stays).
	 */
	public static function cancel() {
		global $wpdb;

		delete_option( self::OPTION );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s)", self::NEXT_META, self::NEXT_EXCLUDE_META, self::NEXT_STOCK_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( function_exists( 'WC' ) && WC()->queue() ) {
			WC()->queue()->cancel_all( self::HOOK, array(), self::GROUP );
		}
	}
}
