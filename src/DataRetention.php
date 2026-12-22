<?php
/**
 * Data retention for shipments: shipments (incl. linked data, e.g. items, labels, attachments and photos) created
 * before a certain period are deleted or anonymized automatically. Shipments follow WooCommerce's privacy tools:
 * they are anonymized together with their order (personal data erasure, order retention) and deleted once their order
 * is deleted.
 *
 * Shipments are purged locally only: labels are not cancelled at the shipping provider, customers are not notified
 * and orders are not re-queued for fulfillment.
 *
 * @package Vendidero/Shiptastic
 */

namespace Vendidero\Shiptastic;

defined( 'ABSPATH' ) || exit;

class DataRetention {

	const BATCH_HOOK = 'woocommerce_shiptastic_shipment_retention_batch';

	const ANONYMIZED_META_KEY = '_anonymized';

	/**
	 * Whether shipments are currently being purged (deleted or anonymized), e.g. to prevent side effects.
	 *
	 * @var int
	 */
	protected static $purging = 0;

	public static function init() {
		add_action( 'woocommerce_shiptastic_daily_cleanup', array( __CLASS__, 'schedule' ), 20 );
		add_action( self::BATCH_HOOK, array( __CLASS__, 'process_batch' ) );

		// WooCommerce privacy: anonymize shipments with their order, delete shipments of deleted orders.
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( __CLASS__, 'anonymize_order_shipments' ), 10, 1 );
		add_action( 'woocommerce_delete_order', array( __CLASS__, 'delete_order_shipments' ), 20, 1 );
		add_filter( 'woocommerce_privacy_export_order_personal_data', array( __CLASS__, 'export_order_personal_data' ), 10, 2 );

		// Log changes of the data retention settings.
		foreach ( self::get_setting_names() as $option_name ) {
			add_action( "add_option_{$option_name}", array( __CLASS__, 'on_add_setting' ), 10, 2 );
			add_action( "update_option_{$option_name}", array( __CLASS__, 'on_update_setting' ), 10, 3 );
		}

