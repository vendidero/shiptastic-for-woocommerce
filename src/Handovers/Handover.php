<?php

namespace Vendidero\Shiptastic\Handovers;

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Shipment;
use WC_Data;
use WC_Data_Store;

defined( 'ABSPATH' ) || exit;

/**
 * A handover bundles the shipments (with labels) handed over to a shipping provider at one address (warehouse) on one
 * day. Depending on the method, the parcels are collected by a booked pickup, collected regularly (contract) or
 * dropped off. A handover may include a pickup booking and/or a manifest (carrier close-out, e.g. a USPS SCAN Form).
 *
 * Statuses:
 * - open: shipments may still be added (a pickup may be booked already)
 * - closed: the handover has been closed (e.g. the manifest has been created), no more shipments may be added
 */
class Handover extends WC_Data {

	protected $data_store_name = 'handover';

	protected $object_type = 'handover';

	protected $cache_group = 'handover';

	protected $data = array(
		'shipping_provider'   => '',
		'location'            => '',
		'address_key'         => '',
		'method'              => 'regular',
		'status'              => 'open',
		'date_created'        => null,
		'date_handover'       => null,
		'date_closed'         => null,
		'shipment_ids'        => array(),
		'tracking_numbers'    => array(),
		'address'             => array(),
		'manifest_number'     => '',
		'manifest_path'       => '',
		'pickup_status'       => '',
		'pickup_confirmation' => '',
		'pickup_location'     => '',
		'pickup_instructions' => '',
		'pickup_ready_time'   => '',
		'pickup_close_time'   => '',
		'pickup_data'         => array(),
	);

	/**
	 * @param int|object|Handover $data
	 */
	public function __construct( $data = 0 ) {
		parent::__construct( $data );

		if ( $data instanceof Handover ) {
			$this->set_id( absint( $data->get_id() ) );
		} elseif ( is_numeric( $data ) ) {
			$this->set_id( $data );
		}

		$this->data_store = WC_Data_Store::load( $this->data_store_name );

		if ( $this->get_id() > 0 ) {
			$this->data_store->read( $this );
		} else {
			/**
			 * Track changes of new handovers - otherwise props set after creating the handover (e.g. the status
			 * while closing a handover within the same request) are not persisted.
			 */
			$this->set_object_read( true );
		}
	}

	/**
	 * @return array status => title
	 */
	public static function get_statuses() {
		return array(
			'open'   => _x( 'Open', 'shipments-handover-status', 'shiptastic-for-woocommerce' ),
			'closed' => _x( 'Closed', 'shipments-handover-status', 'shiptastic-for-woocommerce' ),
		);
	}

	/**
	 * @return array method => title
	 */
	public static function get_methods() {
		return array(
			'booked'   => _x( 'Booked pickup', 'shipments-handover-method', 'shiptastic-for-woocommerce' ),
			'regular'  => _x( 'Regular pickup', 'shipments-handover-method', 'shiptastic-for-woocommerce' ),
			'drop_off' => _x( 'Drop-off', 'shipments-handover-method', 'shiptastic-for-woocommerce' ),
		);
	}

	public function get_general_hook_prefix() {
		return 'woocommerce_shiptastic_handover_';
	}

	protected function get_hook_prefix() {
		return $this->get_general_hook_prefix() . 'get_';
	}

	/*
	|--------------------------------------------------------------------------
	| Getters
	|--------------------------------------------------------------------------
	*/

	public function get_shipping_provider( $context = 'view' ) {
		return $this->get_prop( 'shipping_provider', $context );
	}

	/**
	 * @return \Vendidero\Shiptastic\ShippingProvider\Auto|false
	 */
	public function get_shipping_provider_instance() {
		$provider = wc_stc_get_shipping_provider( $this->get_shipping_provider() );

		return is_a( $provider, '\Vendidero\Shiptastic\ShippingProvider\Auto' ) ? $provider : false;
	}

	public function get_shipping_provider_title() {
		$provider = $this->get_shipping_provider_instance();

		return $provider ? $provider->get_title() : $this->get_shipping_provider();
	}

	/**
	 * @return string The warehouse name (shipment location) in case all shipments belong to the same warehouse, empty
	 *                for the default warehouse or several warehouses sharing the address.
	 */
	public function get_location( $context = 'view' ) {
		return $this->get_prop( 'location', $context );
	}

	/**
	 * Handovers are bundled per address the parcels are handed over at (not per warehouse): warehouses sharing an
	 * address share their handovers.
	 *
	 * @return string Hash of the (normalized) handover address.
	 */
	public function get_address_key( $context = 'view' ) {
		return $this->get_prop( 'address_key', $context );
	}

