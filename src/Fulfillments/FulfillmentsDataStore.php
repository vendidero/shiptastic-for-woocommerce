<?php

namespace Vendidero\Shiptastic\Fulfillments;

use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment as WooFulfillment;
use Vendidero\Shiptastic\SimpleShipment;

defined( 'ABSPATH' ) || exit;

/**
 * Fulfillments data store of WooCommerce: fulfillments of orders are (simple) Shiptastic shipments. WooCommerce's
 * fulfillment objects of orders (e.g. created by the "Mark as fulfilled" bulk action, auto-fulfilling downloads or
 * other extensions) are stored as shipments, their id is the shipment id. Fulfillments of other entities are stored
 * by WooCommerce (inherited).
 *
 * Disable via the filter `woocommerce_shiptastic_fulfillments_use_shipments_data_store` (see Helper).
 */
class FulfillmentsDataStore extends \Automattic\WooCommerce\Admin\Features\Fulfillments\DataStore\FulfillmentsDataStore {

	/**
	 * Fulfillment fields stored as meta data by WooCommerce, stored as shipment props: meta key => (negative) meta id.
	 */
	const MAPPED_META = array(
		'_items'             => -1,
		'_tracking_number'   => -2,
		'_tracking_url'      => -3,
		'_shipment_provider' => -4,
		'_provider_name'     => -5,
		'_shipping_option'   => -6,
		'_date_fulfilled'    => -7,
	);

	/**
	 * Whether WooCommerce's own storage is used (e.g. while importing the fulfillments stored by WooCommerce before).
	 *
	 * @var bool
	 */
	protected static $use_core_storage = false;

	/**
	 * Shipments (wrapped) of the fulfillment objects being saved: fulfillment id => Fulfillment.
	 *
	 * @var Fulfillment[]
	 */
	protected $wrappers = array();

	/**
	 * Runs a callback with WooCommerce's storage of fulfillments, e.g. to read the fulfillments stored by WooCommerce.
	 *
	 * @param callable $callback
	 *
	 * @return mixed The callback's result.
	 */
	public static function with_core_storage( $callback ) {
		$previous               = self::$use_core_storage;
		self::$use_core_storage = true;

		try {
			return call_user_func( $callback );
		} finally {
			self::$use_core_storage = $previous;
		}
	}

	/**
	 * @param \WC_Data $data
	 *
	 * @return bool Whether the object is a fulfillment of an order stored as shipment.
	 */
	protected function is_shipment_fulfillment( $data ) {
		if ( self::$use_core_storage || ! is_a( $data, WooFulfillment::class ) || is_a( $data, Fulfillment::class ) ) {
			return false;
		}

		$entity_type = $data->get_entity_type();

		// Objects only known by id (read) belong to orders.
		return empty( $entity_type ) || \WC_Order::class === $entity_type;
	}

	/**
	 * @param WooFulfillment $data
	 *
	 * @return Fulfillment|null
	 */
	protected function get_wrapper( $data ) {
		$id = $data->get_id();

		if ( $id && isset( $this->wrappers[ $id ] ) ) {
			return $this->wrappers[ $id ];
		}

		$shipment = $id ? wc_stc_get_shipment( $id ) : false;

		if ( ! $shipment || 'simple' !== $shipment->get_type() ) {
			return null;
		}

		$wrapper = new Fulfillment( $shipment );

		if ( $id ) {
			$this->wrappers[ $id ] = $wrapper;
		}

		return $wrapper;
	}

	/**
	 * @param WooFulfillment $data
	 *
	 * @return array order item id => quantity
	 */
	protected static function get_item_quantities( $data ) {
		$items = array();

		foreach ( (array) $data->get_items() as $item ) {
			$item = (array) $item;

			if ( ! empty( $item['item_id'] ) ) {
				$items[ absint( $item['item_id'] ) ] = ( isset( $items[ absint( $item['item_id'] ) ] ) ? $items[ absint( $item['item_id'] ) ] : 0 ) + absint( isset( $item['qty'] ) ? $item['qty'] : 1 );
			}
		}

		return $items;
	}

