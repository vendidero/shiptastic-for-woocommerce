<?php

namespace Vendidero\Shiptastic\Handovers;

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\ShipmentError;
use Vendidero\Shiptastic\ShippingProvider\Auto;

defined( 'ABSPATH' ) || exit;

/**
 * Handovers: shipments (with labels) are bundled per shipping provider, location (warehouse) and day. A handover may
 * include a booked pickup (carrier collection) and/or a manifest (carrier close-out) - depending on the provider.
 */
class Helper {

	const SHIPMENT_META_KEY = '_handover_id';

	public static function init() {
		add_action( 'woocommerce_shiptastic_shipment_created_label', array( __CLASS__, 'on_label_created' ), 30, 2 );
		add_action( 'woocommerce_shiptastic_shipment_deleted_label', array( __CLASS__, 'on_delete_label' ), 10, 1 );

		add_action( 'init', array( __CLASS__, 'setup_housekeeping' ), 20 );
		add_action( 'woocommerce_shiptastic_handover_housekeeping', array( __CLASS__, 'run_housekeeping' ) );

		if ( is_admin() ) {
			Admin::init();

			add_action( 'admin_post_woocommerce_stc_handover', array( __CLASS__, 'handle_admin_action' ) );
			add_action( 'admin_init', array( __CLASS__, 'download_manifest' ) );
			add_action( 'admin_notices', array( __CLASS__, 'output_notices' ) );

			add_filter( 'woocommerce_shiptastic_shipments_table_bulk_actions', array( __CLASS__, 'register_bulk_action' ), 10, 1 );
			add_filter( 'woocommerce_shiptastic_bulk_action', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );

			// Shipments table: filter by handover (linked from the handovers table).
			add_filter( 'woocommerce_shiptastic_shipments_table_query_args', array( __CLASS__, 'filter_shipments_table' ), 10, 1 );
			add_action( 'woocommerce_shiptastic_shipments_table_filters', array( __CLASS__, 'render_shipments_table_filter' ), 10, 1 );
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Queries
	|--------------------------------------------------------------------------
	*/

	/**
	 * @param int $handover_id
	 *
	 * @return Handover|false
	 */
	public static function get_handover( $handover_id ) {
		try {
			$handover = new Handover( absint( $handover_id ) );

			return $handover->get_id() > 0 ? $handover : false;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * @param array $args See DataStores\Handover::query()
	 *
	 * @return Handover[]
	 */
	public static function get_handovers( $args = array() ) {
		$data_store = \WC_Data_Store::load( 'handover' );

		return array_values( array_filter( array_map( array( __CLASS__, 'get_handover' ), $data_store->query( $args ) ) ) );
	}

	public static function count_handovers( $args = array() ) {
		$data_store = \WC_Data_Store::load( 'handover' );

		return $data_store->query( array_merge( $args, array( 'count' => true ) ) );
	}

	/**
	 * @return Auto[] Activated shipping providers supporting handovers.
	 */
	public static function get_providers() {
		$providers = array();

		foreach ( wc_stc_get_shipping_providers() as $provider ) {
			if ( is_a( $provider, '\Vendidero\Shiptastic\ShippingProvider\Auto' ) && $provider->is_activated() && is_callable( array( $provider, 'supports_handovers' ) ) && $provider->supports_handovers() ) {
				$providers[ $provider->get_name() ] = $provider;
			}
		}

		return $providers;
	}

	/**
	 * @param Auto|string $provider
	 *
	 * @return Auto|false
	 */
	public static function get_provider( $provider ) {
		if ( is_string( $provider ) ) {
			$provider = wc_stc_get_shipping_provider( $provider );
		}

		return is_a( $provider, '\Vendidero\Shiptastic\ShippingProvider\Auto' ) && is_callable( array( $provider, 'supports_handovers' ) ) && $provider->supports_handovers() ? $provider : false;
	}

	/**
	 * The open handover of a provider at an address for a certain day. Handovers are bundled per address the parcels
	 * are handed over at - warehouses sharing an address (e.g. without an address of their own) share the handover.
	 *
	 * @param Auto|string $provider
	 * @param Shipment|array $shipment_or_address The shipment (its sender address and warehouse) or an address.
	 * @param bool $create Create a new handover in case none is open.
	 * @param \WC_DateTime|null $date The handover day, defaults to the provider's next handover date.
	 *
	 * @return Handover|false
	 */
	public static function get_current_handover( $provider, $shipment_or_address = array(), $create = true, $date = null ) {
		if ( ! $provider = self::get_provider( $provider ) ) {
			return false;
		}

		$date = $date ? $date : $provider->get_next_handover_date();

		if ( ! $date ) {
			return false;
		}

		if ( is_a( $shipment_or_address, '\Vendidero\Shiptastic\Shipment' ) ) {
			$address  = $shipment_or_address->get_sender_address();
			$location = $shipment_or_address->get_location();
		} else {
			$address  = empty( $shipment_or_address ) ? $provider->get_shipper_address_data() : (array) $shipment_or_address;
			$location = '';
		}

		$handovers = self::get_handovers(
			array(
				'shipping_provider' => $provider->get_name(),
				'address_key'       => Handover::get_address_key_for( $address ),
				'status'            => 'open',
				'date_handover'     => $date->date_i18n( 'Y-m-d' ),
				'limit'             => 1,
			)
		);

		if ( ! empty( $handovers ) ) {
			return $handovers[0];
		}

		if ( ! $create ) {
			return false;
		}

		/**
		 * An open handover of a past day (nothing handed over, e.g. no collection on that day): moves to this day instead of
		 * creating another one.
		 */
		foreach ( self::get_handovers(
			array(
				'shipping_provider' => $provider->get_name(),
				'address_key'       => Handover::get_address_key_for( $address ),
				'status'            => 'open',
				'date_before'       => $date->date_i18n( 'Y-m-d' ),
				'limit'             => 1,
				'orderby'           => 'date_handover',
				'order'             => 'DESC',
			)
		) as $past ) {
			if ( self::can_carry_over( $past ) && ( $carried = self::carry_over( $past, $date ) ) ) {
				return $carried;
			}
		}

		$handover = new Handover();
		$handover->set_shipping_provider( $provider->get_name() );
		$handover->set_address( $address );
		$handover->set_location( (string) $location );
		$handover->set_method( $provider->get_handover_method() );
		$handover->set_status( 'open' );
		$handover->set_date_handover( new \WC_DateTime( $date->date_i18n( 'Y-m-d' ) . ' 00:00:00', wp_timezone() ) );
		$handover->set_pickup_location( $provider->get_handover_pickup_location() );
		$handover->set_pickup_instructions( $provider->get_handover_pickup_instructions() );
		$handover->save();

		do_action( 'woocommerce_shiptastic_handover_created', $handover );

		return $handover;
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return Handover|false
	 */
	public static function get_shipment_handover( $shipment ) {
		$handover_id = absint( $shipment->get_meta( self::SHIPMENT_META_KEY ) );

		if ( ! $handover_id || ! ( $handover = self::get_handover( $handover_id ) ) ) {
			return false;
		}

		return $handover->has_shipment( $shipment->get_id() ) ? $handover : false;
	}

	/**
	 * @param Handover $handover
	 *
	 * @return string E.g. "Dec 2, 2026 via UPS" or "Dec 2, 2026 via UPS (Warehouse North)" for a non-default warehouse.
	 */
	public static function get_title( $handover ) {
		$location = self::get_location_title( $handover->get_location() );
		$date     = $handover->get_date_handover() ? wc_format_datetime( $handover->get_date_handover() ) : '';
		$provider = $handover->get_shipping_provider_title();

		if ( $location ) {
			/* translators: 1: handover day 2: shipping provider 3: warehouse */
			return sprintf( _x( '%1$s via %2$s (%3$s)', 'shipments-handover-title', 'shiptastic-for-woocommerce' ), $date, $provider, $location );
		}

		/* translators: 1: handover day 2: shipping provider */
		return sprintf( _x( '%1$s via %2$s', 'shipments-handover-title', 'shiptastic-for-woocommerce' ), $date, $provider );
	}

	/**
	 * @param Handover $handover
	 *
	 * @return string E.g. "Dec 2, 2026, 09:00 – 18:00 (2929602E9CP)"
	 */
	public static function get_pickup_details( $handover ) {
		/* translators: 1: pickup day 2: ready time 3: close time */
		$details = sprintf( _x( '%1$s, %2$s – %3$s', 'shipments-pickup-details', 'shiptastic-for-woocommerce' ), $handover->get_date_handover() ? wc_format_datetime( $handover->get_date_handover() ) : '', $handover->get_pickup_ready_time(), $handover->get_pickup_close_time() );

		if ( $handover->get_pickup_confirmation() ) {
			$details .= ' (' . $handover->get_pickup_confirmation() . ')';
		}

		return $details;
	}

	/**
	 * @param Handover $handover
	 *
	 * @return string The method incl. the booked pickup, e.g. "Booked pickup: Dec 2, 2026, 09:00 – 18:00 (2929602E9CP)"
	 */
	public static function get_method_text( $handover ) {
		if ( $handover->has_pickup() ) {
			/* translators: 1: method title 2: pickup details (day, window, confirmation) */
			return sprintf( _x( '%1$s: %2$s', 'shipments-pickup-method', 'shiptastic-for-woocommerce' ), $handover->get_method_title(), self::get_pickup_details( $handover ) );
		}

		return $handover->get_method_title();
	}

	/**
	 * @param Handover $handover
	 *
	 * @return string E.g. "Pickup: Dec 2, 2026, 09:00 – 18:00 (2929602E9CP)"
	 */
	public static function get_pickup_summary( $handover ) {
		/* translators: %s: pickup details (day, window, confirmation) */
		return sprintf( _x( 'Pickup: %s', 'shipments-pickup-summary', 'shiptastic-for-woocommerce' ), self::get_pickup_details( $handover ) );
	}

	/**
	 * @param string $location Warehouse name.
	 *
	 * @return string The warehouse title, empty for the default warehouse.
	 */
	public static function get_location_title( $location ) {
		if ( '' === (string) $location ) {
			return '';
		}

		$warehouse = function_exists( 'wc_stc_get_warehouse' ) ? wc_stc_get_warehouse( $location ) : false;

		return $warehouse ? $warehouse->get_title() : $location;
	}

	/*
	|--------------------------------------------------------------------------
	| Actions
	|--------------------------------------------------------------------------
	*/

	/**
	 * Add shipments to an open handover. Shipments not supported by the provider or belonging to another handover
	 * already are skipped.
	 *
	 * @param Handover $handover
	 * @param Shipment[] $shipments
	 *
	 * @return int|ShipmentError Number of shipments added.
	 */
	public static function add_shipments( $handover, $shipments ) {
		$provider = $handover->get_shipping_provider_instance();

		if ( ! $provider ) {
			return new ShipmentError( 'handover_provider', _x( 'The shipping provider of this handover is not available.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $handover->is_open() ) {
			return new ShipmentError( 'handover_closed', _x( 'Shipments cannot be added to a closed handover.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$added = 0;

		foreach ( $shipments as $shipment ) {
			if ( ! $provider->supports_handover_shipment( $shipment ) || $handover->has_shipment( $shipment->get_id() ) || self::get_shipment_handover( $shipment ) ) {
				continue;
			}

			$handover->add_shipment( $shipment );

			$shipment->update_meta_data( self::SHIPMENT_META_KEY, $handover->get_id() );
			$shipment->save();

			++$added;
		}

		if ( $added > 0 ) {
			$handover->save();

			/**
			 * Update the booked pickup (e.g. the package count).
			 */
			if ( $handover->has_pickup() ) {
				$result = $provider->update_pickup( $handover );
				$handover->save();

				if ( is_wp_error( $result ) ) {
					Package::log( sprintf( 'Error while updating pickup %1$s of handover #%2$d: %3$s', $handover->get_pickup_confirmation(), $handover->get_id(), implode( ', ', $result->get_error_messages() ) ), 'error' );
				}
			}

			do_action( 'woocommerce_shiptastic_handover_shipments_added', $handover, $shipments );
		}

		return $added;
	}

	/**
	 * @param Handover $handover
	 * @param Shipment|int $shipment
	 */
	public static function remove_shipment( $handover, $shipment ) {
		$shipment = is_numeric( $shipment ) ? wc_stc_get_shipment( $shipment ) : $shipment;

		if ( ! $shipment || ! $handover->is_open() ) {
			return;
		}

		$handover->remove_shipment( $shipment );
		$handover->save();

		if ( absint( $shipment->get_meta( self::SHIPMENT_META_KEY ) ) === $handover->get_id() ) {
			$shipment->delete_meta_data( self::SHIPMENT_META_KEY );
			$shipment->save();
		}
	}

	/**
	 * Assign a shipment (with a label) to the current handover of its provider and location.
	 *
	 * @param Shipment $shipment
	 * @param array|false $props Label props (label form), false for automatic label requests.
	 *
	 * @return Handover|false|ShipmentError
	 */
	public static function assign_shipment( $shipment, $props = false ) {
		$provider = self::get_provider( $shipment->get_shipping_provider_instance() );

		if ( ! $provider || ! $provider->supports_handover_shipment( $shipment ) ) {
			return false;
		}

		if ( $handover = self::get_shipment_handover( $shipment ) ) {
			return $handover;
		}

		if ( ! $handover = self::get_current_handover( $provider, $shipment ) ) {
			return false;
		}

		$result = self::add_shipments( $handover, array( $shipment ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/**
		 * Book the pickup in case requested (label form) or by default (automatic labels).
		 */
		if ( $handover->is_booked_method() && ! $handover->has_pickup() && $provider->supports_pickups() ) {
			if ( is_array( $props ) && array_key_exists( 'handover_pickup', $props ) ) {
				$book = wc_string_to_bool( $props['handover_pickup'] );
			} else {
				$book = $provider->enable_handover_auto_booking();
			}

			if ( apply_filters( 'woocommerce_shiptastic_handover_book_pickup_on_label', $book, $handover, $shipment, $props ) ) {
				$result = self::schedule_pickup( $handover );

				if ( is_wp_error( $result ) ) {
					Package::log( sprintf( 'Error while booking a pickup for handover #%1$d (shipment #%2$d): %3$s', $handover->get_id(), $shipment->get_id(), implode( ', ', $result->get_error_messages() ) ), 'error' );

					return $result;
				}
			}
		}

		return $handover;
	}

	/**
	 * @param Shipment $shipment
	 * @param array|false $props
	 */
	public static function on_label_created( $shipment, $props = false ) {
		$result = self::assign_shipment( $shipment, $props );

		if ( is_wp_error( $result ) && is_admin() ) {
			foreach ( $result->get_error_messages() as $message ) {
				self::add_notice( sprintf( _x( 'The pickup could not be booked: %s', 'shipments', 'shiptastic-for-woocommerce' ), $message ), 'warning' );
			}
		}
	}

	/**
	 * Remove shipments from open handovers in case their label is deleted.
	 *
	 * @param Shipment $shipment
	 */
	public static function on_delete_label( $shipment ) {
		if ( $handover = self::get_shipment_handover( $shipment ) ) {
			self::remove_shipment( $handover, $shipment );
		}
	}

	/**
	 * Change the method of an open handover (e.g. book a pickup today instead of the usual drop-off).
	 *
	 * @param Handover $handover
	 * @param string $method
	 *
	 * @return true|ShipmentError
	 */
	public static function set_method( $handover, $method ) {
		$provider = $handover->get_shipping_provider_instance();

		if ( ! $provider || ! array_key_exists( $method, $provider->get_handover_methods() ) ) {
			return new ShipmentError( 'handover_method', _x( 'This method is not available for the shipping provider.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( $handover->has_pickup() && 'booked' !== $method ) {
			return new ShipmentError( 'handover_method', _x( 'Please cancel the booked pickup first.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$handover->set_method( $method );
		$handover->save();

		return true;
	}

	/**
	 * Book a pickup for a handover.
	 *
	 * @param Handover $handover
	 * @param array $args date (Y-m-d or WC_DateTime), location, instructions, ready_time, close_time
	 *
	 * @return true|ShipmentError
	 */
	public static function schedule_pickup( $handover, $args = array() ) {
		$provider = $handover->get_shipping_provider_instance();

		if ( ! $provider || ! $provider->supports_pickups() ) {
			return new ShipmentError( 'handover_pickup', _x( 'The shipping provider does not support pickups.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( $handover->has_pickup() ) {
			return true;
		}

		if ( ! $handover->is_open() ) {
			return new ShipmentError( 'handover_closed', _x( 'Pickups cannot be booked for a closed handover.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( empty( $handover->get_shipment_ids() ) ) {
			return new ShipmentError( 'handover_empty', _x( 'There are no shipments to pick up.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$args = wp_parse_args(
			$args,
			array(
				'date'         => '',
				'location'     => $handover->get_pickup_location() ? $handover->get_pickup_location() : $provider->get_handover_pickup_location(),
				'instructions' => $handover->get_pickup_instructions() ? $handover->get_pickup_instructions() : $provider->get_handover_pickup_instructions(),
				'ready_time'   => $handover->get_pickup_ready_time( 'edit' ),
				'close_time'   => $handover->get_pickup_close_time( 'edit' ),
			)
		);

		$available = array_map(
			function ( $date ) {
				return $date->format( 'Y-m-d' );
			},
			$provider->get_handover_dates( 14, true )
		);

		if ( empty( $args['date'] ) ) {
			$args['date'] = $handover->get_handover_day();
		} elseif ( is_a( $args['date'], 'WC_DateTime' ) ) {
			$args['date'] = $args['date']->date_i18n( 'Y-m-d' );
		}

		/**
		 * The handover day may not be available for pickups anymore (e.g. the lead time has passed): use the next one.
		 */
		if ( ! in_array( $args['date'], $available, true ) ) {
			if ( empty( $available ) || $args['date'] > $available[0] ) {
				return new ShipmentError( 'handover_pickup_date', _x( 'There is no pickup available on the date chosen.', 'shipments', 'shiptastic-for-woocommerce' ) );
			}

			$args['date'] = $available[0];
		}

		$handover->set_method( 'booked' );
		$handover->set_date_handover( new \WC_DateTime( $args['date'] . ' 00:00:00', wp_timezone() ) );
		$handover->set_pickup_location( $args['location'] );
		$handover->set_pickup_instructions( $args['instructions'] );
		$handover->set_pickup_ready_time( $args['ready_time'] );
		$handover->set_pickup_close_time( $args['close_time'] );

		$result = $provider->schedule_pickup( $handover );

		if ( is_wp_error( $result ) ) {
			$handover->save();

			return wc_stc_get_shipment_error( $result );
		}

		$handover->set_pickup_status( 'scheduled' );
		$handover->save();

		do_action( 'woocommerce_shiptastic_handover_pickup_scheduled', $handover );

		return true;
	}

	/**
	 * Cancel the pickup of a handover. Some providers (e.g. UPS) return the same confirmation for pickups at the same
	 * address: the pickup of other handovers sharing the confirmation is cancelled as well.
	 *
	 * @param Handover $handover
	 *
	 * @return true|ShipmentError
	 */
	public static function cancel_pickup( $handover ) {
		$provider = $handover->get_shipping_provider_instance();

		if ( ! $handover->has_pickup() ) {
			return true;
		}

		if ( ! $provider ) {
			return new ShipmentError( 'handover_provider', _x( 'The shipping provider of this handover is not available.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$result = $provider->cancel_pickup( $handover );

		if ( is_wp_error( $result ) ) {
			return wc_stc_get_shipment_error( $result );
		}

		$handover->set_pickup_status( 'cancelled' );
		$handover->save();

		foreach ( self::get_handovers_sharing_pickup( $handover ) as $other ) {
			$other->set_pickup_status( 'cancelled' );
			$other->save();
		}

		do_action( 'woocommerce_shiptastic_handover_pickup_cancelled', $handover );

		return true;
	}

	/**
	 * @param Handover $handover
	 *
	 * @return Handover[] Other handovers with a booked pickup sharing the confirmation.
	 */
	public static function get_handovers_sharing_pickup( $handover ) {
		if ( ! $handover->get_pickup_confirmation() ) {
			return array();
		}

		return array_values(
			array_filter(
				self::get_handovers(
					array(
						'shipping_provider'   => $handover->get_shipping_provider(),
						'pickup_confirmation' => $handover->get_pickup_confirmation(),
						'limit'               => 50,
					)
				),
				function ( $other ) use ( $handover ) {
					return $other->get_id() !== $handover->get_id() && $other->has_pickup();
				}
			)
		);
	}

	/**
	 * Close a handover: create the manifest (optionally, in case supported by the provider).
	 *
	 * @param Handover $handover
	 * @param array $args manifest (bool, defaults to the provider setting)
	 *
	 * @return true|ShipmentError
	 */
	public static function close( $handover, $args = array() ) {
		$provider = $handover->get_shipping_provider_instance();

		if ( ! $provider ) {
			return new ShipmentError( 'handover_provider', _x( 'The shipping provider of this handover is not available.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $handover->is_open() ) {
			return new ShipmentError( 'handover_closed', _x( 'This handover has been closed already.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$args = wp_parse_args(
			$args,
			array(
				'manifest' => $provider->enable_handover_manifest(),
			)
		);

		$create_manifest = $args['manifest'] && $provider->supports_manifests() && ! $handover->has_manifest() && ! empty( $handover->get_shipment_ids() );

		if ( $create_manifest ) {
			$result = $provider->create_manifest( $handover );

			if ( is_wp_error( $result ) ) {
				$handover->save();

				return wc_stc_get_shipment_error( $result );
			}
		}

		$handover->set_status( 'closed' );
		$handover->set_date_closed( time() );
		$handover->save();

		/**
		 * Manifests covering the whole day (e.g. Austrian Post) close the other open handovers of the day as well.
		 */
		if ( $create_manifest && 'day' === $provider->get_manifest_scope() ) {
			foreach ( self::get_handovers(
				array(
					'shipping_provider' => $provider->get_name(),
					'status'            => 'open',
					'date_handover'     => $handover->get_handover_day(),
					'limit'             => 50,
				)
			) as $other ) {
				$other->set_manifest_number( $handover->get_manifest_number() );
				$other->set_manifest_path( $handover->get_manifest_path() );
				$other->set_status( 'closed' );
				$other->set_date_closed( time() );
				$other->save();
			}
		}

		do_action( 'woocommerce_shiptastic_handover_closed', $handover );

		return true;
	}

	/*
	|--------------------------------------------------------------------------
	| Carry-over
	|--------------------------------------------------------------------------
	*/

	/**
	 * An open handover of a past day which may not have been handed over moves to the next handover day incl. its
	 * shipments: a drop-off (e.g. postponed) or a booked handover without a pickup (nobody came). Regular pickups take
	 * place on every handover day, booked pickups on their day - those are closed instead. The manifest (in case
	 * supported) is created once the handover is closed on the day it is actually handed over.
	 *
	 * @param Handover $handover
	 *
	 * @return bool
	 */
	public static function can_carry_over( $handover ) {
		if ( ! $handover->is_open() || ! $handover->is_past() || $handover->has_manifest() ) {
			return false;
		}

		$can_carry_over = 'drop_off' === $handover->get_method() || ( 'booked' === $handover->get_method() && ! $handover->has_pickup() );

		return (bool) apply_filters( 'woocommerce_shiptastic_handover_can_carry_over', $can_carry_over, $handover );
	}

	/**
	 * Moves an open handover to another (the next) handover day. In case a handover is open on that day already (same
	 * provider and address), the shipments are merged into it and the (empty) past handover is deleted.
	 *
	 * @param Handover $handover
	 * @param \WC_DateTime|null $date Defaults to the provider's next handover date.
	 *
	 * @return Handover|false The handover the shipments belong to now.
	 */
	public static function carry_over( $handover, $date = null ) {
		$provider = $handover->get_shipping_provider_instance();
		$date     = $date ? $date : ( $provider ? $provider->get_next_handover_date() : null );

		if ( ! $date || ! self::can_carry_over( $handover ) || $date->date_i18n( 'Y-m-d' ) <= $handover->get_handover_day() ) {
			return false;
		}

		$day      = $date->date_i18n( 'Y-m-d' );
		$existing = current(
			array_filter(
				self::get_handovers(
					array(
						'shipping_provider' => $handover->get_shipping_provider(),
						'address_key'       => $handover->get_address_key(),
						'status'            => 'open',
						'date_handover'     => $day,
						'limit'             => 2,
					)
				),
				function ( $other ) use ( $handover ) {
					return $other->get_id() !== $handover->get_id();
				}
			)
		);

		if ( $existing ) {
			$shipments = $handover->get_shipments();

			foreach ( $shipments as $shipment ) {
				self::remove_shipment( $handover, $shipment );
			}

			self::add_shipments( $existing, $shipments );

			$handover->delete( true );

			do_action( 'woocommerce_shiptastic_handover_carried_over', $existing, $handover->get_id() );

			return self::get_handover( $existing->get_id() );
		}

		$handover->set_date_handover( new \WC_DateTime( $day . ' 00:00:00', wp_timezone() ) );
		$handover->save();

		do_action( 'woocommerce_shiptastic_handover_carried_over', $handover, $handover->get_id() );

		return $handover;
	}

	/*
	|--------------------------------------------------------------------------
	| Housekeeping & automation
	|--------------------------------------------------------------------------
	*/

	public static function setup_housekeeping() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		if ( ! empty( self::get_providers() ) ) {
			if ( ! as_has_scheduled_action( 'woocommerce_shiptastic_handover_housekeeping', array(), 'woocommerce-shiptastic' ) ) {
				as_schedule_recurring_action( time() + 60, HOUR_IN_SECONDS, 'woocommerce_shiptastic_handover_housekeeping', array(), 'woocommerce-shiptastic' );
			}
		} elseif ( function_exists( 'as_unschedule_all_actions' ) && as_has_scheduled_action( 'woocommerce_shiptastic_handover_housekeeping', array(), 'woocommerce-shiptastic' ) ) {
			as_unschedule_all_actions( 'woocommerce_shiptastic_handover_housekeeping', array(), 'woocommerce-shiptastic' );
		}
	}

	/**
	 * Hourly: carries over or closes open handovers of past days and closes the handovers of the day automatically once
	 * the close time passed (provider setting).
	 */
	public static function run_housekeeping() {
		$now   = new \WC_DateTime( 'now', wp_timezone() );
		$today = $now->format( 'Y-m-d' );

		foreach ( self::get_handovers(
			array(
				'status'      => 'open',
				'date_before' => $today,
				'limit'       => 100,
				'orderby'     => 'date_handover',
				'order'       => 'ASC',
			)
		) as $handover ) {
			$handover = self::get_handover( $handover->get_id() );

			// E.g. deleted while merging a previous one.
			if ( ! $handover || ! $handover->is_open() ) {
				continue;
			}

			// Possibly not handed over (drop-off, booked without a pickup): moves to the next handover day.
			if ( self::can_carry_over( $handover ) ) {
				self::carry_over( $handover );
				continue;
			}

			// Handed over on that day: closed - unless the manifest is still to be created (the user decides).
			$provider = $handover->get_shipping_provider_instance();

			if ( $provider && $provider->enable_handover_manifest() && ! $handover->has_manifest() && ! empty( $handover->get_shipment_ids() ) ) {
				continue;
			}

			self::close( $handover, array( 'manifest' => false ) );
		}

		/**
		 * Close the handovers of the day once the close time passed: labels created afterwards belong to the next handover
		 * day already. Failed closings (e.g. the manifest) are retried hourly.
		 */
		foreach ( self::get_providers() as $provider ) {
			if ( ! $provider->enable_handover_automation() ) {
				continue;
			}

			$time = explode( ':', $provider->get_handover_close_time() );
			$due  = clone $now;
			$due->setTime( absint( $time[0] ), isset( $time[1] ) ? absint( $time[1] ) : 0 );

			if ( $now < $due ) {
				continue;
			}

			foreach ( self::get_handovers(
				array(
					'shipping_provider' => $provider->get_name(),
					'status'            => 'open',
					'date_handover'     => $today,
					'limit'             => 50,
				)
			) as $handover ) {
				if ( empty( $handover->get_shipment_ids() ) || ! $handover->is_open() ) {
					continue;
				}

				$result = self::close( $handover );

				if ( is_wp_error( $result ) ) {
					Package::log( sprintf( 'Error while closing handover #%1$d of %2$s: %3$s', $handover->get_id(), $provider->get_title(), implode( ', ', $result->get_error_messages() ) ), 'error' );
				}
			}
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Admin
	|--------------------------------------------------------------------------
	*/

	public static function get_admin_url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . Admin::PAGE ) );
	}

	/**
	 * @param Handover $handover
	 *
	 * @return string The shipments table filtered by the handover.
	 */
	public static function get_shipments_url( $handover ) {
		return add_query_arg( array( 'handover_id' => $handover->get_id() ), admin_url( 'admin.php?page=wc-stc-shipments' ) );
	}

	/**
	 * @return Handover|false The handover the shipments table is filtered by.
	 */
	protected static function get_shipments_table_handover() {
		$handover_id = isset( $_GET['handover_id'] ) ? absint( $_GET['handover_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return $handover_id ? self::get_handover( $handover_id ) : false;
	}

	public static function filter_shipments_table( $args ) {
		if ( isset( $_GET['handover_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$handover        = self::get_shipments_table_handover();
			$ids             = $handover ? $handover->get_shipment_ids() : array();
			$args['include'] = empty( $ids ) ? array( 0 ) : $ids;
		}

		return $args;
	}

	public static function render_shipments_table_filter( $which ) {
		if ( 'top' !== $which || ! ( $handover = self::get_shipments_table_handover() ) ) {
			return;
		}
		?>
		<input type="hidden" name="handover_id" value="<?php echo esc_attr( $handover->get_id() ); ?>" />
		<span class="wc-stc-handover-filter">
			<a href="<?php echo esc_url( self::get_admin_url() ); ?>"><?php echo esc_html( sprintf( _x( 'Handover #%1$d (%2$s)', 'shipments', 'shiptastic-for-woocommerce' ), $handover->get_id(), $handover->get_shipping_provider_title() ) ); ?></a>
			<a class="wc-stc-handover-filter-remove" href="<?php echo esc_url( remove_query_arg( array( 'handover_id', 'paged' ) ) ); ?>" aria-label="<?php echo esc_attr_x( 'Remove filter', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&times;</a>
		</span>
		<?php
	}

	public static function get_action_url( $action, $args = array() ) {
		return wp_nonce_url(
			add_query_arg(
				array_merge(
					array(
						'action'          => 'woocommerce_stc_handover',
						'handover_action' => $action,
					),
					$args
				),
				admin_url( 'admin-post.php' )
			),
			'woocommerce-stc-handover'
		);
	}

	/**
	 * @param string $message
	 * @param string $type success, error, warning
	 */
	public static function add_notice( $message, $type = 'success' ) {
		$notices   = (array) get_transient( 'woocommerce_stc_handover_notices_' . get_current_user_id() );
		$notices[] = array(
			'message' => $message,
			'type'    => $type,
		);

		set_transient( 'woocommerce_stc_handover_notices_' . get_current_user_id(), array_filter( $notices ), MINUTE_IN_SECONDS * 5 );
	}

	public static function output_notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ! in_array( $screen->id, array( 'woocommerce_page_wc-stc-handovers', 'woocommerce_page_wc-stc-shipments' ), true ) ) {
			return;
		}

		$notices = get_transient( 'woocommerce_stc_handover_notices_' . get_current_user_id() );

		if ( ! is_array( $notices ) ) {
			return;
		}

		delete_transient( 'woocommerce_stc_handover_notices_' . get_current_user_id() );

		foreach ( $notices as $notice ) {
			if ( empty( $notice['message'] ) ) {
				continue;
			}

			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' is-dismissible"><p>' . wp_kses_post( $notice['message'] ) . '</p></div>';
		}
	}

	/**
	 * @param ShipmentError|\WP_Error $error
	 */
	public static function add_error_notices( $error ) {
		$error = wc_stc_get_shipment_error( $error );

		foreach ( $error->get_error_messages_by_type() as $type => $messages ) {
			foreach ( $messages as $message ) {
				self::add_notice( $message, 'soft' === $type ? 'warning' : 'error' );
			}
		}
	}

	public static function handle_admin_action() {
		check_admin_referer( 'woocommerce-stc-handover' );

		if ( ! current_user_can( 'edit_others_shop_orders' ) ) {
			wp_die( -1 );
		}

		$action   = isset( $_REQUEST['handover_action'] ) ? sanitize_key( wp_unslash( $_REQUEST['handover_action'] ) ) : '';
		$handover = isset( $_REQUEST['handover_id'] ) ? self::get_handover( absint( $_REQUEST['handover_id'] ) ) : false;

		if ( ! $handover ) {
			wp_safe_redirect( self::get_admin_url() );
			exit();
		}

		switch ( $action ) {
			case 'schedule_pickup':
				$result = self::schedule_pickup(
					$handover,
					array_filter(
						array(
							'date'         => isset( $_REQUEST['pickup_date'] ) ? wc_clean( wp_unslash( $_REQUEST['pickup_date'] ) ) : '',
							'location'     => isset( $_REQUEST['pickup_location'] ) ? wc_clean( wp_unslash( $_REQUEST['pickup_location'] ) ) : '',
							'instructions' => isset( $_REQUEST['pickup_instructions'] ) ? wc_clean( wp_unslash( $_REQUEST['pickup_instructions'] ) ) : '',
							'ready_time'   => isset( $_REQUEST['pickup_ready_time'] ) ? wc_clean( wp_unslash( $_REQUEST['pickup_ready_time'] ) ) : '',
							'close_time'   => isset( $_REQUEST['pickup_close_time'] ) ? wc_clean( wp_unslash( $_REQUEST['pickup_close_time'] ) ) : '',
						)
					)
				);

				if ( true === $result ) {
					self::add_notice( sprintf( _x( 'The pickup has been booked for %1$s (confirmation %2$s).', 'shipments', 'shiptastic-for-woocommerce' ), wc_format_datetime( $handover->get_date_handover() ), $handover->get_pickup_confirmation() ) );
				} else {
					self::add_error_notices( $result );
				}
				break;
			case 'cancel_pickup':
				$shared = self::get_handovers_sharing_pickup( $handover );
				$result = self::cancel_pickup( $handover );

				if ( true === $result ) {
					self::add_notice( _x( 'The pickup has been cancelled.', 'shipments', 'shiptastic-for-woocommerce' ) );

					if ( ! empty( $shared ) ) {
						$shared_ids = array();

						foreach ( $shared as $other ) {
							$shared_ids[] = '#' . $other->get_id();
						}

						self::add_notice( sprintf( _x( 'The pickup of handover(s) %s has been cancelled as well as it shares the confirmation.', 'shipments', 'shiptastic-for-woocommerce' ), implode( ', ', $shared_ids ) ), 'warning' );
					}
				} else {
					self::add_error_notices( $result );
				}
				break;
			case 'set_method':
				$method = isset( $_REQUEST['method'] ) ? sanitize_key( wp_unslash( $_REQUEST['method'] ) ) : '';
				$result = self::set_method( $handover, $method );

				if ( true !== $result ) {
					self::add_error_notices( $result );
				}
				break;
			case 'close':
				$result = self::close( $handover, array( 'manifest' => isset( $_REQUEST['manifest'] ) && wc_string_to_bool( wc_clean( wp_unslash( $_REQUEST['manifest'] ) ) ) ) );

				if ( true === $result ) {
					self::add_notice( $handover->has_manifest() ? sprintf( _x( 'Handover #%d has been closed and the manifest has been created.', 'shipments', 'shiptastic-for-woocommerce' ), $handover->get_id() ) : sprintf( _x( 'Handover #%d has been closed.', 'shipments', 'shiptastic-for-woocommerce' ), $handover->get_id() ) );
				} else {
					self::add_error_notices( $result );
				}
				break;
			default:
				do_action( "woocommerce_shiptastic_handover_admin_action_{$action}", $handover );
				break;
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::get_admin_url() );
		exit();
	}

	public static function download_manifest() {
		if ( ! isset( $_GET['action'], $_GET['handover_id'], $_GET['_wpnonce'] ) || 'wc-stc-download-handover-manifest' !== $_GET['action'] ) {
			return;
		}

		if ( ! wp_verify_nonce( wc_clean( wp_unslash( $_GET['_wpnonce'] ) ), 'download-handover-manifest' ) || ! current_user_can( 'edit_others_shop_orders' ) ) {
			wp_die( -1 );
		}

		$handover = self::get_handover( absint( $_GET['handover_id'] ) );

		if ( $handover && ( $file = $handover->get_manifest_file() ) ) {
			\Vendidero\Shiptastic\DownloadHandler::download( $file, basename( $file ), false );
		}

		wp_die( esc_html_x( 'The manifest does not exist.', 'shipments', 'shiptastic-for-woocommerce' ) );
	}

	public static function register_bulk_action( $actions ) {
		if ( ! empty( self::get_providers() ) ) {
			$actions['stc_add_to_handover'] = _x( 'Add to handover', 'shipments', 'shiptastic-for-woocommerce' );
		}

		return $actions;
	}

	/**
	 * Add the selected shipments (with labels) to the current handover of their provider and location.
	 *
	 * @param int $changed
	 * @param string $action
	 * @param int[] $ids
	 *
	 * @return int
	 */
	public static function handle_bulk_action( $changed, $action, $ids ) {
		if ( 'stc_add_to_handover' !== $action ) {
			return $changed;
		}

		$added = array();

		foreach ( (array) $ids as $id ) {
			if ( ! $shipment = wc_stc_get_shipment( $id ) ) {
				continue;
			}

			if ( self::get_shipment_handover( $shipment ) ) {
				continue;
			}

			$result = self::assign_shipment( $shipment, array( 'handover_pickup' => 'no' ) );

			if ( is_a( $result, '\Vendidero\Shiptastic\Handovers\Handover' ) ) {
				$added[ $result->get_id() ] = $result;
				++$changed;
			}
		}

		foreach ( $added as $handover ) {
			self::add_notice( sprintf( _x( 'Shipments have been added to %1$s. <a href="%2$s">View handovers</a>', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $handover->get_title() ), esc_url( self::get_admin_url() ) ) );
		}

		if ( 0 === $changed ) {
			self::add_notice( _x( 'None of the selected shipments could be added to a handover. Only shipments with labels which do not belong to a handover yet can be added.', 'shipments', 'shiptastic-for-woocommerce' ), 'warning' );
		}

		return $changed;
	}
}