	/**
	 * @param array $address
	 *
	 * @return string
	 */
	public static function get_address_key_for( $address ) {
		$address = (array) $address;
		$parts   = array();

		foreach ( array( 'address_1', 'address_2', 'postcode', 'city', 'country' ) as $field ) {
			$value   = isset( $address[ $field ] ) ? (string) $address[ $field ] : '';
			$parts[] = preg_replace( '/[^a-z0-9]/', '', remove_accents( wc_strtolower( $value ) ) );
		}

		return md5( implode( '|', $parts ) );
	}

	/**
	 * @return string booked, regular or drop_off
	 */
	public function get_method( $context = 'view' ) {
		return $this->get_prop( 'method', $context );
	}

	public function get_method_title() {
		$methods = self::get_methods();

		return isset( $methods[ $this->get_method() ] ) ? $methods[ $this->get_method() ] : $this->get_method();
	}

	public function is_booked_method() {
		return 'booked' === $this->get_method();
	}

	public function get_status( $context = 'view' ) {
		return $this->get_prop( 'status', $context );
	}

	public function has_status( $status ) {
		return in_array( $this->get_status(), (array) $status, true );
	}

	public function is_open() {
		return $this->has_status( 'open' );
	}

	public function get_status_title() {
		$statuses = self::get_statuses();

		return isset( $statuses[ $this->get_status() ] ) ? $statuses[ $this->get_status() ] : $this->get_status();
	}

	/**
	 * @return \WC_DateTime|null
	 */
	public function get_date_created( $context = 'view' ) {
		return $this->get_prop( 'date_created', $context );
	}

	/**
	 * The day the shipments are handed over to the shipping provider (also the pickup date).
	 *
	 * @return \WC_DateTime|null
	 */
	public function get_date_handover( $context = 'view' ) {
		return $this->get_prop( 'date_handover', $context );
	}

	/**
	 * @return string Y-m-d (site timezone) or an empty string.
	 */
	public function get_handover_day() {
		return $this->get_date_handover() ? $this->get_date_handover()->date_i18n( 'Y-m-d' ) : '';
	}

	public function is_past() {
		$day = $this->get_handover_day();

		return '' !== $day && $day < ( new \WC_DateTime( 'now', wp_timezone() ) )->format( 'Y-m-d' );
	}

	/**
	 * @return \WC_DateTime|null
	 */
	public function get_date_closed( $context = 'view' ) {
		return $this->get_prop( 'date_closed', $context );
	}

	/**
	 * @return int[]
	 */
	public function get_shipment_ids( $context = 'view' ) {
		return $this->get_prop( 'shipment_ids', $context );
	}

	/**
	 * @return Shipment[]
	 */
	public function get_shipments() {
		return array_values( array_filter( array_map( 'wc_stc_get_shipment', $this->get_shipment_ids() ) ) );
	}

	public function has_shipment( $shipment_id ) {
		return in_array( absint( $shipment_id ), $this->get_shipment_ids(), true );
	}

	public function get_shipment_count() {
		return count( $this->get_shipment_ids() );
	}

	/**
	 * Tracking (label) numbers of the shipments included, keyed by shipment id.
	 *
	 * @return array
	 */
	public function get_tracking_numbers( $context = 'view' ) {
		return $this->get_prop( 'tracking_numbers', $context );
	}

	/**
	 * The address the shipments are handed over at (sender address of the first shipment).
	 *
	 * @return array
	 */
	public function get_address( $context = 'view' ) {
		$address = $this->get_prop( 'address', $context );

		if ( 'view' === $context ) {
			$address = wp_parse_args(
				(array) $address,
				array(
					'company'    => '',
					'first_name' => '',
					'last_name'  => '',
					'address_1'  => '',
					'address_2'  => '',
					'postcode'   => '',
					'city'       => '',
					'country'    => '',
					'state'      => '',
					'email'      => '',
					'phone'      => '',
				)
			);
		}

		return $address;
	}

	public function get_formatted_address( $separator = ', ' ) {
		$address = $this->get_address();
		$parts   = array_filter(
			array(
				$address['company'],
				$address['address_1'],
				trim( $address['postcode'] . ' ' . $address['city'] ),
			)
		);

		return implode( $separator, $parts );
	}

	/**
	 * @return float Total weight of the shipments (labels) in kg.
	 */
	public function get_total_weight() {
		$weight = 0.0;

		foreach ( $this->get_shipments() as $shipment ) {
			if ( $label = $shipment->get_label() ) {
				$weight += (float) $label->get_weight();
			} else {
				$weight += (float) wc_get_weight( (float) $shipment->get_total_weight(), 'kg', $shipment->get_weight_unit() );
			}
		}

		return $weight;
	}