	/**
	 * Creates the shipment of an order's fulfillment: the items not shipped yet (of the fulfillment's items).
	 *
	 * @param WooFulfillment $data
	 */
	public function create( &$data ): void {
		if ( ! $this->is_shipment_fulfillment( $data ) ) {
			parent::create( $data );
			return;
		}

		if ( ! $data->get_entity_id() || ! wc_get_order( absint( $data->get_entity_id() ) ) ) {
			throw new \Exception( esc_html_x( 'Invalid entity ID.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$data->set_date_updated( current_time( 'mysql' ) );
		$data = apply_filters( 'woocommerce_fulfillment_before_create', $data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$is_fulfill_action = $data->get_is_fulfilled();

		if ( $is_fulfill_action ) {
			$data->set_date_fulfilled( current_time( 'mysql' ) );
			$data = apply_filters( 'woocommerce_fulfillment_before_fulfill', $data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		}

		$wrapper = new Fulfillment( new SimpleShipment() );
		$wrapper->set_entity_id( (string) $data->get_entity_id() );
		$wrapper->sync();
		$wrapper->sync_items( self::get_item_quantities( $data ) );

		// Nothing left to ship (e.g. all items are part of shipments already): no shipment is created.
		if ( empty( $wrapper->get_items() ) ) {
			$data->set_object_read( true );
			return;
		}

		$wrapper->set_status( $data->get_status() );
		$wrapper->save();

		$data->set_id( $wrapper->get_id() );
		$this->wrappers[ $wrapper->get_id() ] = $wrapper;

		// Tracking, provider etc. (meta data of the fulfillment, items are limited to the ones left to ship).
		$data->save_meta_data();
		$wrapper->save();

		$this->read_into( $data, $wrapper );
		unset( $this->wrappers[ $wrapper->get_id() ] );

		if ( ! doing_action( 'woocommerce_fulfillment_after_create' ) ) {
			do_action( 'woocommerce_fulfillment_after_create', $data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		}

		if ( $is_fulfill_action && ! doing_action( 'woocommerce_fulfillment_after_fulfill' ) ) {
			do_action( 'woocommerce_fulfillment_after_fulfill', $data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		}
	}

	/**
	 * @param WooFulfillment $data
	 */
	public function read( &$data ): void {
		if ( ! $this->is_shipment_fulfillment( $data ) ) {
			parent::read( $data );
			return;
		}

		$wrapper = $this->get_wrapper( $data );

		if ( ! $wrapper ) {
			throw new \Exception( esc_html_x( 'Fulfillment not found.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$this->read_into( $data, $wrapper );
		unset( $this->wrappers[ $wrapper->get_id() ] );
	}

	/**
	 * Sets the props and meta data of a fulfillment object from its shipment.
	 *
	 * @param WooFulfillment $data
	 * @param Fulfillment    $wrapper
	 */
	protected function read_into( &$data, $wrapper ) {
		$data->set_props_from_storage(
			array(
				'entity_type'  => \WC_Order::class,
				'entity_id'    => (string) $wrapper->get_entity_id(),
				'status'       => $wrapper->get_status(),
				'is_fulfilled' => $wrapper->get_is_fulfilled(),
				'date_updated' => $wrapper->get_date_updated() ? $wrapper->get_date_updated() : null,
				'date_deleted' => null,
			)
		);
		$data->set_id( $wrapper->get_id() );

		$this->wrappers[ $wrapper->get_id() ] = $wrapper;
		$data->read_meta_data( true );

		$data->set_object_read( true );
		$data->apply_changes();
	}

	/**
	 * @param WooFulfillment $data
	 */
	public function update( &$data ): void {
		if ( ! $this->is_shipment_fulfillment( $data ) ) {
			parent::update( $data );
			return;
		}

		$wrapper = $this->get_wrapper( $data );

		if ( ! $wrapper ) {
			throw new \Exception( esc_html_x( 'Failed to update fulfillment.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$data = apply_filters( 'woocommerce_fulfillment_before_update', $data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$is_fulfill_action = false;

		if ( $data->get_is_fulfilled() && ! $wrapper->get_is_fulfilled() ) {
			$is_fulfill_action = true;
			$data->set_date_fulfilled( current_time( 'mysql' ) );
			$data = apply_filters( 'woocommerce_fulfillment_before_fulfill', $data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		}

		$changes         = $data->get_changes();
		$previous_status = $data->get_data()['status'] ?? 'unfulfilled';

		$wrapper->set_status( $data->get_status() );
		$data->save_meta_data();
		$wrapper->save();

		$this->read_into( $data, $wrapper );
		unset( $this->wrappers[ $wrapper->get_id() ] );

		if ( ! doing_action( 'woocommerce_fulfillment_after_update' ) ) {
			do_action( 'woocommerce_fulfillment_after_update', $data, $changes, $previous_status ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		}

		if ( $is_fulfill_action && ! doing_action( 'woocommerce_fulfillment_after_fulfill' ) ) {
			do_action( 'woocommerce_fulfillment_after_fulfill', $data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		}
	}

	/**
	 * Deletes the shipment.
	 *
	 * @param WooFulfillment $data
	 * @param array          $args
	 */
	public function delete( &$data, $args = array() ): void {
		if ( ! $this->is_shipment_fulfillment( $data ) ) {
			parent::delete( $data, $args );
			return;
		}

		$wrapper = $this->get_wrapper( $data );

		if ( ! $wrapper ) {
			return;
		}

		$data = apply_filters( 'woocommerce_fulfillment_before_delete', $data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$wrapper->delete( true );
		unset( $this->wrappers[ $wrapper->get_id() ] );

		$data->set_date_deleted( current_time( 'mysql' ) );
		$data->apply_changes();
		$data->set_object_read( true );

		if ( ! doing_action( 'woocommerce_fulfillment_after_delete' ) ) {
			do_action( 'woocommerce_fulfillment_after_delete', $data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		}

		$data = new WooFulfillment();
	}

	/**
	 * The meta data of the shipment: the fulfillment fields (items, tracking, provider etc.) and the shipment's own
	 * meta data.
	 *
	 * @param WooFulfillment $data
	 *
	 * @return array
	 */
	public function read_meta( &$data ): array {
		if ( ! $this->is_shipment_fulfillment( $data ) ) {
			return parent::read_meta( $data );
		}

		$wrapper = $this->get_wrapper( $data );
		$meta    = array();

		if ( ! $wrapper ) {
			return $meta;
		}

		foreach ( $wrapper->get_raw_meta_data() as $entry ) {
			$entry = (array) $entry;

			if ( ! isset( $entry['key'] ) || ! isset( self::MAPPED_META[ $entry['key'] ] ) ) {
				continue;
			}

			// Empty values are not stored (e.g. no tracking number yet).
			if ( '' === $entry['value'] || null === $entry['value'] || array() === $entry['value'] ) {
				continue;
			}

			$meta[] = (object) array(
				'meta_id'    => self::MAPPED_META[ $entry['key'] ],
				'meta_key'   => $entry['key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $entry['value'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			);
		}

		foreach ( $wrapper->get_shipment()->get_meta_data() as $entry ) {
			if ( isset( self::MAPPED_META[ $entry->key ] ) ) {
				continue;
			}

			$meta[] = (object) array(
				'meta_id'    => $entry->id,
				'meta_key'   => $entry->key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $entry->value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			);
		}

		return $meta;
	}

	/**
	 * @param WooFulfillment $data
	 * @param \stdClass      $meta key, value
	 *
	 * @return int The meta id (negative for the fulfillment fields).
	 */
	public function add_meta( &$data, $meta ): int {
		if ( ! $this->is_shipment_fulfillment( $data ) ) {
			return parent::add_meta( $data, $meta );
		}

		return $this->set_meta( $data, $meta->key, $meta->value );
	}

	/**
	 * @param WooFulfillment $data
	 * @param \stdClass      $meta id, key, value
	 *
	 * @return int
	 */
	public function update_meta( &$data, $meta ): int {
		if ( ! $this->is_shipment_fulfillment( $data ) ) {
			return parent::update_meta( $data, $meta );
		}

		return $this->set_meta( $data, $meta->key, $meta->value );
	}

	/**
	 * @param WooFulfillment $data
	 * @param \stdClass      $meta id, key
	 */
	public function delete_meta( &$data, $meta ): void {
		if ( ! $this->is_shipment_fulfillment( $data ) ) {
			parent::delete_meta( $data, $meta );
			return;
		}

		$wrapper = $this->get_wrapper( $data );

		if ( ! $wrapper ) {
			return;
		}

		if ( isset( self::MAPPED_META[ $meta->key ] ) ) {
			$this->set_mapped_meta( $wrapper, $meta->key, null );
		} else {
			$wrapper->get_shipment()->delete_meta_data( $meta->key );
		}
	}

	/**
	 * Stores a meta value of a fulfillment within its shipment (saved with the shipment).
	 *
	 * @param WooFulfillment $data
	 * @param string         $key
	 * @param mixed          $value
	 *
	 * @return int
	 */
	protected function set_meta( &$data, $key, $value ) {
		$wrapper = $this->get_wrapper( $data );

		if ( ! $wrapper ) {
			return 0;
		}

		if ( isset( self::MAPPED_META[ $key ] ) ) {
			$this->set_mapped_meta( $wrapper, $key, $value );

			return self::MAPPED_META[ $key ];
		}

		// Updated by key: the shipment's meta id is not known before it is saved.
		$wrapper->get_shipment()->update_meta_data( $key, $value );

		return 0;
	}

	/**
	 * @param Fulfillment $wrapper
	 * @param string      $key
	 * @param mixed       $value null to remove the value.
	 */
	protected function set_mapped_meta( $wrapper, $key, $value ) {
		switch ( $key ) {
			case '_items':
				$wrapper->set_items( is_array( $value ) ? $value : array() );
				break;
			case '_tracking_number':
				$wrapper->set_tracking_number( is_scalar( $value ) ? (string) $value : '' );
				break;
			case '_tracking_url':
				$wrapper->set_tracking_url( is_scalar( $value ) ? (string) $value : '' );
				break;
			case '_shipment_provider':
				$wrapper->set_shipment_provider( is_scalar( $value ) ? (string) $value : '' );
				break;
			case '_provider_name':
				$wrapper->set_provider_name( is_scalar( $value ) ? (string) $value : '' );
				break;
			case '_shipping_option':
				$wrapper->set_shipping_option( is_scalar( $value ) ? (string) $value : '' );
				break;
			case '_date_fulfilled':
				$wrapper->set_date_fulfilled( is_scalar( $value ) ? (string) $value : '' );
				break;
		}
	}

	/**
	 * @param string $entity_type
	 * @param string $entity_id
	 * @param bool $with_deleted
	 *
	 * @return WooFulfillment[] The shipments of an order (as WooCommerce fulfillment objects).
	 */
	public function read_fulfillments( string $entity_type, string $entity_id, bool $with_deleted = false ): array {
		if ( self::$use_core_storage || \WC_Order::class !== $entity_type ) {
			return parent::read_fulfillments( $entity_type, $entity_id, $with_deleted );
		}

		$fulfillments = array();

		if ( ! absint( $entity_id ) ) {
			return $fulfillments;
		}

		$order_id = absint( $entity_id );
		$primed   = \Vendidero\Shiptastic\Orders\Factory::get_primed_shipment_ids( $order_id );

		/*
		 * Shipments loaded for several orders at once (e.g. the orders list): no query. The primed ids are cleared once a
		 * shipment of the order is saved.
		 */
		if ( is_array( $primed ) ) {
			$shipments = array_values(
				array_filter(
					array_map( 'wc_stc_get_shipment', $primed ),
					function ( $shipment ) {
						return $shipment && 'simple' === $shipment->get_type();
					}
				)
			);
		} else {
			$shipments = wc_stc_get_shipments(
				array(
					'order_id' => $order_id,
					'type'     => 'simple',
					'limit'    => -1,
					'orderby'  => 'date_created',
					'order'    => 'ASC',
				)
			);
		}

		// The items of all shipments at once (instead of per shipment).
		\Vendidero\Shiptastic\ShipmentFactory::prime_caches(
			$shipments,
			array(
				'attachments' => false,
				'labels'      => false,
				'orders'      => false,
			)
		);

		foreach ( $shipments as $shipment ) {
			/*
			 * WooCommerce's own fulfillment objects (read from the shipment via this data store): extensions get the same
			 * object as when loading a fulfillment by id, saving it runs through update() incl. WooCommerce's hooks.
			 */
			try {
				$fulfillment = new WooFulfillment( $shipment->get_id() );
			} catch ( \Exception $e ) {
				continue;
			}

			if ( $fulfillment->get_id() > 0 ) {
				$fulfillments[] = $fulfillment;
			}
		}

		return $fulfillments;
	}
}
