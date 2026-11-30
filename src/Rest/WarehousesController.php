<?php

namespace Vendidero\Shiptastic\Rest;

use Vendidero\Shiptastic\Warehouse;
use Vendidero\Shiptastic\Warehouse\Helper;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only warehouse list (wc/v3/shiptastic/warehouses), e.g. to look up the names used by the product `warehouses`
 * field and the shipments `warehouse` param.
 */
class WarehousesController extends \WC_REST_Controller {

	protected $namespace = 'wc/v3';

	protected $rest_base = 'shiptastic/warehouses';

	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'context' => $this->get_context_param( array( 'default' => 'view' ) ),
						'type'    => array(
							'description' => _x( 'Limit result set to warehouses of a fulfillment type.', 'shipments', 'shiptastic-for-woocommerce' ),
							'type'        => 'string',
							'enum'        => array_keys( wc_stc_get_warehouse_types() ),
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<name>[\w-]+)',
			array(
				'args'   => array(
					'name' => array(
						'description' => _x( 'Warehouse name.', 'shipments', 'shiptastic-for-woocommerce' ),
						'type'        => 'string',
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'context' => $this->get_context_param( array( 'default' => 'view' ) ),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		$permission = current_user_can( 'edit_shop_orders' );

		if ( ! apply_filters( 'woocommerce_shiptastic_rest_check_permissions', $permission, 'warehouse', 'read', 0 ) ) {
			return new WP_Error( 'woocommerce_rest_cannot_view', _x( 'Sorry, you cannot list warehouses.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$args = array();

		if ( ! empty( $request['type'] ) ) {
			$args['type'] = wc_clean( wp_unslash( $request['type'] ) );
		}

		$data = array();

		foreach ( Helper::get_warehouse_list( $args ) as $warehouse ) {
			$data[] = $this->prepare_response_for_collection( $this->prepare_item_for_response( $warehouse, $request ) );
		}

		return rest_ensure_response( $data );
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$warehouse = Helper::get_warehouse_by_name( wc_clean( wp_unslash( $request['name'] ) ) );

		if ( ! $warehouse ) {
			return new WP_Error( 'woocommerce_stc_rest_invalid_warehouse', _x( 'Invalid warehouse.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 404 ) );
		}

		return $this->prepare_item_for_response( $warehouse, $request );
	}

	/**
	 * @param Warehouse $warehouse
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function prepare_item_for_response( $warehouse, $request ) {
		$context = ! empty( $request['context'] ) ? $request['context'] : 'view';
		$data    = array(
			'name'                 => $warehouse->get_name(),
			'title'                => $warehouse->get_title(),
			'type'                 => $warehouse->get_type(),
			'default'              => $warehouse->is_default(),
			'priority'             => (int) $warehouse->get_order(),
			'zones'                => array_map( 'absint', $warehouse->get_zones() ),
			'returns_to_warehouse' => $warehouse->get_returns_to_warehouse(),
			'address'              => $warehouse->has_address() ? $warehouse->get_address() : null,
		);

		$data = $this->filter_response_by_context( $data, $context );

		/**
		 * Filter the warehouse data returned by the REST API.
		 *
		 * @param \WP_REST_Response $response
		 * @param Warehouse $warehouse
		 * @param WP_REST_Request $request
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_rest_prepare_warehouse', rest_ensure_response( $data ), $warehouse, $request );
	}

	public function get_item_schema() {
		$schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'shiptastic_warehouse',
			'type'       => 'object',
			'properties' => array(
				'name'                 => array(
					'description' => _x( 'Warehouse name.', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'title'                => array(
					'description' => _x( 'Warehouse title.', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'type'                 => array(
					'description' => _x( 'Fulfillment type.', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'        => 'string',
					'enum'        => array_keys( wc_stc_get_warehouse_types() ),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'default'              => array(
					'description' => _x( 'Whether this is the default warehouse.', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'        => 'boolean',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'priority'             => array(
					'description' => _x( 'Priority (lower values first).', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'        => 'integer',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'zones'                => array(
					'description' => _x( 'Shipping zone IDs the warehouse serves (empty: all zones, 0: locations not covered by other zones).', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'integer' ),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'returns_to_warehouse' => array(
					'description' => _x( 'Whether returns go to this warehouse.', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'        => 'boolean',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'address'              => array(
					'description' => _x( 'Custom address of the warehouse (null: the shipper address).', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'edit' ),
					'readonly'    => true,
				),
			),
		);

		return $this->add_additional_fields_schema( $schema );
	}
}
