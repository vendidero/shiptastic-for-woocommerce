<?php
/**
 * Initializes blocks in WordPress.
 *
 * @package WooCommerce/Blocks
 */
namespace Vendidero\Shiptastic;

use Vendidero\Shiptastic\Rest\ShipmentsController;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

class Api {

	public static function init() {
		add_filter( 'woocommerce_rest_api_get_rest_namespaces', array( __CLASS__, 'register_controllers' ) );

		add_filter( 'woocommerce_rest_shop_order_schema', array( __CLASS__, 'order_shipments_schema' ), 10 );
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( __CLASS__, 'prepare_order_shipments' ), 15, 3 );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( __CLASS__, 'insert_order_shipments' ), 10, 3 );

		add_filter( 'woocommerce_rest_product_schema', array( __CLASS__, 'product_schema' ) );
		add_filter( 'woocommerce_rest_product_variation_schema', array( __CLASS__, 'product_variation_schema' ) );

		add_filter( 'woocommerce_rest_pre_insert_product_object', array( __CLASS__, 'update_product' ), 10, 2 );
		add_filter( 'woocommerce_rest_pre_insert_product_variation_object', array( __CLASS__, 'update_product' ), 10, 2 );

		add_filter( 'woocommerce_rest_prepare_product_object', array( __CLASS__, 'prepare_product' ), 10, 3 );
		add_filter( 'woocommerce_rest_prepare_product_variation_object', array( __CLASS__, 'prepare_product' ), 10, 3 );
	}

	public static function prepare_product( $response, $product_object, $request ) {
		if ( $product = wc_get_product( $product_object ) ) {
			$context = ! empty( $request['context'] ) ? $request['context'] : 'view';

			$response->set_data( array_replace_recursive( $response->data, self::get_product_data( $product, $context ) ) );
		}

		return $response;
	}

	private static function get_product_data( $product, $context = 'view' ) {
		$data = array();

		if ( $shipments_product = wc_shiptastic_get_product( $product ) ) {
			$data['hs_code']  = $shipments_product->get_hs_code( $context );
			$data['mid_code'] = $shipments_product->get_mid_code( $context );

			if ( ! is_callable( array( $product, 'get_customs_description' ) ) ) {
				$data['customs_description'] = $shipments_product->get_customs_description( $context );
			}

			$data['manufacture_country'] = $shipments_product->get_manufacture_country( $context );
			$data['shipping_weight']     = $shipments_product->get_shipping_weight( $context );
			$data['shipping_dimensions'] = array(
				'length' => $shipments_product->get_shipping_length( $context ),
				'width'  => $shipments_product->get_shipping_width( $context ),
				'height' => $shipments_product->get_shipping_height( $context ),
			);
			$data['warehouses']          = \Vendidero\Shiptastic\Warehouse\ProductData::get_entries( $product );
		}

		return $data;
	}

	/**
	 * @param \WC_Product $product
	 * @param $request
	 *
	 * @return \WC_Product $product
	 *
	 * @throws \WC_REST_Exception Invalid warehouse entries.
	 */
	public static function update_product( $product, $request ) {
		if ( is_a( $product, 'WC_Product' ) && ( $shipments_product = wc_shiptastic_get_product( $product ) ) ) {
			if ( isset( $request['warehouses'] ) ) {
				$result = \Vendidero\Shiptastic\Warehouse\ProductData::set_entries( $product, $request['warehouses'] );

				if ( is_wp_error( $result ) ) {
					throw new \WC_REST_Exception( esc_html( $result->get_error_code() ), esc_html( $result->get_error_message() ), 400 );
				}
			}

			if ( ! is_callable( array( $product, 'get_customs_description' ) ) && isset( $request['customs_description'] ) ) {
				$shipments_product->set_customs_description( wc_clean( wp_unslash( $request['customs_description'] ) ) );
			}

			if ( isset( $request['hs_code'] ) ) {
				$shipments_product->set_hs_code( wc_clean( wp_unslash( $request['hs_code'] ) ) );
			}

			if ( isset( $request['manufacture_country'] ) ) {
				$shipments_product->set_manufacture_country( wc_clean( wp_unslash( $request['manufacture_country'] ) ) );
			}

			if ( isset( $request['mid_code'] ) ) {
				$shipments_product->set_mid_code( wc_clean( wp_unslash( $request['mid_code'] ) ) );
			}

			// Virtual.
			if ( isset( $request['virtual'] ) && true === $request['virtual'] ) {
				$shipments_product->set_shipping_weight( '' );
				$shipments_product->set_shipping_length( '' );
				$shipments_product->set_shipping_width( '' );
				$shipments_product->set_shipping_height( '' );
			} else {
				// Weight.
				if ( isset( $request['shipping_weight'] ) ) {
					$shipments_product->set_shipping_weight( $request['shipping_weight'] );
				}

				// Height.
				if ( isset( $request['shipping_dimensions']['height'] ) ) {
					$shipments_product->set_shipping_height( $request['shipping_dimensions']['height'] );
				}

				// Width.
				if ( isset( $request['shipping_dimensions']['width'] ) ) {
					$shipments_product->set_shipping_width( $request['shipping_dimensions']['width'] );
				}

				// Length.
				if ( isset( $request['shipping_dimensions']['length'] ) ) {
					$shipments_product->set_shipping_length( $request['shipping_dimensions']['length'] );
				}
			}
		}

		return $product;
	}

	/**
	 * Schema of a product's warehouse entries, see ProductData.
	 *
	 * @param bool $is_variation
	 *
	 * @return array
	 */
	protected static function get_warehouses_schema( $is_variation = false ) {
		return array(
			'description' => $is_variation ? _x( 'The warehouses the variation lives in (as its parent) with its stock (null: not tracked) and storage location (inherited from the parent unless overridden). Updating replaces the variation\'s stock and location overrides.', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'The warehouses the product lives in with its stock (the default warehouse\'s stock is the share of the stock quantity left, null: not tracked) and storage location. Updating replaces all entries, the default warehouse is kept unless other warehouses are listed only.', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'array',
			'context'     => array( 'view', 'edit' ),
			'items'       => array(
				'type'       => 'object',
				'properties' => array(
					'name'     => array(
						'description' => _x( 'Warehouse name.', 'shipments', 'shiptastic-for-woocommerce' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
					),
					'title'    => array(
						'description' => _x( 'Warehouse title.', 'shipments', 'shiptastic-for-woocommerce' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'default'  => array(
						'description' => _x( 'Whether this is the default warehouse.', 'shipments', 'shiptastic-for-woocommerce' ),
						'type'        => 'boolean',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'stock'    => array(
						'description' => _x( 'Stock within the warehouse (null: not tracked). Ignored for the default warehouse.', 'shipments', 'shiptastic-for-woocommerce' ),
						'type'        => array( 'integer', 'null' ),
						'context'     => array( 'view', 'edit' ),
					),
					'location' => array(
						'description' => _x( 'Storage location within the warehouse.', 'shipments', 'shiptastic-for-woocommerce' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
					),
				),
			),
		);
	}

	/**
	 * Extend product variation schema.
	 *
	 *
	 * @param array $schema_properties Data used to create the product.
	 *
	 * @return array
	 */
	public static function product_variation_schema( $schema_properties ) {
		if ( ! Package::woo_has_customs_fields() ) {
			$schema_properties['customs_description'] = array(
				'description' => _x( 'Customs description', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			);
		}

		$schema_properties['hs_code'] = array(
			'description' => _x( 'HS-Code (Customs)', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);

		$schema_properties['mid_code'] = array(
			'description' => _x( 'MID (Customs)', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);

		$schema_properties['manufacture_country'] = array(
			'description' => _x( 'Country of manufacture', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);

		$weight_unit_label = Package::get_weight_unit_label( get_option( 'woocommerce_weight_unit', 'kg' ) );

		$schema_properties['shipping_weight'] = array(
			'description' => sprintf( _x( 'Shipping weight (%s).', 'shipments', 'shiptastic-for-woocommerce' ), $weight_unit_label ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
		);

		$dimension_unit_label = Package::get_dimensions_unit_label( get_option( 'woocommerce_dimension_unit', 'cm' ) );

		$schema_properties['shipping_dimensions'] = array(
			'description' => _x( 'Product shipping dimensions.', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'object',
			'context'     => array( 'view', 'edit' ),
			'properties'  => array(
				'length' => array(
					/* translators: %s: dimension unit */
					'description' => sprintf( _x( 'Shipping length (%s).', 'shipments', 'shiptastic-for-woocommerce' ), $dimension_unit_label ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
				),
				'width'  => array(
					/* translators: %s: dimension unit */
					'description' => sprintf( _x( 'Shipping width (%s).', 'shipments', 'shiptastic-for-woocommerce' ), $dimension_unit_label ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
				),
				'height' => array(
					/* translators: %s: dimension unit */
					'description' => sprintf( _x( 'Shipping height (%s).', 'shipments', 'shiptastic-for-woocommerce' ), $dimension_unit_label ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
				),
			),
		);

		$schema_properties['warehouses'] = self::get_warehouses_schema( true );

		return $schema_properties;
	}

	/**
	 * Extend product schema.
	 *
	 *
	 * @param array $schema_properties Data used to create the product.
	 *
	 * @return array
	 */
	public static function product_schema( $schema_properties ) {
		if ( ! Package::woo_has_customs_fields() ) {
			$schema_properties['customs_description'] = array(
				'description' => _x( 'Customs description', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
			);
		}

		$schema_properties['hs_code'] = array(
			'description' => _x( 'HS-Code (Customs)', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
		);

		$schema_properties['mid_code'] = array(
			'description' => _x( 'MID (Customs)', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
		);

		$schema_properties['manufacture_country'] = array(
			'description' => _x( 'Country of manufacture (Customs)', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
		);

		$weight_unit_label = Package::get_weight_unit_label( get_option( 'woocommerce_weight_unit', 'kg' ) );

		$schema_properties['shipping_weight'] = array(
			'description' => sprintf( _x( 'Shipping weight (%s).', 'shipments', 'shiptastic-for-woocommerce' ), $weight_unit_label ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
		);

		$dimension_unit_label = Package::get_dimensions_unit_label( get_option( 'woocommerce_dimension_unit', 'cm' ) );

		$schema_properties['shipping_dimensions'] = array(
			'description' => _x( 'Product shipping dimensions.', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'object',
			'context'     => array( 'view', 'edit' ),
			'properties'  => array(
				'length' => array(
					/* translators: %s: dimension unit */
					'description' => sprintf( _x( 'Shipping length (%s).', 'shipments', 'shiptastic-for-woocommerce' ), $dimension_unit_label ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
				),
				'width'  => array(
					/* translators: %s: dimension unit */
					'description' => sprintf( _x( 'Shipping width (%s).', 'shipments', 'shiptastic-for-woocommerce' ), $dimension_unit_label ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
				),
				'height' => array(
					/* translators: %s: dimension unit */
					'description' => sprintf( _x( 'Shipping height (%s).', 'shipments', 'shiptastic-for-woocommerce' ), $dimension_unit_label ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
				),
			),
		);

		$schema_properties['warehouses'] = self::get_warehouses_schema( false );

		return $schema_properties;
	}

	/**
	 * @param \WC_Order $order
	 * @param WP_REST_Request $request
	 * @param bool $creating
	 *
	 * @return \WC_Order
	 */
	public static function insert_order_shipments( $order, $request, $creating ) {
		if ( isset( $request['pickup_location_code'] ) ) {
			$order->update_meta_data( '_pickup_location_code', wc_clean( $request['pickup_location_code'] ) );
		}

		if ( isset( $request['pickup_location_customer_number'] ) ) {
			$order->update_meta_data( '_pickup_location_customer_number', wc_clean( $request['pickup_location_customer_number'] ) );
		}

		return $order;
	}

	/**
	 * @param WP_REST_Response $response
	 * @param $post
	 * @param WP_REST_Request $request
	 *
	 * @return mixed
	 */
	public static function prepare_order_shipments( $response, $post, $request ) {
		$order               = wc_get_order( $post );
		$response_order_data = $response->get_data();
		$response_order_data = wp_parse_args(
			$response_order_data,
			array(
				'shipments'                       => array(),
				'shipping_status'                 => 'no-shipping-needed',
				'return_status'                   => 'no-return-needed',
				'shipping_provider'               => '',
				'pickup_location_code'            => '',
				'pickup_location_customer_number' => '',
			)
		);

		if ( $order ) {
			$order_shipment = wc_stc_get_shipment_order( $order );
			$shipments      = $order_shipment->get_shipments();
			$provider       = $order_shipment->get_shipping_provider();

			if ( ! empty( $shipments ) ) {
				foreach ( $shipments as $shipment ) {
					$response_order_data['shipments'][] = ShipmentsController::prepare_shipment( $shipment, 'view', $request['dp'] );
				}
			}

			$response_order_data['shipping_status']                 = $order_shipment->get_shipping_status();
			$response_order_data['return_status']                   = $order_shipment->get_return_status();
			$response_order_data['shipping_provider']               = $provider ? $provider->get_name() : '';
			$response_order_data['pickup_location_code']            = $order_shipment->get_pickup_location_code();
			$response_order_data['pickup_location_customer_number'] = $order_shipment->get_pickup_location_customer_number();
		}

		$response->set_data( $response_order_data );

		return $response;
	}

	public static function order_shipments_schema( $schema_properties ) {
		$statuses = array_keys( wc_stc_get_shipment_order_shipping_statuses() );

		$schema_properties['shipments'] = array(
			'description' => _x( 'List of shipments.', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'array',
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
			'items'       => ShipmentsController::get_single_item_schema(),
		);

		$schema_properties['shipping_status'] = array(
			'description' => _x( 'Shipping status', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'enum'        => $statuses,
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);

		$schema_properties['return_status'] = array(
			'description' => _x( 'Return status', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'enum'        => $statuses,
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);

		$schema_properties['shipping_provider'] = array(
			'description' => _x( 'Shipping service provider', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);

		$schema_properties['pickup_location_code'] = array(
			'description' => _x( 'Pickup location code', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
		);

		$schema_properties['pickup_location_customer_number'] = array(
			'description' => _x( 'Pickup location customer number', 'shipments', 'shiptastic-for-woocommerce' ),
			'type'        => 'string',
			'context'     => array( 'view', 'edit' ),
		);

		return $schema_properties;
	}

	protected static function get_shipment_statuses() {
		$statuses = array_keys( wc_stc_get_shipment_statuses() );

		return $statuses;
	}

	public static function register_controllers( $controller ) {
		$controller['wc/v3']['shipments']                  = ShipmentsController::class;
		$controller['wc/v3']['shiptastic-fulfillment']     = \Vendidero\Shiptastic\Rest\FulfillmentController::class;
		$controller['wc/v3']['shiptastic-warehouses']      = \Vendidero\Shiptastic\Rest\WarehousesController::class;
		$controller['wc/v3']['shiptastic-handovers']       = \Vendidero\Shiptastic\Rest\HandoversController::class;
		$controller['wc/v3']['shiptastic-receiving']       = \Vendidero\Shiptastic\Rest\ReceivingController::class;
		$controller['wc/v3']['shiptastic-order-shipments'] = \Vendidero\Shiptastic\Rest\OrderShipmentsController::class;

		return $controller;
	}
}
