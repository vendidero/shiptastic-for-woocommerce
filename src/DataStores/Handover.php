<?php

namespace Vendidero\Shiptastic\DataStores;

use Vendidero\Shiptastic\Package;
use WC_Data_Store_WP;
use WC_Object_Data_Store_Interface;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Handover data store: stored in the woocommerce_stc_handovers (+ meta) table.
 */
class Handover extends WC_Data_Store_WP implements WC_Object_Data_Store_Interface {

	protected $core_props = array(
		'shipping_provider',
		'location',
		'address_key',
		'method',
		'status',
		'date_created',
		'date_handover',
		'date_closed',
	);

	/**
	 * Data stored in meta keys, but not considered "meta" for a handover.
	 *
	 * @var array
	 */
	protected $internal_meta_keys = array(
		'_shipment_ids',
		'_tracking_numbers',
		'_address',
		'_manifest_number',
		'_manifest_path',
		'_pickup_status',
		'_pickup_confirmation',
		'_pickup_location',
		'_pickup_instructions',
		'_pickup_ready_time',
		'_pickup_close_time',
		'_pickup_data',
	);

	protected $meta_type = 'stc_handover';

	/**
	 * Date props => column prefix.
	 *
	 * @var array
	 */
	protected $date_columns = array(
		'date_created'  => 'handover_date_created',
		'date_handover' => 'handover_date',
		'date_closed'   => 'handover_date_closed',
	);

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 */
	public function create( &$handover ) {
		global $wpdb;

		$handover->set_date_created( time() );

		$data = array(
			'handover_shipping_provider' => $handover->get_shipping_provider( 'edit' ),
			'handover_location'          => $handover->get_location( 'edit' ),
			'handover_address_key'       => $handover->get_address_key( 'edit' ),
			'handover_method'            => $handover->get_method( 'edit' ),
			'handover_status'            => $handover->get_status( 'edit' ),
		);

		foreach ( $this->date_columns as $prop => $column ) {
			$data[ $column ]          = $this->get_date_value( $handover->{"get_{$prop}"}( 'edit' ) );
			$data[ $column . '_gmt' ] = $this->get_date_value( $handover->{"get_{$prop}"}( 'edit' ), true );
		}

		$wpdb->insert( $wpdb->stc_handovers, $data );

		$handover_id = $wpdb->insert_id;

		if ( $handover_id ) {
			$handover->set_id( $handover_id );

			$this->save_handover_data( $handover, true );

			$handover->save_meta_data();
			$handover->apply_changes();

			do_action( 'woocommerce_shiptastic_new_handover', $handover_id, $handover );
		}
	}

