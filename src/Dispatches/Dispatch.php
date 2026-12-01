<?php

namespace Vendidero\Shiptastic\Dispatches;

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Shipment;
use WC_Data;
use WC_Data_Store;

defined( 'ABSPATH' ) || exit;

/**
 * A dispatch bundles the shipments (with labels) handed over to a shipping provider on a certain day, e.g. the
 * end-of-day close-out. Depending on the shipping provider, a dispatch may include a manifest (e.g. a USPS SCAN Form
 * listing all labels) and/or a scheduled pickup (carrier collection) of the shipments.
 *
 * Statuses:
 * - open: shipments may still be added (a pickup may already be scheduled)
 * - closed: the dispatch has been closed (e.g. the manifest has been created), no more shipments may be added
 * - cancelled: the dispatch (and its pickup) has been cancelled
 */
class Dispatch extends WC_Data {

	protected $data_store_name = 'dispatch';

	protected $object_type = 'dispatch';

	protected $cache_group = 'dispatch';

	protected $data = array(
		'shipping_provider'   => '',
		'status'              => 'open',
		'date_created'        => null,
		'date_dispatch'       => null,
		'shipment_ids'        => array(),
		'tracking_numbers'    => array(),
		'manifest_number'     => '',
		'manifest_path'       => '',
		'pickup_confirmation' => '',
		'pickup_status'       => '',
		'pickup_date'         => null,
		'pickup_location'     => '',
		'pickup_instructions' => '',
		'pickup_data'         => array(),
	);

	/**
	 * @param int|object|Dispatch $data
	 */
	public function __construct( $data = 0 ) {
		parent::__construct( $data );

		if ( $data instanceof Dispatch ) {
			$this->set_id( absint( $data->get_id() ) );
		} elseif ( is_numeric( $data ) ) {
			$this->set_id( $data );
		}

		$this->data_store = WC_Data_Store::load( $this->data_store_name );

		if ( $this->get_id() > 0 ) {
			$this->data_store->read( $this );
		}
	}

	/**
	 * @return array status => title
	 */
	public static function get_statuses() {
		return array(
			'open'      => _x( 'Open', 'shipments-dispatch-status', 'shiptastic-for-woocommerce' ),
			'closed'    => _x( 'Closed', 'shipments-dispatch-status', 'shiptastic-for-woocommerce' ),
			'cancelled' => _x( 'Cancelled', 'shipments-dispatch-status', 'shiptastic-for-woocommerce' ),
		);
	}

	public function get_general_hook_prefix() {
		return 'woocommerce_shiptastic_dispatch_';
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

	public function get_status( $context = 'view' ) {
		return $this->get_prop( 'status', $context );
	}

	public function has_status( $status ) {
		return in_array( $this->get_status(), (array) $status, true );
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
	 * The day the shipments are handed over to the shipping provider (mailing date).
	 *
	 * @return \WC_DateTime|null
	 */
	public function get_date_dispatch( $context = 'view' ) {
		return $this->get_prop( 'date_dispatch', $context );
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

	/**
	 * Tracking (label) numbers of the shipments included, keyed by shipment id.
	 *
	 * @return array
	 */
	public function get_tracking_numbers( $context = 'view' ) {
		return $this->get_prop( 'tracking_numbers', $context );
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
				'action'      => 'wc-stc-download-dispatch-manifest',
				'dispatch_id' => $this->get_id(),
			),
			wp_nonce_url( admin_url(), 'download-dispatch-manifest' )
		);
	}

	public function get_pickup_confirmation( $context = 'view' ) {
		return $this->get_prop( 'pickup_confirmation', $context );
	}

	/**
	 * @return string scheduled, cancelled or empty in case no pickup has been requested.
	 */
	public function get_pickup_status( $context = 'view' ) {
		return $this->get_prop( 'pickup_status', $context );
	}

	public function has_pickup() {
		return 'scheduled' === $this->get_pickup_status();
	}

	/**
	 * @return \WC_DateTime|null
	 */
	public function get_pickup_date( $context = 'view' ) {
		return $this->get_prop( 'pickup_date', $context );
	}

	/**
	 * Where the shipments are located for the pickup, e.g. FRONT_DOOR (provider-specific option).
	 */
	public function get_pickup_location( $context = 'view' ) {
		return $this->get_prop( 'pickup_location', $context );
	}

	public function get_pickup_instructions( $context = 'view' ) {
		return $this->get_prop( 'pickup_instructions', $context );
	}

	/**
	 * Additional (provider-specific) pickup data, e.g. an ETag required to update the pickup.
	 */
	public function get_pickup_data( $context = 'view' ) {
		return $this->get_prop( 'pickup_data', $context );
	}

	/**
	 * @return array Sender (pickup) address based on the first shipment.
	 */
	public function get_sender_address() {
		$address = array();

		foreach ( $this->get_shipments() as $shipment ) {
			$address = $shipment->get_sender_address();
			break;
		}

		return apply_filters( "{$this->get_general_hook_prefix()}sender_address", $address, $this );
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

	/*
	|--------------------------------------------------------------------------
	| Setters
	|--------------------------------------------------------------------------
	*/

	public function set_shipping_provider( $provider ) {
		$this->set_prop( 'shipping_provider', wc_clean( $provider ) );
	}

	public function set_status( $status ) {
		$status = array_key_exists( $status, self::get_statuses() ) ? $status : 'open';

		$this->set_prop( 'status', $status );
	}

	public function set_date_created( $date = null ) {
		$this->set_date_prop( 'date_created', $date );
	}

	public function set_date_dispatch( $date = null ) {
		$this->set_date_prop( 'date_dispatch', $date );
	}

	public function set_shipment_ids( $ids ) {
		$this->set_prop( 'shipment_ids', array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) ) );
	}

	public function set_tracking_numbers( $numbers ) {
		$this->set_prop( 'tracking_numbers', array_filter( array_map( 'wc_clean', (array) $numbers ) ) );
	}

	public function set_manifest_number( $number ) {
		$this->set_prop( 'manifest_number', wc_clean( $number ) );
	}

	public function set_manifest_path( $path ) {
		$this->set_prop( 'manifest_path', $path );
	}

	public function set_pickup_confirmation( $confirmation ) {
		$this->set_prop( 'pickup_confirmation', wc_clean( $confirmation ) );
	}

	public function set_pickup_status( $status ) {
		$this->set_prop( 'pickup_status', in_array( $status, array( 'scheduled', 'cancelled', '' ), true ) ? $status : '' );
	}

	public function set_pickup_date( $date = null ) {
		$this->set_date_prop( 'pickup_date', $date );
	}

	public function set_pickup_location( $location ) {
		$this->set_prop( 'pickup_location', wc_clean( $location ) );
	}

	public function set_pickup_instructions( $instructions ) {
		$this->set_prop( 'pickup_instructions', wc_clean( $instructions ) );
	}

	public function set_pickup_data( $data ) {
		$this->set_prop( 'pickup_data', (array) $data );
	}

	/**
	 * Add a shipment (incl. its tracking number) to the dispatch.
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

	public function save() {
		if ( ! $this->get_date_dispatch( 'edit' ) ) {
			$this->set_date_dispatch( time() );
		}

		return parent::save();
	}
}
