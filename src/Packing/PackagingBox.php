<?php

namespace Vendidero\Shiptastic\Packing;

use Vendidero\Shiptastic\Interfaces\PackingBox;
use Vendidero\Shiptastic\Packaging;

defined( 'ABSPATH' ) || exit;

class PackagingBox implements PackingBox {

	/**
	 * @var Packaging
	 */
	protected $packaging = null;

	protected $dimensions = array();

	protected $inner_dimensions = array();

	/**
	 * Inner dimensions (in case no explicit inner dimensions exist) calculated
	 * based on the outer dimensions and the inner dimension buffer.
	 *
	 * @var array
	 */
	protected $buffered_inner_dimensions = array();

	protected $reference = null;

	protected $max_weight = 0;

	protected $weight = 0;

	protected $costs = 0.0;

	protected $quantity_available = PHP_INT_MAX;

	/**
	 * Whether the box has been added for inner boxes with this fixed packaging only (it is not available otherwise,
	 * e.g. for the shipping method) - other items are not packed into it.
	 *
	 * @var bool
	 */
	protected $fixed_packaging_only = false;

	/**
	 * Box constructor.
	 *
	 * @param Packaging $packaging
	 */
	public function __construct( $packaging ) {
		$this->packaging = $packaging;

		$width  = empty( $this->packaging->get_width() ) ? 0 : (float) wc_format_decimal( $this->packaging->get_width() );
		$length = empty( $this->packaging->get_length() ) ? 0 : (float) wc_format_decimal( $this->packaging->get_length() );
		$depth  = empty( $this->packaging->get_height() ) ? 0 : (float) wc_format_decimal( $this->packaging->get_height() );

		/**
		 * The rucksack algorithm has issues with rotations in case depth/height is greater than width/length
		 */
		if ( $depth > $width && $depth > $length ) {
			$tmp_width = $width;
			$width     = $depth;
			$depth     = $tmp_width;
		}

		$this->dimensions = array(
			'width'  => (int) floor( (float) wc_get_dimension( $width, 'mm', wc_stc_get_packaging_dimension_unit() ) ),
			'length' => (int) floor( (float) wc_get_dimension( $length, 'mm', wc_stc_get_packaging_dimension_unit() ) ),
			'depth'  => (int) floor( (float) wc_get_dimension( $depth, 'mm', wc_stc_get_packaging_dimension_unit() ) ),
		);

		if ( $this->packaging->has_inner_dimensions() ) {
			$inner_width  = empty( $this->packaging->get_inner_width() ) ? 0 : (float) wc_format_decimal( $this->packaging->get_inner_width() );
			$inner_length = empty( $this->packaging->get_inner_length() ) ? 0 : (float) wc_format_decimal( $this->packaging->get_inner_length() );
			$inner_depth  = empty( $this->packaging->get_inner_height() ) ? 0 : (float) wc_format_decimal( $this->packaging->get_inner_height() );

			/**
			 * The rucksack algorithm has issues with rotations in case depth/height is greater than width/length
			 */
			if ( $inner_depth > $inner_width && $inner_depth > $inner_length ) {
				$tmp_inner_width = $inner_width;
				$inner_width     = $inner_depth;
				$inner_depth     = $tmp_inner_width;
			}

			$this->inner_dimensions = array(
				'width'  => (int) floor( (float) wc_get_dimension( $inner_width, 'mm', wc_stc_get_packaging_dimension_unit() ) ),
				'length' => (int) floor( (float) wc_get_dimension( $inner_length, 'mm', wc_stc_get_packaging_dimension_unit() ) ),
				'depth'  => (int) floor( (float) wc_get_dimension( $inner_depth, 'mm', wc_stc_get_packaging_dimension_unit() ) ),
			);
		}

		$weight       = empty( $this->packaging->get_weight() ) ? 0 : (float) wc_format_decimal( $this->packaging->get_weight() );
		$this->weight = (int) floor( (float) wc_get_weight( $weight, 'g', wc_stc_get_packaging_weight_unit() ) );

		$max_content_weight = empty( $this->packaging->get_max_content_weight() ) ? 0 : (float) wc_format_decimal( $this->packaging->get_max_content_weight() );
		$this->max_weight   = (int) floor( (float) wc_get_weight( $max_content_weight, 'g', wc_stc_get_packaging_weight_unit() ) );

		/**
		 * If no max weight was chosen - use 5000 kg as fallback
		 */
		if ( empty( $this->max_weight ) ) {
			$this->max_weight = apply_filters( 'shiptastic_packaging_box_empty_max_weight_default', 5000000, $this );
		}
	}

	public function set_costs( $costs ) {
		$this->costs = (float) wc_format_decimal( $costs );
	}

	public function set_quantity_available( $quantity_available ) {
		$this->quantity_available = absint( $quantity_available );
	}