	/**
	 * @param \WC_DateTime|null $date
	 * @param bool $gmt
	 *
	 * @return string|null
	 */
	protected function get_date_value( $date, $gmt = false ) {
		if ( ! $date ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', $gmt ? $date->getTimestamp() : $date->getOffsetTimestamp() );
	}

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 */
	public function update( &$handover ) {
		global $wpdb;

		$changed_props = array_keys( $handover->get_changes() );
		$data          = array();

		foreach ( $changed_props as $prop ) {
			if ( ! in_array( $prop, $this->core_props, true ) ) {
				continue;
			}

			if ( array_key_exists( $prop, $this->date_columns ) ) {
				$column                   = $this->date_columns[ $prop ];
				$data[ $column ]          = $this->get_date_value( $handover->{"get_{$prop}"}( 'edit' ) );
				$data[ $column . '_gmt' ] = $this->get_date_value( $handover->{"get_{$prop}"}( 'edit' ), true );
			} else {
				$data[ 'handover_' . $prop ] = $handover->{'get_' . $prop}( 'edit' );
			}
		}

		if ( ! empty( $data ) ) {
			$wpdb->update( $wpdb->stc_handovers, $data, array( 'handover_id' => $handover->get_id() ) );
		}

		$this->save_handover_data( $handover );

		$handover->save_meta_data();
		$handover->apply_changes();

		wp_cache_delete( $handover->get_id(), $this->meta_type . '_meta' );

		do_action( 'woocommerce_shiptastic_handover_updated', $handover->get_id(), $handover );
	}

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 * @param array $args
	 */
	public function delete( &$handover, $args = array() ) {
		global $wpdb;

		$wpdb->delete( $wpdb->stc_handovers, array( 'handover_id' => $handover->get_id() ), array( '%d' ) );
		$wpdb->delete( $wpdb->stc_handovermeta, array( 'stc_handover_id' => $handover->get_id() ), array( '%d' ) );

		wp_cache_delete( $handover->get_id(), $this->meta_type . '_meta' );

		do_action( 'woocommerce_shiptastic_handover_deleted', $handover->get_id(), $handover );
	}

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 *
	 * @throws Exception
	 */
	public function read( &$handover ) {
		global $wpdb;

		$data = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->stc_handovers} WHERE handover_id = %d LIMIT 1",
				$handover->get_id()
			)
		);

		if ( ! $data ) {
			throw new Exception( esc_html_x( 'Invalid handover.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$props = array(
			'shipping_provider' => $data->handover_shipping_provider,
			'location'          => $data->handover_location,
			'address_key'       => $data->handover_address_key,
			'method'            => $data->handover_method,
			'status'            => $data->handover_status,
		);

		foreach ( $this->date_columns as $prop => $column ) {
			$gmt            = $data->{$column . '_gmt'};
			$props[ $prop ] = Package::is_valid_mysql_date( $gmt ) ? wc_string_to_timestamp( $gmt ) : null;
		}

		$handover->set_props( $props );

		$this->read_handover_data( $handover );

		$handover->read_meta_data();
		$handover->set_object_read( true );

		do_action( 'woocommerce_shiptastic_handover_loaded', $handover );
	}

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 */
	protected function read_handover_data( &$handover ) {
		$props = array();

		foreach ( $this->internal_meta_keys as $meta_key ) {
			$props[ substr( $meta_key, 1 ) ] = get_metadata( $this->meta_type, $handover->get_id(), $meta_key, true );
		}

		$handover->set_props( $props );
	}

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 * @param bool $force Save all props (e.g. on create).
	 */
	protected function save_handover_data( &$handover, $force = false ) {
		$changes = $handover->get_changes();

		foreach ( $this->internal_meta_keys as $meta_key ) {
			$prop = substr( $meta_key, 1 );

			if ( ! $force && ! array_key_exists( $prop, $changes ) ) {
				continue;
			}

			$value = $handover->{"get_{$prop}"}( 'edit' );

			if ( '' === $value || array() === $value || null === $value ) {
				delete_metadata( $this->meta_type, $handover->get_id(), $meta_key );
			} else {
				update_metadata( $this->meta_type, $handover->get_id(), $meta_key, $value );
			}
		}
	}

	/**
	 * @param array $args shipping_provider, location (null = any), address_key (null = any), method, status, date_handover (Y-m-d, local),
	 *                    date_before (Y-m-d, local, exclusive), pickup_confirmation, limit, offset,
	 *                    orderby (date_handover|date_created|id|status|shipping_provider|method), order, count
	 *
	 * @return int[]|int
	 */
	public function query( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'shipping_provider'   => '',
				'location'            => null,
				'address_key'         => null,
				'method'              => '',
				'status'              => '',
				'date_handover'       => '',
				'date_before'         => '',
				'pickup_confirmation' => '',
				'limit'               => 20,
				'offset'              => 0,
				'orderby'             => 'id',
				'order'               => 'DESC',
				'count'               => false,
			)
		);

		$join  = '';
		$where = array( '1=1' );

		if ( ! empty( $args['shipping_provider'] ) ) {
			$providers = array_map( 'esc_sql', (array) $args['shipping_provider'] );
			$where[]   = "handover_shipping_provider IN ('" . implode( "','", $providers ) . "')";
		}

		if ( ! is_null( $args['location'] ) ) {
			$where[] = $wpdb->prepare( 'handover_location = %s', $args['location'] );
		}

		if ( ! is_null( $args['address_key'] ) ) {
			$where[] = $wpdb->prepare( 'handover_address_key = %s', $args['address_key'] );
		}

		if ( ! empty( $args['method'] ) ) {
			$methods = array_map( 'esc_sql', (array) $args['method'] );
			$where[] = "handover_method IN ('" . implode( "','", $methods ) . "')";
		}

		if ( ! empty( $args['status'] ) ) {
			$statuses = array_map( 'esc_sql', (array) $args['status'] );
			$where[]  = "handover_status IN ('" . implode( "','", $statuses ) . "')";
		}

		if ( ! empty( $args['date_handover'] ) ) {
			$where[] = $wpdb->prepare( 'DATE(handover_date) = %s', $args['date_handover'] );
		}

		if ( ! empty( $args['date_before'] ) ) {
			$where[] = $wpdb->prepare( 'DATE(handover_date) < %s', $args['date_before'] );
		}

		if ( ! empty( $args['pickup_confirmation'] ) ) {
			$join   .= " INNER JOIN {$wpdb->stc_handovermeta} AS confirmation_meta ON confirmation_meta.stc_handover_id = handover_id AND confirmation_meta.meta_key = '_pickup_confirmation'";
			$where[] = $wpdb->prepare( 'confirmation_meta.meta_value = %s', $args['pickup_confirmation'] );
		}

		$where = implode( ' AND ', $where );

		if ( $args['count'] ) {
			return (int) $wpdb->get_var( "SELECT COUNT(handover_id) FROM {$wpdb->stc_handovers}{$join} WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$orderby_columns = array(
			'date_handover'     => 'handover_date_gmt',
			'date_created'      => 'handover_date_created_gmt',
			'id'                => 'handover_id',
			'status'            => 'handover_status',
			'shipping_provider' => 'handover_shipping_provider',
			'method'            => 'handover_method',
		);

		$orderby = array_key_exists( $args['orderby'], $orderby_columns ) ? $orderby_columns[ $args['orderby'] ] : 'handover_id';
		$order   = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';

		return array_map(
			'absint',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT handover_id FROM {$wpdb->stc_handovers}{$join} WHERE {$where} ORDER BY {$orderby} {$order}, handover_id {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					absint( $args['limit'] ),
					absint( $args['offset'] )
				)
			)
		);
	}
}
