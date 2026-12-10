<?php

namespace Vendidero\Shiptastic\Rest;

use Vendidero\Shiptastic\BulkFulfillments\ShipmentLayout;
use Vendidero\Shiptastic\Receiving;
use Vendidero\Shiptastic\Shipment;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Receiving within the fulfillment app (wc/v3/shiptastic/fulfillment/receiving): incoming shipments (returns, inbound
 * shipments) expected, arrived and on hold, finding them by scanned codes, checking them, creating returns for parcels
 * without a prepared return and refunding checked returns (admins/shop managers, online only).
 */
class ReceivingController extends \WC_REST_Controller {

	protected $namespace = 'wc/v3';

	protected $rest_base = 'shiptastic/fulfillment/receiving';

	public function register_routes() {
		$id_args = array(
			'id' => array(
				'description' => _x( 'Shipment id.', 'shipments', 'shiptastic-for-woocommerce' ),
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
			'/' . $this->rest_base . '/offline',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_offline_items' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/find',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'find' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'code' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				'args' => $id_args,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/check',
			array(
				'args' => $id_args,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'check' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'items'         => array( 'type' => 'object' ),
						'unexpected'    => array( 'type' => 'array' ),
						'note'          => array( 'type' => 'string' ),
						'hold_reason'   => array( 'type' => 'string' ),
						'restock'       => array( 'type' => 'boolean' ),
						'received_with' => array( 'type' => 'string' ),
						'issues'        => array( 'type' => 'array' ),
						'decisions'     => array( 'type' => 'object' ),
						// Idempotency (e.g. checks made offline, replayed once online).
						'request_key'   => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/resolve',
			array(
				'args' => $id_args,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resolve' ),
					'permission_callback' => array( $this, 'can_decide' ),
					'args'                => array(
						'decisions' => array( 'type' => 'object' ),
						'note'      => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/not-returned',
			array(
				'args' => $id_args,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'not_returned' ),
					'permission_callback' => array( $this, 'can_decide' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/photos',
			array(
				'args' => $id_args,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_photo' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/photos/(?P<key>[a-z0-9]+)',
			array(
				'args' => $id_args,
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_photo' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/orders/(?P<id>[\d]+)/return',
			array(
				'args' => array(
					'id' => array(
						'description' => _x( 'Order id.', 'shipments', 'shiptastic-for-woocommerce' ),
						'type'        => 'integer',
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_return' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'items'       => array( 'type' => 'object' ),
						'request_key' => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/refund',
			array(
				'args' => $id_args,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_refund_preview' ),
					'permission_callback' => array( $this, 'can_refund' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'refund' ),
					'permission_callback' => array( $this, 'can_refund' ),
					'args'                => array(
						'items'       => array( 'type' => 'object' ),
						'request_key' => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	public function can_read() {
		$permission = current_user_can( 'edit_shop_orders' );

		if ( ! apply_filters( 'woocommerce_shiptastic_rest_check_permissions', $permission, 'receiving', 'read', 0 ) ) {
			return new WP_Error( 'woocommerce_rest_cannot_view', _x( 'Sorry, you cannot list incoming shipments.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	public function can_edit() {
		$permission = current_user_can( 'edit_shop_orders' );

		if ( ! apply_filters( 'woocommerce_shiptastic_rest_check_permissions', $permission, 'receiving', 'edit', 0 ) ) {
			return new WP_Error( 'woocommerce_rest_cannot_edit', _x( 'Sorry, you cannot check incoming shipments.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Decisions on shipments on hold: admins and shop managers by default.
	 */
	public function can_decide() {
		if ( ! Receiving::current_user_can_decide() ) {
			return new WP_Error( 'woocommerce_rest_cannot_decide', _x( 'Sorry, you cannot decide on shipments on hold.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Refunds (via the payment gateway): admins and shop managers only.
	 */
	public function can_refund() {
		if ( ! Receiving::current_user_can_refund() ) {
			return new WP_Error( 'woocommerce_rest_cannot_refund', _x( 'Sorry, you cannot refund returns.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return Shipment|WP_Error
	 */
	protected function get_shipment( $request ) {
		$shipment = wc_stc_get_shipment( absint( $request['id'] ) );

		if ( ! $shipment || ! $shipment->is_incoming() ) {
			return new WP_Error( 'woocommerce_rest_shipment_invalid_id', _x( 'Invalid shipment.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 404 ) );
		}

		return $shipment;
	}

	/**
	 * Incoming shipments expected, arrived (needs check) and on hold.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$lists = array();

		foreach ( array( 'expected', 'arrived', 'on_hold' ) as $list ) {
			$lists[ $list ] = array_map(
				function ( $shipment ) {
					return $this->prepare_shipment( $shipment, false );
				},
				Receiving::get_shipments( $list )
			);
		}

		return rest_ensure_response( $lists );
	}

	/**
	 * Shipments checked within the app while offline: the ones arrived and expected incl. their items (the details
	 * needed to check them), stored on the device.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_offline_items( $request ) {
		/**
		 * Filter the maximum number of shipments (arrived, expected) stored on devices for checking them offline.
		 *
		 * @param int $limit
		 *
		 * @package Vendidero/Shiptastic
		 */
		$limit     = (int) apply_filters( 'woocommerce_shiptastic_receiving_offline_limit', 200 );
		$shipments = array();

		foreach ( array( 'arrived', 'expected' ) as $list ) {
			foreach ( Receiving::get_shipments( $list ) as $shipment ) {
				if ( count( $shipments ) >= $limit ) {
					break 2;
				}

				$shipments[ $shipment->get_id() ] = $this->prepare_shipment( $shipment, true );
			}
		}

		return rest_ensure_response(
			array(
				'shipments' => array_values( $shipments ),
				'time'      => time(),
			)
		);
	}

	public function get_item( $request ) {
		$shipment = $this->get_shipment( $request );

		if ( is_wp_error( $shipment ) ) {
			return $shipment;
		}

		return rest_ensure_response( $this->prepare_shipment( $shipment, true ) );
	}

	/**
	 * Shipments matching a scanned/typed code and the order matched by its number (offering a return in case the
	 * parcel arrived without a prepared return).
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function find( $request ) {
		$found = Receiving::find( (string) $request['code'] );
		$order = null;

		if ( $found['order'] && ( $order_shipment = wc_stc_get_shipment_order( $found['order'] ) ) ) {
			$items = array();

			if ( $order_shipment->needs_return() ) {
				foreach ( $order_shipment->get_available_items_for_return() as $order_item_id => $item ) {
					if ( $order_item = $found['order']->get_item( $order_item_id ) ) {
						$items[] = array_merge(
							ShipmentLayout::get_item_data( $order_shipment, $order_item ),
							array(
								'id'       => $order_item_id,
								'quantity' => absint( $item['max_quantity'] ),
							)
						);
					}
				}
			}

			$order = array(
				'id'       => $found['order']->get_id(),
				'number'   => $found['order']->get_order_number(),
				'customer' => $this->get_customer_name( $found['order'] ),
				'items'    => $items,
			);
		}

		return rest_ensure_response(
			array(
				'shipments' => array_map( array( $this, 'prepare_shipment' ), $found['shipments'] ),
				'order'     => $order,
			)
		);
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function check( $request ) {
		$shipment = $this->get_shipment( $request );

		if ( is_wp_error( $shipment ) ) {
			return $shipment;
		}

		$request_key = sanitize_key( (string) $request['request_key'] );

		// Sent again (e.g. replayed after a lost response): the check was saved already.
		if ( $request_key && $request_key === $shipment->get_meta( '_check_request_key', true ) ) {
			return rest_ensure_response(
				array(
					'status'    => $shipment->get_status(),
					'split'     => null,
					'restocked' => array(),
					'skipped'   => array(),
					'shipment'  => $this->prepare_shipment( $shipment, true ),
					'replayed'  => true,
				)
			);
		}

		// Items unknown to the shipment (e.g. changed after the device stored it for checking offline): a conflict.
		foreach ( array_keys( (array) $request['items'] ) as $item_id ) {
			if ( ! $shipment->get_item( absint( $item_id ) ) ) {
				return new WP_Error( 'woocommerce_rest_receiving_conflict', _x( 'The items of this shipment changed in the meantime. Please check it again.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 409 ) );
			}
		}

		$args = array(
			'items'         => $this->parse_items( $request['items'], array( 'ok', 'damaged', 'missing_decision' ) ),
			'unexpected'    => is_array( $request['unexpected'] ) ? $request['unexpected'] : array(),
			'note'          => (string) $request['note'],
			'hold_reason'   => (string) $request['hold_reason'],
			'received_with' => (string) $request['received_with'],
			'issues'        => is_array( $request['issues'] ) ? $request['issues'] : array(),
			'decisions'     => is_array( $request['decisions'] ) ? $request['decisions'] : array(),
		);

		// Checking a shipment on hold again would lift the hold: the shop's decision (managers) only.
		if ( $shipment->is_on_hold() && ! Receiving::current_user_can_decide() ) {
			return new WP_Error( 'woocommerce_rest_cannot_decide', _x( 'This parcel is on hold. Only shop managers may decide about it.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		if ( isset( $request['restock'] ) ) {
			$args['restock'] = (bool) $request['restock'];
		}

		$result = Receiving::check( $shipment, $args );

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();

			if ( ! is_array( $data ) || empty( $data['status'] ) ) {
				$result->add_data( array( 'status' => 400 ) );
			}

			return $result;
		}

		$shipment = wc_stc_get_shipment( $shipment->get_id() );

		if ( $request_key ) {
			$shipment->update_meta_data( '_check_request_key', $request_key );
			$shipment->save_meta_data();
		}

		return rest_ensure_response(
			array_merge(
				$result,
				array(
					'shipment' => $this->prepare_shipment( $shipment, true ),
					'split'    => $result['split'] ? $this->prepare_shipment( wc_stc_get_shipment( $result['split'] ) ) : null,
				)
			)
		);
	}

	/**
	 * Decides on a shipment on hold per issue (accept, accept and restock, reject, still expected, not returned).
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function resolve( $request ) {
		$shipment = $this->get_shipment( $request );

		if ( is_wp_error( $shipment ) ) {
			return $shipment;
		}

		$result = Receiving::resolve_issues( $shipment, is_array( $request['decisions'] ) ? $request['decisions'] : array(), sanitize_textarea_field( (string) $request['note'] ) );

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );

			return $result;
		}

		return rest_ensure_response(
			array(
				'shipment' => $this->prepare_shipment( wc_stc_get_shipment( $shipment->get_id() ), true ),
				'rejected' => $result['rejected'] ? $this->prepare_shipment( wc_stc_get_shipment( $result['rejected'] ), false ) : null,
				'expected' => $result['expected'] ? $this->prepare_shipment( wc_stc_get_shipment( $result['expected'] ), false ) : null,
			)
		);
	}

	/**
	 * Marks a still expected shipment as not returned (e.g. the missing units of a return).
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function not_returned( $request ) {
		$shipment = $this->get_shipment( $request );

		if ( is_wp_error( $shipment ) ) {
			return $shipment;
		}

		$result = Receiving::mark_not_returned( $shipment );

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );

			return $result;
		}

		return rest_ensure_response( $this->prepare_shipment( wc_stc_get_shipment( $shipment->get_id() ), false ) );
	}

	/**
	 * Adds a photo (multipart field "photo") to the check of a shipment, e.g. of a damage.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function add_photo( $request ) {
		$shipment = $this->get_shipment( $request );

		if ( is_wp_error( $shipment ) ) {
			return $shipment;
		}

		$files = $request->get_file_params();

		if ( empty( $files['photo'] ) ) {
			return new WP_Error( 'woocommerce_rest_photo_missing', _x( 'The photo could not be uploaded.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$photo = Receiving::add_photo( $shipment, $files['photo'], sanitize_key( (string) $request['issue'] ), sanitize_key( (string) $request['key'] ) );

		if ( is_wp_error( $photo ) ) {
			$photo->add_data( array( 'status' => 400 ) );

			return $photo;
		}

		return rest_ensure_response( $photo );
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function delete_photo( $request ) {
		$shipment = $this->get_shipment( $request );

		if ( is_wp_error( $shipment ) ) {
			return $shipment;
		}

		// Photos of shipments on hold document the issues the shop decides about.
		if ( $shipment->is_on_hold() && ! Receiving::current_user_can_decide() ) {
			return new WP_Error( 'woocommerce_rest_cannot_decide', _x( 'This parcel is on hold. Only shop managers may delete its photos.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		if ( ! Receiving::delete_photo( $shipment, sanitize_key( $request['key'] ) ) ) {
			return new WP_Error( 'woocommerce_rest_photo_invalid', _x( 'The photo does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * Creates a return for a parcel without a prepared return (arrived, checked afterwards).
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function create_return( $request ) {
		$order = wc_get_order( absint( $request['id'] ) );

		if ( ! $order ) {
			return new WP_Error( 'woocommerce_rest_order_invalid_id', _x( 'Invalid order.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 404 ) );
		}

		// Retries (e.g. a double tap) return the return created before.
		$request_key = sanitize_key( (string) $request['request_key'] );
		$cache_key   = $request_key ? 'woocommerce_stc_receiving_return_' . md5( $order->get_id() . '_' . $request_key ) : '';

		if ( $cache_key && ( $existing = wc_stc_get_shipment( absint( get_transient( $cache_key ) ) ) ) ) {
			return rest_ensure_response( $this->prepare_shipment( $existing, true ) );
		}

		$items  = is_array( $request['items'] ) ? array_filter( array_map( 'absint', $request['items'] ) ) : array();
		$return = Receiving::create_return( $order, $items );

		if ( is_wp_error( $return ) ) {
			$return->add_data( array( 'status' => 400 ) );

			return $return;
		}

		if ( $cache_key ) {
			set_transient( $cache_key, $return->get_id(), DAY_IN_SECONDS );
		}

		return rest_ensure_response( $this->prepare_shipment( $return, true ) );
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function get_refund_preview( $request ) {
		$shipment = $this->get_shipment( $request );

		if ( is_wp_error( $shipment ) ) {
			return $shipment;
		}

		if ( ! is_callable( array( $shipment, 'get_refund_preview' ) ) || 'return' !== $shipment->get_type() ) {
			return new WP_Error( 'woocommerce_rest_refund_invalid', _x( 'Only returns can be refunded.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
		}

		return rest_ensure_response( $this->prepare_refund_preview( $shipment ) );
	}

	/**
	 * Refunds a checked return (via the payment gateway in case it supports refunds). Retries with the same request key
	 * return the refund created before.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function refund( $request ) {
		$shipment = $this->get_shipment( $request );

		if ( is_wp_error( $shipment ) ) {
			return $shipment;
		}

		if ( 'return' !== $shipment->get_type() ) {
			return new WP_Error( 'woocommerce_rest_refund_invalid', _x( 'Only returns can be refunded.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$request_key = sanitize_key( (string) $request['request_key'] );

		// Retries of a refund created before (same request key) return it, everything else needs a refund.
		if ( ! $shipment->needs_refund() && ! ( $request_key && $this->has_refund_with_key( $shipment, $request_key ) ) ) {
			return new WP_Error( 'woocommerce_rest_refund_invalid', _x( 'This return does not need a refund.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$refund = $shipment->create_refund(
			array(
				'items'         => $this->parse_items( $request['items'], array( 'quantity', 'deduction' ) ),
				'request_key'   => $request_key,
				// Restocked while checking.
				'restock_items' => false,
			)
		);

		if ( is_wp_error( $refund ) ) {
			$refund->add_data( array( 'status' => 400 ) );

			return $refund;
		}

		return rest_ensure_response(
			array(
				'refund'   => array(
					'id'               => $refund->get_id(),
					'amount'           => (float) $refund->get_amount(),
					'amount_formatted' => self::format_price( $refund->get_amount(), $refund->get_currency() ),
					'refunded_payment' => (bool) $refund->get_refunded_payment(),
				),
				'shipment' => $this->prepare_shipment( wc_stc_get_shipment( $shipment->get_id() ), true ),
			)
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\ReturnShipment $shipment
	 * @param string                               $request_key
	 *
	 * @return bool
	 */
	protected function has_refund_with_key( $shipment, $request_key ) {
		if ( $order = wc_get_order( $shipment->get_order_id() ) ) {
			foreach ( $order->get_refunds() as $refund ) {
				if ( $request_key === $refund->get_meta( '_stc_refund_request_key', true ) && (int) $refund->get_meta( '_shiptastic_return_id', true ) === $shipment->get_id() ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param mixed    $items
	 * @param string[] $keys
	 *
	 * @return array shipment item id => array( key => value )
	 */
	protected function parse_items( $items, $keys ) {
		$parsed = array();

		foreach ( (array) $items as $item_id => $data ) {
			$data = (array) $data;
			$item = array();

			foreach ( $keys as $key ) {
				if ( isset( $data[ $key ] ) ) {
					if ( 'deduction' === $key ) {
						$item[ $key ] = (float) wc_format_decimal( $data[ $key ] );
					} elseif ( 'missing_decision' === $key ) {
						$item[ $key ] = sanitize_key( $data[ $key ] );
					} else {
						$item[ $key ] = absint( $data[ $key ] );
					}
				}
			}

			$parsed[ absint( $item_id ) ] = $item;
		}

		return $parsed;
	}

	/**
	 * @param \Vendidero\Shiptastic\ReturnShipment $shipment
	 *
	 * @return array
	 */
	protected function prepare_refund_preview( $shipment ) {
		$preview  = $shipment->get_refund_preview();
		$order    = $shipment->get_order();
		$currency = $order ? $order->get_currency() : get_woocommerce_currency();
		$format   = function ( $amount ) use ( $currency ) {
			return self::format_price( $amount, $currency );
		};

		if ( is_wp_error( $preview ) ) {
			return array(
				'needs_refund' => false,
				'error'        => $preview->get_error_message(),
			);
		}

		$lines = array();

		foreach ( $preview['lines'] as $line ) {
			$gross   = $line['refund_total'] + array_sum( $line['refund_tax'] ) + $line['deduction'];
			$lines[] = array(
				'item_id'             => $line['item_id'],
				'name'                => $line['name'],
				'quantity'            => $line['qty'],
				'total'               => (float) wc_format_decimal( $gross, wc_get_price_decimals() ),
				'total_formatted'     => $format( $gross ),
				'deduction'           => (float) $line['deduction'],
				'deduction_formatted' => $format( $line['deduction'] ),
			);
		}

		$gateway = $order ? wc_get_payment_gateway_by_order( $order ) : false;

		return array(
			'needs_refund'           => $shipment->needs_refund(),
			'lines'                  => $lines,
			'return_costs'           => $preview['return_costs'],
			'return_costs_formatted' => $format( $preview['return_costs'] ),
			'total'                  => $preview['total'],
			'total_formatted'        => $format( $preview['total'] ),
			'currency'               => $currency,
			'gateway'                => $gateway ? wp_strip_all_tags( $gateway->get_title() ) : '',
			'gateway_refunds'        => $gateway && $order && $gateway->can_refund_order( $order ),
		);
	}

	/**
	 * Plain text price (no HTML, entities decoded), e.g. 60,00 €.
	 *
	 * @param float  $amount
	 * @param string $currency
	 *
	 * @return string
	 */
	protected static function format_price( $amount, $currency ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}

	/**
	 * @param \WC_Order $order
	 *
	 * @return string
	 */
	protected function get_customer_name( $order ) {
		$name = trim( $order->get_formatted_billing_full_name() );

		return '' !== $name ? $name : $order->get_billing_email();
	}

	/**
	 * @param Shipment $shipment
	 * @param bool     $with_items
	 *
	 * @return array
	 */
	public function prepare_shipment( $shipment, $with_items = true ) {
		$order          = $shipment->get_order();
		$order_shipment = $shipment->get_order_shipment();
		$check          = Receiving::get_check_data( $shipment );
		$items          = array();
		$type_title     = 'inbound' === $shipment->get_type() ? _x( 'Inbound shipment', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'Return', 'shipments', 'shiptastic-for-woocommerce' );
		$title          = sprintf( '%1$s #%2$s', $type_title, $shipment->get_shipment_number() );

		if ( $check['split_from'] && ( $parent = wc_stc_get_shipment( $check['split_from'] ) ) ) {
			if ( 'rejected' === $shipment->get_meta( '_resolution', true ) ) {
				/* translators: 1: shipment title 2: number of the shipment it was split from */
				$title = sprintf( _x( '%1$s (rejected from #%2$s)', 'shipments', 'shiptastic-for-woocommerce' ), $title, $parent->get_shipment_number() );
			} else {
				/* translators: 1: shipment title 2: number of the shipment it was split from */
				$title = sprintf( _x( '%1$s (rest of #%2$s)', 'shipments', 'shiptastic-for-woocommerce' ), $title, $parent->get_shipment_number() );
			}
		}

		if ( $with_items && $order && $order_shipment ) {
			foreach ( $shipment->get_items() as $item ) {
				$order_item = $order->get_item( $item->get_order_item_id() );

				if ( ! $order_item ) {
					continue;
				}

				$items[] = array_merge(
					ShipmentLayout::get_item_data( $order_shipment, $order_item ),
					array(
						'id'                   => $item->get_id(),
						'quantity'             => $item->get_quantity(),
						'check'                => isset( $check['items'][ $item->get_id() ] ) ? $check['items'][ $item->get_id() ] : null,
						// The refundable amount of a unit (gross), shown next to deductions.
						'unit_total_formatted' => 'return' === $shipment->get_type() ? Receiving::format_price( $shipment, Receiving::get_unit_total( $shipment, $item->get_id() ) ) : '',
						'unit_total'           => 'return' === $shipment->get_type() ? Receiving::get_unit_total( $shipment, $item->get_id() ) : 0,
					)
				);
			}
		}

		$provider = $shipment->get_shipping_provider_instance();
		$date     = $shipment->get_date_created();

		return array(
			'id'              => $shipment->get_id(),
			'type'            => $shipment->get_type(),
			'number'          => $shipment->get_shipment_number(),
			'title'           => $title,
			'status'          => $shipment->get_status(),
			'status_title'    => wc_stc_get_shipment_status_name( $shipment->get_status(), $shipment->get_type() ),
			'order_id'        => $shipment->get_order_id(),
			'order_number'    => $order ? $order->get_order_number() : '',
			'customer'        => $order ? $this->get_customer_name( $order ) : '',
			'tracking_id'     => $shipment->get_tracking_id(),
			'provider'        => $provider ? $provider->get_title() : '',
			'date'            => $date ? wc_format_datetime( $date ) : '',
			'item_count'      => $shipment->get_item_count(),
			'items'           => $items,
			'is_checked'      => $shipment->is_checked(),
			'is_on_hold'      => $shipment->is_on_hold(),
			// Still expected (e.g. missing units): may be marked as not returned.
			'is_expected'     => in_array( $shipment->get_status(), Receiving::get_expected_statuses(), true ),
			'checked_text'    => $shipment->is_checked() ? Receiving::get_checked_text( $shipment ) : '',
			'needs_refund'    => is_callable( array( $shipment, 'needs_refund' ) ) && $shipment->needs_refund(),
			// Refunded automatically in the background (setting).
			'auto_refund'     => $check['auto_refund'],
			'check'           => $check,
			'currency_symbol' => Receiving::get_currency_symbol( $shipment ),
			'price_format'    => Receiving::get_price_format( $shipment ),
			'edit_url'        => $order ? $order->get_edit_order_url() : '',
			// Changes (e.g. of a shipment stored on the device for checking offline).
			'version'         => $shipment->get_date_modified() ? $shipment->get_date_modified()->getTimestamp() : 0,
		);
	}
}
