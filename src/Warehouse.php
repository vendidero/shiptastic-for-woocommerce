<?php
/**
 * Warehouse
 *
 * @package Vendidero/Shiptastic
 * @version 1.0.0
 */
namespace Vendidero\Shiptastic;

use WC_Data;
use WC_Data_Store;
use Exception;
use WC_DateTime;

defined( 'ABSPATH' ) || exit;

/**
 * Warehouse Class.
 */
class Warehouse extends WC_Data {

	/**
	 * This is the name of this object type.
	 *
	 * @var string
	 */
	protected $object_type = 'warehouse';

	/**
	 * Contains a reference to the data store for this class.
	 *
	 * @var object
	 */
	protected $data_store_name = 'warehouse';

	/**
	 * Stores meta in cache for future reads.
	 * A group must be set to to enable caching.
	 *
	 * @var string
	 */
	protected $cache_group = 'warehouse';

	/**
	 * Stores warehouse data.
	 *
	 * @var array
	 */
	protected $data = array(
		'date_created'         => null,
		'order'                => 0,
		'type'                 => '',
		'description'          => '',
		'title'                => '',
		'name'                 => '',
		'address'              => array(),
		'zones'                => array(),
		// External fulfillment/dropship: who receives the hand-off e-mail (comma separated).
		'handoff_recipients'   => '',
		// Returns of items shipped from this warehouse go to its address (instead of your return address).
		'returns_to_warehouse' => false,
		'override_address'     => false,
		'location_schema'      => array(),
	);

	/**
	 * Get the warehouse if ID is passed, otherwise the warehouse is new and empty.
	 * This class should NOT be instantiated, but the `wc_stc_get_warehouse` function should be used.
	 *
	 * @param int|object|Warehouse $warehouse warehouse to read.
	 */
	public function __construct( $data = 0 ) {
		parent::__construct( $data );

		$db_data = null;

		if ( $data instanceof Warehouse ) {
			$this->set_id( absint( $data->get_id() ) );
		} elseif ( is_numeric( $data ) ) {
			$this->set_id( $data );
		} elseif ( ! empty( $data->warehouse_id ) ) {
			$this->set_id( absint( $data->warehouse_id ) );

			$db_data = $data;
		}

		$this->data_store = WC_Data_Store::load( $this->data_store_name );

		// If we have an ID, load the user from the DB.
		if ( $this->get_id() ) {
			try {
				$this->data_store->read( $this, $db_data );
			} catch ( Exception $e ) {
				$this->set_id( 0 );
				$this->set_object_read( true );
			}
		} else {
			$this->set_object_read( true );
		}
	}

	/**
	 * This method overwrites the base class's clone method to make it a no-op. In base class WC_Data, we are unsetting the meta_id to clone.
	 *
	 * @see WC_Abstract_Order::__clone()
	 */
	public function __clone() {}

