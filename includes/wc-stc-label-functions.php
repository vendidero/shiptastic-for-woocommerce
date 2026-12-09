<?php
/**
 * Label specific functions
 *
 * Functions for shipment specific things.
 *
 * @package WooCommerce_Shiptastic/Functions
 * @version 3.4.0
 */
defined( 'ABSPATH' ) || exit;

/**
 * Standard way of retrieving labels based on certain parameters.
 *
 * @param  array $args Array of args (above).
 * @return \Vendidero\Shiptastic\Interfaces\ShipmentLabel[] Number of pages and an array of order objects if
 * paginate is true, or just an array of values.
 */
function wc_stc_get_shipment_labels( $args ) {
	$query = new \Vendidero\Shiptastic\Labels\Query( $args );

	return $query->get_labels();
}

function wc_stc_get_label_type_by_shipment( $shipment ) {
	$type = is_a( $shipment, '\Vendidero\Shiptastic\Shipment' ) ? $shipment->get_type() : $shipment;

	/*
	 * Inbound shipments (e.g. items sent in for repair) use return labels or regular labels with the customer as
	 * sender, depending on the shipping provider (and shipment), see InboundShipment::get_inbound_label_type().
	 */
	if ( 'inbound' === $type ) {
		$type = is_a( $shipment, '\Vendidero\Shiptastic\InboundShipment' ) ? $shipment->get_inbound_label_type() : 'return';
	}

	return apply_filters( 'woocommerce_shiptastic_shipment_label_type', $type, $shipment );
}

/**
 * The type of label configuration (settings: products, services) used for a shipment. Equals the label type except for
 * inbound shipments which use the inbound label settings of the shipping provider (as long as the label type of the
 * shipment equals the provider's inbound label type), see Shipment::get_label_configuration_set().
 *
 * @param \Vendidero\Shiptastic\Shipment $shipment
 *
 * @return string
 */
function wc_stc_get_label_configuration_type_by_shipment( $shipment ) {
	$type = wc_stc_get_label_type_by_shipment( $shipment );

	if ( is_a( $shipment, '\Vendidero\Shiptastic\InboundShipment' ) ) {
		$provider = $shipment->get_shipping_provider_instance();

		if ( $provider && is_callable( array( $provider, 'get_inbound_label_type' ) ) && $provider->get_inbound_label_type() === $type ) {
			$type = 'inbound';
		}
	}

	return apply_filters( 'woocommerce_shiptastic_shipment_label_configuration_type', $type, $shipment );
}

/**
 * Types of label configurations (settings sections of shipping providers): the label types plus inbound labels.
 *
 * @return string[]
 */
function wc_stc_get_label_configuration_types() {
	return apply_filters( 'woocommerce_shiptastic_label_configuration_types', array_merge( wc_stc_get_shipment_label_types(), array( 'inbound' ) ) );
}

/**
 * Label types available for inbound shipments: return labels (the provider's return products, e.g. incl. pickups at
 * the customer) or regular labels with the customer as sender.
 *
 * @return string[]
 */
function wc_stc_get_inbound_label_types() {
	return apply_filters(
		'woocommerce_shiptastic_inbound_label_types',
		array(
			'return' => _x( 'Return label', 'shipments-inbound-label-type', 'shiptastic-for-woocommerce' ),
			'simple' => _x( 'Regular label (customer as sender)', 'shipments-inbound-label-type', 'shiptastic-for-woocommerce' ),
		)
	);
}

function wc_stc_get_shipment_label_types() {
	return apply_filters(
		'woocommerce_shiptastic_shipment_label_types',
		array(
			'simple',
			'return',
		)
	);
}

