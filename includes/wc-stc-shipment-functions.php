<?php
/**
 * Shipment Functions
 *
 * Functions for shipment specific things.
 *
 * @version 3.4.0
 */
use Vendidero\Shiptastic\Order;
use Vendidero\Shiptastic\ReturnReason;
use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\AddressSplitter;
use Vendidero\Shiptastic\ShipmentFactory;
use Vendidero\Shiptastic\ShipmentItem;
use Vendidero\Shiptastic\ShipmentReturnItem;
use Vendidero\Shiptastic\ShippingProvider\Helper;
use Vendidero\Shiptastic\SimpleShipment;
use Vendidero\Shiptastic\ReturnShipment;
use Vendidero\Shiptastic\InboundShipment;
use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\ShippingProvider;

defined( 'ABSPATH' ) || exit;

function wc_stc_get_formatted_state( $country = '', $state = '' ) {
	if ( empty( $country ) ) {
		return '';
	}

	$states          = WC()->countries ? WC()->countries->get_states( $country ) : array();
	$formatted_state = ( $states && isset( $states[ $state ] ) ) ? $states[ $state ] : $state;

	return $formatted_state;
}

function wc_stc_parse_pickup_location_code( $location_code ) {
	$parts = wc_stc_get_pickup_location_code_parts( $location_code );

	return $parts['code'];
}

function wc_stc_get_pickup_location_code_parts( $location_code ) {
	$parts      = array(
		'code'              => $location_code,
		'postcode'          => '',
		'country'           => '',
		'shipping_provider' => '',
	);
	$code_parts = explode( '_', $location_code );

	if ( count( $code_parts ) >= 3 ) {
		$parts['code']     = $code_parts[0];
		$parts['country']  = strtoupper( $code_parts[1] );
		$parts['postcode'] = $code_parts[2];

		if ( count( $code_parts ) >= 4 ) {
			$parts['shipping_provider'] = str_replace( '#', '_', $code_parts[3] );
		}
	}

	return $parts;
}

function wc_stc_country_to_alpha3( $country ) {
	return Package::get_country_iso_alpha3( $country );
}

function wc_stc_get_customer_preferred_shipping_provider( $user_id ) {
	$default_provider = wc_stc_get_default_shipping_provider();
	$provider         = false;

	if ( ! $default_provider ) {
		$available        = ShippingProvider\Helper::instance()->get_selectable_shipping_providers();
		$default_provider = 1 === count( $available ) ? array_values( $available )[0] : false;
	}

	if ( is_a( $user_id, 'WC_Customer' ) ) {
		$customer = $user_id;
	} elseif ( is_numeric( $user_id ) ) {
		$customer = new WC_Customer( $user_id );
	} elseif ( WC()->customer ) {
		$customer = WC()->customer;
	} else {
		$customer = null;
	}

	if ( $customer ) {
		if ( $last_order = $customer->get_last_order() ) {
			$provider = wc_stc_get_order_shipping_provider( $last_order );
		}
	}

	if ( ! $provider && $default_provider ) {
		$provider = wc_stc_get_shipping_provider( $default_provider );
	}

	return apply_filters( 'woocommerce_shiptastic_customer_shipping_provider', $provider, $user_id );
}

function wc_stc_country_to_alpha2( $country ) {
	return Package::get_country_iso_alpha2( $country );
}

function wc_stc_get_shipment_order( $order ) {
	return \Vendidero\Shiptastic\Orders\Factory::get_order( $order );
}

function wc_stc_get_shipment_label_title( $type, $plural = false ) {
	$type_data = wc_stc_get_shipment_type_data( $type );

	return ( ! $plural ? $type_data['labels']['singular'] : $type_data['labels']['plural'] );
}

function wc_stc_get_shipping_label_zones() {
	return apply_filters(
		'woocommerce_shiptastic_shipping_label_zones',
		array(
			'dom' => _x( 'Domestic', 'shipments', 'shiptastic-for-woocommerce' ),
			'eu'  => _x( 'EU', 'shipments', 'shiptastic-for-woocommerce' ),
			'int' => _x( 'International', 'shipments', 'shiptastic-for-woocommerce' ),
		)
	);
}

function wc_stc_get_shipping_label_zone_title( $zone ) {
	$zones = wc_stc_get_shipping_label_zones();
	$title = array_key_exists( $zone, $zones ) ? $zones[ $zone ] : '';

	return apply_filters( 'woocommerce_shiptastic_shipping_label_zone_title', $title, $zone );
}

function wc_stc_get_shipping_shipments_label_zone_title( $zone ) {
	$title = _x( '%1$s shipments', 'shipments-zone-title', 'shiptastic-for-woocommerce' );

	$zones = array(
		'dom' => _x( 'Domestic Shipments', 'shipments', 'shiptastic-for-woocommerce' ),
		'eu'  => _x( 'EU Shipments', 'shipments', 'shiptastic-for-woocommerce' ),
		'int' => _x( 'International Shipments', 'shipments', 'shiptastic-for-woocommerce' ),
	);

	$title = array_key_exists( $zone, $zones ) ? $zones[ $zone ] : $title;

	return apply_filters( 'woocommerce_shiptastic_shipping_shipments_label_zone_title', $title, $zone );
}

function wc_stc_get_shipment_types() {
	return array_keys( wc_stc_get_shipment_type_data( false ) );
}

/**
 * Get shipment type data by type.
 *
 * @param  string $type type name.
 * @return bool|array Details about the shipment type.
 *
 * @package Vendidero/Shiptastic
 */
function wc_stc_get_shipment_type_data( $type = false ) {
	$types = apply_filters(
		'woocommerce_shiptastic_shipment_type_data',
		array(
			'simple'  => array(
				'class_name' => '\Vendidero\Shiptastic\SimpleShipment',
				'labels'     => array(
					'singular' => _x( 'Shipment', 'shipments', 'shiptastic-for-woocommerce' ),
					'plural'   => _x( 'Shipments', 'shipments', 'shiptastic-for-woocommerce' ),
				),
			),
			'return'  => array(
				'class_name' => '\Vendidero\Shiptastic\ReturnShipment',
				'labels'     => array(
					'singular' => _x( 'Return', 'shipments', 'shiptastic-for-woocommerce' ),
					'plural'   => _x( 'Returns', 'shipments', 'shiptastic-for-woocommerce' ),
				),
			),
			'inbound' => array(
				'class_name' => '\Vendidero\Shiptastic\InboundShipment',
				'labels'     => array(
					'singular' => _x( 'Inbound shipment', 'shipments', 'shiptastic-for-woocommerce' ),
					'plural'   => _x( 'Inbound shipments', 'shipments', 'shiptastic-for-woocommerce' ),
				),
			),
		)
	);

	if ( $type && array_key_exists( $type, $types ) ) {
		return $types[ $type ];
	} elseif ( false === $type ) {
		return $types;
	} else {
		return $types['simple'];
	}
}

function wc_stc_get_shipments_by_order( $order ) {
	$shipments = array();

	if ( $order_shipment = wc_stc_get_shipment_order( $order ) ) {
		$shipments = $order_shipment->get_shipments();
	}

	return $shipments;
}

function wc_stc_get_simple_shipments_by_order( $order ) {
	$shipments = array();

	if ( $order_shipment = wc_stc_get_shipment_order( $order ) ) {
		$shipments = $order_shipment->get_simple_shipments();
	}

	return $shipments;
}

function wc_stc_get_order_last_tracking_id( $order ) {
	$tracking_id = '';

	if ( $order_shipment = wc_stc_get_shipment_order( $order ) ) {
		$tracking_id = $order_shipment->get_last_tracking_id();
	}

	return $tracking_id;
}

/**
 * @param $tracking_id
 *
 * @return false|Shipment
 */
function wc_stc_get_shipment_by_tracking_id( $tracking_id ) {
	$shipments = wc_stc_get_shipments(
		array(
			'tracking_id' => $tracking_id,
			'limit'       => 1,
		)
	);

	if ( ! empty( $shipments ) ) {
		return $shipments[0];
	}

	return false;
}