	/**
	 * Merge changes with data and clear.
	 * Overrides WC_Data::apply_changes.
	 *
	 */
	public function apply_changes() {
		if ( function_exists( 'array_replace' ) ) {
			$this->data = array_replace( $this->data, $this->changes ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.array_replaceFound
		} else { // PHP 5.2 compatibility.
			foreach ( $this->changes as $key => $change ) {
				$this->data[ $key ] = $change;
			}
		}
		$this->changes = array();
	}

	/**
	 * Prefix for action and filter hooks on data.
	 *
	 * @return string
	 */
	protected function get_hook_prefix() {
		return $this->get_general_hook_prefix() . 'get_';
	}

	/**
	 * Prefix for action and filter hooks on data.
	 *
	 * @return string
	 */
	protected function get_general_hook_prefix() {
		return 'woocommerce_shiptastic_warehouse_';
	}

	/**
	 * Return the date this warehouse was created.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return WC_DateTime|null object if the date is set or null if there is no date.
	 */
	public function get_date_created( $context = 'view' ) {
		return $this->get_prop( 'date_created', $context );
	}

	/**
	 * Returns the warehouse order within its list.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_order( $context = 'view' ) {
		return $this->get_prop( 'order', $context );
	}

	/**
	 * Returns the warehouse type e.g. box or letter.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_type( $context = 'view' ) {
		return $this->get_prop( 'type', $context );
	}

	/**
	 * Returns the warehouse description.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_description( $context = 'view' ) {
		return $this->get_prop( 'description', $context );
	}

	public function get_title( $context = 'view' ) {
		return $this->get_prop( 'title', $context );
	}

	public function get_name( $context = 'view' ) {
		return $this->get_prop( 'name', $context );
	}

	/**
	 * Set the date this warehouse was created.
	 *
	 * @param  string|integer|null $date UTC timestamp, or ISO 8601 DateTime. If the DateTime string has no timezone or offset, WordPress site timezone will be assumed. Null if their is no date.
	 */
	public function set_date_created( $date = null ) {
		$this->set_date_prop( 'date_created', $date );
	}

	/**
	 * Set warehouse order.
	 *
	 * @param integer $order The order.
	 */
	public function set_order( $order ) {
		$this->set_prop( 'order', absint( $order ) );
	}

	/**
	 * Set warehouse type
	 *
	 * @param string $type The type.
	 */
	public function set_type( $type ) {
		$this->set_prop( 'type', $type );
	}

	/**
	 * Set warehouse title
	 *
	 * @param string $tile The title.
	 */
	public function set_title( $title ) {
		$this->set_prop( 'title', $title );
	}

	/**
	 * Set warehouse name
	 *
	 * @param string $name The name.
	 */
	public function set_name( $name ) {
		$this->set_prop( 'name', $name );
	}

	/**
	 * Set warehouse description
	 *
	 * @param string $description The description.
	 */
	public function set_description( $description ) {
		$this->set_prop( 'description', $description );
	}

	/**
	 * Warehouse groups were removed (each warehouse is a location of its own), kept for compatibility.
	 *
	 * @return bool
	 */
	public function is_group() {
		return false;
	}

	/**
	 * Whether this is the default warehouse: it holds the product stock not assigned to other warehouses and ships
	 * everything without a warehouse (location `''`).
	 *
	 * @return bool
	 */
	public function is_default() {
		$default = \Vendidero\Shiptastic\Warehouse\Helper::get_default_warehouse();

		return $default && $default->get_name() === $this->get_name();
	}

	/**
	 * The location (key) of shipments/packages from this warehouse: its name, an empty string for the default warehouse.
	 *
	 * @return string
	 */
	public function get_location_name() {
		return $this->is_default() ? '' : $this->get_name();
	}

	/**
	 * Compatibility: each warehouse is its own location.
	 *
	 * @return Warehouse
	 */
	public function get_location() {
		return $this;
	}

	/**
	 * Whether your own team fulfills shipments from this warehouse (fulfillment queue/app, pick lists, storage
	 * locations). External fulfillment and dropship warehouses are handed off instead, see Warehouse\Handoff.
	 *
	 * @return bool
	 */
	public function is_internal() {
		/**
		 * Filter whether a warehouse is fulfilled internally.
		 *
		 * @param bool $is_internal
		 * @param Warehouse $warehouse
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (bool) apply_filters( "{$this->get_general_hook_prefix()}is_internal", ! in_array( $this->get_type(), array( 'external', 'dropship' ), true ), $this );
	}

	/**
	 * Whether returns of items shipped from this warehouse go to it (its custom address), see Warehouse\Returns.
	 *
	 * @param string $context
	 *
	 * @return bool
	 */
	public function get_returns_to_warehouse( $context = 'view' ) {
		return (bool) $this->get_prop( 'returns_to_warehouse', $context );
	}

	public function set_returns_to_warehouse( $returns_to_warehouse ) {
		$this->set_prop( 'returns_to_warehouse', wc_string_to_bool( $returns_to_warehouse ) );
	}

	/**
	 * @return bool
	 */
	public function is_dropship() {
		return 'dropship' === $this->get_type();
	}

	/**
	 * @param string $context
	 *
	 * @return string Comma separated e-mail addresses.
	 */
	public function get_handoff_recipients( $context = 'view' ) {
		return (string) $this->get_prop( 'handoff_recipients', $context );
	}

	public function set_handoff_recipients( $recipients ) {
		$recipients = array_filter( array_map( 'trim', explode( ',', (string) $recipients ) ), 'is_email' );

		$this->set_prop( 'handoff_recipients', implode( ', ', array_map( 'sanitize_email', $recipients ) ) );
	}

	/**
	 * Shipping zones (ids) the warehouse ships to. Empty: all zones.
	 *
	 * @param string $context
	 *
	 * @return int[]
	 */
	public function get_zones( $context = 'view' ) {
		$zones = array_values( array_map( 'absint', (array) $this->get_prop( 'zones', $context ) ) );

		// Zones deleted meanwhile do not count (all deleted: all zones).
		if ( 'view' === $context && ! empty( $zones ) && ( $existing = self::get_existing_zone_ids() ) ) {
			$zones = array_values( array_intersect( $zones, $existing ) );
		}

		return $zones;
	}

	/**
	 * @return int[] Ids of the existing shipping zones incl. 0 (locations not covered by other zones).
	 */
	protected static function get_existing_zone_ids() {
		static $cache = array();

		$version = class_exists( 'WC_Cache_Helper' ) ? \WC_Cache_Helper::get_transient_version( 'shipping' ) : '';

		if ( ! isset( $cache[ $version ] ) ) {
			$ids = array( 0 );

			if ( class_exists( 'WC_Data_Store' ) ) {
				try {
					foreach ( \WC_Data_Store::load( 'shipping-zone' )->get_zones() as $zone ) {
						$ids[] = absint( $zone->zone_id );
					}
				} catch ( \Exception $e ) {
					$ids = array();
				}
			}

			$cache = array( $version => $ids );
		}

		return empty( $cache[ $version ] ) ? array() : $cache[ $version ];
	}

	public function set_zones( $zones ) {
		$zones = is_array( $zones ) ? $zones : ( '' === $zones || null === $zones ? array() : array( $zones ) );
		$zones = array_filter(
			$zones,
			function ( $zone ) {
				return '' !== $zone && null !== $zone && is_numeric( $zone );
			}
		);

		$this->set_prop( 'zones', array_values( array_unique( array_map( 'absint', $zones ) ) ) );
	}

	/**
	 * Whether the warehouse ships to a shipping zone (zone 0 = "Locations not covered by your other zones").
	 *
	 * @param int|null $zone_id Null: unknown destination (every warehouse serves it).
	 *
	 * @return bool
	 */
	public function serves_zone( $zone_id ) {
		$zones = $this->get_zones();

		return empty( $zones ) || is_null( $zone_id ) || in_array( absint( $zone_id ), $zones, true );
	}

	/**
	 * Returns the raw warehouse address.
	 *
	 * @param string $context
	 *
	 * @return array
	 */
	public function get_address( $context = 'view' ) {
		return (array) $this->get_prop( 'address', $context );
	}

	public function set_address( $address ) {
		$address = array_filter( array_map( 'wc_clean', (array) $address ) );

		$this->set_prop( 'address', array_intersect_key( $address, array_flip( self::get_address_props() ) ) );
	}

	public function get_address_prop( $prop, $context = 'view' ) {
		$address = $this->get_address( $context );

		return array_key_exists( $prop, $address ) ? $address[ $prop ] : '';
	}

	public static function get_address_props() {
		return array( 'company', 'first_name', 'last_name', 'address_1', 'address_2', 'postcode', 'city', 'country', 'phone', 'email' );
	}

	/**
	 * Raw storage location schema data, see `Warehouse\LocationSchema`. Only warehouses (not groups) have a schema.
	 *
	 * @param string $context
	 *
	 * @return array
	 */
	public function get_location_schema( $context = 'view' ) {
		return (array) $this->get_prop( 'location_schema', $context );
	}

	public function set_location_schema( $schema ) {
		$this->set_prop( 'location_schema', \Vendidero\Shiptastic\Warehouse\LocationSchema::sanitize( $schema ) );
	}

	/**
	 * @return \Vendidero\Shiptastic\Warehouse\LocationSchema
	 */
	public function get_location_schema_instance() {
		return new \Vendidero\Shiptastic\Warehouse\LocationSchema( $this->get_location_schema() );
	}

	/**
	 * Converts a storage location code within this warehouse into a sortable pick sequence.
	 *
	 * @param string $code
	 *
	 * @return string
	 */
	public function get_pick_sequence( $code ) {
		return $this->get_location_schema_instance()->get_pick_sequence( $code );
	}

	/**
	 * @param string $code
	 *
	 * @return true|\WP_Error
	 */
	public function validate_location_code( $code ) {
		return $this->get_location_schema_instance()->validate( $code );
	}

	/**
	 * Whether the warehouse overrides the (shipper) address.
	 *
	 * @param string $context
	 *
	 * @return bool
	 */
	public function get_override_address( $context = 'view' ) {
		return $this->get_prop( 'override_address', $context );
	}

	public function set_override_address( $override ) {
		$this->set_prop( 'override_address', wc_string_to_bool( $override ) );
	}

	/**
	 * Whether a custom (sender) address is used for this warehouse, the shipper address otherwise.
	 *
	 * @return bool
	 */
	public function has_address() {
		return true === $this->get_override_address() && '' !== $this->get_address_prop( 'address_1' ) && '' !== $this->get_address_prop( 'country' );
	}

	/**
	 * Returns the formatted sender address used for shipments from this location,
	 * in the same format as `wc_stc_get_shipment_setting_address_fields()`.
	 * Falls back to the shipper address in case the location does not override the address.
	 *
	 * @return array
	 */
	public function get_sender_address() {
		$shipper = wc_stc_get_shipment_setting_address_fields( 'shipper' );

		if ( ! $this->has_address() ) {
			return $shipper;
		}

		$address = array_merge(
			$shipper,
			array_fill_keys( self::get_address_props(), '' ),
			$this->get_address()
		);

		$country_state      = wc_format_country_state_string( $address['country'] );
		$address['country'] = $country_state['country'];
		$address['state']   = $country_state['state'];

		$split                    = wc_stc_split_shipment_street( $address['address_1'] );
		$address['street']        = $split['street'];
		$address['street_number'] = $split['number'];
		$address['full_name']     = trim( sprintf( _x( '%1$s %2$s', 'full name', 'shiptastic-for-woocommerce' ), $address['first_name'], $address['last_name'] ) );

		/**
		 * Filter to adjust the sender address of a warehouse.
		 *
		 * @param array     $address The address.
		 * @param Warehouse $warehouse The warehouse.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( "{$this->get_general_hook_prefix()}sender_address", $address, $this );
	}
}