function wc_stc_get_label_by_shipment( $the_shipment, $type = '' ) {
	$shipment_id = \Vendidero\Shiptastic\ShipmentFactory::get_shipment_id( $the_shipment );
	$label       = false;

	if ( $shipment_id ) {
		$primed_label = \Vendidero\Shiptastic\Labels\Factory::get_primed_shipment_label( $shipment_id, $type );

		if ( ! is_null( $primed_label ) ) {
			return apply_filters( 'woocommerce_shiptastic_shipment_label_for_shipment', $primed_label, $the_shipment );
		}

		$args = array(
			'shipment_id' => $shipment_id,
			'limit'       => 1,
		);

		if ( ! empty( $type ) ) {
			$args['type'] = $type;
		}

		$labels = wc_stc_get_shipment_labels( $args );

		if ( ! empty( $labels ) ) {
			$label = $labels[0];
		}
	}

	return apply_filters( 'woocommerce_shiptastic_shipment_label_for_shipment', $label, $the_shipment );
}

/**
 * @param false $the_label
 * @param string $shipping_provider
 * @param string $type
 *
 * @return \Vendidero\Shiptastic\Interfaces\ShipmentLabel|boolean
 */
function wc_stc_get_shipment_label( $the_label = false, $shipping_provider = '', $type = 'simple' ) {
	return apply_filters( 'woocommerce_shiptastic_shipment_label', \Vendidero\Shiptastic\Labels\Factory::get_label( $the_label, $shipping_provider, $type ), $the_label, $shipping_provider, $type );
}

/**
 * @param \Vendidero\Shiptastic\Shipment $shipment
 * @param bool $net_weight
 * @param string $unit
 *
 * @return float
 */
function wc_stc_get_shipment_label_weight( $shipment, $net_weight = false, $unit = 'kg' ) {
	$shipment_weight           = $shipment->get_total_weight();
	$shipment_content_weight   = $shipment->get_weight();
	$shipment_packaging_weight = $shipment->get_packaging_weight();

	if ( ! empty( $shipment_weight ) ) {
		$shipment_weight = wc_get_weight( $shipment_weight, $unit, $shipment->get_weight_unit() );
	}

	if ( ! empty( $shipment_content_weight ) ) {
		$shipment_content_weight = wc_get_weight( $shipment_content_weight, $unit, $shipment->get_weight_unit() );
	}

	if ( ! empty( $shipment_packaging_weight ) ) {
		$shipment_packaging_weight = wc_get_weight( $shipment_packaging_weight, $unit, $shipment->get_weight_unit() );
	}

	/**
	 * The net weight does not include packaging weight.
	 */
	if ( $net_weight ) {
		$shipment_packaging_weight = 0;
		$shipment_weight           = $shipment_content_weight;
	}

	if ( $provider = $shipment->get_shipping_provider_instance() ) {
		$min_weight     = wc_get_weight( $provider->get_label_minimum_shipment_weight(), $unit, 'kg' );
		$default_weight = wc_get_weight( $provider->get_label_default_shipment_weight(), $unit, 'kg' );

		if ( empty( $shipment_content_weight ) ) {
			$shipment_weight = $default_weight;

			if ( ! $net_weight ) {
				$shipment_weight += $shipment_packaging_weight;
			}
		}

		if ( $shipment_weight < $min_weight ) {
			$shipment_weight = $min_weight;
		}
	}

	$shipment_weight = wc_format_decimal( $shipment_weight, 3 );

	return apply_filters( 'woocommerce_shiptastic_shipment_label_weight', $shipment_weight, $shipment, $unit );
}

/**
 * @param \Vendidero\Shiptastic\Shipment $shipment
 * @param string $dimension
 * @param string $unit
 */
function wc_stc_get_shipment_label_dimensions( $shipment, $unit = 'cm' ) {
	$dimensions = array(
		'length' => 0,
		'width'  => 0,
		'height' => 0,
	);

	if ( $shipment->has_dimensions() ) {
		$dimensions = $shipment->get_package_dimensions();

		foreach ( $dimensions as $key => $data ) {
			$dimensions[ $key ] = wc_get_dimension( $data, $unit, $shipment->get_dimension_unit() );
		}
	}

	return apply_filters( 'woocommerce_shiptastic_shipment_label_dimensions', $dimensions, $shipment, $unit );
}
