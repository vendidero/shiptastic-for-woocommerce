<?php

namespace Vendidero\Shiptastic\DataStores;

use Vendidero\Shiptastic\Package;
use WC_Data_Store_WP;
use WC_Object_Data_Store_Interface;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Dispatch data store: stored in the woocommerce_stc_dispatches (+ meta) table.
 */
class Dispatch extends WC_Data_Store_WP implements WC_Object_Data_Store_Interface {

	protected $core_props = array(
		'shipping_provider',
		'status',
		'date_created',
		'date_dispatch',
	);

	/**
	 * Data stored in meta keys, but not considered "meta" for a dispatch.
	 *
	 * @var array
	 */
	protected $internal_meta_keys = array(
		'_shipment_ids',
		'_tracking_numbers',
		'_manifest_number',
		'_manifest_path',
		'_pickup_confirmation',
		'_pickup_status',
		'_pickup_date',
		'_pickup_location',
		'_pickup_instructions',
		'_pickup_data',
	);

	protected $meta_type = 'stc_dispatch';

	/**
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 */
	public function create( &$dispatch ) {
		global $wpdb;

		$dispatch->set_date_created( time() );

		$wpdb->insert(
			$wpdb->stc_dispatches,
			array(
				'dispatch_shipping_provider' => $dispatch->get_shipping_provider( 'edit' ),
				'dispatch_status'            => $dispatch->get_status( 'edit' ),
				'dispatch_date_created'      => $this->get_date_value( $dispatch->get_date_created( 'edit' ) ),
				'dispatch_date_created_gmt'  => $this->get_date_value( $dispatch->get_date_created( 'edit' ), true ),
				'dispatch_date'              => $this->get_date_value( $dispatch->get_date_dispatch( 'edit' ) ),
				'dispatch_date_gmt'          => $this->get_date_value( $dispatch->get_date_dispatch( 'edit' ), true ),
			)
		);

		$dispatch_id = $wpdb->insert_id;

		if ( $dispatch_id ) {
			$dispatch->set_id( $dispatch_id );

			$this->save_dispatch_data( $dispatch );

			$dispatch->save_meta_data();
			$dispatch->apply_changes();

			do_action( 'woocommerce_shiptastic_new_dispatch', $dispatch_id, $dispatch );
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
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 */
	public function update( &$dispatch ) {
		global $wpdb;

		$changed_props = array_keys( $dispatch->get_changes() );
		$data          = array();

		foreach ( $changed_props as $prop ) {
			if ( ! in_array( $prop, $this->core_props, true ) ) {
				continue;
			}

			switch ( $prop ) {
				case 'date_created':
					$data['dispatch_date_created']     = $this->get_date_value( $dispatch->get_date_created( 'edit' ) );
					$data['dispatch_date_created_gmt'] = $this->get_date_value( $dispatch->get_date_created( 'edit' ), true );
					break;
				case 'date_dispatch':
					$data['dispatch_date']     = $this->get_date_value( $dispatch->get_date_dispatch( 'edit' ) );
					$data['dispatch_date_gmt'] = $this->get_date_value( $dispatch->get_date_dispatch( 'edit' ), true );
					break;
				default:
					$data[ 'dispatch_' . $prop ] = $dispatch->{'get_' . $prop}( 'edit' );
					break;
			}
		}

		if ( ! empty( $data ) ) {
			$wpdb->update( $wpdb->stc_dispatches, $data, array( 'dispatch_id' => $dispatch->get_id() ) );
		}

		$this->save_dispatch_data( $dispatch );

		$dispatch->save_meta_data();
		$dispatch->apply_changes();

		wp_cache_delete( $dispatch->get_id(), $this->meta_type . '_meta' );

		do_action( 'woocommerce_shiptastic_dispatch_updated', $dispatch->get_id(), $dispatch );
	}

	/**
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 * @param array $args
	 */
	public function delete( &$dispatch, $args = array() ) {
		global $wpdb;

		$wpdb->delete( $wpdb->stc_dispatches, array( 'dispatch_id' => $dispatch->get_id() ), array( '%d' ) );
		$wpdb->delete( $wpdb->stc_dispatchmeta, array( 'stc_dispatch_id' => $dispatch->get_id() ), array( '%d' ) );

		wp_cache_delete( $dispatch->get_id(), $this->meta_type . '_meta' );

		do_action( 'woocommerce_shiptastic_dispatch_deleted', $dispatch->get_id(), $dispatch );
	}

	/**
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 *
	 * @throws Exception
	 */
	public function read( &$dispatch ) {
		global $wpdb;

		$data = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->stc_dispatches} WHERE dispatch_id = %d LIMIT 1",
				$dispatch->get_id()
			)
		);