function wc_stc_get_shipment_order_shipping_statuses() {
	$shipment_statuses = array(
		'not-shipped'                  => _x( 'Not shipped', 'shipments', 'shiptastic-for-woocommerce' ),
		'ready-for-shipping'           => _x( 'Ready for shipping', 'shipments', 'shiptastic-for-woocommerce' ),
		'partially-ready-for-shipping' => _x( 'Partially ready for shipping', 'shipments', 'shiptastic-for-woocommerce' ),
		'partially-shipped'            => _x( 'Partially shipped', 'shipments', 'shiptastic-for-woocommerce' ),
		'shipped'                      => _x( 'Shipped', 'shipments', 'shiptastic-for-woocommerce' ),
		'partially-delivered'          => _x( 'Partially delivered', 'shipments', 'shiptastic-for-woocommerce' ),
		'delivered'                    => _x( 'Delivered', 'shipments', 'shiptastic-for-woocommerce' ),
		'no-shipping-needed'           => _x( 'No shipping needed', 'shipments', 'shiptastic-for-woocommerce' ),
	);

	/**
	 * Filter to adjust or add order shipping statuses.
	 * An order might retrieve a shipping status e.g. not shipped.
	 *
	 * @param array $shipment_statuses Available order shipping statuses.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_order_shipping_statuses', $shipment_statuses );
}

function wc_stc_get_shipment_order_inbound_statuses() {
	$shipment_statuses = array(
		'not-received'       => _x( 'Not received', 'shipments', 'shiptastic-for-woocommerce' ),
		'partially-shipped'  => _x( 'Partially shipped', 'shipments', 'shiptastic-for-woocommerce' ),
		'shipped'            => _x( 'Shipped', 'shipments', 'shiptastic-for-woocommerce' ),
		'partially-received' => _x( 'Partially received', 'shipments', 'shiptastic-for-woocommerce' ),
		'received'           => _x( 'Received', 'shipments', 'shiptastic-for-woocommerce' ),
		'no-inbound-needed'  => _x( 'No inbound needed', 'shipments', 'shiptastic-for-woocommerce' ),
	);

	/**
	 * Filter to adjust or add order inbound statuses, e.g. whether the items the customer sends in were received.
	 *
	 * @param array $shipment_statuses Available order inbound statuses.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_order_inbound_statuses', $shipment_statuses );
}

/**
 * Modes of products the customer sends in before they are (maybe) shipped back.
 *
 * @return string[]
 */
function wc_stc_get_inbound_modes() {
	return apply_filters(
		'woocommerce_shiptastic_inbound_modes',
		array(
			''          => _x( 'No', 'shipments-inbound-mode', 'shiptastic-for-woocommerce' ),
			'send_back' => _x( 'Yes, send it back afterwards (e.g. repair)', 'shipments-inbound-mode', 'shiptastic-for-woocommerce' ),
			'keep'      => _x( 'Yes, keep it (e.g. buy-back, trade-in)', 'shipments-inbound-mode', 'shiptastic-for-woocommerce' ),
		)
	);
}

/**
 * Whether a shipment is sent to the shop (returns, inbound shipments) instead of the customer.
 *
 * @param Shipment|string $shipment The shipment or shipment type.
 *
 * @return bool
 */
function wc_stc_shipment_is_incoming( $shipment ) {
	$type = is_a( $shipment, '\Vendidero\Shiptastic\Shipment' ) ? $shipment->get_type() : (string) $shipment;

	return (bool) apply_filters( 'woocommerce_shiptastic_shipment_type_is_incoming', in_array( $type, array( 'return', 'inbound' ), true ), $type );
}

function wc_stc_get_shipment_order_return_statuses() {
	$shipment_statuses = array(
		'not-returned'        => _x( 'Not returned', 'shipments', 'shiptastic-for-woocommerce' ),
		'partially-shipped'   => _x( 'Partially shipped', 'shipments', 'shiptastic-for-woocommerce' ),
		'shipped'             => _x( 'Shipped', 'shipments', 'shiptastic-for-woocommerce' ),
		'partially-returned'  => _x( 'Partially returned', 'shipments', 'shiptastic-for-woocommerce' ),
		'returned'            => _x( 'Returned', 'shipments', 'shiptastic-for-woocommerce' ),
		'partially-requested' => _x( 'Partially requested', 'shipments', 'shiptastic-for-woocommerce' ),
		'requested'           => _x( 'Requested', 'shipments', 'shiptastic-for-woocommerce' ),
		'rejected'            => _x( 'Rejected', 'shipments', 'shiptastic-for-woocommerce' ),
		'no-return-needed'    => _x( 'No return needed', 'shipments', 'shiptastic-for-woocommerce' ),
	);

	/**
	 * Filter to adjust or add order return statuses.
	 * An order might retrieve a shipping status e.g. not shipped.
	 *
	 * @param array $shipment_statuses Available order return statuses.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_order_return_statuses', $shipment_statuses );
}

/**
 * @param $instance_id
 *
 * @return \Vendidero\Shiptastic\ShippingMethod\ProviderMethod|false
 */
function wc_stc_get_shipping_provider_method( $instance_id ) {
	return \Vendidero\Shiptastic\ShippingMethod\MethodHelper::get_provider_method( $instance_id );
}

/**
 * Returns the current shipping method rate id.
 *
 * @return false|string
 */
function wc_stc_get_current_shipping_method_id() {
	$chosen_shipping_methods = wc_stc_get_current_shipping_method_ids();

	if ( ! empty( $chosen_shipping_methods ) ) {
		return reset( $chosen_shipping_methods );
	}

	return false;
}

/**
 * Checks whether the current cart/checkout contains multiple packages.
 *
 * @return bool
 */
function wc_stc_cart_has_multiple_packages() {
	return count( WC()->shipping()->get_packages() ) > 1;
}

/**
 * @return array
 */
function wc_stc_get_current_shipping_method_ids() {
	return WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods' ) : array();
}

function wc_stc_get_current_shipping_provider_method() {
	if ( $current = wc_stc_get_current_shipping_method_id() ) {
		if ( $method = wc_stc_get_shipping_provider_method( $current ) ) {
			if ( wc_stc_cart_has_multiple_packages() ) {
				$method = clone $method;
				$method->set_provider_is_disabled( true );
			}

			return $method;
		}
	}

	return false;
}

/**
 * @return \Vendidero\Shiptastic\ShippingMethod\ProviderMethod[]
 */
function wc_stc_get_current_shipping_provider_methods() {
	$methods = array();

	foreach ( wc_stc_get_current_shipping_method_ids() as $shipping_method_id ) {
		if ( $method = wc_stc_get_shipping_provider_method( $shipping_method_id ) ) {
			$methods[ $shipping_method_id ] = $method;
		}
	}

	return $methods;
}

function wc_stc_get_prefixed_shipment_status_name( $status ) {
	return $status;
}

function wc_stc_get_shipment_order_shipping_status_name( $status ) {
	$status_name = '';
	$statuses    = wc_stc_get_shipment_order_shipping_statuses();

	if ( array_key_exists( $status, $statuses ) ) {
		$status_name = $statuses[ $status ];
	}

	/**
	 * Filter to adjust the status name for a certain order shipping status.
	 *
	 * @see wc_stc_get_shipment_order_shipping_statuses()
	 *
	 * @param string $status_name The status name.
	 * @param string $status The shipping status.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_order_shipping_status_name', $status_name, $status );
}

function wc_stc_get_shipment_order_inbound_status_name( $status ) {
	$statuses = wc_stc_get_shipment_order_inbound_statuses();

	return apply_filters( 'woocommerce_shiptastic_order_inbound_status_name', array_key_exists( $status, $statuses ) ? $statuses[ $status ] : '', $status );
}

function wc_stc_get_shipment_order_return_status_name( $status ) {
	$status_name = '';
	$statuses    = wc_stc_get_shipment_order_return_statuses();

	if ( array_key_exists( $status, $statuses ) ) {
		$status_name = $statuses[ $status ];
	}

	/**
	 * Filter to adjust the status name for a certain order return status.
	 *
	 * @see wc_stc_get_shipment_order_return_statuses()
	 *
	 * @param string $status_name The status name.
	 * @param string $status The return status.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_order_return_status_name', $status_name, $status );
}

/**
 * Standard way of retrieving shipments based on certain parameters.
 *
 * @param  array $args Array of args (above).
 *
 * @return Shipment[] The shipments found.
 */
function wc_stc_get_shipments( $args ) {
	$query = new Vendidero\Shiptastic\ShipmentQuery( $args );

	return $query->get_shipments();
}

function wc_stc_get_shipment_customer_visible_statuses( $shipment_type = 'simple' ) {
	$statuses = array_keys( wc_stc_get_shipment_statuses() );
	$statuses = array_diff( $statuses, array( 'draft' ) );

	/**
	 * Filter to decide which shipment statuses should be visible to customers
	 * e.g. whether a shipment of a certain status should be shown or not.
	 *
	 * @param array  $shipment_statuses The available shipment statuses.
	 * @param string $shipment_type The shipment type.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_shipment_customer_visible_statuses', $statuses, $shipment_type );
}

/**
 * Main function for returning shipments.
 *
 * @param  mixed $the_shipment Object or shipment id.
 *
 * @return bool|SimpleShipment|ReturnShipment|Shipment
 */
function wc_stc_get_shipment( $the_shipment ) {
	return ShipmentFactory::get_shipment( $the_shipment );
}

/**
 * Get all shipment statuses.
 *
 * @return array
 */
function wc_stc_get_shipment_statuses() {
	$shipment_statuses = array(
		'draft'              => _x( 'Draft', 'shipments', 'shiptastic-for-woocommerce' ),
		'processing'         => _x( 'Processing', 'shipments', 'shiptastic-for-woocommerce' ),
		'ready-for-shipping' => _x( 'Ready for shipping', 'shipments', 'shiptastic-for-woocommerce' ),
		'shipped'            => _x( 'Shipped', 'shipments', 'shiptastic-for-woocommerce' ),
		'delivered'          => _x( 'Delivered', 'shipments', 'shiptastic-for-woocommerce' ),
		'checked'            => _x( 'Checked', 'shipments', 'shiptastic-for-woocommerce' ),
		'on-hold'            => _x( 'On hold', 'shipments', 'shiptastic-for-woocommerce' ),
		'requested'          => _x( 'Requested', 'shipments', 'shiptastic-for-woocommerce' ),
		'rejected'           => _x( 'Rejected', 'shipments', 'shiptastic-for-woocommerce' ),
		'deleted'            => _x( 'Deleted', 'shipments', 'shiptastic-for-woocommerce' ),
	);

	/**
	 * Add or adjust available Shipment statuses.
	 *
	 * @param array $shipment_statuses The available shipment statuses.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_shipment_statuses', $shipment_statuses );
}

/**
 * @param Shipment $shipment
 *
 * @return mixed|void
 */
function wc_stc_get_shipment_selectable_statuses( $shipment ) {
	$shipment_statuses = wc_stc_get_shipment_statuses();

	if ( ! $shipment->has_status( 'requested' ) && isset( $shipment_statuses['requested'] ) ) {
		unset( $shipment_statuses['requested'] );
	}

	if ( ! $shipment->has_status( 'rejected' ) && isset( $shipment_statuses['rejected'] ) ) {
		unset( $shipment_statuses['rejected'] );
	}

	unset( $shipment_statuses['deleted'] );

	// Only incoming shipments (returns, inbound shipments) are checked (or put on hold) by the shop.
	if ( ! $shipment->is_incoming() ) {
		unset( $shipment_statuses['checked'], $shipment_statuses['on-hold'] );
	}

	/**
	 * Add or remove selectable shipment statuses for a certain shipment and/or shipment type.
	 *
	 * @param array    $shipment_statuses The available shipment statuses.
	 * @param string   $type The shipment type e.g. return.
	 * @param Shipment $shipment The shipment instance.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_shipment_selectable_statuses', $shipment_statuses, $shipment->get_type(), $shipment );
}

/**
 * @param Order $order_shipment
 * @param array $args
 *
 * @return ReturnShipment|WP_Error
 */
function wc_stc_create_return_shipment( $order_shipment, $args = array() ) {
	try {
		if ( ! $order_shipment || ! is_a( $order_shipment, 'Vendidero\Shiptastic\Order' ) ) {
			throw new Exception( esc_html_x( 'Invalid order.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $order_shipment->needs_return() ) {
			throw new Exception( esc_html_x( 'This order is already fully returned.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$args = wp_parse_args(
			$args,
			array(
				'items' => array(),
				'props' => array(),
				'save'  => true,
			)
		);

		$shipment = ShipmentFactory::get_shipment( false, 'return' );

		if ( ! $shipment ) {
			throw new Exception( esc_html_x( 'Error while creating the shipment instance', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		// Make sure shipment knows its parent
		$shipment->set_order_shipment( $order_shipment );
		$shipment->sync( $args['props'] );
		$shipment->sync_items( $args );
		$shipment->calculate_return_costs();

		if ( $args['save'] ) {
			$shipment->save();
		}
	} catch ( Exception $e ) {
		return new WP_Error( 'error', $e->getMessage() );
	}

	return $shipment;
}

/**
 * Creates an inbound shipment, e.g. the item a customer sends in for repair.
 *
 * @param Order $order_shipment
 * @param array $args
 *
 * @return InboundShipment|WP_Error
 */
function wc_stc_create_inbound_shipment( $order_shipment, $args = array() ) {
	try {
		if ( ! $order_shipment || ! is_a( $order_shipment, 'Vendidero\Shiptastic\Order' ) ) {
			throw new Exception( esc_html_x( 'Invalid order.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $order_shipment->needs_inbound() ) {
			throw new Exception( esc_html_x( 'This order contains enough inbound shipments already.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$args = wp_parse_args(
			$args,
			array(
				'items' => array(),
				'props' => array(),
				'save'  => true,
			)
		);

		$shipment = ShipmentFactory::get_shipment( false, 'inbound' );

		if ( ! $shipment ) {
			throw new Exception( esc_html_x( 'Error while creating the shipment instance', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$shipment->set_order_shipment( $order_shipment );
		$shipment->sync( $args['props'] );
		$shipment->sync_items( $args );

		if ( ! $shipment->get_item_count() ) {
			throw new Exception( esc_html_x( 'There are no items left to be sent in.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( $args['save'] ) {
			$shipment->save();
		}

		\Vendidero\Shiptastic\Inbound::mark_used();
	} catch ( Exception $e ) {
		return new WP_Error( 'error', $e->getMessage() );
	}

	return $shipment;
}

/**
 * @param Order $order_shipment
 * @param array $args
 *
 * @return Shipment|WP_Error
 */
function wc_stc_create_shipment( $order_shipment, $args = array() ) {
	try {
		if ( ! $order_shipment || ! is_a( $order_shipment, 'Vendidero\Shiptastic\Order' ) ) {
			throw new Exception( esc_html_x( 'Invalid shipment order', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $order = $order_shipment->get_order() ) {
			throw new Exception( esc_html_x( 'Invalid shipment order', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$args = wp_parse_args(
			$args,
			array(
				'items' => array(),
				'props' => array(),
			)
		);

		$shipment = ShipmentFactory::get_shipment( false, 'simple' );

		if ( ! $shipment ) {
			throw new Exception( esc_html_x( 'Error while creating the shipment instance', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$shipment->set_order_shipment( $order_shipment );
		$shipment->sync( $args['props'] );
		$shipment->sync_items( $args );

		/**
		 * Determine the location based on the items in case it was not passed explicitly.
		 */
		if ( ! array_key_exists( 'location', $args['props'] ) ) {
			$shipment->set_location( wc_stc_get_shipment_items_location_name( $shipment ) );
		}

		$shipment->save();
	} catch ( Exception $e ) {
		return new WP_Error( 'error', $e->getMessage() );
	}

	return $shipment;
}

/**
 * Returns the location a shipment's items are shipped from. In case items belong to different
 * locations (or no items exist) the default location (empty string) is returned.
 *
 * @param \Vendidero\Shiptastic\Shipment $shipment
 *
 * @return string
 */
function wc_stc_get_shipment_items_location_name( $shipment ) {
	$locations = array();

	foreach ( $shipment->get_items() as $item ) {
		if ( $item->get_item_parent_id() > 0 ) {
			continue;
		}

		$locations[] = \Vendidero\Shiptastic\Warehouse\Helper::get_location_name( $item->get_warehouse() );
	}

	$locations = array_unique( $locations );

	return 1 === count( $locations ) ? (string) current( $locations ) : '';
}

/**
 * @param string $attachment_type
 * @param boolean $force_default
 *
 * @return \Vendidero\Shiptastic\ShipmentAttachment|WP_Error
 */
function wc_stc_create_shipment_attachment( $attachment_type, $force_default = false ) {
	try {
		$attachment = wc_stc_get_shipment_attachment( false, $attachment_type, $force_default );

		if ( ! $attachment ) {
			throw new Exception( esc_html_x( 'Error while creating the shipment attachment instance', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		return $attachment;
	} catch ( Exception $e ) {
		return new WP_Error( 'error', $e->getMessage() );
	}
}

function wc_stc_create_shipment_item( $shipment, $order_item, $args = array() ) {
	try {
		if ( ! $order_item || ! is_a( $order_item, 'WC_Order_Item' ) ) {
			throw new Exception( esc_html_x( 'Invalid order item', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$item = new Vendidero\Shiptastic\ShipmentItem();

		$item->set_order_item_id( $order_item->get_id() );
		$item->set_shipment( $shipment );
		$item->sync( $args );

		if ( $shipment->get_id() > 0 ) {
			$item->save();
		}
	} catch ( Exception $e ) {
		return new WP_Error( 'error', $e->getMessage() );
	}

	return $item;
}

function wc_stc_allow_customer_return_empty_return_reason( $order ) {
	return apply_filters( 'woocommerce_shiptastic_allow_customer_return_empty_return_reason', true, $order );
}

/**
 * @param bool $allow_none
 * @param bool|WC_Order_Item $order_item
 *
 * @return ReturnReason[]
 */
function wc_stc_get_return_shipment_reasons( $order_item = false ) {
	$reasons = Package::get_setting( 'return_reasons' );

	if ( ! is_array( $reasons ) ) {
		$reasons = array();
	} else {
		$reasons = array_filter( $reasons );
	}

	/**
	 * Filter that allows adjusting raw return reasons for a specific shipment (e.g. array containing reason data with code, reason and order).
	 *
	 * @param array               $reasons Available return reasons.
	 * @param WC_Order_Item|false $order_item The order item object if available to further filter reasons.
	 *
	 * @package Vendidero/Shiptastic
	 */
	$reasons   = apply_filters( 'woocommerce_shiptastic_return_shipment_reasons_raw', $reasons, $order_item );
	$instances = array();

	foreach ( $reasons as $reason ) {
		$instances[] = new ReturnReason( $reason );
	}

	usort( $instances, '_wc_stc_sort_return_shipment_reasons' );

	/**
	 * Filter that allows to adjust available return reasons for a specific shipment.
	 *
	 * @param ReturnReason[]         $reasons Available return reasons.
	 * @param WC_Order_Item|false    $order_item The order item object if available to further filter reasons.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_return_shipment_reasons', $instances, $order_item );
}

function wc_stc_return_shipment_reason_exists( $maybe_reason, $shipment = false ) {
	$reasons = wc_stc_get_return_shipment_reasons( $shipment );
	$exists  = false;

	foreach ( $reasons as $reason ) {

		if ( $reason->get_code() === $maybe_reason ) {
			$exists = true;
			break;
		}
	}

	return $exists;
}

/**
 * @param ReturnReason $a
 * @param ReturnReason $b
 */
function _wc_stc_sort_return_shipment_reasons( $a, $b ) {
	if ( $a->get_order() === $b->get_order() ) {
		return 0;
	} elseif ( $a->get_order() > $b->get_order() ) {
		return 1;
	} else {
		return -1;
	}
}

/**
 * @param WP_Error $error
 *
 * @return bool
 */
function wc_stc_shipment_wp_error_has_errors( $error ) {
	if ( is_callable( array( $error, 'has_errors' ) ) ) {
		return $error->has_errors();
	} else {
		$errors = $error->errors;

		return ( ! empty( $errors ) ? true : false );
	}
}

/**
 * @param Shipment $shipment
 * @param ShipmentItem $shipment_item
 * @param array $args
 *
 * @return ShipmentReturnItem|WP_Error
 */
function wc_stc_create_return_shipment_item( $shipment, $shipment_item, $args = array() ) {
	try {
		if ( ! $shipment_item || ! is_a( $shipment_item, '\Vendidero\Shiptastic\ShipmentItem' ) ) {
			throw new Exception( esc_html_x( 'Invalid shipment item', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$item = new Vendidero\Shiptastic\ShipmentReturnItem();
		$item->set_order_item_id( $shipment_item->get_order_item_id() );
		$item->set_shipment( $shipment );
		$item->sync( $args );
		$item->save();
	} catch ( Exception $e ) {
		return new WP_Error( 'error', $e->getMessage() );
	}

	return $item;
}

function wc_stc_get_shipment_editable_statuses() {
	/**
	 * Filter that allows to adjust Shipment statuses which decide upon whether
	 * a Shipment is editable or not.
	 *
	 * @param array $statuses Statuses which should be considered as editable.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_shipment_editable_statuses', array( 'draft', 'requested', 'processing', 'rejected' ) );
}

/**
 * @param Shipment $shipment
 */
function wc_stc_get_shipment_address_addition( $shipment ) {
	$addition        = $shipment->get_address_2();
	$street_addition = $shipment->get_address_street_addition();

	if ( ! empty( $street_addition ) ) {
		$addition = $street_addition . ( ! empty( $addition ) ? ' ' . $addition : '' );
	}

	return trim( $addition );
}

function wc_stc_get_address_from_street_and_number( $street, $number, $country ) {
	$pad_to         = 'right';
	$countries_left = array(
		'CA',
		'US',
		'GB',
		'FR',
		'AU',
	);

	if ( in_array( $country, $countries_left, true ) ) {
		$pad_to = 'left';
	}

	if ( 'left' === $pad_to ) {
		$address = ( ! empty( $number ) ? $number . ' ' : '' ) . $street;
	} else {
		$address = $street . ( ! empty( $number ) ? ' ' . $number : '' );
	}

	return $address;
}

/**
 * Formats address_1 and address_2 based on known formats for certain countries.
 * Falls back to searching house number in address_2 if house number is not provided in address_1 line.
 *
 * @param array|string $address
 * @param string $country
 *
 * @return array
 */
function wc_stc_get_formatted_address_data( $address, $country ) {
	if ( is_string( $address ) ) {
		$address = array(
			'address_1' => $address,
			'address_2' => '',
		);
	}

	$address = wp_parse_args(
		(array) $address,
		array(
			'address_1'                 => '',
			'address_2'                 => '',
			'house_number_in_address_2' => false,
		)
	);

	if ( null === $address['address_2'] ) {
		$address['address_2'] = '';
	}

	$format = Package::get_country_street_format( $country );

	if ( $format && ! empty( $address['address_1'] ) ) {
		$split = wc_stc_split_shipment_street( $address['address_1'] );

		/**
		 * Fallback to searching for house number in both address_1 and address_2.
		 */
		if ( empty( $split['number'] ) ) {
			$full_split = wc_stc_split_shipment_street( wc_stc_format_address_line( $format, $address['address_2'], $address['address_1'] ) );

			if ( ! empty( $full_split['number'] ) ) {
				$address['house_number_in_address_2'] = true;
				$split                                = $full_split;
			}
		}

		if ( ! empty( $split['number'] ) ) {
			$address_addition     = $split['addition'] . ( ! empty( $split['addition_2'] ) ? ' ' . $split['addition_2'] : '' );
			$address['address_1'] = wc_stc_format_address_line( $format, $split['number'], $split['street'], $address_addition );

			if ( ! empty( $address_addition ) ) {
				$address['address_2'] = $address_addition . ', ' . $address['address_2'];

				/**
				 * Override address_2 field with address addition in case house number is in address_2
				 */
				if ( $address['house_number_in_address_2'] ) {
					$address['address_2'] = $address_addition;

					/**
					 * Address addition (which contains house number) has already been added to address_1
					 */
					if ( strstr( $format, '%sa' ) ) {
						$address['address_2'] = '';
					}
				}
			}

			/**
			 * Remove trailing comma + (duplicate) whitespace
			 */
			$address['address_2'] = preg_replace( '/\s+/', ' ', rtrim( $address['address_2'], ', ' ) );
		}
	}

	return $address;
}

function wc_stc_format_address_line( $format, $number, $street, $street_addition = '' ) {
	$formatted_address_line = str_replace( array( '%n', '%sa', '%s' ), array( $number, $street_addition, $street ), $format );

	/**
	 * Remove trailing comma + (duplicate) whitespace
	 */
	return preg_replace( '/\s+/', ' ', rtrim( $formatted_address_line, ', ' ) );
}

function wc_stc_split_shipment_street( $street_str ) {
	$return = array(
		'street'     => $street_str,
		'number'     => '',
		'addition'   => '',
		'addition_2' => '',
	);

	try {
		$split = AddressSplitter::split_address( $street_str );

		$return['street'] = $split['streetName'];
		$return['number'] = $split['houseNumber'];
		/**
		 * e.g. 5. OG
		 */
		$return['addition'] = isset( $split['additionToAddress2'] ) ? $split['additionToAddress2'] : '';
		/**
		 * E.g. details to the location prefixed to the street name
		 */
		$return['addition_2'] = isset( $split['additionToAddress1'] ) ? $split['additionToAddress1'] : '';
	} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
	}

	return $return;
}

/**
 * @return ShippingProvider\Auto[]|ShippingProvider\Simple[]
 */
function wc_stc_get_shipping_providers() {
	return ShippingProvider\Helper::instance()->get_shipping_providers();
}

function wc_stc_get_available_shipping_providers() {
	return ShippingProvider\Helper::instance()->get_available_shipping_providers();
}

function wc_stc_get_shipping_provider( $name ) {
	return ShippingProvider\Helper::instance()->get_shipping_provider( $name );
}

function wc_stc_get_default_shipping_provider() {
	$default = Package::get_setting( 'default_shipping_provider' );

	/**
	 * Filter to adjust the default shipping provider used as a fallback for shipments
	 * for which no provider could be determined automatically (e.g. by chosen shipping method).
	 *
	 * @param string  $title The shipping provider slug.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_default_shipping_provider', $default );
}

/**
 * @return \Vendidero\Shiptastic\Interfaces\ShippingProvider|ShippingProvider\Auto|ShippingProvider\Simple|null
 */
function wc_stc_get_default_shipping_provider_instance() {
	$default = wc_stc_get_default_shipping_provider();

	if ( ! empty( $default ) && ( $provider = wc_stc_get_shipping_provider( $default ) ) ) {
		if ( $provider->is_activated() ) {
			return $provider;
		}
	}

	return null;
}

/**
 * @param $props
 * @param $is_manual
 *
 * @return ShippingProvider\Simple
 */
function wc_stc_create_shipping_provider( $props = array(), $is_manual = true ) {
	$props = wp_parse_args(
		$props,
		array(
			'title'                    => '',
			'description'              => '',
			'original_name'            => '',
			'tracking_url_placeholder' => '',
		)
	);

	$provider = new ShippingProvider\Simple();
	$provider->set_props( $props );

	if ( empty( $provider->get_tracking_desc_placeholder( 'edit' ) ) ) {
		$provider->set_tracking_desc_placeholder( $provider->get_default_tracking_desc_placeholder() );
	}

	if ( empty( $provider->get_tracking_url_placeholder( 'edit' ) ) ) {
		$provider->set_tracking_url_placeholder( $provider->get_default_tracking_url_placeholder() );
	}

	if ( $is_manual ) {
		add_filter( 'woocommerce_shiptastic_shipping_provider_is_manual_creation_request', '__return_true', 9999 );
	}

	$provider->activate();
	$provider->save();

	if ( $is_manual ) {
		remove_filter( 'woocommerce_shiptastic_shipping_provider_is_manual_creation_request', '__return_true', 9999 );
	}

	return $provider;
}

function wc_stc_get_shipping_provider_select( $include_none = true ) {
	$providers = ShippingProvider\Helper::instance()->get_selectable_shipping_providers();
	$select    = $include_none ? array(
		'' => _x( 'None', 'shipments', 'shiptastic-for-woocommerce' ),
	) : array();

	foreach ( $providers as $provider ) {
		$select[ $provider->get_name() ] = $provider->get_title();
	}

	return $select;
}

function wc_stc_get_shipping_provider_title( $slug ) {
	$providers = wc_stc_get_shipping_providers();

	if ( array_key_exists( $slug, $providers ) ) {
		$title = $providers[ $slug ]->get_title();
	} else {
		$title = $slug;
	}

	/**
	 * Filter to adjust the title of a certain shipping provider e.g. DHL.
	 *
	 * @param string  $title The shipping provider title.
	 * @param string  $slug The shipping provider slug.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_shipping_provider_title', $title, $slug );
}

/**
 * @param Shipment $shipment
 */
function wc_stc_get_shipment_shipping_provider_title( $shipment ) {
	$title = $shipment->get_shipping_provider_title();

	if ( empty( $title ) ) {
		$title = apply_filters( 'woocommerce_shiptastic_shipping_provider_unknown_title', _x( 'Unknown', 'shipments-shipping-provider', 'shiptastic-for-woocommerce' ) );
	}

	return $title;
}

function wc_stc_get_shipping_provider_service_locations() {
	return array( 'settings', 'shipping_provider_settings', 'shipping_method_settings', 'packaging_settings', 'labels', 'label_services' );
}

function wc_stc_get_shipping_provider_slug( $provider ) {
	$providers = wc_stc_get_shipping_providers();

	if ( in_array( $provider, $providers, true ) ) {
		$slug = array_search( $provider, $providers, true );
	} elseif ( array_key_exists( $provider, $providers ) ) {
		$slug = $provider;
	} else {
		$slug = sanitize_key( $provider );
	}

	return $slug;
}

function _wc_shiptastic_keep_force_filename( $new_filename ) {
	return isset( $GLOBALS['stc_unique_filename'] ) ? $GLOBALS['stc_unique_filename'] : $new_filename;
}

/**
 * File formats supported for label files: PDF documents, raw printer languages for thermal printers (ZPL, EPL) and
 * images.
 *
 * @return array format => array( mime, raw (whether the file contains printer commands), title )
 */
function wc_stc_get_label_file_formats() {
	return apply_filters(
		'woocommerce_shiptastic_label_file_formats',
		array(
			'pdf' => array(
				'mime'  => 'application/pdf',
				'raw'   => false,
				'title' => _x( 'PDF', 'shipments-file-format', 'shiptastic-for-woocommerce' ),
			),
			'zpl' => array(
				'mime'  => 'text/plain',
				'raw'   => true,
				'title' => _x( 'ZPL (thermal printer)', 'shipments-file-format', 'shiptastic-for-woocommerce' ),
			),
			'epl' => array(
				'mime'  => 'text/plain',
				'raw'   => true,
				'title' => _x( 'EPL (thermal printer)', 'shipments-file-format', 'shiptastic-for-woocommerce' ),
			),
			'png' => array(
				'mime'  => 'image/png',
				'raw'   => false,
				'title' => _x( 'PNG image', 'shipments-file-format', 'shiptastic-for-woocommerce' ),
			),
			'gif' => array(
				'mime'  => 'image/gif',
				'raw'   => false,
				'title' => _x( 'GIF image', 'shipments-file-format', 'shiptastic-for-woocommerce' ),
			),
			'jpg' => array(
				'mime'  => 'image/jpeg',
				'raw'   => false,
				'title' => _x( 'JPEG image', 'shipments-file-format', 'shiptastic-for-woocommerce' ),
			),
		)
	);
}

/**
 * @param string $format
 *
 * @return bool Whether the file format contains raw printer commands (e.g. ZPL) to be sent to a (thermal) printer as is.
 */
function wc_stc_is_raw_label_file_format( $format ) {
	$formats = wc_stc_get_label_file_formats();

	return isset( $formats[ $format ] ) && ! empty( $formats[ $format ]['raw'] );
}

/**
 * @param string $path File path or name.
 *
 * @return string The label file format based on the file extension (defaults to pdf).
 */
function wc_stc_get_label_file_format_by_path( $path ) {
	$ext     = strtolower( (string) pathinfo( (string) $path, PATHINFO_EXTENSION ) );
	$ext     = 'jpeg' === $ext ? 'jpg' : $ext;
	$formats = wc_stc_get_label_file_formats();

	return array_key_exists( $ext, $formats ) ? $ext : 'pdf';
}

/**
 * Detect the file format of label data returned by a shipping provider API.
 *
 * @param string $stream
 *
 * @return string pdf, zpl, epl, png, gif or jpg - defaults to pdf.
 */
function wc_stc_detect_label_file_format( $stream ) {
	$stream = (string) $stream;
	$start  = ltrim( substr( $stream, 0, 1024 ) );
	$format = 'pdf';

	if ( 0 === strpos( $start, '%PDF' ) ) {
		$format = 'pdf';
	} elseif ( 0 === strpos( $start, "\x89PNG" ) ) {
		$format = 'png';
	} elseif ( 0 === strpos( $start, 'GIF8' ) ) {
		$format = 'gif';
	} elseif ( 0 === strpos( $start, "\xFF\xD8\xFF" ) ) {
		$format = 'jpg';
	} elseif ( preg_match( '/(^|[\r\n])\s*[\^~](XA|DG|DY|CT|CC|JA)/', $start ) || false !== strpos( $start, '^XA' ) ) {
		$format = 'zpl';
	} elseif ( preg_match( '/^(\r?\n)*(N|O[A-Z]*|Q\d+|q\d+)\r?\n/', $start ) && preg_match( '/(^|\n)P\d+(,\d+)?\s*$/', rtrim( $stream ) ) ) {
		$format = 'epl';
	}

	return apply_filters( 'woocommerce_shiptastic_detect_label_file_format', $format, $stream );
}

/**
 * Allow uploading label file formats which are not allowed by WordPress by default (e.g. ZPL) while
 * Shiptastic stores files within its own upload directory.
 *
 * @param array $mimes
 *
 * @return array
 */
function _wc_shiptastic_label_upload_mimes( $mimes ) {
	foreach ( wc_stc_get_label_file_formats() as $format => $format_data ) {
		if ( ! empty( $format_data['raw'] ) && ! isset( $mimes[ $format ] ) ) {
			$mimes[ $format ] = $format_data['mime'];
		}
	}

	return $mimes;
}

function wc_shiptastic_upload_data( $filename, $bits, $relative = true, $force_override = true ) {
	try {
		Package::set_upload_dir_filter();
		add_filter( 'upload_mimes', '_wc_shiptastic_label_upload_mimes', 9999 );

		if ( $force_override ) {
			add_filter( 'wp_unique_filename', '_wc_shiptastic_keep_force_filename', 10, 1 );
			$GLOBALS['stc_unique_filename'] = $filename;
		}

		$tmp = wp_upload_bits( $filename, null, $bits );

		remove_filter( 'upload_mimes', '_wc_shiptastic_label_upload_mimes', 9999 );

		if ( $force_override ) {
			unset( $GLOBALS['stc_unique_filename'] );
			remove_filter( 'wp_unique_filename', '_wc_shiptastic_keep_force_filename', 10 );
		}

		Package::unset_upload_dir_filter();

		if ( isset( $tmp['file'] ) ) {
			$path = $tmp['file'];

			if ( $relative ) {
				$path = Package::get_relative_upload_dir( $path );
			}

			return $path;
		} else {
			$error_msg = '';

			if ( isset( $tmp['error'] ) ) {
				$error_msg = $tmp['error'];
			}

			Package::log( sprintf( 'Error while uploading file %1$s: %2$s', $filename, $error_msg ) );

			throw new Exception( sprintf( esc_html_x( 'Error while uploading file: %1$s', 'shipments', 'shiptastic-for-woocommerce' ), esc_html( $error_msg ) ) );
		}
	} catch ( Exception $e ) {
		return new WP_Error( 'file-upload', $e->getMessage() );
	}
}

function wc_stc_get_shipment_setting_default_address_fields( $type = 'shipper' ) {
	$address_fields = array(
		'first_name'               => _x( 'First Name', 'shipments', 'shiptastic-for-woocommerce' ),
		'last_name'                => _x( 'Last Name', 'shipments', 'shiptastic-for-woocommerce' ),
		'full_name'                => _x( 'Full Name', 'shipments', 'shiptastic-for-woocommerce' ),
		'company'                  => _x( 'Company', 'shipments', 'shiptastic-for-woocommerce' ),
		'address_1'                => _x( 'Address 1', 'shipments', 'shiptastic-for-woocommerce' ),
		'address_2'                => _x( 'Address 2', 'shipments', 'shiptastic-for-woocommerce' ),
		'street'                   => _x( 'Street', 'shipments', 'shiptastic-for-woocommerce' ),
		'street_number'            => _x( 'House Number', 'shipments', 'shiptastic-for-woocommerce' ),
		'postcode'                 => _x( 'Postcode', 'shipments', 'shiptastic-for-woocommerce' ),
		'city'                     => _x( 'City', 'shipments', 'shiptastic-for-woocommerce' ),
		'country'                  => _x( 'Country', 'shipments', 'shiptastic-for-woocommerce' ),
		'state'                    => _x( 'State', 'shipments', 'shiptastic-for-woocommerce' ),
		'phone'                    => _x( 'Phone', 'shipments', 'shiptastic-for-woocommerce' ),
		'email'                    => _x( 'Email', 'shipments', 'shiptastic-for-woocommerce' ),
		'customs_reference_number' => _x( 'Customs Reference Number', 'shipments', 'shiptastic-for-woocommerce' ),
		'vat_id'                   => _x( 'VAT ID (EU)', 'shipments', 'shiptastic-for-woocommerce' ),
		'customs_uk_vat_id'        => _x( 'UK VAT ID (HMRC)', 'shipments', 'shiptastic-for-woocommerce' ),
	);

	// Postcode and city labels as used within the base country (e.g. ZIP Code in the US, Town / City in the UK).
	if ( function_exists( 'WC' ) && WC()->countries ) {
		$locale = WC()->countries->get_country_locale();
		$base   = Package::get_base_country();

		foreach ( array( 'postcode', 'city' ) as $prop ) {
			if ( ! empty( $locale[ $base ][ $prop ]['label'] ) ) {
				$address_fields[ $prop ] = $locale[ $base ][ $prop ]['label'];
			}
		}
	}

	return apply_filters( 'woocommerce_shiptastic_shipment_default_address_fields', $address_fields, $type );
}

/**
 * @return array
 */
function wc_stc_get_shipment_setting_address_fields( $address_type = 'shipper' ) {
	$default_address_fields = array_keys( wc_stc_get_shipment_setting_default_address_fields( $address_type ) );

	if ( 'return' === $address_type ) {
		$default_address_data = wc_stc_get_shipment_setting_address_fields( 'shipper' );

		if ( 'no' === Package::get_setting( 'use_alternate_return' ) ) {
			return apply_filters( "woocommerce_shiptastic_shipment_{$address_type}_address_fields", $default_address_data, $address_type );
		}

		$default_address_data['country'] = $default_address_data['country'] . ':' . $default_address_data['state'];
	} else {
		$default_address_data = array(
			'company'   => get_option( 'blogname', '' ),
			'address_1' => get_option( 'woocommerce_store_address', '' ),
			'address_2' => get_option( 'woocommerce_store_address_2', '' ),
			'city'      => get_option( 'woocommerce_store_city', '' ),
			'postcode'  => get_option( 'woocommerce_store_postcode', '' ),
			'email'     => get_option( 'woocommerce_email_from_address', '' ),
			'country'   => get_option( 'woocommerce_default_country', '' ),
		);
	}

	/**
	 * Load all (potentially non-autoloaded) address options within a single query.
	 */
	if ( function_exists( 'wp_prime_option_caches' ) ) {
		wp_prime_option_caches(
			array_map(
				function ( $prop ) use ( $address_type ) {
					return "woocommerce_shiptastic_{$address_type}_address_{$prop}";
				},
				$default_address_fields
			)
		);
	}

	foreach ( $default_address_fields as $prop ) {
		$key   = "woocommerce_shiptastic_{$address_type}_address_{$prop}";
		$value = get_option( $key, null );

		if ( null === $value ) {
			if ( array_key_exists( $prop, $default_address_data ) && ! in_array( $prop, array( 'state' ), true ) ) {
				$value = $default_address_data[ $prop ];
			} else {
				$value = apply_filters( "woocommerce_shiptastic_shipment_{$address_type}_address_default_field_value", $value, $prop );
			}
		}

		$address_fields[ $prop ] = $value;
	}

	if ( ! empty( $address_fields['country'] ) && strlen( $address_fields['country'] ) > 2 ) {
		$value                     = wc_format_country_state_string( $address_fields['country'] );
		$address_fields['country'] = $value['country'];
		$address_fields['state']   = $value['state'];
	}

	/**
	 * Format/split address 1 into street and house number
	 */
	if ( ! empty( $address_fields['address_1'] ) ) {
		$split = wc_stc_split_shipment_street( $address_fields['address_1'] );

		$address_fields['street']        = $split['street'];
		$address_fields['street_number'] = $split['number'];
	} else {
		$address_fields['street']        = '';
		$address_fields['street_number'] = '';
	}

	/**
	 * Attach formatted full name
	 */
	$address_fields['full_name'] = trim( sprintf( _x( '%1$s %2$s', 'full name', 'shiptastic-for-woocommerce' ), $address_fields['first_name'], $address_fields['last_name'] ) );

	return apply_filters( "woocommerce_shiptastic_shipment_{$address_type}_address_fields", $address_fields, $address_type );
}

/**
 * @param Order $shipment_order
 *
 * @return array
 */
function wc_stc_get_shipment_return_address( $shipment_order = false ) {
	return wc_stc_get_shipment_setting_address_fields( 'return' );
}

/**
 * @param WC_Order|\Vendidero\Shiptastic\Order $order
 * @param string $method_id
 *
 * @return WC_Order_Item_Shipping|false
 */
function wc_stc_get_shipment_order_shipping_method( $order, $method_id = '' ) {
	$method = false;

	if ( is_a( $order, '\Vendidero\Shiptastic\Order' ) ) {
		$shipment_order = $order;
		$order          = $order->get_order();
	} else {
		$shipment_order = wc_stc_get_shipment_order( $order );
	}

	if ( $shipment_order ) {
		$method = $shipment_order->get_shipping_method( $method_id );
	}

	/**
	 * Allows adjusting the shipping method for a certain order.
	 *
	 * @param WC_Order_Item_Shipping|false $method The order item.
	 * @param WC_Order $order The order object.
	 * @param string $method_id The shipping method if, if available
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_shipment_order_shipping_method', $method, $order, $method_id );
}

/**
 * @param WC_Order|\Vendidero\Shiptastic\Order $order
 * @param string $method_id
 *
 * @return string
 */
function wc_stc_get_shipment_order_shipping_method_id( $order, $method_id = '' ) {
	$id = '';

	if ( $method = wc_stc_get_shipment_order_shipping_method( $order, $method_id ) ) {
		$id = $method->get_method_id() . ':' . $method->get_instance_id();
	}

	/**
	 * Allows adjusting the shipping method id for a certain Order.
	 *
	 * @param string   $id The shipping method id.
	 * @param WC_Order $order The order object.
	 * @param string   $method_id The shipping method id, if available
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_shipment_order_shipping_method_id', $id, $order, $method_id );
}

/**
 * @param array $actions
 * @param array $args in_menu: render the actions as items of a "More actions" menu (name shown, see
 *                    Admin\TableActions::render()).
 *
 * @return string
 */
function wc_stc_render_shipment_action_buttons( $actions, $args = array() ) {
	$args         = wp_parse_args(
		$args,
		array(
			'in_menu' => false,
		)
	);
	$actions_html = '';

	foreach ( $actions as $action ) {
		$action = wp_parse_args(
			$action,
			array(
				'url'               => '#',
				'group'             => '',
				'action'            => '',
				'target'            => '_self',
				'classes'           => '',
				'name'              => '',
				'custom_attributes' => array(),
				'title'             => '',
			)
		);

		if ( ! empty( $action['group'] ) ) {
			if ( $args['in_menu'] ) {
				$actions_html .= '<div class="wc-stc-shipment-action-button-group" role="group" aria-label="' . esc_attr( $action['group'] ) . '"><span class="wc-stc-action-menu-title">' . esc_html( $action['group'] ) . '</span>' . wc_stc_render_shipment_action_buttons( $action['actions'], $args ) . '</div>';
			} else {
				$actions_html .= '<div class="wc-stc-shipment-action-button-group"><label>' . esc_html( $action['group'] ) . '</label> <span class="wc-stc-shipment-action-button-group__items">' . wc_stc_render_shipment_action_buttons( $action['actions'] ) . '</span></div>';
			}
		} elseif ( isset( $action['action'], $action['url'], $action['name'] ) ) {
			$classes = 'button wc-stc-shipment-action-button ' . ( $args['in_menu'] ? 'wc-stc-action-menu-item' : 'tip' ) . ' wc-stc-shipment-action-button-' . $action['action'] . ' ' . $action['action'] . ' ' . $action['classes'];

			if ( empty( $action['title'] ) ) {
				$action['title'] = $action['name'];
			}

			$custom_attributes = $args['in_menu'] ? ' role="menuitem"' : '';

			foreach ( $action['custom_attributes'] as $attribute => $val ) {
				$custom_attributes .= ' ' . esc_attr( $attribute ) . '="' . esc_attr( $val ) . '"';
			}

			$actions_html .= sprintf( '<a class="%1$s" href="%2$s" aria-label="%3$s" title="%3$s" target="%4$s" %5$s><span class="btn-content">%6$s</span></a>', esc_attr( $classes ), esc_url( $action['url'] ), esc_attr( $action['title'] ), esc_attr( $action['target'] ), $custom_attributes, esc_html( $action['name'] ) );
		}
	}

	return $actions_html;
}

function wc_stc_get_shipment_status_name( $status, $shipment_type = '' ) {
	$status_name = '';
	$statuses    = wc_stc_get_shipment_statuses();

	if ( array_key_exists( $status, $statuses ) ) {
		$status_name = $statuses[ $status ];
	}

	/**
	 * Filter to adjust the shipment status name or title.
	 *
	 * @param string  $status_name The status name or title.
	 * @param integer $status The status slug.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_shipment_status_name', $status_name, $status );
}

function wc_stc_get_shipment_sent_statuses() {
	/**
	 * Filter to adjust which Shipment statuses should be considered as sent.
	 *
	 * @param array $statuses An array of statuses considered as shipped,
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters(
		'woocommerce_shiptastic_shipment_sent_statuses',
		array(
			'shipped',
			'delivered',
			'checked',
			'on-hold',
		)
	);
}

function wc_stc_get_shipment_order_shipping_sent_statuses() {
	/**
	 * Filter to adjust which Shipment order statuses should be considered as sent.
	 *
	 * @param array $statuses An array of statuses considered as shipped,
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters(
		'woocommerce_shiptastic_shipment_order_shipping_sent_statuses',
		array(
			'shipped',
			'delivered',
			'partially-delivered',
		)
	);
}

function wc_stc_get_shipment_counts( $type = '' ) {
	$counts   = array();
	$statuses = array_keys( wc_stc_get_shipment_statuses() );

	if ( $data_store = WC_Data_Store::load( 'shipment' ) ) {
		$data_store->prime_shipment_counts( $statuses, $type );
	}

	foreach ( $statuses as $status ) {
		$counts[ $status ] = wc_stc_get_shipment_count( $status, $type );
	}

	return $counts;
}

function wc_stc_get_shipment_count( $status, $type = '' ) {
	$count             = 0;
	$shipment_statuses = array_keys( wc_stc_get_shipment_statuses() );

	if ( ! in_array( $status, $shipment_statuses, true ) ) {
		return 0;
	}

	$cache_key    = WC_Cache_Helper::get_cache_prefix( 'shipments' ) . $status . $type;
	$cached_count = wp_cache_get( $cache_key, 'counts' );

	if ( false !== $cached_count ) {
		return $cached_count;
	}

	$data_store = WC_Data_Store::load( 'shipment' );

	if ( $data_store ) {
		$count += $data_store->get_shipment_count( $status, $type );
	}

	wp_cache_set( $cache_key, $count, 'counts' );

	return $count;
}

/**
 * See if a string is a shipment status.
 *
 * @param  string $maybe_status Status, including any wc-stc- prefix.
 * @return bool
 */
function wc_stc_is_shipment_status( $maybe_status ) {
	$shipment_statuses = wc_stc_get_shipment_statuses();

	return isset( $shipment_statuses[ $maybe_status ] );
}

/**
 * Main function for returning shipment items.
 *
 *
 * @param mixed $the_item Object or shipment item id.
 * @param string $item_type The shipment item type.
 *
 * @return bool|ShipmentItem
 */
function wc_stc_get_shipment_item( $the_item = false, $item_type = 'simple' ) {
	$item_id = wc_stc_get_shipment_item_id( $the_item );

	if ( ! $item_id ) {
		return false;
	}

	$item_class = 'Vendidero\Shiptastic\ShipmentItem';

	if ( 'return' === $item_type ) {
		$item_class = 'Vendidero\Shiptastic\ShipmentReturnItem';
	}

	/**
	 * Filter to adjust the classname used to construct a ShipmentItem.
	 *
	 * @param string  $classname The classname to be used.
	 * @param integer $item_id The shipment item id.
	 * @param string  $item_type The shipment item type.
	 *
	 * @package Vendidero/Shiptastic
	 */
	$classname = apply_filters( 'woocommerce_shiptastic_shipment_item_class', $item_class, $item_id, $item_type );

	if ( ! class_exists( $classname ) ) {
		return false;
	}

	try {
		return new $classname( $item_id );
	} catch ( Exception $e ) {
		wc_caught_exception( $e, __FUNCTION__, array( $the_item, $item_type ) );
		return false;
	}
}

/**
 * Get the shipment item ID depending on what was passed.
 *
 * @param  mixed $item Item data to convert to an ID.
 * @return int|bool false on failure
 */
function wc_stc_get_shipment_item_id( $item ) {
	if ( is_numeric( $item ) ) {
		return $item;
	} elseif ( $item instanceof Vendidero\Shiptastic\ShipmentItem ) {
		return $item->get_id();
	} elseif ( ! empty( $item->shipment_item_id ) ) {
		return $item->shipment_item_id;
	} else {
		return false;
	}
}

/**
 * Format dimensions for display.
 *
 * @param  array $dimensions Array of dimensions.
 * @return string
 */
function wc_stc_format_shipment_dimensions( $dimensions, $unit = '' ) {
	$dimension_string = implode( ' &times; ', array_filter( array_map( 'wc_format_localized_decimal', $dimensions ) ) );

	if ( ! empty( $dimension_string ) ) {
		$unit              = empty( $unit ) ? get_option( 'woocommerce_dimension_unit' ) : $unit;
		$dimension_string .= ' ' . $unit;
	} else {
		$dimension_string = _x( 'N/A', 'shipments', 'shiptastic-for-woocommerce' );
	}

	/**
	 * Filter to adjust the format of Shipment dimensions e.g. LxBxH.
	 *
	 * @param string  $dimension_string The dimension string.
	 * @param array   $dimensions Array containing the dimensions.
	 * @param string  $unit The dimension unit.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_format_shipment_dimensions', $dimension_string, $dimensions, $unit );
}

/**
 * Format a weight for display.
 *
 * @param  float $weight Weight.
 * @return string
 */
function wc_stc_format_shipment_weight( $weight, $unit = '' ) {
	$weight_string = wc_format_localized_decimal( $weight );

	if ( ! empty( $weight_string ) ) {
		$unit           = empty( $unit ) ? get_option( 'woocommerce_weight_unit' ) : $unit;
		$weight_string .= ' ' . $unit;
	} else {
		$weight_string = _x( 'N/A', 'shipments', 'shiptastic-for-woocommerce' );
	}

	/**
	 * Filter to adjust the format of Shipment weight.
	 *
	 * @param string  $weight_string The weight string.
	 * @param string  $weight The Shipment weight.
	 * @param string  $unit The dimension unit.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_format_shipment_weight', $weight_string, $weight, $unit );
}

/**
 * Get My Account > Shipments columns.
 *
 * @return array
 */
function wc_stc_get_account_shipments_columns( $type = 'simple' ) {
	/**
	 * Filter to adjust columns being used to display shipments in a table view on the customer
	 * account page.
	 *
	 * @param string[] $columns The columns in key => value pairs.
	 * @param string   $type    The shipment type e.g. simple or return.
	 *
	 * @package Vendidero/Shiptastic
	 */
	$columns = apply_filters(
		'woocommerce_stc_account_shipments_columns',
		array(
			'shipment-number'   => _x( 'Shipment', 'shipments', 'shiptastic-for-woocommerce' ),
			'shipment-date'     => _x( 'Date', 'shipments', 'shiptastic-for-woocommerce' ),
			'shipment-status'   => _x( 'Status', 'shipments', 'shiptastic-for-woocommerce' ),
			'shipment-tracking' => _x( 'Tracking', 'shipments', 'shiptastic-for-woocommerce' ),
			'shipment-actions'  => _x( 'Actions', 'shipments', 'shiptastic-for-woocommerce' ),
		),
		$type
	);

	if ( ! is_user_logged_in() ) {
		$columns = array_diff_key( $columns, array( 'shipment-actions' => '' ) );
	}

	return $columns;
}

function wc_stc_get_order_customer_add_return_url( $order ) {
	if ( ! $shipment_order = wc_stc_get_shipment_order( $order ) ) {
		return false;
	}

	$url = wc_get_endpoint_url( 'add-return-shipment', $shipment_order->get_order()->get_id(), wc_get_page_permalink( 'myaccount' ) );

	if ( $shipment_order->get_order()->get_customer_id() <= 0 ) {
		$key = $shipment_order->get_order_return_request_key();

		if ( ! empty( $key ) ) {
			$url = add_query_arg( array( 'key' => $key ), $url );
		} else {
			$url = '';
		}
	}

	/**
	 * Filter to adjust the URL the customer (or guest) might access to add a return to a certain order.
	 *
	 * @param string   $url The URL pointing to the add return page.
	 * @param WC_Order $order The order object.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_add_return_shipment_url', $url, $shipment_order->get_order() );
}

/**
 * @param WC_Order $order
 *
 * @return integer
 */
function wc_stc_get_order_return_days_open( $order ) {
	$maximum_days = absint( Package::get_setting( 'customer_return_open_days', 14 ) );

	/**
	 * Filter to adjust number of days the order is open for returns after being completed.
	 *
	 * @param integer  $days The number of days.
	 * @param WC_Order $order The order object.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_order_return_days_open', $maximum_days, $order );
}

/**
 * @param WC_Order $order
 *
 * @return mixed
 */
function wc_stc_order_is_customer_returnable( $order, $check_date = true ) {
	$is_returnable = false;

	if ( ! $shipment_order = wc_stc_get_shipment_order( $order ) ) {
		return false;
	}

	if ( $provider = wc_stc_get_order_shipping_provider( $order ) ) {
		$is_returnable = $provider->supports_customer_returns( $shipment_order->get_order() );

		if ( $shipment_order->get_order()->get_customer_id() <= 0 && ! $provider->supports_guest_returns() ) {
			$is_returnable = false;
		}
	}

	// Shipment is fully returned
	if ( ! $shipment_order->needs_return() ) {
		$is_returnable = false;
	}

	if ( $check_date && ! wc_stc_order_return_request_is_in_date_range( $order ) ) {
		$is_returnable = false;
	}

	/**
	 * Filter to decide whether a customer might add return request to a certain order.
	 *
	 * @param bool     $is_returnable Whether or not shipment supports customer added returns
	 * @param WC_Order $order The order instance for which the return shall be created.
	 * @param bool     $check_date Whether to check for a maximum date or not.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_order_is_returnable_by_customer', $is_returnable, $shipment_order->get_order(), $check_date );
}

/**
 * @param WC_Order $order
 *
 * @return boolean
 */
function wc_stc_order_return_request_is_in_date_range( $order ) {
	$maximum_days = wc_stc_get_order_return_days_open( $order );
	$is_in_range  = true;

	if ( ! empty( $maximum_days ) ) {
		$days = wc_stc_get_days_since_order_completed( $order );

		if ( $days > $maximum_days ) {
			$is_in_range = false;
		}
	}

	return $is_in_range;
}

/**
 * @param WC_Order $order
 *
 * @return integer
 */
function wc_stc_get_days_since_order_completed( $order ) {
	$days = 0;

	if ( ! $shipment_order = wc_stc_get_shipment_order( $order ) ) {
		return false;
	}

	$completed_date = $shipment_order->get_order()->get_date_created();

	if ( $shipment_order->get_date_delivered() ) {
		$completed_date = $shipment_order->get_date_delivered();
	} elseif ( $shipment_order->get_date_shipped() ) {
		$completed_date = $shipment_order->get_date_shipped();
	} elseif ( $shipment_order->get_order()->get_date_completed() ) {
		$completed_date = $shipment_order->get_order()->get_date_completed();
	}

	if ( $completed_date ) {
		/**
		 * Allow cancellation requests until next day at 00:00:01.
		 */
		$completed_date->modify( 'midnight' );
		$completed_date->modify( '+1 second' );
		$completed_date->modify( '+1 day' );
	}

	/**
	 * Filter to adjust the completed date of an order used to determine whether an order is
	 * still returnable by the customer or not. The date is constructed by checking for existence in the following order:
	 *
	 * 1. The date the order was delivered completely
	 * 2. The date the order was shipped completely
	 * 3. The date the order was marked as completed
	 * 4. The date the order was created
	 *
	 * @param WC_DateTime $completed_date The order completed date.
	 * @param WC_Order    $order The order instance.
	 *
	 * @package Vendidero/Shiptastic
	 */
	$completed_date = apply_filters( 'woocommerce_shiptastic_order_return_completed_date', $completed_date, $shipment_order->get_order() );

	if ( $completed_date ) {
		$today = new WC_DateTime();
		$diff  = $today->diff( $completed_date );
		$days  = $diff->days;
	}

	return $days;
}

/**
 * @param $order
 *
 * @return bool|\Vendidero\Shiptastic\Interfaces\ShippingProvider
 */
function wc_stc_get_order_shipping_provider( $order, $method_id = '' ) {
	$shipment_order = false;

	if ( is_numeric( $order ) ) {
		$order = wc_get_order( $order );
	} elseif ( is_a( $order, '\Vendidero\Shiptastic\Order' ) ) {
		$shipment_order = $order;
		$order          = $shipment_order->get_order();
	}

	if ( ! is_a( $order, 'WC_Order' ) ) {
		return false;
	}

	if ( ! $shipment_order ) {
		$shipment_order = wc_stc_get_shipment_order( $order );
	}

	$provider        = false;
	$shipping_method = $shipment_order->get_shipping_method_by_id( $method_id );

	if ( is_a( $shipping_method, 'WC_Order_Item_Shipping' ) ) {
		$provider_name = $shipping_method->get_meta( '_shipping_provider' );

		if ( ! empty( $provider_name ) && ( $provider_instance = wc_stc_get_shipping_provider( $provider_name ) ) ) {
			$provider = $provider_instance;
		}
	}

	/**
	 * Allow the actual shipping provider to be overridden in case shipments have
	 * already been created (manually).
	 */
	foreach ( array_reverse( $shipment_order->get_shipments() ) as $shipment ) {
		// Items sent in by the customer (e.g. with a return label) do not decide upon the provider shipping the order.
		if ( 'inbound' === $shipment->get_type() ) {
			continue;
		}

		if ( ! empty( $method_id ) && $shipment->get_shipping_method() !== $method_id ) {
			continue;
		}

		if ( $shipment->get_shipping_provider_instance() ) {
			$provider = $shipment->get_shipping_provider_instance();
			break;
		}
	}

	if ( ! $provider ) {
		if ( $method = $shipment_order->get_shipping_method( $method_id ) ) {
			$provider = $method->get_shipping_provider_instance();
		}
	}

	if ( ! $provider ) {
		if ( $provider_name = wc_stc_get_default_shipping_provider() ) {
			$provider = wc_stc_get_shipping_provider( $provider_name );
		}
	}

	/**
	 * Filters the shipping provider detected for a specific order.
	 *
	 * @param bool|\Vendidero\Shiptastic\Interfaces\ShippingProvider $provider The shipping provider instance.
	 * @param WC_Order              $order The order instance.
	 * @param string                $method_id The order item shipping id, if available
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_get_order_shipping_provider', $provider, $order, $method_id );
}

function wc_stc_get_customer_order_return_request_key() {
	$key = ( isset( $_REQUEST['key'] ) ? wc_clean( wp_unslash( $_REQUEST['key'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	return $key;
}

function wc_shiptastic_additional_costs_include_tax() {
	return apply_filters( 'woocommerce_shiptastic_additional_costs_include_tax', false );
}

function wc_stc_customer_can_add_return_shipment( $order_id ) {
	$can_view_shipments = false;

	if ( isset( $_REQUEST['key'] ) && ! empty( $_REQUEST['key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key = wc_stc_get_customer_order_return_request_key();

		if ( ( $order_shipment = wc_stc_get_shipment_order( $order_id ) ) && ! empty( $key ) ) {
			if ( hash_equals( $order_shipment->get_order_return_request_key(), $key ) ) {
				$can_view_shipments = true;
			}
		}
	} elseif ( is_user_logged_in() ) {
		$can_view_shipments = current_user_can( 'view_order', $order_id );
	}

	/**
	 * Filters whether a logged in user (or guest) might view shipments belonging to an order or not.
	 *
	 * @param bool    $can_view_shipments Whether the user (or guest) might see shipments or not.
	 * @param integer $order_id The order id.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_customer_can_view_shipments', $can_view_shipments, $order_id );
}

/**
 * @param WC_Order|integer $order
 */
function wc_stc_customer_return_needs_manual_confirmation( $order ) {
	if ( is_numeric( $order ) ) {
		$order = wc_get_order( $order );
	}

	if ( ! $order ) {
		return true;
	}

	$needs_manual_confirmation = true;

	if ( $provider = wc_stc_get_order_shipping_provider( $order ) ) {
		$needs_manual_confirmation = $provider->needs_manual_confirmation_for_returns();
	}

	/**
	 * Filter to decide whether a customer added return of a certain order
	 * needs manual confirmation by the shop manager or not.
	 *
	 * @param bool     $needs_manual_confirmation Whether needs manual confirmation or not.
	 * @param WC_Order $order The order instance for which the return shall be created.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_customer_return_needs_manual_confirmation', $needs_manual_confirmation, $order );
}

/**
 * @param WC_Order|integer $order
 */
function wc_stc_customer_allow_self_arranged_return( $order ) {
	if ( is_numeric( $order ) ) {
		$order = wc_get_order( $order );
	}

	if ( ! $order ) {
		return false;
	}

	$allow_self_arranged = 'yes' === Package::get_setting( 'allow_customer_self_arranged_returns', 'yes' );

	/**
	 * Filter to decide whether to allow a self-arranged return for a certain order.
	 *
	 * @param bool     $allow_self_arranged Whether to allow self-arranged return or not.
	 * @param WC_Order $order The order instance for which the return shall be created.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_customer_allow_self_arranged_return', $allow_self_arranged, $order );
}

/**
 * @param ReturnShipment|integer $shipment
 */
function wc_stc_get_self_arranged_return_instructions( $shipment ) {
	if ( is_numeric( $shipment ) ) {
		$shipment = wc_stc_get_shipment( $shipment );
	}

	if ( ! $shipment || ! is_a( $shipment, 'Vendidero\Shiptastic\ReturnShipment' ) ) {
		return false;
	}

	$instructions = Package::get_setting( 'customer_self_arranged_return_instructions', '' );

	/**
	 * Filter for the self arranged return instructions.
	 *
	 * @param string   $instructions The instructions.
	 * @param ReturnShipment $shipment The shipment instance.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_self_arranged_return_instructions', $instructions, $shipment );
}

/**
 * Instructions on how to send in the items of an inbound shipment (e.g. a device for repair): the instructions of
 * the settings, the return instructions of the shipping provider otherwise.
 *
 * @param InboundShipment|int $shipment
 *
 * @return string
 */
function wc_stc_get_inbound_shipment_instructions( $shipment ) {
	if ( is_numeric( $shipment ) ) {
		$shipment = wc_stc_get_shipment( $shipment );
	}

	if ( ! $shipment || 'inbound' !== $shipment->get_type() ) {
		return '';
	}

	$instructions = (string) Package::get_setting( 'inbound_instructions', '' );

	if ( '' === trim( $instructions ) && ! $shipment->is_self_arranged() && ( $provider = $shipment->get_shipping_provider_instance() ) && $provider->has_return_instructions() ) {
		$instructions = $provider->get_return_instructions();
	}

	/**
	 * Filter the instructions on how to send in the items of an inbound shipment.
	 *
	 * @param string          $instructions The instructions.
	 * @param InboundShipment $shipment The shipment instance.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return (string) apply_filters( 'woocommerce_shiptastic_inbound_shipment_instructions', $instructions, $shipment );
}

/**
 * Get account shipments actions.
 *
 * @param  int|Shipment $shipment Shipment instance or ID.
 * @return array
 */
function wc_stc_get_account_shipments_actions( $shipment ) {
	if ( ! is_object( $shipment ) ) {
		$shipment_id = absint( $shipment );
		$shipment    = wc_stc_get_shipment( $shipment_id );
	}

	if ( ! $shipment ) {
		return array();
	}

	$actions = array(
		'view' => array(
			'url'  => $shipment->get_view_shipment_url(),
			'name' => _x( 'View', 'shipments', 'shiptastic-for-woocommerce' ),
		),
	);

	if ( $shipment->is_incoming() && $shipment->has_label() && ! $shipment->has_status( 'delivered' ) ) {
		$actions['download-label'] = array(
			'url'  => $shipment->get_label()->get_download_url(),
			'name' => _x( 'Download label', 'shipments', 'shiptastic-for-woocommerce' ),
		);
	}

	/**
	 * Filter to adjust available actions in the shipments table view on the customer account page
	 * for a specific shipment.
	 *
	 * @param string[] $actions Available actions containing an id as key and a URL and name.
	 * @param Shipment $shipment The shipment instance.
	 *
	 * @package Vendidero/Shiptastic
	 */
	return apply_filters( 'woocommerce_shiptastic_account_shipments_actions', $actions, $shipment );
}

function wc_shiptastic_get_product( $the_product ) {
	try {
		if ( is_a( $the_product, '\Vendidero\Shiptastic\Product' ) ) {
			return $the_product;
		}

		return new \Vendidero\Shiptastic\Product( $the_product );
	} catch ( \Exception $e ) {
		return false;
	}
}

function wc_stc_get_volume_dimension( $dimension, $to_unit, $from_unit = '' ) {
	$to_unit = strtolower( $to_unit );

	if ( empty( $from_unit ) ) {
		$from_unit = strtolower( get_option( 'woocommerce_dimension_unit' ) );
	}

	// Unify all units to cm first.
	if ( $from_unit !== $to_unit ) {
		switch ( $from_unit ) {
			case 'm':
				$dimension *= 1000000;
				break;
			case 'mm':
				$dimension *= 0.001;
				break;
		}

		// Output desired unit.
		switch ( $to_unit ) {
			case 'm':
				$dimension *= 0.000001;
				break;
			case 'mm':
				$dimension *= 1000;
				break;
		}
	}

	return ( $dimension < 0 ) ? 0 : $dimension;
}

if ( ! function_exists( 'wc_stc_wp_theme_get_element_class_name' ) ) {
	/**
	 * Given an element name, returns a class name.
	 *
	 * If the WP-related function is not defined, return empty string.
	 *
	 * @param string $element The name of the element.
	 *
	 * @return string
	 */
	function wc_stc_wp_theme_get_element_class_name( $element ) {
		if ( function_exists( 'wc_wp_theme_get_element_class_name' ) ) {
			return wc_wp_theme_get_element_class_name( $element );
		} elseif ( function_exists( 'wp_theme_get_element_class_name' ) ) {
			return wp_theme_get_element_class_name( $element );
		}

		return '';
	}
}

function wc_shiptastic_allow_deferred_sync( $type = 'shipments' ) {
	$allow_defer = true;

	if ( 'shipments' === $type || 'label' === $type || 'return_label' === $type ) {
		if ( is_admin() && current_user_can( 'manage_woocommerce' ) ) {
			$allow_defer = false;
		}
	}

	if ( apply_filters( 'woocommerce_shiptastic_disable_deferred_sync', false ) ) {
		$allow_defer = false;
	}

	return apply_filters( "woocommerce_shiptastic_allow_{$type}_deferred_sync", $allow_defer );
}

/**
 * Forces a WP_Error object to be converted to a ShipmentError.
 *
 * @param $error
 *
 * @return mixed|\Vendidero\Shiptastic\ShipmentError
 */
function wc_stc_get_shipment_error( $error ) {
	if ( ! is_wp_error( $error ) ) {
		return $error;
	} elseif ( is_a( $error, 'Vendidero\Shiptastic\ShipmentError' ) ) {
		return $error;
	} else {
		return \Vendidero\Shiptastic\ShipmentError::from_wp_error( $error );
	}
}

function wc_shiptastic_substring( $str, $start, $length = null ) {
	if ( is_array( $str ) ) {
		return array_map( 'wc_shiptastic_substring', $str );
	} elseif ( is_scalar( $str ) ) {
		if ( function_exists( 'mb_substr' ) ) {
			$str = mb_substr( $str, $start, $length );
		} else {
			$str = substr( $str, $start, $length );
		}

		return $str;
	} else {
		return $str;
	}
}

/**
 *
 * Remove any special char except dash and whitespace.
 *
 * @param string|array $str
 *
 * @return string|array
 */
function wc_shiptastic_get_alphanumeric_string( $str ) {
	return \Vendidero\Shiptastic\Encoding::to_alphanumeric( $str );
}

/**
 * Convert html entities, e.g. &amp; to utf-8.
 * Do not call html_entity_decode on bool as that would transform true => 1.
 *
 * @param string|array $str
 *
 * @return string|array
 */
function wc_shiptastic_decode_html( $str ) {
	return \Vendidero\Shiptastic\Encoding::to_utf8( $str );
}

/**
 * @param WC_Email $email
 */
function wc_stc_get_email_locale_helper( $email ) {
	return new \Vendidero\Shiptastic\EmailLocale( $email );
}

/**
 * @param int $attachment_id
 *
 * @return bool|\Vendidero\Shiptastic\ShipmentAttachment
 */
function wc_stc_get_shipment_attachment( $attachment_id = 0, $attachment_type = 'packing_slip', $force_default = false ) {
	return ShipmentFactory::get_shipment_attachment( $attachment_id, $attachment_type, $force_default );
}

/**
 * Get all available attachment types.
 *
 * @return array
 */
function wc_stc_get_shipment_attachment_types( $shipment_type = 'simple' ) {
	$attachment_types = array(
		'packing_slip'       => array(
			'singular' => 'return' === $shipment_type ? _x( 'Return Slip', 'shipments-attachment-type-name', 'shiptastic-for-woocommerce' ) : _x( 'Packing Slip', 'shipments-attachment-type-name', 'shiptastic-for-woocommerce' ),
			'plural'   => 'return' === $shipment_type ? _x( 'Return Slips', 'shipments-attachment-type-name-plural', 'shiptastic-for-woocommerce' ) : _x( 'Packing Slips', 'shipments-attachment-type-name-plural', 'shiptastic-for-woocommerce' ),
			'supports' => array(
				'upload',
			),
		),
		'commercial_invoice' => array(
			'singular' => _x( 'Commercial Invoice', 'shipments-attachment-type-name', 'shiptastic-for-woocommerce' ),
			'plural'   => _x( 'Commercial Invoices', 'shipments-attachment-type-name-plural', 'shiptastic-for-woocommerce' ),
			'supports' => array(
				'upload',
			),
		),
	);

	if ( Package::base_country_supports_abd_document() ) {
		$attachment_types['abd'] = array(
			'singular' => _x( 'ABD (Export Declaration)', 'shipments-attachment-type-name', 'shiptastic-for-woocommerce' ),
			'plural'   => _x( 'ABD (Export Declarations)', 'shipments-attachment-type-name-plural', 'shiptastic-for-woocommerce' ),
			'supports' => array(
				'upload',
			),
		);
	}

	/**
	 * Add or adjust available shipment attachment types.
	 *
	 * @param array $attachment_types The available shipment attachment types.
	 * @param string $document_type The shipment type
	 */
	$attachment_types = apply_filters( 'woocommerce_shiptastic_shipment_attachment_types', $attachment_types, $shipment_type );

	foreach ( $attachment_types as $type => $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'singular'   => '',
				'plural'     => '',
				'supports'   => array( 'upload' ),
				'mime_types' => array(
					'application/pdf',
				),
			)
		);

		$attachment_types[ $type ] = $args;
	}

	return $attachment_types;
}

function wc_stc_get_shipment_attachment_type_data( $type, $shipment_type = 'simple' ) {
	$types = wc_stc_get_shipment_attachment_types( $shipment_type );

	return array_key_exists( $type, $types ) ? $types[ $type ] : array(
		'singular'   => '',
		'plural'     => '',
		'supports'   => array( 'upload' ),
		'mime_types' => array(
			'application/pdf',
		),
	);
}

/**
 * @param Shipment $shipment
 * @param string $attachment_type
 * @param array $params
 *
 * @return \Vendidero\Shiptastic\ShipmentError|true
 */
function wc_stc_create_or_update_shipment_attachment( $shipment, $attachment_type, $params = array() ) {
	$error     = new \Vendidero\Shiptastic\ShipmentError();
	$supported = $shipment->get_supported_attachment_types();

	if ( ! in_array( $attachment_type, array_keys( $supported ), true ) ) {
		$error->add( 'attachment_not_supported', sprintf( _x( 'The shipment does not support attachments of type %s.', 'shipments', 'shiptastic-for-woocommerce' ), $attachment_type ) );

		return $error;
	}

	$attachment = $shipment->get_attachment( $attachment_type );

	if ( ! $attachment ) {
		$attachment = wc_stc_create_shipment_attachment( $attachment_type );
		$attachment->set_shipment( $shipment );
	}

	do_action( "woocommerce_shiptastic_before_create_shipment_attachment_{$attachment_type}", $attachment, $shipment, $error );

	if ( wc_stc_shipment_wp_error_has_errors( $error ) ) {
		return wc_stc_get_shipment_error( $error );
	} elseif ( is_callable( array( $attachment, 'generate' ) ) ) {
		$result = $attachment->generate( $shipment, $params );

		if ( true === $result ) {
			return true;
		} elseif ( is_wp_error( $result ) ) {
			return wc_stc_get_shipment_error( $result );
		}
	} else {
		$error->add( 'attachment_not_supported', sprintf( _x( 'The shipment does not support attachments of type %s.', 'shipments', 'shiptastic-for-woocommerce' ), $attachment_type ) );
	}

	return $error;
}

function wc_stc_get_shipment_attachment_type_name( $type, $shipment_type = 'simple', $plural = false ) {
	$label_key = $plural ? 'plural' : 'singular';

	if ( is_array( $type ) ) {
		$type = wp_parse_args(
			$type,
			array(
				'singular' => '',
				'plural'   => '',
			)
		);
	} else {
		$type = wc_stc_get_shipment_attachment_type_data( $type, $shipment_type );
	}

	return $type[ $label_key ];
}

function wc_stc_shipment_attachment_type_supports( $type, $what, $shipment_type = 'simple' ) {
	if ( is_array( $type ) ) {
		$type = wp_parse_args(
			$type,
			array(
				'supports' => array(),
			)
		);
	} else {
		$type = wc_stc_get_shipment_attachment_type_data( $type, $shipment_type );
	}

	return in_array( $what, (array) $type['supports'], true );
}

/**
 * @param Shipment $shipment
 * @param string $attachment_type
 *
 * @return array
 */
function wc_stc_get_shipment_attachment_actions( $shipment, $attachment_type, $display_for = 'detail' ) {
	$type_data  = wc_stc_get_shipment_attachment_type_data( $attachment_type, $shipment->get_type() );
	$attachment = $shipment->get_attachment( $attachment_type );
	$actions    = array();

	if ( $attachment ) {
		$actions['download'] = array(
			'url'     => $attachment->get_download_url(),
			'name'    => sprintf( _x( 'Download %s', 'shipments-attachment', 'shiptastic-for-woocommerce' ), wc_stc_get_shipment_attachment_type_name( $type_data ) ),
			'action'  => 'download_attachment',
			'classes' => 'download',
			'target'  => '_blank',
		);

		if ( 'detail' === $display_for && wc_stc_shipment_attachment_type_supports( $type_data, 'create' ) && is_callable( array( $attachment, 'generate' ) ) ) {
			$actions['refresh'] = array(
				'name'              => sprintf( _x( 'Refresh %s', 'shipments-attachment', 'shiptastic-for-woocommerce' ), wc_stc_get_shipment_attachment_type_name( $type_data ) ),
				'action'            => 'create_attachment',
				'classes'           => 'refresh',
				'custom_attributes' => array(
					'data-attachment-type' => $attachment_type,
				),
			);
		}

		if ( 'detail' === $display_for ) {
			$actions['delete'] = array(
				'classes'           => 'remove-attachment delete',
				'name'              => sprintf( _x( 'Delete %s', 'shipments-attachment', 'shiptastic-for-woocommerce' ), wc_stc_get_shipment_attachment_type_name( $type_data ) ),
				'action'            => 'delete_attachment',
				'custom_attributes' => array(
					'data-attachment'      => $attachment->get_id(),
					'data-attachment-type' => $attachment->get_type(),
				),
			);
		}
	} else {
		if ( wc_stc_shipment_attachment_type_supports( $type_data, 'upload' ) ) {
			$actions['upload'] = array(
				'name'              => sprintf( _x( 'Upload %s', 'shipments-attachment', 'shiptastic-for-woocommerce' ), wc_stc_get_shipment_attachment_type_name( $type_data ) ),
				'action'            => 'upload_attachment',
				'classes'           => 'upload',
				'custom_attributes' => array(
					'data-attachment-type' => $attachment_type,
				),
			);
		}

		if ( wc_stc_shipment_attachment_type_supports( $type_data, 'create' ) ) {
			$actions['create'] = array(
				'name'              => sprintf( _x( 'Create %s', 'shipments-attachment', 'shiptastic-for-woocommerce' ), wc_stc_get_shipment_attachment_type_name( $type_data ) ),
				'action'            => 'create_attachment',
				'classes'           => 'create',
				'custom_attributes' => array(
					'data-attachment-type' => $attachment_type,
				),
			);
		}
	}

	if ( wc_stc_shipment_attachment_type_supports( $type_data, 'create_modal' ) ) {
		$action_key = 'create';

		if ( array_key_exists( 'refresh', $actions ) ) {
			$action_key = 'refresh';
		}

		if ( array_key_exists( $action_key, $actions ) ) {
			$actions[ $action_key ]['has_modal']         = true;
			$actions[ $action_key ]['action']            = 'create_attachment_modal';
			$actions[ $action_key ]['classes']          .= ' has-shipment-modal';
			$actions[ $action_key ]['custom_attributes'] = array_merge(
				$actions[ $action_key ]['custom_attributes'],
				array(
					'id'                         => "wc-stc-create-attachment-modal-{$attachment_type}-{$shipment->get_id()}",
					'data-reference'             => $shipment->get_id(),
					'data-id'                    => "wc-stc-create-attachment-modal-{$attachment_type}",
					'data-nonce-params'          => 'wc_shiptastic_admin_shipment_attachments_params',
					'data-param_attachment_type' => $attachment_type,
					'data-action'                => 'woocommerce_stc_create_shipment_attachment',
					'data-load-async'            => true,
				)
			);
		}
	}

	return apply_filters( 'woocommerce_shiptastic_shipment_attachment_actions', $actions, $shipment, $attachment_type, $display_for, $attachment );
}

/**
 * Tries to extract tracking info from a string by looking for keywords e.g. shipment.
 *
 * @param $tracking_str
 *
 * @return array
 */
function wc_stc_extract_tracking_info_from_string( $tracking_str ) {
	$clean_label_cb = function ( $label ) {
		return trim( preg_replace( '/\s+/', ' ', preg_replace( '/[^\w| ]/', ' ', strtolower( trim( $label ) ) ) ) );
	};

	$build_word_regex_cb = function ( $words ) {
		return '/(' . implode( '|', array_map( 'preg_quote', $words ) ) . ')/';
	};

	$shipment_label_lookup = array_map(
		$clean_label_cb,
		array(
			_x( 'Shipment', 'shipments', 'shiptastic-for-woocommerce' ),
			'Shipment',
		)
	);

	$third_party_provider_lookup = array_map(
		$clean_label_cb,
		apply_filters(
			'woocommerce_shiptastic_third_party_tracking_providers',
			array(
				'SendCloud',
				'SendDrop',
				'ShipStation',
				'Pirate Ship',
				'Skydropx',
				'Envia',
				'Easyship',
				'Packlink',
			)
		)
	);

	$shipping_provider_label_lookup = array_map(
		$clean_label_cb,
		array(
			_x( 'Shipping Provider', 'shipments', 'shiptastic-for-woocommerce' ),
			'Shipping Provider',
			'Shipping Carrier',
			'Carrier',
		)
	);

	$words                         = $clean_label_cb( $tracking_str );
	$contains_shipment             = preg_match( $build_word_regex_cb( $shipment_label_lookup ), $words );
	$contains_third_party_provider = preg_match( $build_word_regex_cb( $third_party_provider_lookup ), $words, $contains_third_party_providers_found );
	$tracking_info                 = array(
		'tracking_id'             => '',
		'tracking_url'            => '',
		'shipping_provider_title' => '',
		'shipping_provider_name'  => '',
		'third_party_provider'    => '',
		'confidence_score'        => 0.0,
	);

	if ( $contains_shipment || $contains_third_party_provider ) {
		if ( ! empty( $contains_third_party_providers_found ) ) {
			$tracking_info['third_party_provider'] = wc_clean( array_values( $contains_third_party_providers_found )[0] );
		}

		$tracking_info['confidence_score'] = 0.5;
		$line_by_line                      = preg_split( "/\r\n|\n|\r/", $tracking_str );

		foreach ( $line_by_line as $line ) {
			$line = trim( preg_replace( '/\s+/', ' ', $line ) );

			if ( empty( $line ) ) {
				continue;
			}

			$content_parts         = explode( ': ', $line );
			$is_label_value_format = 2 === count( $content_parts );

			$next_is_shipping_carrier_label = false;

			foreach ( $content_parts as $i => $content_part ) {
				$content_part        = trim( $content_part );
				$content_part_words  = preg_split( '/\s+/', $content_part );
				$contains_alpha_only = preg_match( '/^\w*$/', $content_part_words[0], $tracking_number );
				$contains_digit      = preg_match( '/\d/', $content_part_words[0] );
				$content_part_clean  = $clean_label_cb( $content_part );

				if ( $contains_alpha_only && $contains_digit && strlen( $tracking_number[0] ) >= 8 ) {
					$tracking_info['tracking_id']       = $tracking_number[0];
					$tracking_info['confidence_score'] += .25;
				} elseif ( wc_is_valid_url( $content_part_words[0] ) ) {
					$tracking_info['tracking_url']      = esc_url_raw( $content_part_words[0] );
					$tracking_info['confidence_score'] += .125;
				} elseif ( $next_is_shipping_carrier_label ) {
					$tracking_info['shipping_provider_title'] = $is_label_value_format ? wc_clean( $content_part ) : wc_clean( implode( ' ', array_slice( $content_part_words, 0, 2 ) ) );
					$tracking_info['confidence_score']       += .125;
				}

				$next_is_shipping_carrier_label = false;
				$contains_shipping_provider     = preg_match( $build_word_regex_cb( $shipping_provider_label_lookup ), $content_part_clean );

				if ( $contains_shipping_provider ) {
					$next_is_shipping_carrier_label = true;
				}
			}
		}
	}

	$tracking_info = apply_filters( 'woocommerce_shiptastic_extract_tracking_info_from_string', $tracking_info, $tracking_str );
	$tracking_info = wp_parse_args(
		$tracking_info,
		array(
			'tracking_id'             => '',
			'tracking_url'            => '',
			'shipping_provider_title' => '',
			'shipping_provider_name'  => '',
			'third_party_provider'    => '',
			'confidence_score'        => 0.0,
		)
	);

	if ( ! empty( $tracking_info['shipping_provider_title'] ) && empty( $tracking_info['shipping_provider_name'] ) ) {
		$provider = Helper::instance()->get_shipping_provider_by_title( $tracking_info['shipping_provider_title'] );
		$provider = apply_filters( 'woocommerce_shiptastic_find_shipping_provider_by_tracking_info', $provider, $tracking_info['shipping_provider_title'], $tracking_info );

		if ( $provider ) {
			$tracking_info['shipping_provider_name'] = $provider->get_name();
		}
	}

	return $tracking_info;
}

/**
 * Truncates a slug (e.g. of shipping providers, warehouses) to a max length without cutting
 * percent-encoded characters. Uses wp_truncate_slug() (WordPress 7.2+) and falls back to _truncate_post_slug().
 *
 * @param string $slug
 * @param int $length
 *
 * @return string
 */
function wc_stc_truncate_slug( $slug, $length = 200 ) {
	if ( function_exists( 'wp_truncate_slug' ) ) {
		return wp_truncate_slug( $slug, $length );
	}

	return _truncate_post_slug( $slug, $length );
}