	public function get_manifest_number( $context = 'view' ) {
		return $this->get_prop( 'manifest_number', $context );
	}

	public function get_manifest_path( $context = 'view' ) {
		return $this->get_prop( 'manifest_path', $context );
	}

	public function has_manifest() {
		return '' !== $this->get_manifest_number() || '' !== $this->get_manifest_path();
	}

	/**
	 * @return string|false The absolute path to the manifest file (e.g. the SCAN Form PDF).
	 */
	public function get_manifest_file() {
		if ( ! $path = $this->get_manifest_path() ) {
			return false;
		}

		$file = Package::get_file_by_path( $path );

		return $file && file_exists( $file ) ? $file : false;
	}

	public function get_manifest_download_url() {
		if ( ! $this->get_manifest_file() ) {
			return '';
		}

		return add_query_arg(
			array(
				'action'      => 'wc-stc-download-handover-manifest',
				'handover_id' => $this->get_id(),
			),
			wp_nonce_url( admin_url(), 'download-handover-manifest' )
		);
	}

	/**
	 * @return string scheduled, cancelled or empty in case no pickup has been booked.
	 */
	public function get_pickup_status( $context = 'view' ) {
		return $this->get_prop( 'pickup_status', $context );
	}

	public function has_pickup() {
		return 'scheduled' === $this->get_pickup_status();
	}

	public function get_pickup_confirmation( $context = 'view' ) {
		return $this->get_prop( 'pickup_confirmation', $context );
	}

	/**
	 * Where the parcels are located for the pickup (provider-specific option, e.g. FRONT_DOOR).
	 */
	public function get_pickup_location( $context = 'view' ) {
		return $this->get_prop( 'pickup_location', $context );
	}

	public function get_pickup_location_title() {
		$provider = $this->get_shipping_provider_instance();
		$options  = $provider ? $provider->get_pickup_location_options() : array();

		return isset( $options[ $this->get_pickup_location() ] ) ? $options[ $this->get_pickup_location() ] : $this->get_pickup_location();
	}

	public function get_pickup_instructions( $context = 'view' ) {
		return $this->get_prop( 'pickup_instructions', $context );
	}

	/**
	 * @return string H:i (site timezone) from which the parcels are ready for the pickup.
	 */
	public function get_pickup_ready_time( $context = 'view' ) {
		$time = $this->get_prop( 'pickup_ready_time', $context );

		if ( 'view' === $context && '' === $time && ( $provider = $this->get_shipping_provider_instance() ) ) {
			$time = $provider->get_handover_ready_time();
		}

		return $time;
	}

	/**
	 * @return string H:i (site timezone) until which the parcels may be collected.
	 */
	public function get_pickup_close_time( $context = 'view' ) {
		$time = $this->get_prop( 'pickup_close_time', $context );

		if ( 'view' === $context && '' === $time && ( $provider = $this->get_shipping_provider_instance() ) ) {
			$time = $provider->get_handover_close_time();
		}

		return $time;
	}

	/**
	 * @return \WC_DateTime|null The pickup date (the handover day) at a certain time (H:i).
	 */
	public function get_pickup_datetime( $time = '' ) {
		if ( ! $date = $this->get_date_handover() ) {
			return null;
		}

		$time     = '' === $time ? $this->get_pickup_ready_time() : $time;
		$parts    = explode( ':', $time );
		$datetime = new \WC_DateTime( $date->date_i18n( 'Y-m-d' ) . ' 00:00:00', wp_timezone() );
		$datetime->setTime( absint( $parts[0] ), isset( $parts[1] ) ? absint( $parts[1] ) : 0 );

		return $datetime;
	}

	/**
	 * Additional (provider-specific) pickup data, e.g. an ETag required to update the pickup.
	 */
	public function get_pickup_data( $context = 'view' ) {
		return $this->get_prop( 'pickup_data', $context );
	}

	/*
	|--------------------------------------------------------------------------
	| Setters
	|--------------------------------------------------------------------------
	*/

	public function set_shipping_provider( $provider ) {
		$this->set_prop( 'shipping_provider', wc_clean( $provider ) );
	}

	public function set_location( $location ) {
		$this->set_prop( 'location', wc_clean( $location ) );
	}

	public function set_address_key( $key ) {
		$this->set_prop( 'address_key', wc_clean( $key ) );
	}

	public function set_method( $method ) {
		$method = array_key_exists( $method, self::get_methods() ) ? $method : 'regular';

		$this->set_prop( 'method', $method );
	}

	public function set_status( $status ) {
		$status = array_key_exists( $status, self::get_statuses() ) ? $status : 'open';

		$this->set_prop( 'status', $status );
	}

