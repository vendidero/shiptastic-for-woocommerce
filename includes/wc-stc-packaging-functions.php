<?php
/**
 *
 * @package Shiptastic/Functions
 * @version 3.3.0
 */
defined( 'ABSPATH' ) || exit;

/**
 * Get Packaging.
 *
 * @param mixed $packaging_id (default: false) Packaging id to get or empty if new.
 *
 * @return \Vendidero\Shiptastic\Packaging|bool
 */
function wc_stc_get_packaging( $packaging_id = false ) {
	return \Vendidero\Shiptastic\PackagingFactory::get_packaging( $packaging_id );
}

function wc_stc_get_packaging_types() {
	$types = array(
		'cardboard' => _x( 'Cardboard', 'shipments', 'shiptastic-for-woocommerce' ),
		'letter'    => _x( 'Letter', 'shipments', 'shiptastic-for-woocommerce' ),
	);

	return apply_filters( 'woocommerce_shiptastic_packaging_types', $types );
}

/**
 * @return \Vendidero\Shiptastic\Packaging[] $packaging_list
 */
function wc_stc_get_packaging_list( $args = array() ) {
	$list = \Vendidero\Shiptastic\Packaging\Helper::get_packaging_list( $args );

	return $list;
}

function wc_stc_get_packaging_weight_unit() {
	return apply_filters( 'woocommerce_shiptastic_packaging_weight_unit', get_option( 'woocommerce_weight_unit', 'kg' ) );
}

function wc_stc_get_packaging_dimension_unit() {
	return apply_filters( 'woocommerce_shiptastic_packaging_dimension_unit', get_option( 'woocommerce_dimension_unit', 'cm' ) );
}

/**
 * Returns the volume unit used for volume-based packaging settings (e.g. the filler weight):
 * litres for metric dimension units, cubic feet for imperial dimension units.
 *
 * @return string l or ft3
 */
function wc_stc_get_packaging_volume_unit() {
	$unit = in_array( wc_stc_get_packaging_dimension_unit(), array( 'in', 'yd' ), true ) ? 'ft3' : 'l';

	return apply_filters( 'woocommerce_shiptastic_packaging_volume_unit', $unit );
}

/**
 * @param string $unit
 *
 * @return string
 */
function wc_stc_get_volume_unit_label( $unit ) {
	$labels = array(
		'l'   => _x( 'litre', 'shipments-volume-unit', 'shiptastic-for-woocommerce' ),
		'ft3' => _x( 'ft³', 'shipments-volume-unit', 'shiptastic-for-woocommerce' ),
	);

	return isset( $labels[ $unit ] ) ? $labels[ $unit ] : $unit;
}

/**
 * Converts a volume between volume units (l, ml, ft3, in3, yd3, m3, cm3, mm3).
 *
 * @param float  $volume
 * @param string $to_unit
 * @param string $from_unit
 *
 * @return float
 */
function wc_stc_get_volume( $volume, $to_unit, $from_unit = 'l' ) {
	$litres_per_unit = array(
		'l'   => 1.0,
		'ml'  => 0.001,
		'm3'  => 1000.0,
		'cm3' => 0.001,
		'mm3' => 0.000001,
		'ft3' => 28.316846592,
		'in3' => 0.016387064,
		'yd3' => 764.554857984,
	);

	if ( ! isset( $litres_per_unit[ $to_unit ], $litres_per_unit[ $from_unit ] ) || $to_unit === $from_unit ) {
		return (float) $volume;
	}

	return (float) $volume * $litres_per_unit[ $from_unit ] / $litres_per_unit[ $to_unit ];
}

/**
 * Converts a volume calculated from dimensions (e.g. length × width × height in cm) to litres.
 *
 * @param float  $volume
 * @param string $dimension_unit The dimension unit, e.g. cm or in.
 *
 * @return float
 */
function wc_stc_get_volume_in_litres( $volume, $dimension_unit ) {
	$units = array(
		'mm' => 'mm3',
		'cm' => 'cm3',
		'm'  => 'm3',
		'in' => 'in3',
		'yd' => 'yd3',
	);

	return isset( $units[ $dimension_unit ] ) ? wc_stc_get_volume( $volume, 'l', $units[ $dimension_unit ] ) : (float) $volume;
}

function wc_stc_get_packaging_select( $args = array() ) {
	$list   = wc_stc_get_packaging_list( $args );
	$select = array(
		'' => _x( 'None', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
	);

	foreach ( $list as $packaging ) {
		$select[ $packaging->get_id() ] = $packaging->get_title();
	}

	return $select;
}
