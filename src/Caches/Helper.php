<?php

namespace Vendidero\Shiptastic\Caches;

use Automattic\WooCommerce\Caching\ObjectCache;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

class Helper {

	private static $disabled = array();

	private static $caches = array();

	public static function init() {
		add_action(
			'woocommerce_after_order_object_save',
			function ( $order_id ) {
				self::flush_order_cache( $order_id );
			}
		);

		add_action(
			'woocommerce_before_delete_order',
			function ( $order_id ) {
				self::flush_order_cache( $order_id );
			}
		);

		add_action( 'before_woocommerce_init', array( __CLASS__, 'register_non_persistent_groups' ) );

		/**
		 * Clear our transients together with WooCommerce's transients (WooCommerce > Status > Tools > Clear transients),
		 * executed via the admin (first hook) or the REST API/WP-CLI (second hook).
		 */
		add_action( 'woocommerce_system_status_tool_executed', array( __CLASS__, 'on_system_status_tool_executed' ) );
		add_action( 'woocommerce_rest_insert_system_status_tool', array( __CLASS__, 'on_system_status_tool_executed' ) );
		add_filter( 'woocommerce_debug_tools', array( __CLASS__, 'register_clear_transients_tool_description' ), 20 );
	}

	/**
	 * Transient prefixes of (temporary) data which is safe to delete, e.g. cached API results.
	 *
	 * @return string[]
	 */
	public static function get_clearable_transient_prefixes() {
		/**
		 * Filter the transient prefixes which are deleted by the WooCommerce clear transients tool.
		 * Do only add prefixes of cached data which is fetched again on demand (e.g. no access tokens).
		 *
		 * @param string[] $prefixes The transient name prefixes.
		 */
		return array_filter(
			(array) apply_filters(
				'woocommerce_shiptastic_clearable_transient_prefixes',
				array(
					'woocommerce_stc_pickup_',
					'woocommerce_stc_address_validation_',
				)
			)
		);
	}

	/**
	 * Delete transients (stored in the options table) by our clearable prefixes.
	 *
	 * @return int Number of deleted transients.
	 */
	public static function delete_transients() {
		global $wpdb;

		$deleted = 0;

		foreach ( self::get_clearable_transient_prefixes() as $prefix ) {
			$option_names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_' . $prefix ) . '%'
				)
			);

			// Use the transient API to clear (object) caches too.
			foreach ( $option_names as $option_name ) {
				if ( delete_transient( substr( $option_name, strlen( '_transient_' ) ) ) ) {
					++$deleted;
				}
			}

			// Orphaned timeouts.
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
				)
			);
		}

		return $deleted;
	}

	/**
	 * @param array $tool
	 *
	 * @return void
	 */
	public static function on_system_status_tool_executed( $tool ) {
		if ( is_array( $tool ) && isset( $tool['id'] ) && 'clear_transients' === $tool['id'] ) {
			self::delete_transients();
		}
	}

	public static function register_clear_transients_tool_description( $tools ) {
		if ( isset( $tools['clear_transients']['desc'] ) ) {
			$tools['clear_transients']['desc'] .= ' ' . _x( 'Includes cached Shiptastic data, e.g. pickup location searches.', 'shipments', 'shiptastic-for-woocommerce' );
		}

		return $tools;
	}

	/**
	 * We don't want to persist the order + shipments objects in cache. It should be in-memory only.
	 *
	 * @return void
	 */
	public static function register_non_persistent_groups() {
		$non_persistent_groups = array(
			self::get_cache_object( 'shipment-orders' ) ? self::get_cache_object( 'shipment-orders' )->get_object_type() : null,
			self::get_cache_object( 'shipments' ) ? self::get_cache_object( 'shipments' )->get_object_type() : null,
			self::get_cache_object( 'shipment-labels' ) ? self::get_cache_object( 'shipment-labels' )->get_object_type() : null,
		);

		$non_persistent_groups = array_filter( $non_persistent_groups );

		if ( empty( $non_persistent_groups ) ) {
			return;
		}

		wp_cache_add_non_persistent_groups( $non_persistent_groups );
	}

	public static function flush_order_cache( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}

		if ( ! is_callable( array( $order, 'get_id' ) ) ) {
			return false;
		}

		if ( $cache = self::get_cache_object( 'shipment-orders' ) ) {
			return $cache->remove( $order->get_id() );
		}

		return false;
	}

	public static function is_enabled( $type ) {
		if ( ! class_exists( '\Automattic\WooCommerce\Caching\ObjectCache' ) ) {
			return false;
		}

		$is_enabled = ! in_array( $type, self::$disabled, true );

		if ( 'shipment-orders' === $type ) {
			$is_enabled = false;

			if ( class_exists( 'Automattic\WooCommerce\Utilities\OrderUtil' ) && is_callable( array( 'Automattic\WooCommerce\Utilities\OrderUtil', 'orders_cache_usage_is_enabled' ) ) && OrderUtil::orders_cache_usage_is_enabled() ) {
				$is_enabled = true;
			}
		}

		return apply_filters( "woocommerce_shiptastic_enable_{$type}_cache", $is_enabled, $type );
	}

	public static function disable( $type ) {
		self::$disabled[] = $type;
	}

	public static function enable( $type ) {
		self::$disabled = array_diff( self::$disabled, array( $type ) );
	}

	protected static function get_types() {
		return array(
			'shipments'          => '\Vendidero\Shiptastic\Caches\ShipmentCache',
			'packagings'         => '\Vendidero\Shiptastic\Caches\PackagingCache',
			'shipment-labels'    => '\Vendidero\Shiptastic\Caches\ShipmentLabelCache',
			'shipping-providers' => '\Vendidero\Shiptastic\Caches\ShippingProviderCache',
			'shipment-orders'    => '\Vendidero\Shiptastic\Caches\ShipmentOrderCache',
		);
	}

	/**
	 * @param string $type
	 *
	 * @return false|ObjectCache
	 */
	public static function get_cache_object( $type ) {
		$types = self::get_types();

		if ( version_compare( WC()->version, '8.0.0', '<' ) ) {
			return false;
		}

		if ( ! self::is_enabled( $type ) || ! array_key_exists( $type, $types ) ) {
			return false;
		}

		if ( ! array_key_exists( $type, self::$caches ) ) {
			self::$caches[ $type ] = new $types[ $type ]();
		}

		return self::$caches[ $type ];
	}
}