		// Fires before the option is deleted (unlike delete_option_{$option}).
		add_action( 'delete_option', array( __CLASS__, 'on_delete_setting' ), 10, 1 );
	}

	/**
	 * @param string $option_name
	 */
	public static function on_delete_setting( $option_name ) {
		if ( ! in_array( $option_name, self::get_setting_names(), true ) ) {
			return;
		}

		self::log( sprintf( 'Setting %1$s deleted (was "%2$s") by %3$s.', $option_name, self::format_setting_value( $option_name, get_option( $option_name, '' ) ), self::get_current_user_label() ) );
	}

	/**
	 * @return string[]
	 */
	protected static function get_setting_names() {
		return array(
			'woocommerce_shiptastic_shipment_retention_enable',
			'woocommerce_shiptastic_shipment_retention',
			'woocommerce_shiptastic_shipment_retention_mode',
		);
	}

	/**
	 * Logs (regardless of the debug mode) as data retention deletes data.
	 *
	 * @param string $message
	 * @param string $level
	 */
	public static function log( $message, $level = 'info' ) {
		if ( ! function_exists( 'wc_get_logger' ) || ! ( $logger = wc_get_logger() ) ) {
			return;
		}

		$logger->log( $level, $message, array( 'source' => 'wc-shiptastic-data-retention' ) );
	}

	/**
	 * @param string $option_name
	 * @param mixed  $value
	 *
	 * @return string
	 */
	protected static function format_setting_value( $option_name, $value ) {
		if ( 'woocommerce_shiptastic_shipment_retention' === $option_name ) {
			$period = function_exists( 'wc_parse_relative_date_option' ) ? wc_parse_relative_date_option( $value ) : (array) $value;

			return empty( $period['number'] ) ? 'none' : absint( $period['number'] ) . ' ' . $period['unit'];
		}

		if ( '' === $value || null === $value || false === $value ) {
			return 'none';
		}

		return is_scalar( $value ) ? (string) $value : wp_json_encode( $value );
	}

	protected static function get_current_user_label() {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : false;

		if ( $user && $user->ID > 0 ) {
			return sprintf( 'user #%1$d (%2$s)', $user->ID, $user->user_login );
		}

		return wp_doing_cron() ? 'cron' : ( defined( 'WP_CLI' ) && WP_CLI ? 'WP-CLI' : 'system' );
	}

	/**
	 * @param string $option_name
	 * @param mixed  $value
	 */
	public static function on_add_setting( $option_name, $value ) {
		self::on_update_setting( null, $value, $option_name );
	}

	/**
	 * @param mixed  $old_value
	 * @param mixed  $value
	 * @param string $option_name
	 */
	public static function on_update_setting( $old_value, $value, $option_name ) {
		$old = null === $old_value ? 'none' : self::format_setting_value( $option_name, $old_value );
		$new = self::format_setting_value( $option_name, $value );

		if ( $old === $new ) {
			return;
		}

		self::log( sprintf( 'Setting %1$s changed from "%2$s" to "%3$s" by %4$s.', $option_name, $old, $new, self::get_current_user_label() ) );

		if ( self::is_enabled() ) {
			$cutoff = self::get_cutoff_date();

			self::log( sprintf( 'Data retention is active: shipments created before %1$s (UTC) will be %2$s.', $cutoff ? $cutoff->date( 'Y-m-d H:i:s' ) : '-', 'anonymize' === self::get_retention_mode() ? 'anonymized' : 'deleted' ), 'notice' );
		} else {
			self::log( 'Data retention is inactive.' );
		}
	}

	/**
	 * @return bool
	 */
	public static function is_purging() {
		return self::$purging > 0;
	}

	/**
	 * Returns the retention period, e.g. array( 'number' => 2, 'unit' => 'years' ). An empty number disables retention.
	 *
	 * @return array
	 */
	public static function get_retention_period() {
		$period = get_option( 'woocommerce_shiptastic_shipment_retention', array() );

		return function_exists( 'wc_parse_relative_date_option' ) ? wc_parse_relative_date_option( $period ) : wp_parse_args(
			(array) $period,
			array(
				'number' => '',
				'unit'   => 'days',
			)
		);
	}

	/**
	 * @return string delete or anonymize
	 */
	public static function get_retention_mode() {
		$mode = get_option( 'woocommerce_shiptastic_shipment_retention_mode', 'delete' );

		return in_array( $mode, array( 'delete', 'anonymize' ), true ) ? $mode : 'delete';
	}

	/**
	 * Whether shipments are deleted or anonymized automatically after the retention period. Applies to the retention
	 * period only: shipments of orders anonymized or deleted by WooCommerce are handled regardless.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$period = self::get_retention_period();

		return 'yes' === get_option( 'woocommerce_shiptastic_shipment_retention_enable', 'no' ) && ! empty( $period['number'] );
	}

	/**
	 * Shipments created before this date (GMT) are purged.
	 *
	 * @return \WC_DateTime|null
	 */
	public static function get_cutoff_date() {
		if ( ! self::is_enabled() ) {
			return null;
		}

		$period = self::get_retention_period();

		try {
			$date = new \WC_DateTime( 'now', new \DateTimeZone( 'UTC' ) );
			$date->modify( sprintf( '-%d %s', absint( $period['number'] ), $period['unit'] ) );

			return $date;
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Starts purging (daily): shipments are processed in batches via Action Scheduler.
	 */
	public static function schedule() {
		if ( ! self::is_enabled() || ! function_exists( 'WC' ) || ! ( $queue = WC()->queue() ) ) {
			return;
		}

		if ( null === $queue->get_next( self::BATCH_HOOK, array(), 'woocommerce_shiptastic' ) ) {
			$queue->add( self::BATCH_HOOK, array(), 'woocommerce_shiptastic' );
		}
	}

	/**
	 * @param int $limit
	 *
	 * @return int[]
	 */
	public static function get_shipment_ids_to_purge( $limit = 25 ) {
		global $wpdb;

		$cutoff = self::get_cutoff_date();

		if ( ! $cutoff ) {
			return array();
		}

		$anonymize = 'anonymize' === self::get_retention_mode();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT shipments.shipment_id FROM {$wpdb->stc_shipments} AS shipments
				LEFT JOIN {$wpdb->stc_shipmentmeta} AS meta ON meta.stc_shipment_id = shipments.shipment_id AND meta.meta_key = %s
				WHERE shipments.shipment_date_created_gmt < %s AND ( %d = 0 OR meta.meta_id IS NULL )
				ORDER BY shipments.shipment_date_created_gmt ASC, shipments.shipment_id ASC
				LIMIT %d",
				self::ANONYMIZED_META_KEY,
				$cutoff->date( 'Y-m-d H:i:s' ),
				$anonymize ? 1 : 0,
				absint( $limit )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'absint', $ids );
	}

	/**
	 * Processes a batch of shipments and schedules the next batch in case more shipments exist.
	 */
	public static function process_batch() {
		$batch_size = max( 1, absint( apply_filters( 'woocommerce_shiptastic_shipment_retention_batch_size', 25 ) ) );
		$ids        = self::get_shipment_ids_to_purge( $batch_size );
		$mode       = self::get_retention_mode();
		$processed  = 0;

		foreach ( $ids as $shipment_id ) {
			if ( $shipment = wc_stc_get_shipment( $shipment_id ) ) {
				if ( 'anonymize' === $mode ) {
					self::anonymize_shipment( $shipment );
				} else {
					self::delete_shipment( $shipment );
				}

				++$processed;
			} else {
				// The shipment could not be loaded (e.g. unknown type): remove its data anyway.
				self::delete_shipment_data( $shipment_id );
				++$processed;
			}
		}

		if ( $processed > 0 ) {
			self::log( sprintf( '%1$d shipment(s) %2$s (#%3$s).', $processed, 'anonymize' === $mode ? 'anonymized' : 'deleted', implode( ', #', $ids ) ) );
		}

		if ( count( $ids ) >= $batch_size && function_exists( 'WC' ) && ( $queue = WC()->queue() ) ) {
			$queue->add( self::BATCH_HOOK, array(), 'woocommerce_shiptastic' );
		}
	}

	/**
	 * Deletes a shipment incl. its returns, labels (incl. files), attachments (incl. files), photos, items and meta.
	 * Labels are not cancelled at the shipping provider.
	 *
	 * @param Shipment $shipment
	 */
	public static function delete_shipment( $shipment ) {
		++self::$purging;

		try {
			/**
			 * Action that fires before a shipment is deleted due to data retention.
			 *
			 * @param Shipment $shipment The shipment.
			 *
			 * @package Vendidero/Shiptastic
			 */
			do_action( 'woocommerce_shiptastic_before_purge_shipment', $shipment );

			if ( 'simple' === $shipment->get_type() ) {
				foreach ( self::get_return_shipments( $shipment ) as $return ) {
					self::delete_shipment( $return );
				}
			}

			self::delete_labels( $shipment->get_id() );
			Receiving::delete_photo_files( $shipment );

			// Delete via data store: Shipment::delete() would cancel labels at the shipping provider.
			$shipment_id = $shipment->get_id();
			$shipment->get_data_store()->delete( $shipment, true );
			$shipment->set_id( 0 );

			self::delete_shipment_data( $shipment_id );
		} finally {
			--self::$purging;
		}
	}

	/**
	 * Removes personal data from a shipment (incl. its returns): addresses (except the country), tracking, pickup
	 * location data, tracking events, labels (incl. files), attachments (incl. files) and photos.
	 * The shipment and its items are kept, e.g. for packaging reports.
	 *
	 * @param Shipment $shipment
	 */
	public static function anonymize_shipment( $shipment ) {
		++self::$purging;

		try {
			/**
			 * Action that fires before a shipment is anonymized.
			 *
			 * @param Shipment $shipment The shipment.
			 *
			 * @package Vendidero/Shiptastic
			 */
			do_action( 'woocommerce_shiptastic_before_anonymize_shipment', $shipment );

			if ( 'simple' === $shipment->get_type() ) {
				foreach ( self::get_return_shipments( $shipment ) as $return ) {
					if ( 'yes' !== $return->get_meta( self::ANONYMIZED_META_KEY ) ) {
						self::anonymize_shipment( $return );
					}
				}
			}

			self::delete_labels( $shipment->get_id() );
			Receiving::delete_photo_files( $shipment );

			foreach ( $shipment->get_attachments() as $attachment ) {
				$attachment->delete( true );
			}

			$shipment->set_address( self::anonymize_address( $shipment->get_address( 'edit' ) ) );
			$shipment->set_billing_address( self::anonymize_address( $shipment->get_billing_address( 'edit' ) ) );

			if ( is_callable( array( $shipment, 'set_sender_address' ) ) && is_a( $shipment, '\Vendidero\Shiptastic\ReturnShipment' ) ) {
				$shipment->set_sender_address( self::anonymize_address( $shipment->get_sender_address( 'edit' ) ) );
			}

			$shipment->set_props(
				array(
					'tracking_id'                     => '',
					'tracking_url'                    => '',
					'tracking_instruction'            => '',
					'pickup_location_code'            => '',
					'pickup_location_customer_number' => '',
					'remote_status_events'            => array(),
				)
			);

			foreach ( array( '_check_photos' ) as $meta_key ) {
				$shipment->delete_meta_data( $meta_key );
			}

			$shipment->update_meta_data( self::ANONYMIZED_META_KEY, 'yes' );
			$shipment->save();

			/**
			 * Action that fires after a shipment has been anonymized.
			 *
			 * @param Shipment $shipment The shipment.
			 *
			 * @package Vendidero/Shiptastic
			 */
			do_action( 'woocommerce_shiptastic_anonymized_shipment', $shipment );
		} finally {
			--self::$purging;
		}
	}

	/**
	 * Anonymizes an address (like WooCommerce does for orders), the country is kept (e.g. for packaging reports).
	 *
	 * @param array $address
	 *
	 * @return array
	 */
	public static function anonymize_address( $address ) {
		$address = (array) $address;
		$keep    = apply_filters( 'woocommerce_shiptastic_anonymize_address_keep_fields', array( 'country' ) );

		foreach ( $address as $field => $value ) {
			if ( in_array( $field, $keep, true ) || null === $value || '' === $value || is_array( $value ) ) {
				continue;
			}

			if ( 'state' === $field ) {
				$type = 'address_state';
			} elseif ( 'email' === $field ) {
				$type = 'email';
			} elseif ( 'phone' === $field ) {
				$type = 'phone';
			} else {
				$type = 'text';
			}

			$address[ $field ] = function_exists( 'wp_privacy_anonymize_data' ) ? wp_privacy_anonymize_data( $type, $value ) : '';
		}

		return $address;
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return ReturnShipment[]
	 */
	protected static function get_return_shipments( $shipment ) {
		return wc_stc_get_shipments(
			array(
				'type'      => 'return',
				'parent_id' => $shipment->get_id(),
				'limit'     => -1,
			)
		);
	}

	/**
	 * Deletes all labels (incl. children and files) of a shipment locally, without cancelling them at the provider.
	 *
	 * @param int $shipment_id
	 */
	protected static function delete_labels( $shipment_id ) {
		global $wpdb;

		$labels = wc_stc_get_shipment_labels(
			array(
				'shipment_id' => $shipment_id,
				'limit'       => -1,
			)
		);

		// Labels which can not be loaded (e.g. of a provider which is no longer available) are returned as false.
		foreach ( array_filter( (array) $labels, 'is_object' ) as $label ) {
			self::delete_label( $label );
		}

		// Remove the rows of labels which could not be loaded.
		self::delete_label_rows( $wpdb->get_col( $wpdb->prepare( "SELECT label_id FROM {$wpdb->stc_shipment_labels} WHERE label_shipment_id = %d", $shipment_id ) ) );
	}

	/**
	 * @param Labels\Label $label
	 */
	protected static function delete_label( $label ) {
		// Delete children first: deleting a label via its data store deletes children via Label::delete().
		foreach ( $label->get_children() as $child ) {
			self::delete_label( $child );
		}

		if ( $data_store = $label->get_data_store() ) {
			$data_store->delete( $label, true );
		}
	}

	/**
	 * @param int[] $label_ids
	 */
	protected static function delete_label_rows( $label_ids ) {
		global $wpdb;

		foreach ( array_filter( array_map( 'absint', (array) $label_ids ) ) as $label_id ) {
			$wpdb->delete( $wpdb->stc_shipment_labels, array( 'label_id' => $label_id ), array( '%d' ) );
			$wpdb->delete( $wpdb->stc_shipment_labelmeta, array( 'stc_shipment_label_id' => $label_id ), array( '%d' ) );
		}
	}

	/**
	 * Removes remaining (raw) data of a shipment, e.g. in case the shipment could not be loaded.
	 *
	 * @param int $shipment_id
	 */
	protected static function delete_shipment_data( $shipment_id ) {
		global $wpdb;

		$shipment_id = absint( $shipment_id );

		if ( ! $shipment_id ) {
			return;
		}

		self::delete_labels( $shipment_id );

		$wpdb->query( $wpdb->prepare( "DELETE FROM itemmeta USING {$wpdb->stc_shipment_itemmeta} itemmeta INNER JOIN {$wpdb->stc_shipment_items} items WHERE itemmeta.stc_shipment_item_id = items.shipment_item_id AND items.shipment_id = %d", $shipment_id ) );
		$wpdb->delete( $wpdb->stc_shipment_items, array( 'shipment_id' => $shipment_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->stc_shipmentmeta, array( 'stc_shipment_id' => $shipment_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->stc_shipments, array( 'shipment_id' => $shipment_id ), array( '%d' ) );
	}

	/**
	 * @param int $order_id
	 *
	 * @return Shipment[]
	 */
	protected static function get_order_shipments( $order_id ) {
		return wc_stc_get_shipments(
			array(
				'order_id' => absint( $order_id ),
				'type'     => wc_stc_get_shipment_types(),
				'limit'    => -1,
			)
		);
	}

	/**
	 * Anonymizes the shipments of an order anonymized by WooCommerce (personal data erasure or order retention).
	 *
	 * @param \WC_Order $order
	 */
	public static function anonymize_order_shipments( $order ) {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		foreach ( self::get_order_shipments( $order->get_id() ) as $shipment ) {
			if ( 'yes' !== $shipment->get_meta( self::ANONYMIZED_META_KEY ) ) {
				self::anonymize_shipment( $shipment );
			}
		}
	}

	/**
	 * Deletes the (remaining) shipments of a deleted order, e.g. deleted by WooCommerce's order retention.
	 *
	 * @param int $order_id
	 */
	public static function delete_order_shipments( $order_id ) {
		foreach ( self::get_order_shipments( $order_id ) as $shipment ) {
			// Returns are deleted with their parent shipment.
			if ( $shipment->get_id() > 0 && wc_stc_get_shipment( $shipment->get_id() ) ) {
				self::delete_shipment( $shipment );
			}
		}
	}

	/**
	 * Adds shipment data (e.g. tracking numbers) to WooCommerce's personal data export of an order.
	 *
	 * @param array     $personal_data
	 * @param \WC_Order $order
	 *
	 * @return array
	 */
	public static function export_order_personal_data( $personal_data, $order ) {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return $personal_data;
		}

		foreach ( self::get_order_shipments( $order->get_id() ) as $shipment ) {
			$details = array_filter(
				array(
					$shipment->get_shipping_provider_title(),
					$shipment->get_tracking_id() ? sprintf( _x( 'Tracking number: %s', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_tracking_id() ) : '',
					str_replace( array( '<br/>', '<br>', '<br />' ), ', ', $shipment->get_formatted_address() ),
				)
			);

			$personal_data[] = array(
				'name'  => sprintf( _x( 'Shipment %s', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_shipment_number() ),
				'value' => wp_strip_all_tags( implode( ', ', $details ) ),
			);
		}

		return $personal_data;
	}
}
