<?php

namespace Vendidero\Shiptastic\Dispatches;

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\ShipmentError;
use Vendidero\Shiptastic\ShippingProvider\Auto;

defined( 'ABSPATH' ) || exit;

/**
 * Dispatches (end-of-day close-out): bundle shipments with labels per shipping provider and day, create manifests
 * (e.g. USPS SCAN Forms) and schedule pickups (carrier collection), manually (Dispatches page, shipments bulk action,
 * label creation) or automatically at a configured time.
 */
class Helper {

	const SHIPMENT_META_KEY = '_dispatch_id';

	public static function init() {
		add_action( 'woocommerce_shiptastic_shipment_created_label', array( __CLASS__, 'maybe_add_to_pickup' ), 30, 2 );
		add_action( 'woocommerce_shiptastic_shipment_deleted_label', array( __CLASS__, 'on_delete_label' ), 10, 1 );

		add_action( 'init', array( __CLASS__, 'setup_automation' ), 20 );
		add_action( 'woocommerce_shiptastic_dispatch_automation', array( __CLASS__, 'run_automation' ) );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
			add_action( 'admin_post_woocommerce_stc_dispatch', array( __CLASS__, 'handle_admin_action' ) );
			add_action( 'admin_init', array( __CLASS__, 'download_manifest' ) );
			add_action( 'admin_notices', array( __CLASS__, 'output_notices' ) );

			add_filter( 'woocommerce_shiptastic_shipments_table_bulk_actions', array( __CLASS__, 'register_bulk_action' ), 10, 1 );
			add_filter( 'woocommerce_shiptastic_bulk_action', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Queries
	|--------------------------------------------------------------------------
	*/

	/**
	 * @param int $dispatch_id
	 *
	 * @return Dispatch|false
	 */
	public static function get_dispatch( $dispatch_id ) {
		try {
			$dispatch = new Dispatch( absint( $dispatch_id ) );

			return $dispatch->get_id() > 0 ? $dispatch : false;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * @param array $args See DataStores\Dispatch::query()
	 *
	 * @return Dispatch[]
	 */
	public static function get_dispatches( $args = array() ) {
		$data_store = \WC_Data_Store::load( 'dispatch' );

		return array_values( array_filter( array_map( array( __CLASS__, 'get_dispatch' ), $data_store->query( $args ) ) ) );
	}

	public static function count_dispatches( $args = array() ) {
		$data_store = \WC_Data_Store::load( 'dispatch' );

		return $data_store->query( array_merge( $args, array( 'count' => true ) ) );
	}

	/**
	 * @return Auto[] Activated shipping providers supporting dispatches (manifests and/or pickups).
	 */
	public static function get_providers() {
		$providers = array();

		foreach ( wc_stc_get_shipping_providers() as $provider ) {
			if ( is_a( $provider, '\Vendidero\Shiptastic\ShippingProvider\Auto' ) && $provider->is_activated() && $provider->supports_dispatches() ) {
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
	protected static function get_provider( $provider ) {
		if ( is_string( $provider ) ) {
			$provider = wc_stc_get_shipping_provider( $provider );
		}

		return is_a( $provider, '\Vendidero\Shiptastic\ShippingProvider\Auto' ) && $provider->supports_dispatches() ? $provider : false;
	}

	/**
	 * The current (open) dispatch of a shipping provider.
	 *
	 * @param Auto|string $provider
	 * @param bool $create Create a new dispatch in case none is open.
	 *
	 * @return Dispatch|false
	 */
	public static function get_open_dispatch( $provider, $create = true ) {
		if ( ! $provider = self::get_provider( $provider ) ) {
			return false;
		}

		$dispatches = self::get_dispatches(
			array(
				'shipping_provider' => $provider->get_name(),
				'status'            => 'open',
				'limit'             => 1,
			)
		);

		if ( ! empty( $dispatches ) ) {
			return $dispatches[0];
		}

		if ( ! $create ) {
			return false;
		}

		$dispatch = new Dispatch();
		$dispatch->set_shipping_provider( $provider->get_name() );
		$dispatch->set_status( 'open' );
		$dispatch->set_date_dispatch( time() );
		$dispatch->set_pickup_location( $provider->get_dispatch_pickup_location() );
		$dispatch->set_pickup_instructions( $provider->get_dispatch_pickup_instructions() );
		$dispatch->save();

		return $dispatch;
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return Dispatch|false
	 */
	public static function get_shipment_dispatch( $shipment ) {
		$dispatch_id = absint( $shipment->get_meta( self::SHIPMENT_META_KEY ) );

		return $dispatch_id ? self::get_dispatch( $dispatch_id ) : false;
	}

	/**
	 * Shipments with a label of the provider which have not been dispatched yet.
	 *
	 * @param Auto|string $provider
	 * @param array $args days (labels created within the last x days), limit
	 *
	 * @return Shipment[]
	 */
	public static function get_pending_shipments( $provider, $args = array() ) {
		global $wpdb;

		if ( ! $provider = self::get_provider( $provider ) ) {
			return array();
		}

		$args = wp_parse_args(
			$args,
			array(
				'days'  => 14,
				'limit' => 500,
			)
		);

		$shipment_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT shipments.shipment_id FROM {$wpdb->stc_shipment_labels} AS labels
				INNER JOIN {$wpdb->stc_shipments} AS shipments ON shipments.shipment_id = labels.label_shipment_id
				LEFT JOIN {$wpdb->stc_shipmentmeta} AS dispatch_meta ON dispatch_meta.stc_shipment_id = shipments.shipment_id AND dispatch_meta.meta_key = %s
				WHERE labels.label_shipping_provider = %s AND labels.label_type = 'simple' AND labels.label_parent_id = 0
				AND shipments.shipment_type = 'simple' AND shipments.shipment_status NOT IN ('delivered', 'returned', 'requested')
				AND labels.label_date_created_gmt >= %s AND dispatch_meta.meta_id IS NULL
				ORDER BY shipments.shipment_id ASC LIMIT %d",
				self::SHIPMENT_META_KEY,
				$provider->get_name(),
				gmdate( 'Y-m-d H:i:s', time() - absint( $args['days'] ) * DAY_IN_SECONDS ),
				absint( $args['limit'] )
			)
		);

		$shipments = array();

		foreach ( $shipment_ids as $shipment_id ) {
			if ( ( $shipment = wc_stc_get_shipment( $shipment_id ) ) && $provider->supports_dispatch_shipment( $shipment ) ) {
				$shipments[] = $shipment;
			}
		}

		return apply_filters( 'woocommerce_shiptastic_dispatch_pending_shipments', $shipments, $provider, $args );
	}

	/*
	|--------------------------------------------------------------------------
	| Actions
	|--------------------------------------------------------------------------
	*/

	/**
	 * Add shipments to a dispatch. Shipments not supported by the provider or dispatched already are skipped.
	 *
	 * @param Dispatch $dispatch
	 * @param Shipment[] $shipments
	 *
	 * @return int|ShipmentError Number of shipments added.
	 */
	public static function add_shipments( $dispatch, $shipments ) {
		$provider = $dispatch->get_shipping_provider_instance();

		if ( ! $provider ) {
			return new ShipmentError( 'dispatch_provider', _x( 'The shipping provider of this dispatch is not available.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $dispatch->has_status( 'open' ) ) {
			return new ShipmentError( 'dispatch_closed', _x( 'Shipments cannot be added to a closed dispatch.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$added = 0;

		foreach ( $shipments as $shipment ) {
			if ( ! $provider->supports_dispatch_shipment( $shipment ) || $dispatch->has_shipment( $shipment->get_id() ) ) {
				continue;
			}

			if ( ( $current = self::get_shipment_dispatch( $shipment ) ) && ! $current->has_status( 'cancelled' ) ) {
				continue;
			}

			$dispatch->add_shipment( $shipment );

			$shipment->update_meta_data( self::SHIPMENT_META_KEY, $dispatch->get_id() );
			$shipment->save();

			++$added;
		}

		if ( $added > 0 ) {
			$dispatch->save();

			/**
			 * Update the scheduled pickup (e.g. the package count).
			 */
			if ( $dispatch->has_pickup() ) {
				$result = $provider->update_pickup( $dispatch );
				$dispatch->save();

				if ( is_wp_error( $result ) ) {
					Package::log( sprintf( 'Error while updating pickup %1$s of dispatch #%2$d: %3$s', $dispatch->get_pickup_confirmation(), $dispatch->get_id(), implode( ', ', $result->get_error_messages() ) ), 'error' );
				}
			}
		}

		return $added;
	}

	/**
	 * @param Dispatch $dispatch
	 * @param Shipment|int $shipment
	 */
	public static function remove_shipment( $dispatch, $shipment ) {
		$shipment = is_numeric( $shipment ) ? wc_stc_get_shipment( $shipment ) : $shipment;

		if ( ! $shipment || ! $dispatch->has_status( 'open' ) ) {
			return;
		}

		$dispatch->remove_shipment( $shipment );
		$dispatch->save();

		$shipment->delete_meta_data( self::SHIPMENT_META_KEY );
		$shipment->save();
	}

	/**
	 * @param Dispatch $dispatch
	 * @param array $args date (timestamp/WC_DateTime/Y-m-d), location, instructions
	 *
	 * @return true|ShipmentError
	 */
	public static function schedule_pickup( $dispatch, $args = array() ) {
		$provider = $dispatch->get_shipping_provider_instance();

		if ( ! $provider || ! $provider->supports_pickups() ) {
			return new ShipmentError( 'dispatch_pickup', _x( 'The shipping provider does not support pickups.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( $dispatch->has_pickup() ) {
			return true;
		}

		$args = wp_parse_args(
			$args,
			array(
				'date'         => '',
				'location'     => $dispatch->get_pickup_location() ? $dispatch->get_pickup_location() : $provider->get_dispatch_pickup_location(),
				'instructions' => $dispatch->get_pickup_instructions() ? $dispatch->get_pickup_instructions() : $provider->get_dispatch_pickup_instructions(),
			)
		);

		if ( empty( $args['date'] ) ) {
			$dates        = $provider->get_pickup_dates( 1 );
			$args['date'] = ! empty( $dates ) ? $dates[0] : null;
		} elseif ( is_string( $args['date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $args['date'] ) ) {
			$args['date'] = new \WC_DateTime( $args['date'] . ' 00:00:00', wp_timezone() );
		}

		if ( empty( $args['date'] ) ) {
			return new ShipmentError( 'dispatch_pickup_date', _x( 'There is no pickup date available.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$dispatch->set_pickup_date( $args['date'] );
		$dispatch->set_pickup_location( $args['location'] );
		$dispatch->set_pickup_instructions( $args['instructions'] );

		$result = $provider->schedule_pickup( $dispatch );

		if ( is_wp_error( $result ) ) {
			$dispatch->save();

			return $result;
		}

		$dispatch->set_pickup_status( 'scheduled' );
		$dispatch->save();

		do_action( 'woocommerce_shiptastic_dispatch_pickup_scheduled', $dispatch );

		return true;
	}

	/**
	 * @param Dispatch $dispatch
	 *
	 * @return true|ShipmentError
	 */
	public static function cancel_pickup( $dispatch ) {
		$provider = $dispatch->get_shipping_provider_instance();

		if ( ! $dispatch->has_pickup() ) {
			return true;
		}

		if ( ! $provider ) {
			return new ShipmentError( 'dispatch_provider', _x( 'The shipping provider of this dispatch is not available.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$result = $provider->cancel_pickup( $dispatch );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$dispatch->set_pickup_status( 'cancelled' );
		$dispatch->save();

		do_action( 'woocommerce_shiptastic_dispatch_pickup_cancelled', $dispatch );

		return true;
	}

	/**
	 * Close a dispatch: schedule the pickup (optionally) and create the manifest (in case supported by the provider).
	 *
	 * @param Dispatch $dispatch
	 * @param array $args schedule_pickup (bool), pickup_date, pickup_location, pickup_instructions
	 *
	 * @return true|ShipmentError Soft errors (e.g. a failed pickup request) do not prevent closing the dispatch.
	 */
	public static function close( $dispatch, $args = array() ) {
		$provider = $dispatch->get_shipping_provider_instance();
		$args     = wp_parse_args(
			$args,
			array(
				'schedule_pickup'     => false,
				'pickup_date'         => '',
				'pickup_location'     => '',
				'pickup_instructions' => '',
			)
		);

		if ( ! $provider ) {
			return new ShipmentError( 'dispatch_provider', _x( 'The shipping provider of this dispatch is not available.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $dispatch->has_status( 'open' ) ) {
			return new ShipmentError( 'dispatch_closed', _x( 'This dispatch has been closed already.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( empty( $dispatch->get_shipment_ids() ) ) {
			return new ShipmentError( 'dispatch_empty', _x( 'There are no shipments to dispatch.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$errors = new ShipmentError();

		/**
		 * Schedule the pickup first - some providers (e.g. USPS) link the manifest with the pickup.
		 */
		if ( $args['schedule_pickup'] && $provider->supports_pickups() && ! $dispatch->has_pickup() ) {
			$result = self::schedule_pickup(
				$dispatch,
				array_filter(
					array(
						'date'         => $args['pickup_date'],
						'location'     => $args['pickup_location'],
						'instructions' => $args['pickup_instructions'],
					)
				)
			);

			if ( is_wp_error( $result ) ) {
				foreach ( $result->get_error_messages() as $message ) {
					$errors->add_soft_error( 'dispatch_pickup', sprintf( _x( 'The pickup could not be scheduled: %s', 'shipments', 'shiptastic-for-woocommerce' ), $message ) );
				}
			}
		}

		if ( $provider->supports_manifests() ) {
			$result = $provider->create_manifest( $dispatch );

			if ( is_wp_error( $result ) ) {
				$dispatch->save();

				return wc_stc_get_shipment_error( $result );
			}
		}

		$dispatch->set_status( 'closed' );
		$dispatch->save();

		do_action( 'woocommerce_shiptastic_dispatch_closed', $dispatch );

		return $errors->has_errors() ? $errors : true;
	}

	/**
	 * Close the day for a provider: add all pending shipments to the open dispatch and close it.
	 *
	 * @param Auto|string $provider
	 * @param array $args See close()
	 *
	 * @return Dispatch|ShipmentError
	 */
	public static function close_day( $provider, $args = array() ) {
		if ( ! $provider = self::get_provider( $provider ) ) {
			return new ShipmentError( 'dispatch_provider', _x( 'The shipping provider does not support dispatches.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$dispatch = self::get_open_dispatch( $provider, false );
		$pending  = self::get_pending_shipments( $provider );

		if ( ! $dispatch && empty( $pending ) ) {
			return new ShipmentError( 'dispatch_empty', sprintf( _x( 'There are no %s shipments to dispatch.', 'shipments', 'shiptastic-for-woocommerce' ), $provider->get_title() ) );
		}

		if ( ! $dispatch ) {
			$dispatch = self::get_open_dispatch( $provider );
		}

		self::add_shipments( $dispatch, $pending );

		$result = self::close( $dispatch, $args );

		if ( is_wp_error( $result ) && ! $result->is_soft_error() ) {
			return $result;
		}

		return $dispatch;
	}

	/**
	 * Add a shipment to the open dispatch (and schedule a pickup) in case requested while creating the label.
	 *
	 * @param Shipment $shipment
	 * @param array|false $props The label props submitted (false for automatic label requests).
	 */
	public static function maybe_add_to_pickup( $shipment, $props = array() ) {
		$requested = is_array( $props ) && isset( $props['dispatch_pickup'] ) ? wc_string_to_bool( $props['dispatch_pickup'] ) : false;

		if ( ! $requested && ( $label = $shipment->get_label() ) ) {
			$requested = wc_string_to_bool( $label->get_meta( 'dispatch_pickup' ) );
		}

		if ( ! $requested ) {
			return;
		}

		$provider = $shipment->get_shipping_provider_instance();

		if ( ! $provider || ! self::get_provider( $provider ) || ! $provider->supports_pickups() ) {
			return;
		}

		if ( ! $dispatch = self::get_open_dispatch( $provider ) ) {
			return;
		}

		self::add_shipments( $dispatch, array( $shipment ) );

		if ( ! $dispatch->has_pickup() ) {
			$result = self::schedule_pickup( $dispatch );

			if ( is_wp_error( $result ) ) {
				Package::log( sprintf( 'Error while scheduling a pickup for shipment #%1$d: %2$s', $shipment->get_id(), implode( ', ', $result->get_error_messages() ) ), 'error' );
			}
		}
	}

	/**
	 * Remove shipments from open dispatches in case their label is deleted.
	 *
	 * @param Shipment $shipment
	 */
	public static function on_delete_label( $shipment ) {
		if ( is_a( $shipment, '\Vendidero\Shiptastic\Shipment' ) && ( $dispatch = self::get_shipment_dispatch( $shipment ) ) && $dispatch->has_status( 'open' ) ) {
			self::remove_shipment( $dispatch, $shipment );
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Automation
	|--------------------------------------------------------------------------
	*/

	public static function setup_automation() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		$has_automation = false;

		foreach ( self::get_providers() as $provider ) {
			if ( $provider->enable_dispatch_automation() ) {
				$has_automation = true;
				break;
			}
		}

		$is_scheduled = as_has_scheduled_action( 'woocommerce_shiptastic_dispatch_automation', array(), 'woocommerce-shiptastic' );

		if ( $has_automation && ! $is_scheduled ) {
			as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, 'woocommerce_shiptastic_dispatch_automation', array(), 'woocommerce-shiptastic' );
		} elseif ( ! $has_automation && $is_scheduled && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'woocommerce_shiptastic_dispatch_automation', array(), 'woocommerce-shiptastic' );
		}
	}

	/**
	 * Close the day for providers with automation enabled once the configured time passed.
	 */
	public static function run_automation() {
		$now = new \WC_DateTime( 'now', wp_timezone() );

		foreach ( self::get_providers() as $provider ) {
			if ( ! $provider->enable_dispatch_automation() ) {
				continue;
			}

			$option   = "woocommerce_shiptastic_dispatch_automation_{$provider->get_name()}_last_run";
			$last_run = get_option( $option, '' );
			$time     = explode( ':', $provider->get_dispatch_automation_time() );
			$due      = clone $now;
			$due->setTime( absint( $time[0] ), isset( $time[1] ) ? absint( $time[1] ) : 0 );

			if ( $now < $due || $now->format( 'Y-m-d' ) === $last_run ) {
				continue;
			}

			update_option( $option, $now->format( 'Y-m-d' ), false );

			$result = self::close_day( $provider, array( 'schedule_pickup' => $provider->enable_dispatch_automation_pickup() ) );

			if ( is_wp_error( $result ) && 'dispatch_empty' !== $result->get_error_code() ) {
				Package::log( sprintf( 'Error while closing the day for %1$s: %2$s', $provider->get_title(), implode( ', ', $result->get_error_messages() ) ), 'error' );
			}
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Admin
	|--------------------------------------------------------------------------
	*/

	public static function add_menu() {
		if ( empty( self::get_providers() ) ) {
			return;
		}

		add_submenu_page( 'woocommerce', _x( 'Dispatches', 'shipments', 'shiptastic-for-woocommerce' ), _x( 'Dispatches', 'shipments', 'shiptastic-for-woocommerce' ), 'edit_others_shop_orders', 'wc-stc-dispatches', array( __CLASS__, 'render_page' ) );
	}

	public static function get_admin_url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=wc-stc-dispatches' ) );
	}

	public static function get_action_url( $action, $args = array() ) {
		return wp_nonce_url(
			add_query_arg(
				array_merge(
					array(
						'action'          => 'woocommerce_stc_dispatch',
						'dispatch_action' => $action,
					),
					$args
				),
				admin_url( 'admin-post.php' )
			),
			'woocommerce-stc-dispatch'
		);
	}

	/**
	 * @param string $message
	 * @param string $type success, error, warning
	 */
	public static function add_notice( $message, $type = 'success' ) {
		$notices   = (array) get_transient( 'woocommerce_stc_dispatch_notices_' . get_current_user_id() );
		$notices[] = array(
			'message' => $message,
			'type'    => $type,
		);

		set_transient( 'woocommerce_stc_dispatch_notices_' . get_current_user_id(), array_filter( $notices ), MINUTE_IN_SECONDS * 5 );
	}

	public static function output_notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ! in_array( $screen->id, array( 'woocommerce_page_wc-stc-dispatches', 'woocommerce_page_wc-stc-shipments' ), true ) ) {
			return;
		}

		$notices = get_transient( 'woocommerce_stc_dispatch_notices_' . get_current_user_id() );

		if ( ! is_array( $notices ) ) {
			return;
		}

		delete_transient( 'woocommerce_stc_dispatch_notices_' . get_current_user_id() );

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
	protected static function add_error_notices( $error ) {
		$error = wc_stc_get_shipment_error( $error );

		foreach ( $error->get_error_messages_by_type() as $type => $messages ) {
			foreach ( $messages as $message ) {
				self::add_notice( $message, 'soft' === $type ? 'warning' : 'error' );
			}
		}
	}

	public static function handle_admin_action() {
		check_admin_referer( 'woocommerce-stc-dispatch' );

		if ( ! current_user_can( 'edit_others_shop_orders' ) ) {
			wp_die( -1 );
		}

		$action   = isset( $_REQUEST['dispatch_action'] ) ? sanitize_key( wp_unslash( $_REQUEST['dispatch_action'] ) ) : '';
		$dispatch = isset( $_REQUEST['dispatch_id'] ) ? self::get_dispatch( absint( $_REQUEST['dispatch_id'] ) ) : false;
		$provider = isset( $_REQUEST['shipping_provider'] ) ? wc_clean( wp_unslash( $_REQUEST['shipping_provider'] ) ) : '';
		$pickup   = array(
			'schedule_pickup'     => isset( $_REQUEST['schedule_pickup'] ) && wc_string_to_bool( wc_clean( wp_unslash( $_REQUEST['schedule_pickup'] ) ) ),
			'pickup_date'         => isset( $_REQUEST['pickup_date'] ) ? wc_clean( wp_unslash( $_REQUEST['pickup_date'] ) ) : '',
			'pickup_location'     => isset( $_REQUEST['pickup_location'] ) ? wc_clean( wp_unslash( $_REQUEST['pickup_location'] ) ) : '',
			'pickup_instructions' => isset( $_REQUEST['pickup_instructions'] ) ? wc_clean( wp_unslash( $_REQUEST['pickup_instructions'] ) ) : '',
		);

		switch ( $action ) {
			case 'close_day':
				$result = self::close_day( $provider, $pickup );

				if ( is_wp_error( $result ) ) {
					self::add_error_notices( $result );
				} else {
					self::add_notice( sprintf( _x( 'Dispatch #%1$d with %2$d shipment(s) has been closed.', 'shipments', 'shiptastic-for-woocommerce' ), $result->get_id(), count( $result->get_shipment_ids() ) ) );
				}
				break;
			case 'close':
				if ( $dispatch ) {
					$result = self::close( $dispatch, $pickup );

					if ( true === $result ) {
						self::add_notice( sprintf( _x( 'Dispatch #%d has been closed.', 'shipments', 'shiptastic-for-woocommerce' ), $dispatch->get_id() ) );
					} else {
						self::add_error_notices( $result );
					}
				}
				break;
			case 'schedule_pickup':
				if ( $dispatch ) {
					$result = self::schedule_pickup(
						$dispatch,
						array_filter(
							array(
								'date'         => $pickup['pickup_date'],
								'location'     => $pickup['pickup_location'],
								'instructions' => $pickup['pickup_instructions'],
							)
						)
					);

					if ( true === $result ) {
						self::add_notice( sprintf( _x( 'The pickup has been scheduled (confirmation %s).', 'shipments', 'shiptastic-for-woocommerce' ), $dispatch->get_pickup_confirmation() ) );
					} else {
						self::add_error_notices( $result );
					}
				}
				break;
			case 'cancel_pickup':
				if ( $dispatch ) {
					$result = self::cancel_pickup( $dispatch );

					if ( true === $result ) {
						self::add_notice( _x( 'The pickup has been cancelled.', 'shipments', 'shiptastic-for-woocommerce' ) );
					} else {
						self::add_error_notices( $result );
					}
				}
				break;
			case 'remove_shipment':
				if ( $dispatch && isset( $_REQUEST['shipment_id'] ) ) {
					self::remove_shipment( $dispatch, absint( $_REQUEST['shipment_id'] ) );
					self::add_notice( _x( 'The shipment has been removed from the dispatch.', 'shipments', 'shiptastic-for-woocommerce' ) );
				}
				break;
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::get_admin_url() );
		exit();
	}

	public static function download_manifest() {
		if ( ! isset( $_GET['action'], $_GET['dispatch_id'], $_GET['_wpnonce'] ) || 'wc-stc-download-dispatch-manifest' !== $_GET['action'] ) {
			return;
		}

		if ( ! wp_verify_nonce( wc_clean( wp_unslash( $_GET['_wpnonce'] ) ), 'download-dispatch-manifest' ) || ! current_user_can( 'edit_others_shop_orders' ) ) {
			wp_die( -1 );
		}

		$dispatch = self::get_dispatch( absint( $_GET['dispatch_id'] ) );

		if ( $dispatch && ( $file = $dispatch->get_manifest_file() ) ) {
			\Vendidero\Shiptastic\DownloadHandler::download( $file, basename( $file ), false );
		}

		wp_die( esc_html_x( 'The manifest does not exist.', 'shipments', 'shiptastic-for-woocommerce' ) );
	}

	public static function register_bulk_action( $actions ) {
		if ( ! empty( self::get_providers() ) ) {
			$actions['stc_add_to_dispatch'] = _x( 'Add to dispatch', 'shipments', 'shiptastic-for-woocommerce' );
		}

		return $actions;
	}

	/**
	 * Add the selected shipments to the open dispatch of their shipping provider.
	 *
	 * @param int $changed
	 * @param string $action
	 * @param int[] $ids
	 *
	 * @return int
	 */
	public static function handle_bulk_action( $changed, $action, $ids ) {
		if ( 'stc_add_to_dispatch' !== $action ) {
			return $changed;
		}

		$by_provider = array();

		foreach ( (array) $ids as $id ) {
			if ( $shipment = wc_stc_get_shipment( $id ) ) {
				$by_provider[ $shipment->get_shipping_provider() ][] = $shipment;
			}
		}

		foreach ( $by_provider as $provider_name => $shipments ) {
			$provider = self::get_provider( $provider_name );

			if ( ! $provider ) {
				continue;
			}

			$dispatch = self::get_open_dispatch( $provider );
			$result   = $dispatch ? self::add_shipments( $dispatch, $shipments ) : 0;

			if ( is_wp_error( $result ) ) {
				self::add_error_notices( $result );
			} elseif ( $result > 0 ) {
				$changed += $result;

				self::add_notice( sprintf( _x( 'Added %1$d shipment(s) to %2$s dispatch #%3$d. <a href="%4$s">View dispatches</a>', 'shipments', 'shiptastic-for-woocommerce' ), $result, esc_html( $provider->get_title() ), $dispatch->get_id(), esc_url( self::get_admin_url() ) ) );
			}
		}

		if ( 0 === $changed ) {
			self::add_notice( _x( 'None of the selected shipments could be added to a dispatch. Only shipments with labels which have not been dispatched yet can be added.', 'shipments', 'shiptastic-for-woocommerce' ), 'warning' );
		}

		return $changed;
	}

	public static function render_page() {
		$table = new Table();
		$table->prepare_items();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html_x( 'Dispatches', 'shipments', 'shiptastic-for-woocommerce' ); ?></h1>
			<hr class="wp-header-end"/>
			<?php self::render_close_day_forms(); ?>
			<form method="get">
				<input type="hidden" name="page" value="wc-stc-dispatches" />
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * One "Close day" form per provider showing the shipments pending and the pickup options.
	 */
	protected static function render_close_day_forms() {
		foreach ( self::get_providers() as $provider ) {
			$pending  = count( self::get_pending_shipments( $provider ) );
			$dispatch = self::get_open_dispatch( $provider, false );
			$open     = $dispatch ? count( $dispatch->get_shipment_ids() ) : 0;
			$total    = $pending + $open;
			?>
			<div class="card wc-stc-dispatch-close-day" style="max-width: 800px;">
				<h2 class="title"><?php echo esc_html( sprintf( _x( '%s: close the day', 'shipments', 'shiptastic-for-woocommerce' ), $provider->get_title() ) ); ?></h2>
				<p>
					<?php echo esc_html( sprintf( _nx( '%d shipment with a label is ready to be dispatched.', '%d shipments with labels are ready to be dispatched.', $total, 'shipments', 'shiptastic-for-woocommerce' ), $total ) ); ?>
					<?php if ( $dispatch && $dispatch->has_pickup() && $dispatch->get_pickup_date() ) : ?>
						<?php echo esc_html( sprintf( _x( 'A pickup is scheduled for %1$s (confirmation %2$s).', 'shipments', 'shiptastic-for-woocommerce' ), wc_format_datetime( $dispatch->get_pickup_date() ), $dispatch->get_pickup_confirmation() ) ); ?>
					<?php endif; ?>
				</p>
				<?php if ( $total > 0 ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'woocommerce-stc-dispatch' ); ?>
						<input type="hidden" name="action" value="woocommerce_stc_dispatch" />
						<input type="hidden" name="dispatch_action" value="close_day" />
						<input type="hidden" name="shipping_provider" value="<?php echo esc_attr( $provider->get_name() ); ?>" />
						<?php if ( $provider->supports_pickups() && ( ! $dispatch || ! $dispatch->has_pickup() ) ) : ?>
							<p>
								<label><input type="checkbox" name="schedule_pickup" value="yes" /> <?php echo esc_html_x( 'Schedule a pickup on', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
								<select name="pickup_date">
									<?php foreach ( $provider->get_pickup_dates() as $date ) : ?>
										<option value="<?php echo esc_attr( $date->format( 'Y-m-d' ) ); ?>"><?php echo esc_html( wc_format_datetime( $date ) ); ?></option>
									<?php endforeach; ?>
								</select>
								<?php if ( $options = $provider->get_pickup_location_options() ) : ?>
									<select name="pickup_location">
										<?php foreach ( $options as $value => $title ) : ?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $provider->get_dispatch_pickup_location() ); ?>><?php echo esc_html( $title ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php endif; ?>
								<input type="text" name="pickup_instructions" maxlength="100" placeholder="<?php echo esc_attr_x( 'Instructions for the driver', 'shipments', 'shiptastic-for-woocommerce' ); ?>" value="<?php echo esc_attr( $provider->get_dispatch_pickup_instructions() ); ?>" />
							</p>
						<?php endif; ?>
						<p>
							<button type="submit" class="button button-primary"><?php echo esc_html( $provider->supports_manifests() ? _x( 'Close day & create manifest', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'Close day', 'shipments', 'shiptastic-for-woocommerce' ) ); ?></button>
						</p>
					</form>
				<?php endif; ?>
			</div>
			<?php
		}
	}
}
