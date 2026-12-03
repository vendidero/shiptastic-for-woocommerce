<?php

namespace Vendidero\Shiptastic\Tracking;

use Vendidero\Shiptastic\Compatibility\ShipmentTracking;
use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Compatibility\TrackingPlugins;

defined( 'ABSPATH' ) || exit;

/**
 * Imports the tracking numbers stored by WooCommerce Shipment Tracking, Advanced Shipment Tracking and WooCommerce
 * Shipping (order meta _wc_shipment_tracking_items) into shipments - in the background, without notifying customers.
 * Orders without shipments receive a (shipped) shipment, existing shipments without tracking receive the tracking number.
 */
class Migration {

	const OPTION = 'woocommerce_shiptastic_tracking_migration';

	const HOOK = 'woocommerce_shiptastic_tracking_migration_batch';

	const META_KEY = '_wc_shipment_tracking_items';

	const DONE_META_KEY = '_stc_tracking_migrated';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run_batch' ) );
	}

	/**
	 * @return string The plugin the data originates from (shown to the user).
	 */
	public static function get_source_title() {
		if ( class_exists( 'WC_Advanced_Shipment_Tracking_Actions' ) || function_exists( 'ast_insert_tracking_number' ) ) {
			return 'Advanced Shipment Tracking';
		}

		return 'Shipment Tracking';
	}

	/**
	 * @return array status (idle, running, done), orders, shipments, errors, started, finished
	 */
	public static function get_state() {
		return wp_parse_args(
			(array) get_option( self::OPTION, array() ),
			array(
				'status'    => 'idle',
				'orders'    => 0,
				'shipments' => 0,
				'errors'    => 0,
				'started'   => 0,
				'finished'  => 0,
			)
		);
	}

	protected static function update_state( $state ) {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * @param int $limit 0 counts the orders instead.
	 *
	 * @return int[]|int Order ids with tracking data which have not been imported yet (or their count).
	 */
	protected static function query_pending( $limit = 25 ) {
		global $wpdb;

		$excluded = "'trash', 'auto-draft', 'draft', 'wc-checkout-draft'";

		if ( Package::is_hpos_enabled() ) {
			$orders = $wpdb->prefix . 'wc_orders';
			$meta   = $wpdb->prefix . 'wc_orders_meta';
			$from   = "FROM {$orders} o INNER JOIN {$meta} m ON m.order_id = o.id AND m.meta_key = %s LEFT JOIN {$meta} d ON d.order_id = o.id AND d.meta_key = %s WHERE o.type = 'shop_order' AND o.status NOT IN ({$excluded}) AND d.id IS NULL";
		} else {
			$from = "FROM {$wpdb->posts} o INNER JOIN {$wpdb->postmeta} m ON m.post_id = o.ID AND m.meta_key = %s LEFT JOIN {$wpdb->postmeta} d ON d.post_id = o.ID AND d.meta_key = %s WHERE o.post_type = 'shop_order' AND o.post_status NOT IN ({$excluded}) AND d.meta_id IS NULL";
		}

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 0 === $limit ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT o.id) {$from}", self::META_KEY, self::DONE_META_KEY ) );
		}

		return array_map( 'absint', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT o.id {$from} ORDER BY o.id ASC LIMIT %d", self::META_KEY, self::DONE_META_KEY, $limit ) ) );
		// phpcs:enable
	}

	/**
	 * @param int $limit
	 *
	 * @return int[] Order ids with tracking data which have not been imported yet.
	 */
	public static function get_pending_order_ids( $limit = 25 ) {
		return self::query_pending( max( 1, absint( $limit ) ) );
	}

	/**
	 * @param bool $force Skip the cache.
	 *
	 * @return int Number of orders with tracking data which have not been imported yet.
	 */
	public static function get_pending_count( $force = false ) {
		$count = $force ? false : get_transient( 'wc_stc_tracking_migration_pending' );

		if ( false === $count ) {
			$count = self::query_pending( 0 );

			set_transient( 'wc_stc_tracking_migration_pending', $count, DAY_IN_SECONDS );
		}

		return absint( $count );
	}

	public static function start() {
		$state = self::get_state();

		if ( 'running' === $state['status'] && self::is_queued() ) {
			return;
		}

		self::update_state(
			array(
				'status'    => 'running',
				'orders'    => 0,
				'shipments' => 0,
				'errors'    => 0,
				'started'   => time(),
				'finished'  => 0,
			)
		);

		self::queue_next();
	}

	protected static function is_queued() {
		return function_exists( 'WC' ) && WC()->queue()->get_next( self::HOOK, array(), 'woocommerce-shiptastic' );
	}

	protected static function queue_next() {
		WC()->queue()->add( self::HOOK, array(), 'woocommerce-shiptastic' );
	}

	public static function run_batch() {
		$state = self::get_state();

		if ( 'running' !== $state['status'] ) {
			return;
		}

		$order_ids = self::get_pending_order_ids( apply_filters( 'woocommerce_shiptastic_tracking_migration_batch_size', 25 ) );

		foreach ( $order_ids as $order_id ) {
			$result = self::migrate_order( $order_id );

			++$state['orders'];
			$state['shipments'] += $result['shipments'];
			$state['errors']    += $result['errors'];
		}

		if ( empty( $order_ids ) ) {
			$state['status']   = 'done';
			$state['finished'] = time();

			delete_transient( 'wc_stc_tracking_migration_pending' );
		}

		self::update_state( $state );

		if ( 'running' === $state['status'] ) {
			self::queue_next();
		}
	}

	/**
	 * A tracking number of the other plugin was synced (see TrackingPlugins, ShipmentTracking): the order counts as
	 * imported. Tracking numbers stored on the order before (e.g. prior to installing Shiptastic) are imported silently
	 * as the import would (in case items are left to ship) - the order is not offered for import any more.
	 *
	 * @param int $order_id
	 */
	public static function sync_order( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || 'yes' === $order->get_meta( self::DONE_META_KEY ) ) {
			return;
		}

		self::migrate_order( $order_id );

		delete_transient( 'wc_stc_tracking_migration_pending' );
	}

	/**
	 * @param int $order_id
	 *
	 * @return array shipments (tracking numbers imported), errors
	 */
	public static function migrate_order( $order_id ) {
		$result = array(
			'shipments' => 0,
			'errors'    => 0,
		);

		if ( ! $order = wc_get_order( $order_id ) ) {
			return $result;
		}

		$tracking_items = TrackingPlugins::get_tracking_items( $order );

		ExternalTracking::run_silently(
			function () use ( $tracking_items, $order, &$result ) {
				foreach ( $tracking_items as $tracking_item ) {
					$shipment = ShipmentTracking::transfer_tracking_to_shipment(
						$tracking_item,
						$order->get_id(),
						array(
							'source'          => 'tracking-migration',
							'include_shipped' => true,
						)
					);

					if ( is_wp_error( $shipment ) ) {
						// Orders without items left to ship (e.g. cancelled, refunded, virtual) are skipped.
						if ( 'no_open_shipment' !== $shipment->get_error_code() ) {
							++$result['errors'];
						}
					} elseif ( $shipment ) {
						++$result['shipments'];
					}
				}
			}
		);

		// Reload: shipments might have updated the order (e.g. the order status).
		if ( $order = wc_get_order( $order_id ) ) {
			$order->update_meta_data( self::DONE_META_KEY, 'yes' );
			$order->save_meta_data();
		}

		return $result;
	}
}
