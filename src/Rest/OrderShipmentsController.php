<?php

namespace Vendidero\Shiptastic\Rest;

use Vendidero\Shiptastic\Admin\OrderShipments\App;
use Vendidero\Shiptastic\Admin\OrderShipments\Editor;
use Vendidero\Shiptastic\Package;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The shipments of an order as edited within the edit order screen (order shipments app). Each request may contain
 * the changes made within the app (changes + the version they are based on), applied before the request's action.
 * Responses contain the app's (new) state.
 */
class OrderShipmentsController extends \WC_REST_Controller {

	protected $namespace = 'wc/v3';

	protected $rest_base = 'shiptastic/orders/(?P<order_id>[\d]+)';

	public function register_routes() {
		$base    = '/' . $this->rest_base;
		$changes = array(
			'changes' => array(
				'description' => _x( 'Changes of shipment fields and items keyed by shipment id.', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'        => 'object',
				'default'     => array(),
			),
			'version' => array(
				'description' => _x( 'Version of the shipments the changes are based on.', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'        => 'string',
				'default'     => '',
			),
			'moves'   => array(
				'description' => _x( 'Moves of items not sent yet (from, to, item_id, order_item_id, quantity), executed in the order given after applying the changes.', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'        => 'array',
				'items'       => array( 'type' => 'object' ),
				'default'     => array(),
			),
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_state' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					// Not WP_REST_Server::EDITABLE: POST creates shipments.
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $changes,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_shipments' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $changes,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments/validate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'validate' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array_merge(
						$changes,
						array(
							'known_items' => array(
								'description' => _x( 'Shippable quantities per order item id known to the app before the order items changed: units added since are added to the only editable shipment.', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'object',
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/returns',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_return' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array_merge(
						$changes,
						array(
							'items' => array(
								'description' => _x( 'Quantities to return keyed by order item id.', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'object',
								'required'    => true,
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/inbound',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_inbound' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array_merge(
						$changes,
						array(
							'items'    => array(
								'description' => _x( 'Quantities the customer sends in keyed by order item id.', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'object',
								'required'    => true,
							),
							'received' => array(
								'description' => _x( 'Whether the items were received already (e.g. dropped off in person).', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'boolean',
								'default'     => false,
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/inbound/ship-now',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'ship_now' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $changes,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments/(?P<shipment_id>[\d]+)/not-returned',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'not_returned' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $changes,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments/(?P<shipment_id>[\d]+)/resolve',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resolve' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array_merge(
						$changes,
						array(
							'items'     => array(
								'description' => _x( 'Units per shipment item id rejected, still expected or not returned (reject, expected, not_returned).', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'object',
								'default'     => array(),
							),
							'note'      => array(
								'type'    => 'string',
								'default' => '',
							),
							'decisions' => array(
								'description' => _x( 'Decisions per issue key (decision, deduction, note).', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'object',
								'default'     => array(),
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments/(?P<shipment_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_shipment' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $changes,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/items/move',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'move_item' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array_merge(
						$changes,
						array(
							'from'          => array(
								'description' => _x( 'Source: pool (items not yet in a shipment) or a shipment id.', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'string',
								'default'     => '',
							),
							'to'            => array(
								'description' => _x( 'Target: pool, new (a new shipment) or a shipment id.', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'string',
								'default'     => '',
							),
							'item_id'       => array(
								'description' => _x( 'Shipment item id (source shipment), the order item identifies the item if missing.', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'integer',
								'default'     => 0,
							),
							'order_item_id' => array(
								'description' => _x( 'Order item id (source pool).', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'integer',
								'default'     => 0,
							),
							'quantity'      => array(
								'description' => _x( 'Units to move, 0 moves all units.', 'shipments', 'shiptastic-for-woocommerce' ),
								'type'        => 'integer',
								'default'     => 0,
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments/(?P<shipment_id>[\d]+)/items',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_item' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array_merge(
						$changes,
						array(
							'order_item_id' => array(
								'type'     => 'integer',
								'required' => true,
							),
							'quantity'      => array(
								'type'    => 'integer',
								'default' => 0,
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments/(?P<shipment_id>[\d]+)/items/(?P<item_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $changes,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments/(?P<shipment_id>[\d]+)/label',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_label' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments/(?P<shipment_id>[\d]+)/attachments/(?P<attachment_type>[\w-]+)',
			array(
				array(
					// Multipart request containing the file (file).
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_attachment' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_attachment' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/shipments/(?P<shipment_id>[\d]+)/attachments/(?P<attachment_type>[\w-]+)/create',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_attachment' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);
	}

	public function can_edit( $request ) {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return new WP_Error( 'woocommerce_rest_cannot_edit', _x( 'Sorry, you are not allowed to edit shipments.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return \Vendidero\Shiptastic\Order|WP_Error
	 */
	protected function get_order_shipment( $request ) {
		$order          = wc_get_order( absint( $request['order_id'] ) );
		$order_shipment = $order ? wc_stc_get_shipment_order( $order ) : false;

		if ( ! $order_shipment ) {
			return new WP_Error( 'order_not_found', _x( 'The order does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 404 ) );
		}

		return $order_shipment;
	}

	/**
	 * Applies the changes contained within the request (if any).
	 *
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 * @param WP_REST_Request $request
	 * @param array $args See Editor::apply()
	 *
	 * @return true|WP_Error
	 */
	protected function apply_changes( $order_shipment, $request, $args = array() ) {
		$changes = Editor::parse_changes( $request['changes'] );

		if ( empty( $changes ) ) {
			return true;
		}

		if ( Editor::get_version( $order_shipment ) !== (string) $request['version'] ) {
			return new WP_Error(
				'shipments_changed',
				_x( 'The shipments have been changed meanwhile. Please reload the page, your changes have not been saved.', 'shipments', 'shiptastic-for-woocommerce' ),
				array(
					'status' => 409,
					'state'  => App::get_state( $order_shipment ),
				)
			);
		}

		return Editor::apply( $order_shipment, $changes, $args );
	}

	/**
	 * Moves of items made within the app which have not been sent yet (the app sends moves made in a row at once and
	 * along with the next request), see Editor::move_items().
	 *
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 * @param WP_REST_Request $request
	 *
	 * @return true|WP_Error
	 */
	protected function apply_moves( $order_shipment, $request ) {
		$moves = $request->get_param( 'moves' );

		return empty( $moves ) ? true : Editor::move_items( $order_shipment, $moves );
	}

	/**
	 * @param WP_REST_Request $request
	 * @param callable $callback Receives the order shipment (changes applied), returns notices (array) or WP_Error.
	 * @param array $args See Editor::apply()
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	protected function run( $request, $callback, $args = array() ) {
		$order_shipment = $this->get_order_shipment( $request );

		if ( is_wp_error( $order_shipment ) ) {
			return $order_shipment;
		}

		$applied = $this->apply_changes( $order_shipment, $request, $args );

		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		$moved = $this->apply_moves( $order_shipment, $request );

		if ( is_wp_error( $moved ) ) {
			// Moves before the failing one are saved: the app needs the new state.
			$moved->add_data( array_merge( (array) $moved->get_error_data(), array( 'state' => App::get_state( $order_shipment ) ) ) );

			return $moved;
		}

		$notices = $callback ? call_user_func( $callback, $order_shipment ) : array();

		if ( is_wp_error( $notices ) ) {
			$data = (array) $notices->get_error_data();

			// Changes applied before the action failed are saved: the app needs the new state.
			$notices->add_data( array_merge( $data, array( 'state' => App::get_state( $order_shipment ) ) ) );

			return $notices;
		}

		return rest_ensure_response(
			array(
				'state'   => App::get_state( $order_shipment ),
				'notices' => array_values( (array) $notices ),
			)
		);
	}

	public function get_state( $request ) {
		return $this->run( $request, null );
	}

	public function save( $request ) {
		return $this->run( $request, null );
	}

	/**
	 * Order items changed (e.g. added or removed within the order items meta box): sync the editable shipments.
	 */
	public function validate( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				$order_shipment->validate_shipments();

				if ( is_array( $request['known_items'] ) ) {
					$known_items = array();

					foreach ( $request['known_items'] as $order_item_id => $quantity ) {
						$known_items[ absint( $order_item_id ) ] = absint( $quantity );
					}

					return self::add_new_order_items( $order_shipment, $known_items );
				}

				return array();
			},
			array( 'validate' => 'shipments' )
		);
	}

	public function create_shipments( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) {
				if ( ! $order_shipment->needs_shipping() ) {
					return new WP_Error( 'no_items_left', _x( 'This order contains enough shipments already.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				// Backordered units are excluded and may be added manually.
				$shipments = $order_shipment->create_shipments();
				$notice    = self::get_backorder_notice( $order_shipment );

				if ( is_wp_error( $shipments ) ) {
					return new WP_Error( 'create_failed', $shipments->get_error_message(), array( 'status' => 400 ) );
				} elseif ( empty( $shipments ) ) {
					return new WP_Error( 'create_failed', $notice ? $notice['message'] : _x( 'There was an error while adding the shipment', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				return $notice ? array( $notice ) : array();
			}
		);
	}

	public function create_return( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				if ( ! $order_shipment->needs_return() ) {
					return new WP_Error( 'no_items_left', _x( 'This order contains enough returns already.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				$items = array();

				foreach ( (array) $request['items'] as $order_item_id => $quantity ) {
					if ( absint( $quantity ) > 0 ) {
						$items[ absint( $order_item_id ) ] = absint( $quantity );
					}
				}

				if ( empty( $items ) ) {
					return new WP_Error( 'no_items', _x( 'Please choose at least one item to return.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				$returns = $order_shipment->create_returns( $items );

				if ( is_wp_error( $returns ) ) {
					return new WP_Error( 'create_failed', $returns->get_error_message(), array( 'status' => 400 ) );
				} elseif ( empty( $returns ) ) {
					return new WP_Error( 'create_failed', _x( 'There was an error processing the shipment', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				return array();
			}
		);
	}

	/**
	 * Creates an inbound shipment for the items the customer sends in (e.g. for repair). Items received already
	 * (e.g. dropped off in person) are marked as delivered, without a label (self-arranged).
	 */
	public function create_inbound( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				if ( ! $order_shipment->needs_inbound() ) {
					return new WP_Error( 'no_items_left', _x( 'This order contains enough inbound shipments already.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				$items = array();

				foreach ( (array) $request['items'] as $order_item_id => $quantity ) {
					if ( absint( $quantity ) > 0 ) {
						$items[ absint( $order_item_id ) ] = absint( $quantity );
					}
				}

				if ( empty( $items ) ) {
					return new WP_Error( 'no_items', _x( 'Please choose at least one item.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				$props = array();

				if ( wc_string_to_bool( $request['received'] ) ) {
					$props['is_self_arranged'] = true;
				}

				$shipment = $order_shipment->create_inbound_shipment( $items, $props );

				if ( is_wp_error( $shipment ) ) {
					return new WP_Error( 'create_failed', $shipment->get_error_message(), array( 'status' => 400 ) );
				}

				if ( wc_string_to_bool( $request['received'] ) ) {
					$shipment->update_status( 'checked' );
				}

				return array();
			}
		);
	}

	/**
	 * Decision on an incoming shipment on hold (receiving): accepted, rejected, still expected or not returned units.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function resolve( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				$shipment = $this->get_request_shipment( $order_shipment, $request );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				if ( ! \Vendidero\Shiptastic\Receiving::current_user_can_decide() ) {
					return new WP_Error( 'woocommerce_rest_cannot_decide', _x( 'Sorry, you cannot decide on shipments on hold.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
				}

				// Decisions per issue (unit), see Receiving::resolve_issues().
				if ( ! empty( $request['decisions'] ) ) {
					$result = \Vendidero\Shiptastic\Receiving::resolve_issues( $shipment, (array) $request['decisions'], sanitize_textarea_field( (string) $request['note'] ) );
				} else {
					$result = null;
				}

				$decisions = array();

				foreach ( (array) $request['items'] as $item_id => $data ) {
					$data                            = (array) $data;
					$decisions[ absint( $item_id ) ] = array(
						'reject'       => absint( isset( $data['reject'] ) ? $data['reject'] : 0 ),
						'expected'     => absint( isset( $data['expected'] ) ? $data['expected'] : 0 ),
						'not_returned' => absint( isset( $data['not_returned'] ) ? $data['not_returned'] : 0 ),
					);
				}

				if ( null === $result ) {
					$result = \Vendidero\Shiptastic\Receiving::resolve( $shipment, $decisions, sanitize_textarea_field( (string) $request['note'] ) );
				}

				if ( is_wp_error( $result ) ) {
					$result->add_data( array( 'status' => 400 ) );

					return $result;
				}

				// What the decision created, e.g. "Return #124 rejected, return #125 still expected".
				$parts = array();

				foreach ( array( 'rejected', 'expected' ) as $key ) {
					if ( ! empty( $result[ $key ] ) && ( $new = wc_stc_get_shipment( $result[ $key ] ) ) ) {
						/* translators: %s shipment number */
						$parts[] = sprintf( 'rejected' === $key ? _x( '#%s rejected', 'shipments', 'shiptastic-for-woocommerce' ) : _x( '#%s still expected', 'shipments', 'shiptastic-for-woocommerce' ), $new->get_shipment_number() );
					}
				}

				/* translators: 1: shipment number 2: status, e.g. Checked */
				$message = sprintf( _x( 'Decision saved: #%1$s is %2$s.', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_shipment_number(), wc_stc_get_shipment_status_name( $result['status'], $shipment->get_type() ) );

				if ( ! empty( $parts ) ) {
					$message .= ' ' . implode( ', ', $parts ) . '.';
				}

				return array(
					array(
						'type'    => 'success',
						'message' => $message,
					),
				);
			}
		);
	}

	/**
	 * Marks a still expected incoming shipment as not returned (receiving).
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function not_returned( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				if ( ! \Vendidero\Shiptastic\Receiving::current_user_can_decide() ) {
					return new WP_Error( 'woocommerce_rest_cannot_decide', _x( 'Sorry, you cannot decide on shipments on hold.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
				}

				$shipment = $this->get_request_shipment( $order_shipment, $request );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				$result = \Vendidero\Shiptastic\Receiving::mark_not_returned( $shipment );

				if ( is_wp_error( $result ) ) {
					$result->add_data( array( 'status' => 400 ) );

					return $result;
				}

				return array();
			}
		);
	}

	/**
	 * Ships the other items of an order right away instead of holding them back until the items the customer
	 * sends in (e.g. for repair) were received.
	 */
	public function ship_now( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) {
				$order_shipment->set_ships_items_now( true );
				$order_shipment->get_order()->save();

				return array();
			}
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 * @param WP_REST_Request $request
	 *
	 * @return \Vendidero\Shiptastic\Shipment|WP_Error
	 */
	protected function get_request_shipment( $order_shipment, $request ) {
		$shipment = $order_shipment->get_shipment( absint( $request['shipment_id'] ) );

		if ( ! $shipment ) {
			return new WP_Error( 'shipment_not_found', _x( 'The shipment does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 404 ) );
		}

		// Make sure we are working based on the current instance.
		$shipment->set_order_shipment( $order_shipment );

		return $shipment;
	}

	public function delete_shipment( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				$shipment = $this->get_request_shipment( $order_shipment, $request );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				if ( ! $shipment->is_editable() ) {
					return new WP_Error( 'shipment_not_editable', _x( 'The shipment cannot be deleted.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				$shipment_id = $shipment->get_id();

				/*
				 * The order deletes the shipment while saving. Deleting the (same) instance directly before would delete
				 * it twice: the second deletion (id 0) saves - re-creates - the shipment first.
				 */
				$order_shipment->remove_shipment( $shipment_id );

				if ( $shipment->is_incoming() ) {
					$order_shipment->validate_shipments();
				} else {
					$order_shipment->save();
				}

				if ( wc_stc_get_shipment( $shipment_id ) ) {
					return new WP_Error( 'delete_failed', _x( 'There was an error processing the shipment', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				return array();
			}
		);
	}

	public function add_item( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				$shipment = $this->get_request_shipment( $order_shipment, $request );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				if ( ! $shipment->is_editable() ) {
					return new WP_Error( 'shipment_not_editable', _x( 'The shipment is not editable.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				$order_item_id = absint( $request['order_item_id'] );
				$quantity      = absint( $request['quantity'] );
				$error         = new WP_Error( 'add_item_failed', _x( 'The item cannot be added to the shipment.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );

				if ( 'inbound' === $shipment->get_type() ) {
					$order_item    = $order_shipment->get_order()->get_item( $order_item_id );
					$quantity_left = $order_item && ! $shipment->get_item_by_order_item_id( $order_item_id ) ? $order_shipment->get_item_quantity_left_for_inbound( $order_item ) : 0;
					$quantity      = $quantity ? min( $quantity, $quantity_left ) : $quantity_left;
					$item          = $quantity > 0 ? wc_stc_create_shipment_item( $shipment, $order_item, array( 'quantity' => $quantity ) ) : false;

					if ( ! $item || is_wp_error( $item ) ) {
						return $error;
					}

					$shipment->add_item( $item );
				} elseif ( 'return' === $shipment->get_type() ) {
					$shipment_item = $order_shipment->get_simple_shipment_item( $order_item_id );

					if ( ! $shipment_item || $shipment->get_item_by_order_item_id( $order_item_id ) ) {
						return $error;
					}

					$quantity_left = $order_shipment->get_item_quantity_left_for_returning( $order_item_id );
					$quantity      = $quantity ? min( $quantity, $quantity_left ) : $quantity_left;

					if ( $quantity <= 0 || ! ( $item = wc_stc_create_return_shipment_item( $shipment, $shipment_item, array( 'quantity' => $quantity ) ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
						return $error;
					}

					$shipment->add_item( $item );
				} else {
					$order_item = $order_shipment->get_order()->get_item( $order_item_id );

					if ( ! $order_item ) {
						return $error;
					}

					if ( \Vendidero\Shiptastic\Packing\InnerBoxes::order_item_has_boxes( $order_item ) ) {
						// Inner boxes: all boxes still available are added.
						$added = $shipment->add_order_item( $order_item, $quantity ? $quantity : false );

						if ( empty( $added ) ) {
							return $error;
						}
					} else {
						if ( $shipment->get_item_by_order_item_id( $order_item_id ) ) {
							return $error;
						}

						$quantity_left = $order_shipment->get_item_quantity_left_for_shipping( $order_item );
						$quantity      = $quantity ? min( $quantity, $quantity_left ) : $quantity_left;
						$item          = $quantity > 0 ? wc_stc_create_shipment_item( $shipment, $order_item, array( 'quantity' => $quantity ) ) : false;

						if ( ! $item || is_wp_error( $item ) ) {
							return $error;
						}

						$shipment->add_item( $item );
					}
				}

				$shipment->save();

				return array();
			}
		);
	}

	/**
	 * Moves units of an item between the items not yet in a shipment (pool), editable shipments and a new shipment
	 * (from, to, item_id, order_item_id, quantity). Several moves are passed as moves (see run()), e.g. by the app.
	 */
	public function move_item( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				if ( '' === (string) $request['from'] ) {
					return array();
				}

				$result = Editor::move_items(
					$order_shipment,
					array(
						array(
							'from'          => $request['from'],
							'to'            => $request['to'],
							'item_id'       => $request['item_id'],
							'order_item_id' => $request['order_item_id'],
							'quantity'      => $request['quantity'],
						),
					)
				);

				return is_wp_error( $result ) ? $result : array();
			}
		);
	}

	public function delete_item( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				$shipment = $this->get_request_shipment( $order_shipment, $request );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				$item = $shipment->get_item( absint( $request['item_id'] ) );

				if ( ! $shipment->is_editable() || ! $item || $item->is_readonly() ) {
					return new WP_Error( 'delete_item_failed', _x( 'The item cannot be removed from the shipment.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				$shipment->remove_item( $item->get_id() );
				$shipment->save();

				return array();
			}
		);
	}

	public function delete_label( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				$shipment = $this->get_request_shipment( $order_shipment, $request );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				if ( ! $shipment->get_label() || ! $shipment->delete_label( true ) ) {
					return new WP_Error( 'delete_label_failed', _x( 'There was an error deleting the label.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				return array();
			}
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 * @param WP_REST_Request $request
	 *
	 * @return string|WP_Error The attachment type requested (supported by the shipment).
	 */
	protected function get_request_attachment_type( $shipment, $request ) {
		$attachment_type = sanitize_key( $request['attachment_type'] );

		if ( ! array_key_exists( $attachment_type, $shipment->get_supported_attachment_types() ) ) {
			/* translators: %s: attachment type */
			return new WP_Error( 'attachment_not_supported', sprintf( _x( 'The shipment does not support attachments of type %s.', 'shipments', 'shiptastic-for-woocommerce' ), $attachment_type ), array( 'status' => 400 ) );
		}

		return $attachment_type;
	}

	public function upload_attachment( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				$shipment = $this->get_request_shipment( $order_shipment, $request );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				$attachment_type = $this->get_request_attachment_type( $shipment, $request );

				if ( is_wp_error( $attachment_type ) ) {
					return $attachment_type;
				}

				$type_data = wc_stc_get_shipment_attachment_type_data( $attachment_type, $shipment->get_type() );
				$files     = $request->get_file_params();
				$type_name = wc_stc_get_shipment_attachment_type_name( $type_data );

				if ( ! wc_stc_shipment_attachment_type_supports( $type_data, 'upload' ) || empty( $files['file'] ) ) {
					return new WP_Error( 'upload_failed', _x( 'There was an error processing the shipment', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				$file_type = wp_check_filetype( $files['file']['name'] );

				if ( ! in_array( $file_type['type'], (array) $type_data['mime_types'], true ) ) {
					/* translators: 1: attachment type name 2: error message */
					return new WP_Error( 'upload_failed', sprintf( _x( 'There was an error uploading the %1$s: %2$s', 'shipments', 'shiptastic-for-woocommerce' ), $type_name, _x( 'This file type is not supported.', 'shipments', 'shiptastic-for-woocommerce' ) ), array( 'status' => 400 ) );
				}

				$attachment = wc_stc_create_shipment_attachment( $attachment_type );

				// Attachments of extensions (e.g. generated documents) may not store files: uploads are stored as default attachments.
				if ( ! is_wp_error( $attachment ) && ! is_callable( array( $attachment, 'set_relative_path' ) ) ) {
					$attachment = wc_stc_create_shipment_attachment( $attachment_type, true );
				}

				if ( is_wp_error( $attachment ) || ! $attachment ) {
					return new WP_Error( 'upload_failed', _x( 'There was an error processing the shipment', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				require_once ABSPATH . 'wp-admin/includes/file.php';

				Package::set_upload_dir_filter();
				$file = wp_handle_upload( $files['file'], array( 'test_form' => false ) );
				Package::unset_upload_dir_filter();

				if ( isset( $file['error'] ) ) {
					/* translators: 1: attachment type name 2: error message */
					return new WP_Error( 'upload_failed', sprintf( _x( 'There was an error uploading the %1$s: %2$s', 'shipments', 'shiptastic-for-woocommerce' ), $type_name, $file['error'] ), array( 'status' => 400 ) );
				}

				$attachment->set_relative_path( $file['file'] );
				$attachment->set_extension( $file['type'] );

				$shipment->add_attachment( $attachment );
				$shipment->save();

				return array();
			}
		);
	}

	public function create_attachment( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				$shipment = $this->get_request_shipment( $order_shipment, $request );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				$attachment_type = $this->get_request_attachment_type( $shipment, $request );

				if ( is_wp_error( $attachment_type ) ) {
					return $attachment_type;
				}

				$result = wc_stc_create_or_update_shipment_attachment( $shipment, $attachment_type );

				if ( true !== $result ) {
					$messages = is_wp_error( $result ) ? $result->get_error_messages() : array();

					return new WP_Error( 'create_attachment_failed', $messages ? implode( ' ', $messages ) : _x( 'There was an error creating the attachment.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				return array();
			}
		);
	}

	public function delete_attachment( $request ) {
		return $this->run(
			$request,
			function ( $order_shipment ) use ( $request ) {
				$shipment = $this->get_request_shipment( $order_shipment, $request );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				$attachment_type = $this->get_request_attachment_type( $shipment, $request );

				if ( is_wp_error( $attachment_type ) ) {
					return $attachment_type;
				}

				if ( ! $shipment->get_attachment( $attachment_type ) || ! $shipment->remove_attachment( $attachment_type ) ) {
					return new WP_Error( 'delete_attachment_failed', _x( 'There was an error deleting the attachment.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}

				$shipment->save();

				return array();
			}
		);
	}

	/**
	 * Order items changed (e.g. within the order items meta box): units added since the app knew the order items
	 * (new order items or increased quantities, see $known_items) are added to the shipment in case the order contains
	 * exactly one editable shipment. Otherwise they are left for shipping (e.g. to create a new shipment). Backordered
	 * units are not added (notice).
	 *
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 * @param array                       $known_items Order item id => shippable quantity known to the app.
	 *
	 * @return array Notices
	 */
	protected static function add_new_order_items( $order_shipment, $known_items ) {
		$editable = array_values(
			array_filter(
				$order_shipment->get_simple_shipments(),
				function ( $shipment ) {
					return $shipment->is_editable();
				}
			)
		);

		if ( 1 !== count( $editable ) ) {
			return array();
		}

		$shipment  = $editable[0];
		$order     = $order_shipment->get_order();
		$available = $order_shipment->get_available_items_for_shipment(
			array(
				'shipment_id'              => $shipment->get_id(),
				'exclude_current_shipment' => true,
			)
		);
		$backorder = false;
		$added     = false;

		foreach ( $available as $order_item_id => $item_data ) {
			$order_item = ! empty( $item_data['inner_boxes'] ) ? false : $order->get_item( $order_item_id );

			if ( ! $order_item ) {
				continue;
			}

			$known     = isset( $known_items[ $order_item_id ] ) ? absint( $known_items[ $order_item_id ] ) : 0;
			$new_units = (int) $order_shipment->get_shippable_item_quantity( $order_item ) - $known;

			if ( $new_units <= 0 ) {
				continue;
			}

			$existing    = $shipment->get_item_by_order_item_id( $order_item_id );
			$in_shipment = $existing ? (int) $existing->get_quantity() : 0;
			$backordered = (int) $order_shipment->get_item_backordered_quantity( $order_item );
			// Units left for shipping (incl. the ones of this shipment), backordered units excluded.
			$quantity = min( $new_units, (int) $item_data['max_quantity'] - $in_shipment - $backordered );

			if ( $quantity < $new_units && $backordered > 0 ) {
				$backorder = true;
			}

			if ( $quantity <= 0 ) {
				continue;
			}

			if ( $existing ) {
				$existing->sync( array( 'quantity' => $in_shipment + $quantity ) );
			} else {
				$shipment->add_item( wc_stc_create_shipment_item( $shipment, $order_item, array( 'quantity' => $quantity ) ) );
			}

			$added = true;
		}

		if ( $added ) {
			$shipment->sync_packaging();
			$shipment->save();
		}

		$notice = $backorder ? self::get_backorder_notice( $order_shipment ) : null;

		return $notice ? array( $notice ) : array();
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 *
	 * @return array|null Warning notice in case backordered units were not added to shipments: type, message.
	 */
	public static function get_backorder_notice( $order_shipment ) {
		$lines = array();

		foreach ( $order_shipment->get_backordered_items_left_for_shipping() as $data ) {
			$lines[] = sprintf( '%1$s × %2$s', $data['quantity'], wp_strip_all_tags( $data['item']->get_name() ) );
		}

		if ( empty( $lines ) ) {
			return null;
		}

		return array(
			'type'    => 'warning',
			/* translators: 1: list of backordered items 2: "Add item" button label */
			'message' => sprintf( _x( 'Not added due to backorder: %1$s. You may add these items manually by increasing the quantity within a shipment or via "%2$s".', 'shipments', 'shiptastic-for-woocommerce' ), implode( ', ', $lines ), _x( 'Add item', 'shipments', 'shiptastic-for-woocommerce' ) ),
		);
	}
}