	public function get_quantity_available() {
		return $this->quantity_available;
	}

	public function get_costs() {
		return $this->costs;
	}

	public function has_shipping_class_restrictions() {
		return $this->get_packaging()->has_shipping_class_restrictions();
	}

	public function has_shipping_provider_restrictions() {
		return $this->get_packaging()->has_shipping_provider_restrictions();
	}

	public function get_id() {
		return $this->packaging->get_id();
	}

	/**
	 * Reference for box type (e.g. SKU or description).
	 */
	public function getReference(): string {
		if ( is_null( $this->reference ) ) {
			$this->reference = (string) $this->packaging->get_title();
		}

		return $this->reference;
	}

	/**
	 * Outer width in mm.
	 */
	public function getOuterWidth(): int {
		return $this->dimensions['width'];
	}

	/**
	 * @return Packaging
	 */
	public function get_packaging() {
		return $this->packaging;
	}

	public function set_fixed_packaging_only( $fixed_only ) {
		$this->fixed_packaging_only = (bool) $fixed_only;
	}

	public function is_fixed_packaging_only() {
		return $this->fixed_packaging_only;
	}

	/**
	 * Outer length in mm.
	 */
	public function getOuterLength(): int {
		return $this->dimensions['length'];
	}

	/**
	 * Outer depth in mm.
	 */
	public function getOuterDepth(): int {
		return $this->dimensions['depth'];
	}

	/**
	 * Empty weight in g.
	 */
	public function getEmptyWeight(): int {
		return $this->weight;
	}

	/**
	 * Returns the threshold by which the inner dimension gets reduced
	 * in comparison to the outer dimension.
	 *
	 * @param string $type
	 *
	 * @return float
	 */
	public function get_inner_dimension_buffer( $value, $type = 'width' ) {
		if ( 'yes' === get_option( 'woocommerce_shiptastic_enable_auto_packing' ) ) {
			if ( apply_filters( 'woocommerce_shiptastic_packaging_inner_dimension_use_percentage_buffer', ( 'percentage' === get_option( 'woocommerce_shiptastic_packing_inner_buffer_type' ) ), $type, $this ) ) {
				$buffer            = (float) wc_format_decimal( get_option( 'woocommerce_shiptastic_packing_inner_percentage_buffer', '0.5' ), 2 );
				$percentage_buffer = apply_filters( 'woocommerce_shiptastic_packaging_inner_dimension_percentage_buffer', $buffer, $type, $this ) / 100;
				$value             = $value - ( $value * $percentage_buffer );
			} else {
				$buffer       = max( 0, (float) get_option( 'woocommerce_shiptastic_packing_inner_fixed_buffer', 5 ) );
				$fixed_buffer = apply_filters( 'woocommerce_shiptastic_packaging_inner_dimension_fixed_buffer_mm', $buffer, $type, $this );
				$value        = $value - $fixed_buffer;
			}
		}

		return (float) max( $value, 0 );
	}

	/**
	 * Returns the (cached) inner dimension calculated based on the outer dimension and the inner dimension buffer.
	 *
	 * @param string $type
	 *
	 * @return float
	 */
	protected function get_buffered_inner_dimension( $type ) {
		if ( ! array_key_exists( $type, $this->buffered_inner_dimensions ) ) {
			$this->buffered_inner_dimensions[ $type ] = $this->get_inner_dimension_buffer( $this->dimensions[ $type ], $type );
		}

		return $this->buffered_inner_dimensions[ $type ];
	}

	/**
	 * Inner width in mm.
	 */
	public function getInnerWidth(): int {
		if ( ! empty( $this->inner_dimensions ) ) {
			$width = $this->inner_dimensions['width'];
		} else {
			$width = $this->get_buffered_inner_dimension( 'width' );
		}

		return $width;
	}

	/**
	 * Inner length in mm.
	 */
	public function getInnerLength(): int {
		if ( ! empty( $this->inner_dimensions ) ) {
			$length = $this->inner_dimensions['length'];
		} else {
			$length = $this->get_buffered_inner_dimension( 'length' );
		}

		return $length;
	}

	/**
	 * Inner depth in mm.
	 */
	public function getInnerDepth(): int {
		if ( ! empty( $this->inner_dimensions ) ) {
			$depth = $this->inner_dimensions['depth'];
		} else {
			$depth = $this->get_buffered_inner_dimension( 'depth' );
		}

		return $depth;
	}

	/**
	 * Max weight the packaging can hold in g.
	 *
	 * @note Boxpacker seems to expect the max weight to include the empty weight.
	 */
	public function getMaxWeight(): int {
		return $this->max_weight + $this->getEmptyWeight();
	}

	/**
	 * Quantity of boxes available.
	 */
	public function getQuantityAvailable(): int {
		return $this->get_quantity_available();
	}
}
