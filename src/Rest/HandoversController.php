<?php

namespace Vendidero\Shiptastic\Rest;

use Vendidero\Shiptastic\Handovers\Handover;
use Vendidero\Shiptastic\Handovers\Helper;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Handovers within the fulfillment app (wc/v3/shiptastic/fulfillment/handovers): the open handovers (and the ones
 * closed today), booking/cancelling pickups and closing handovers (incl. the manifest).
 */
class HandoversController extends \WC_REST_Controller {

	protected $namespace = 'wc/v3';

	protected $rest_base = 'shiptastic/fulfillment/handovers';

	public function register_routes() {
		$id_args = array(
			'id' => array(
				'description' => _x( 'Handover id.', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'        => 'integer',
			),
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/pickup',
			array(
				'args' => $id_args,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'schedule_pickup' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'date'         => array( 'type' => 'string' ),
						'ready_time'   => array( 'type' => 'string' ),
						'close_time'   => array( 'type' => 'string' ),
						'location'     => array( 'type' => 'string' ),
						'instructions' => array( 'type' => 'string' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'cancel_pickup' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/close',
			array(
				'args' => $id_args,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'close' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'manifest' => array( 'type' => 'boolean' ),
					),
				),
			)
		);
	}

	public function can_read() {
		$permission = current_user_can( 'edit_shop_orders' );

		if ( ! apply_filters( 'woocommerce_shiptastic_rest_check_permissions', $permission, 'handover', 'read', 0 ) ) {
			return new WP_Error( 'woocommerce_rest_cannot_view', _x( 'Sorry, you cannot list handovers.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Booking pickups and closing handovers: same capability as the handovers page.
	 */
	public static function can_edit() {
		$permission = current_user_can( 'edit_others_shop_orders' );

		if ( ! apply_filters( 'woocommerce_shiptastic_rest_check_permissions', $permission, 'handover', 'edit', 0 ) ) {
			return new WP_Error( 'woocommerce_rest_cannot_edit', _x( 'Sorry, you cannot manage handovers.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Open handovers (oldest day first) and the handovers closed today.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$open   = Helper::get_handovers(
			array(
				'status'  => 'open',
				'limit'   => 50,
				'orderby' => 'date_handover',
				'order'   => 'ASC',
			)
		);
		$closed = array_filter(
			Helper::get_handovers(
				array(
					'status'  => 'closed',
					'limit'   => 20,
					'orderby' => 'date_handover',
					'order'   => 'DESC',
				)
			),
			function ( $handover ) {
				return $handover->get_date_closed() && $handover->get_date_closed()->date_i18n( 'Y-m-d' ) === ( new \WC_DateTime( 'now', wp_timezone() ) )->format( 'Y-m-d' );
			}
		);

		return rest_ensure_response( array_values( array_map( array( __CLASS__, 'prepare_handover' ), array_merge( $open, $closed ) ) ) );
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return Handover|WP_Error
	 */
	protected function get_handover( $request ) {
		$handover = Helper::get_handover( absint( $request['id'] ) );

		if ( ! $handover ) {
			return new WP_Error( 'woocommerce_stc_rest_invalid_handover', _x( 'This handover does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 404 ) );
		}

		return $handover;
	}

	/**
	 * @param \WP_Error $error
	 *
	 * @return WP_Error With status 400 and the messages joined.
	 */
	protected function get_error( $error ) {
		return new WP_Error( $error->get_error_code() ? $error->get_error_code() : 'woocommerce_stc_rest_handover', implode( ' ', $error->get_error_messages() ), array( 'status' => 400 ) );
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function schedule_pickup( $request ) {
		$handover = $this->get_handover( $request );

		if ( is_wp_error( $handover ) ) {
			return $handover;
		}

		$result = Helper::schedule_pickup(
			$handover,
			array_filter(
				array(
					'date'         => wc_clean( (string) $request['date'] ),
					'ready_time'   => wc_clean( (string) $request['ready_time'] ),
					'close_time'   => wc_clean( (string) $request['close_time'] ),
					'location'     => wc_clean( (string) $request['location'] ),
					'instructions' => wc_clean( (string) $request['instructions'] ),
				)
			)
		);

		if ( is_wp_error( $result ) ) {
			return $this->get_error( $result );
		}

		return rest_ensure_response( self::prepare_handover( Helper::get_handover( $handover->get_id() ) ) );
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function cancel_pickup( $request ) {
		$handover = $this->get_handover( $request );

		if ( is_wp_error( $handover ) ) {
			return $handover;
		}

		$result = Helper::cancel_pickup( $handover );

		if ( is_wp_error( $result ) ) {
			return $this->get_error( $result );
		}

		return rest_ensure_response( self::prepare_handover( Helper::get_handover( $handover->get_id() ) ) );
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function close( $request ) {
		$handover = $this->get_handover( $request );

		if ( is_wp_error( $handover ) ) {
			return $handover;
		}

		$args = array();

		if ( isset( $request['manifest'] ) ) {
			$args['manifest'] = wc_string_to_bool( $request['manifest'] );
		}

		$result = Helper::close( $handover, $args );

		if ( is_wp_error( $result ) ) {
			return $this->get_error( $result );
		}

		return rest_ensure_response( self::prepare_handover( Helper::get_handover( $handover->get_id() ) ) );
	}

	/**
	 * @param Handover $handover
	 *
	 * @return array
	 */
	public static function prepare_handover( $handover ) {
		$provider      = $handover->get_shipping_provider_instance();
		$is_open       = $handover->is_open();
		$count         = $handover->get_shipment_count();
		$can_edit      = true === self::can_edit();
		$supports_pick = $provider && $provider->supports_pickups();
		$supports_man  = $provider && $provider->supports_manifests();
		$links         = array();

		if ( $url = $handover->get_manifest_download_url() ) {
			$links[] = array(
				'id'    => 'manifest',
				'label' => _x( 'Manifest', 'shipments', 'shiptastic-for-woocommerce' ),
				'url'   => $url,
			);
		}

		$data = array(
			'id'             => $handover->get_id(),
			'title'          => Helper::get_title( $handover ),
			'provider'       => $handover->get_shipping_provider(),
			'provider_title' => $handover->get_shipping_provider_title(),
			'location_title' => Helper::get_location_title( $handover->get_location() ),
			'address'        => $handover->get_formatted_address(),
			'date'           => $handover->get_handover_day(),
			'is_past'        => $is_open && $handover->is_past(),
			'status'         => $handover->get_status(),
			'status_title'   => $handover->get_status_title(),
			'method'         => $handover->get_method(),
			'method_text'    => Helper::get_method_text( $handover ),
			'shipment_count' => $count,
			'shipments_url'  => Helper::get_shipments_url( $handover ),
			'pickup'         => array(
				'status'       => $handover->get_pickup_status(),
				'is_booked'    => $handover->has_pickup(),
				'confirmation' => $handover->get_pickup_confirmation(),
				'details'      => $handover->has_pickup() ? Helper::get_pickup_details( $handover ) : '',
				// Other handovers sharing the booked pickup (e.g. UPS): cancelling it cancels theirs as well.
				'shared'       => $is_open && $handover->has_pickup() ? count( Helper::get_handovers_sharing_pickup( $handover ) ) : 0,
			),
			'manifest'       => array(
				'number'     => $handover->get_manifest_number(),
				'supported'  => $supports_man,
				'default'    => $provider ? $provider->enable_handover_manifest() : false,
				'covers_day' => $supports_man && 'day' === $provider->get_manifest_scope(),
			),
			'can'            => array(
				'book'   => $can_edit && $is_open && $supports_pick && ! $handover->has_pickup() && $count > 0,
				'cancel' => $can_edit && $is_open && $handover->has_pickup(),
				'close'  => $can_edit && $is_open,
			),
			'booking'        => array(),
			'links'          => $links,
		);

		if ( $data['can']['book'] ) {
			$dates     = array();
			$locations = array();

			foreach ( $provider->get_handover_dates( 7, true ) as $date ) {
				$dates[] = array(
					'value' => $date->format( 'Y-m-d' ),
					'label' => wc_format_datetime( $date ),
				);
			}

			foreach ( $provider->get_pickup_location_options() as $value => $label ) {
				$locations[] = array(
					'value' => (string) $value,
					'label' => $label,
				);
			}

			$data['booking'] = array(
				'dates'        => $dates,
				'date'         => in_array( $handover->get_handover_day(), wp_list_pluck( $dates, 'value' ), true ) ? $handover->get_handover_day() : ( empty( $dates ) ? '' : $dates[0]['value'] ),
				'ready_time'   => $handover->get_pickup_ready_time(),
				'close_time'   => $handover->get_pickup_close_time(),
				'locations'    => $locations,
				'location'     => $handover->get_pickup_location() ? $handover->get_pickup_location() : ( $provider ? $provider->get_handover_pickup_location() : '' ),
				'instructions' => $handover->get_pickup_instructions(),
			);
		}

		/**
		 * Filter a handover within the fulfillment app, e.g. to add links (`links`: id, label, url) such as the handover
		 * list (Shiptastic Pro).
		 *
		 * @param array    $data
		 * @param Handover $handover
		 */
		return apply_filters( 'woocommerce_shiptastic_fulfillment_handover', $data, $handover );
	}
}