		if ( ! $data ) {
			throw new Exception( esc_html_x( 'Invalid dispatch.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$dispatch->set_props(
			array(
				'shipping_provider' => $data->dispatch_shipping_provider,
				'status'            => $data->dispatch_status,
				'date_created'      => Package::is_valid_mysql_date( $data->dispatch_date_created_gmt ) ? wc_string_to_timestamp( $data->dispatch_date_created_gmt ) : null,
				'date_dispatch'     => Package::is_valid_mysql_date( $data->dispatch_date_gmt ) ? wc_string_to_timestamp( $data->dispatch_date_gmt ) : null,
			)
		);

		$this->read_dispatch_data( $dispatch );

		$dispatch->read_meta_data();
		$dispatch->set_object_read( true );

		do_action( 'woocommerce_shiptastic_dispatch_loaded', $dispatch );
	}

	/**
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 */
	protected function read_dispatch_data( &$dispatch ) {
		$props = array();

		foreach ( $this->internal_meta_keys as $meta_key ) {
			$value = get_metadata( $this->meta_type, $dispatch->get_id(), $meta_key, true );
			$prop  = substr( $meta_key, 1 );

			if ( 'pickup_date' === $prop ) {
				$value = ! empty( $value ) ? absint( $value ) : null;
			}

			$props[ $prop ] = $value;
		}

		$dispatch->set_props( $props );
	}

	/**
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 */
	protected function save_dispatch_data( &$dispatch ) {
		$changes = $dispatch->get_changes();

		foreach ( $this->internal_meta_keys as $meta_key ) {
			$prop = substr( $meta_key, 1 );

			if ( ! array_key_exists( $prop, $changes ) && $dispatch->get_object_read() ) {
				continue;
			}

			$value = $dispatch->{"get_{$prop}"}( 'edit' );

			if ( 'pickup_date' === $prop ) {
				$value = $value ? $value->getTimestamp() : '';
			}

			if ( '' === $value || array() === $value || null === $value ) {
				delete_metadata( $this->meta_type, $dispatch->get_id(), $meta_key );
			} else {
				update_metadata( $this->meta_type, $dispatch->get_id(), $meta_key, $value );
			}
		}
	}

	/**
	 * @param array $args shipping_provider, status, limit, offset, orderby (date_dispatch|date_created|id), order, date_dispatch (Y-m-d, local date)
	 *
	 * @return int[]
	 */
	public function query( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'shipping_provider' => '',
				'status'            => '',
				'date_dispatch'     => '',
				'limit'             => 20,
				'offset'            => 0,
				'orderby'           => 'id',
				'order'             => 'DESC',
				'count'             => false,
			)
		);

		$where = array( '1=1' );

		if ( ! empty( $args['shipping_provider'] ) ) {
			$where[] = $wpdb->prepare( 'dispatch_shipping_provider = %s', $args['shipping_provider'] );
		}

		if ( ! empty( $args['status'] ) ) {
			$statuses = array_map( 'esc_sql', (array) $args['status'] );
			$where[]  = "dispatch_status IN ('" . implode( "','", $statuses ) . "')";
		}

		if ( ! empty( $args['date_dispatch'] ) ) {
			$where[] = $wpdb->prepare( 'DATE(dispatch_date) = %s', $args['date_dispatch'] );
		}

		$where = implode( ' AND ', $where );

		if ( $args['count'] ) {
			return (int) $wpdb->get_var( "SELECT COUNT(dispatch_id) FROM {$wpdb->stc_dispatches} WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$orderby = in_array( $args['orderby'], array( 'date_dispatch', 'date_created', 'id' ), true ) ? $args['orderby'] : 'id';
		$orderby = 'date_dispatch' === $orderby ? 'dispatch_date_gmt' : ( 'date_created' === $orderby ? 'dispatch_date_created_gmt' : 'dispatch_id' );
		$order   = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';

		return array_map(
			'absint',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT dispatch_id FROM {$wpdb->stc_dispatches} WHERE {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					absint( $args['limit'] ),
					absint( $args['offset'] )
				)
			)
		);
	}
}