	public function set_date_created( $date = null ) {
		$this->set_date_prop( 'date_created', $date );
	}

	public function set_date_handover( $date = null ) {
		$this->set_date_prop( 'date_handover', $date );
	}

	public function set_date_closed( $date = null ) {
		$this->set_date_prop( 'date_closed', $date );
	}

	public function set_shipment_ids( $ids ) {
		$this->set_prop( 'shipment_ids', array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) ) );
	}

	public function set_tracking_numbers( $numbers ) {
		$this->set_prop( 'tracking_numbers', array_filter( array_map( 'wc_clean', (array) $numbers ) ) );
	}

	public function set_address( $address ) {
		$this->set_prop( 'address', array_filter( array_map( 'wc_clean', (array) $address ) ) );

		if ( $this->get_object_read() ) {
			$this->set_address_key( self::get_address_key_for( $address ) );
		}
	}

	public function set_manifest_number( $number ) {
		$this->set_prop( 'manifest_number', wc_clean( $number ) );
	}

	public function set_manifest_path( $path ) {
		$this->set_prop( 'manifest_path', $path );
	}

	public function set_pickup_status( $status ) {
		$this->set_prop( 'pickup_status', in_array( $status, array( 'scheduled', 'cancelled' ), true ) ? $status : '' );
	}

	public function set_pickup_confirmation( $confirmation ) {
		$this->set_prop( 'pickup_confirmation', wc_clean( $confirmation ) );
	}

	public function set_pickup_location( $location ) {
		$this->set_prop( 'pickup_location', wc_clean( $location ) );
	}

	public function set_pickup_instructions( $instructions ) {
		$this->set_prop( 'pickup_instructions', wc_clean( $instructions ) );
	}

	public function set_pickup_ready_time( $time ) {
		$this->set_prop( 'pickup_ready_time', preg_match( '/^\d{2}:\d{2}$/', (string) $time ) ? $time : '' );
	}

	public function set_pickup_close_time( $time ) {
		$this->set_prop( 'pickup_close_time', preg_match( '/^\d{2}:\d{2}$/', (string) $time ) ? $time : '' );
	}

	public function set_pickup_data( $data ) {
		$this->set_prop( 'pickup_data', (array) $data );
	}

	/**
	 * Add a shipment (incl. its tracking number) to the handover.
	 *
	 * @param Shipment $shipment
	 */
	public function add_shipment( $shipment ) {
		$ids     = $this->get_shipment_ids();
		$numbers = $this->get_tracking_numbers();

		if ( ! in_array( $shipment->get_id(), $ids, true ) ) {
			$ids[] = $shipment->get_id();
		}

		if ( $shipment->get_tracking_id() ) {
			$numbers[ $shipment->get_id() ] = $shipment->get_tracking_id();
		}

		if ( empty( $this->get_address( 'edit' ) ) ) {
			$this->set_address( $shipment->get_sender_address() );
		}

		/**
		 * Shipments of several warehouses sharing the address: the handover does not belong to a single warehouse.
		 */
		if ( empty( $ids ) || array( $shipment->get_id() ) === $ids ) {
			$this->set_location( $shipment->get_location() );
		} elseif ( $this->get_location() !== $shipment->get_location() ) {
			$this->set_location( '' );
		}

		$this->set_shipment_ids( $ids );
		$this->set_tracking_numbers( $numbers );
	}

	/**
	 * @param Shipment|int $shipment
	 */
	public function remove_shipment( $shipment ) {
		$shipment_id = is_numeric( $shipment ) ? absint( $shipment ) : $shipment->get_id();
		$numbers     = $this->get_tracking_numbers();

		unset( $numbers[ $shipment_id ] );

		$this->set_shipment_ids( array_diff( $this->get_shipment_ids(), array( $shipment_id ) ) );
		$this->set_tracking_numbers( $numbers );
	}

	/**
	 * Store the manifest document (e.g. the SCAN Form PDF).
	 *
	 * @param string $stream
	 * @param string $file_format
	 *
	 * @return bool
	 */
	public function upload_manifest_file( $stream, $file_format = 'pdf' ) {
		$filename = sanitize_file_name( 'manifest-' . $this->get_shipping_provider() . '-' . $this->get_id() . '.' . $file_format );
		$path     = wc_shiptastic_upload_data( $filename, $stream );

		if ( is_wp_error( $path ) ) {
			return false;
		}

		$this->set_manifest_path( $path );

		return true;
	}

	public function get_title() {
		$title = sprintf( _x( '%1$s handover #%2$d', 'shipments', 'shiptastic-for-woocommerce' ), $this->get_shipping_provider_title(), $this->get_id() );

		return apply_filters( "{$this->get_general_hook_prefix()}title", $title, $this );
	}
}
