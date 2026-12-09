<?php

namespace Vendidero\Shiptastic;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Product
 *
 * @class       Product
 * @version     1.0.0
 * @author      Vendidero
 */
class Product {

	/**
	 * The actual product object
	 *
	 * @var WC_Product
	 */
	protected $product;

	/**
	 * @param WC_Product $product
	 *
	 * @throws \Exception
	 */
	public function __construct( $product ) {
		if ( is_numeric( $product ) ) {
			$product = wc_get_product( $product );
		}

		if ( ! is_a( $product, 'WC_Product' ) ) {
			throw new \Exception( esc_html_x( 'Invalid product.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$this->product = $product;
	}

	/**
	 * Returns the Woo WC_Product original object
	 *
	 * @return object|WC_Product
	 */
	public function get_product() {
		return $this->product;
	}

	public function is_variation() {
		return $this->get_product()->is_type( 'variation' );
	}

	/**
	 * Returns the variation's parent product, if available, else the current product instance.
	 *
	 * @return WC_Product
	 */
	protected function get_parent_product_if_available() {
		if ( $parent = $this->get_parent_product() ) {
			return $parent;
		}

		return $this->product;
	}

	/**
	 * Returns the parent product, if available.
	 *
	 * @return false|WC_Product
	 */
	protected function get_parent_product() {
		$parent = false;

		if ( $this->is_variation() ) {
			if ( $parent = wc_get_product( $this->product->get_parent_id() ) ) {
				return $parent;
			}
		}

		return $parent;
	}

	public function get_ship_separately_via( $context = 'view' ) {
		$data = $this->get_parent_product_if_available()->get_meta( '_ship_separately_via', true, $context );

		return $data;
	}

	public function is_shipped_separately( $context = 'view' ) {
		$separate = $this->get_ship_separately_via( $context );

		return ! empty( $separate );
	}

	public function get_global_unique_id( $context = 'view' ) {
		return is_callable( array( $this->product, 'get_global_unique_id' ) ) ? $this->product->get_global_unique_id( $context ) : '';
	}

	public function get_shipping_weight( $context = 'view' ) {
		$weight = $this->get_product()->get_meta( '_shipping_weight', true, $context );

		if ( 'view' === $context && '' === $weight ) {
			$weight = $this->get_product()->get_weight();

			/**
			 * Check whether the variation does not have a separate weight stored.
			 *
			 * @note For compatibility reason check whether the weight really equals the parents weight before overriding
			 * so that custom filters used to filter the weight won't be overridden by the get_weight( 'edit' ) check.
			 */
			if ( $this->is_variation() && '' === $this->get_product()->get_weight( 'edit' ) ) {
				if ( $parent = $this->get_parent_product() ) {
					if ( '' === $weight || ( $weight === $parent->get_weight() ) ) {
						$weight = wc_shiptastic_get_product( $parent )->get_shipping_weight( $context );
					}
				}
			}
		}

		return $weight;
	}

	public function get_shipping_length( $context = 'view' ) {
		$length = $this->get_product()->get_meta( '_shipping_length', true, $context );

		if ( 'view' === $context && '' === $length ) {
			$length = $this->get_product()->get_length();

			if ( $this->is_variation() && '' === $this->get_product()->get_length( 'edit' ) ) {
				if ( $parent = $this->get_parent_product() ) {
					if ( '' === $length || ( $length === $parent->get_length() ) ) {
						$length = wc_shiptastic_get_product( $parent )->get_shipping_length( $context );
					}
				}
			}
		}

		return $length;
	}

	public function get_shipping_width( $context = 'view' ) {
		$width = $this->get_product()->get_meta( '_shipping_width', true, $context );

		if ( 'view' === $context && '' === $width ) {
			$width = $this->get_product()->get_width();

			if ( $this->is_variation() && '' === $this->get_product()->get_width( 'edit' ) ) {
				if ( $parent = $this->get_parent_product() ) {
					if ( '' === $width || ( $width === $parent->get_width() ) ) {
						$width = wc_shiptastic_get_product( $parent )->get_shipping_width( $context );
					}
				}
			}
		}

		return $width;
	}

	public function get_shipping_height( $context = 'view' ) {
		$height = $this->get_product()->get_meta( '_shipping_height', true, $context );

		if ( 'view' === $context && '' === $height ) {
			$height = $this->get_product()->get_height();

			if ( $this->is_variation() && '' === $this->get_product()->get_height( 'edit' ) ) {
				if ( $parent = $this->get_parent_product() ) {
					if ( '' === $height || ( $height === $parent->get_height() ) ) {
						$height = wc_shiptastic_get_product( $parent )->get_shipping_height( $context );
					}
				}
			}
		}

		return $height;
	}

	public function get_customs_description( $context = 'view' ) {
		return is_callable( array( $this->product, 'get_customs_description' ) ) ? $this->product->get_customs_description( $context ) : $this->get_parent_product_if_available()->get_meta( '_customs_description', true, $context );
	}

	/**
	 * Compatibility: the warehouse the product ships from without a known destination.
	 *
	 * @param string $context
	 *
	 * @return string
	 */
	public function get_warehouse_name( $context = 'view' ) {
		return 'edit' === $context ? '' : \Vendidero\Shiptastic\Warehouse\Helper::get_product_warehouse_name( $this );
	}

	const STOCK_META_PREFIX = '_stc_warehouse_stock_';

	/**
	 * The meta key holding the product's tracked stock within a warehouse (a row of its own per warehouse, updated
	 * atomically like WooCommerce's `_stock`, see Warehouse\Stock::update_stock()).
	 *
	 * @param string $warehouse_name
	 *
	 * @return string
	 */
	public static function get_stock_meta_key( $warehouse_name ) {
		return self::STOCK_META_PREFIX . $warehouse_name;
	}

	/**
	 * The product's warehouse entries: warehouse name => stock (null: not tracked, may be negative in case a warehouse
	 * shipped more than it held), location (storage location code). The warehouses and locations are stored within
	 * `_stc_warehouses`, the stock per warehouse within a meta row of its own (`_stc_warehouse_stock_{name}`). The
	 * default warehouse's entry holds its location only (its stock is derived from the WooCommerce stock, see
	 * Warehouse\Stock).
	 *
	 * Variations (view context): the parent's warehouses, the variation's own entries override stock/location (an empty
	 * location inherits the parent's). Entries for warehouses the parent does not live in are ignored.
	 *
	 * @param string $context
	 *
	 * @return array[] name => array( stock, location )
	 */
	public function get_warehouses( $context = 'view' ) {
		$own = $this->get_own_warehouses( $context );

		if ( 'view' !== $context || ! $this->product->get_parent_id() ) {
			return $own;
		}

		$parent = wc_shiptastic_get_product( $this->get_parent_product_if_available() )->get_own_warehouses( $context );

		foreach ( $parent as $name => $entry ) {
			$own_entry       = isset( $own[ $name ] ) ? $own[ $name ] : array();
			$parent[ $name ] = array(
				'stock'    => isset( $own_entry['stock'] ) ? $own_entry['stock'] : null,
				'location' => ! empty( $own_entry['location'] ) ? $own_entry['location'] : $entry['location'],
			);
		}

		/*
		 * Membership follows the parent: entries of the variation for warehouses the parent does not list count for the
		 * default warehouse only (the parent lists it in case a location is set).
		 */
		$default = \Vendidero\Shiptastic\Warehouse\Helper::get_default_warehouse();

		if ( $default && isset( $own[ $default->get_name() ] ) && ! isset( $parent[ $default->get_name() ] ) && wc_shiptastic_get_product( $this->get_parent_product_if_available() )->is_in_default_warehouse() ) {
			$parent[ $default->get_name() ] = $own[ $default->get_name() ];
		}

		return $parent;
	}

	/**
	 * @param string $context
	 *
	 * @return array[] The product's own entries (no inheritance) incl. the stock rows.
	 */
	protected function get_own_warehouses( $context = 'view' ) {
		$own = array();

		foreach ( self::sanitize_warehouses( $this->product->get_meta( '_stc_warehouses', true, $context ) ) as $name => $entry ) {
			$stock        = $this->product->get_meta( self::get_stock_meta_key( $name ), true, $context );
			$own[ $name ] = array(
				'stock'    => '' === $stock || null === $stock || ! is_numeric( $stock ) ? null : wc_stock_amount( $stock ),
				'location' => $entry['location'],
			);
		}

		return $own;
	}

	/**
	 * Replaces the product's warehouse entries (saved along with the product). Like WooCommerce's stock quantity, a
	 * stock set here overwrites the current value - orders change it atomically (see Warehouse\Stock::update_stock()).
	 *
	 * @param array $warehouses name => array( stock, location )
	 */
	public function set_warehouses( $warehouses ) {
		$warehouses = self::sanitize_warehouses( $warehouses );
		$locations  = array();

		foreach ( $warehouses as $name => $entry ) {
			$locations[ $name ] = array( 'location' => $entry['location'] );

			if ( is_null( $entry['stock'] ) ) {
				$this->product->delete_meta_data( self::get_stock_meta_key( $name ) );
			} else {
				$this->product->update_meta_data( self::get_stock_meta_key( $name ), wc_stock_amount( $entry['stock'] ) );
			}
		}

		// Stock rows of warehouses the product left.
		foreach ( $this->product->get_meta_data() as $meta ) {
			if ( 0 === strpos( $meta->key, self::STOCK_META_PREFIX ) && ! isset( $warehouses[ substr( $meta->key, strlen( self::STOCK_META_PREFIX ) ) ] ) ) {
				$this->product->delete_meta_data( $meta->key );
			}
		}

		if ( empty( $locations ) ) {
			$this->product->delete_meta_data( '_stc_warehouses' );
		} else {
			$this->product->update_meta_data( '_stc_warehouses', $locations );
		}
	}

	/**
	 * @param mixed $warehouses
	 *
	 * @return array[] name => array( stock, location )
	 */
	public static function sanitize_warehouses( $warehouses ) {
		$sanitized = array();

		// Missing meta: an empty string.
		foreach ( is_array( $warehouses ) ? $warehouses : array() as $name => $entry ) {
			$name  = wc_clean( (string) $name );
			$entry = is_array( $entry ) ? $entry : array();

			if ( '' === $name ) {
				continue;
			}

			$stock = isset( $entry['stock'] ) && '' !== $entry['stock'] && null !== $entry['stock'] ? wc_stock_amount( $entry['stock'] ) : null;

			$sanitized[ $name ] = array(
				'stock'    => is_null( $stock ) ? null : max( 0, $stock ),
				'location' => isset( $entry['location'] ) ? \Vendidero\Shiptastic\Warehouse\LocationSchema::normalize_code( wc_clean( (string) $entry['location'] ) ) : '',
			);
		}

		return $sanitized;
	}

	public function is_non_returnable( $context = 'view' ) {
		$is_non_returnable = wc_string_to_bool( $this->get_parent_product_if_available()->get_meta( '_is_non_returnable', true, $context ) );

		return $is_non_returnable;
	}

	/**
	 * Returns whether the customer sends the item in (inbound shipment) before it is (maybe) shipped back:
	 * '' (no inbound shipment), `send_back` (e.g. repairs: sent back afterwards) or `keep` (e.g. buy-back,
	 * trade-in: never shipped to the customer).
	 *
	 * @param string $context
	 *
	 * @return string
	 */
	public function get_inbound_mode( $context = 'view' ) {
		$mode = (string) $this->get_parent_product_if_available()->get_meta( '_inbound_mode', true, $context );

		if ( ! array_key_exists( $mode, wc_stc_get_inbound_modes() ) ) {
			$mode = '';
		}

		if ( 'view' === $context ) {
			/**
			 * Filter to adjust whether the customer sends a product in before it is (maybe) shipped back.
			 *
			 * @param string  $mode The inbound mode: '', `send_back` or `keep`.
			 * @param Product $product The product instance.
			 *
			 * @package Vendidero/Shiptastic
			 */
			$mode = apply_filters( 'woocommerce_shiptastic_product_inbound_mode', $mode, $this );
		}

		return $mode;
	}

	public function needs_inbound() {
		return '' !== $this->get_inbound_mode();
	}

	/**
	 * Returns the HS code.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @param string $country Optional destination country (ISO 3166-1 alpha-2) to retrieve a country-specific code for.
	 *
	 * @return string
	 */
	public function get_hs_code( $context = 'view', $country = '' ) {
		$data = $this->get_parent_product_if_available()->get_meta( '_hs_code', true, $context );

		if ( 'view' === $context ) {
			$legacy_data = $this->get_parent_product_if_available()->get_meta( '_dhl_hs_code', true, $context );
			$woo_core    = is_callable( array( $this->product, 'get_customs_commodity_code' ) ) ? $this->product->get_customs_commodity_code( $context ) : '';

			if ( ! empty( $woo_core ) ) {
				$data = $woo_core;
			} elseif ( '' === $data && ! empty( $legacy_data ) ) {
				$data = $legacy_data;
			}
		}

		if ( 'view' === $context ) {
			/**
			 * Filter the HS code of a product, e.g. to return a country-specific code.
			 *
			 * @param string  $hs_code The (default) HS code.
			 * @param string  $country The destination country, if available.
			 * @param Product $product The Shiptastic product instance.
			 *
			 * @package Vendidero/Shiptastic
			 */
			$data = apply_filters( 'woocommerce_shiptastic_product_hs_code', $data, wc_strtoupper( (string) $country ), $this );
		}

		return $data;
	}

	public function get_mid_code( $context = 'view' ) {
		$data = $this->get_parent_product_if_available()->get_meta( '_mid_code', true, $context );

		if ( '' === $data && ! empty( $legacy_data ) ) {
			$data = $legacy_data;
		}

		return $data;
	}

	public function get_manufacture_country( $context = 'view' ) {
		$data = $this->get_parent_product_if_available()->get_meta( '_manufacture_country', true, $context );

		if ( 'view' === $context ) {
			$woo_core    = is_callable( array( $this->product, 'get_customs_country_of_origin' ) ) ? $this->product->get_customs_country_of_origin( $context ) : '';
			$legacy_data = $this->get_parent_product_if_available()->get_meta( '_dhl_manufacture_country', true, $context );

			if ( ! empty( $woo_core ) ) {
				$data = $woo_core;
			} elseif ( '' === $data && ! empty( $legacy_data ) ) {
				$data = $legacy_data;
			}
		}

		if ( empty( $data ) && 'view' === $context ) {
			$data = Package::get_base_country();
		}

		$data = substr( wc_strtoupper( $data ), 0, 2 );
		$data = strlen( $data ) < 2 ? '' : $data;

		return $data;
	}

	/**
	 * Whether the country of origin is set explicitly (product, WooCommerce customs field or legacy data) - the base
	 * country is used otherwise.
	 *
	 * @return bool
	 */
	public function has_manufacture_country() {
		$product = $this->get_parent_product_if_available();
		$woo     = is_callable( array( $this->product, 'get_customs_country_of_origin' ) ) ? $this->product->get_customs_country_of_origin( 'edit' ) : '';

		return '' !== (string) $product->get_meta( '_manufacture_country', true, 'edit' ) || '' !== (string) $woo || '' !== (string) $product->get_meta( '_dhl_manufacture_country', true, 'edit' );
	}

	public function get_main_category() {
		$ids       = $this->get_parent_product_if_available()->get_category_ids();
		$term_name = '';

		if ( ! empty( $ids ) ) {
			foreach ( $ids as $term_id ) {
				$term = get_term( $term_id, 'product_cat' );

				if ( empty( $term->slug ) ) {
					continue;
				}

				$term_name = $term->name;
				break;
			}
		}

		return $term_name;
	}

	public function set_hs_code( $code ) {
		if ( is_callable( array( $this->product, 'set_customs_commodity_code' ) ) ) {
			$this->product->set_customs_commodity_code( $code );
			$this->product->delete_meta_data( '_hs_code' );
		} else {
			$this->product->update_meta_data( '_hs_code', $code );
		}
	}

	public function set_mid_code( $code ) {
		$this->product->update_meta_data( '_mid_code', $code );
	}

	public function set_manufacture_country( $country ) {
		$country = substr( wc_strtoupper( $country ), 0, 2 );
		$country = strlen( $country ) < 2 ? '' : $country;

		if ( is_callable( array( $this->product, 'set_customs_country_of_origin' ) ) ) {
			$this->product->set_customs_country_of_origin( $country );
			$this->product->delete_meta_data( '_manufacture_country' );
		} else {
			$this->product->update_meta_data( '_manufacture_country', $country );
		}
	}

	public function set_ship_separately_via( $shipping_provider ) {
		$this->product->update_meta_data( '_ship_separately_via', $shipping_provider );
	}

	/**
	 * Whether the product lives in the default warehouse (default: yes). Products stored elsewhere only may leave it,
	 * as long as they live in another warehouse. Variations follow their parent.
	 *
	 * @param string $context
	 *
	 * @return bool
	 */
	public function is_in_default_warehouse( $context = 'view' ) {
		$excluded = wc_string_to_bool( $this->get_parent_product_if_available()->get_meta( '_stc_exclude_default_warehouse', true, $context ) );

		if ( 'view' === $context && $excluded ) {
			$default = \Vendidero\Shiptastic\Warehouse\Helper::get_default_warehouse();
			$others  = array_filter(
				array_keys( wc_shiptastic_get_product( $this->get_parent_product_if_available() )->get_warehouses( 'edit' ) ),
				function ( $name ) use ( $default ) {
					return ( ! $default || $default->get_name() !== $name ) && \Vendidero\Shiptastic\Warehouse\Helper::get_warehouse_by_name( $name );
				}
			);

			// Not in any other warehouse: the default after all.
			$excluded = ! empty( $others );
		}

		return ! $excluded;
	}

	/**
	 * @param bool $in_default
	 */
	public function set_in_default_warehouse( $in_default ) {
		if ( wc_string_to_bool( $in_default ) ) {
			$this->product->delete_meta_data( '_stc_exclude_default_warehouse' );
		} else {
			$this->product->update_meta_data( '_stc_exclude_default_warehouse', 'yes' );
		}
	}

	/**
	 * Adds the product to a warehouse (keeps an existing entry), see set_warehouses().
	 *
	 * @param string $name
	 * @param array $entry stock, location
	 */
	public function add_warehouse( $name, $entry = array() ) {
		$warehouses          = $this->get_warehouses( 'edit' );
		$warehouses[ $name ] = array_merge( isset( $warehouses[ $name ] ) ? $warehouses[ $name ] : array(), $entry );

		$this->set_warehouses( $warehouses );
	}

	/**
	 * The storage location code within a warehouse, e.g. A-03-2-B.
	 *
	 * @param string $context
	 * @param string|null $warehouse_name Null: the default warehouse.
	 *
	 * @return string
	 */
	public function get_warehouse_location( $context = 'view', $warehouse_name = null ) {
		if ( is_null( $warehouse_name ) ) {
			$default        = \Vendidero\Shiptastic\Warehouse\Helper::get_default_warehouse();
			$warehouse_name = $default ? $default->get_name() : '';
		}

		$warehouses = $this->get_warehouses( $context );

		return isset( $warehouses[ $warehouse_name ] ) ? $warehouses[ $warehouse_name ]['location'] : '';
	}

	/**
	 * @param string $location
	 * @param string|null $warehouse_name Null: the default warehouse.
	 */
	public function set_warehouse_location( $location, $warehouse_name = null ) {
		if ( is_null( $warehouse_name ) ) {
			$default        = \Vendidero\Shiptastic\Warehouse\Helper::get_default_warehouse();
			$warehouse_name = $default ? $default->get_name() : '';
		}

		if ( '' !== $warehouse_name ) {
			$this->add_warehouse( $warehouse_name, array( 'location' => $location ) );
		}
	}

	public function set_shipping_weight( $weight ) {
		$this->product->update_meta_data( '_shipping_weight', wc_format_decimal( $weight ) );
	}

	public function set_shipping_length( $length ) {
		$this->product->update_meta_data( '_shipping_length', wc_format_decimal( $length ) );
	}

	public function set_shipping_width( $width ) {
		$this->product->update_meta_data( '_shipping_width', wc_format_decimal( $width ) );
	}

	public function set_shipping_height( $height ) {
		$this->product->update_meta_data( '_shipping_height', wc_format_decimal( $height ) );
	}

	public function set_customs_description( $description ) {
		if ( is_callable( array( $this->product, 'set_customs_description' ) ) ) {
			$this->product->set_customs_description( $description );
		} else {
			$this->product->update_meta_data( '_customs_description', $description );
		}
	}

	public function set_inbound_mode( $mode ) {
		$mode = array_key_exists( (string) $mode, wc_stc_get_inbound_modes() ) ? (string) $mode : '';

		if ( '' === $mode ) {
			$this->product->delete_meta_data( '_inbound_mode' );
		} else {
			$this->product->update_meta_data( '_inbound_mode', $mode );

			Inbound::mark_used();
		}
	}

	public function set_is_non_returnable( $is_non_returnable ) {
		$this->product->update_meta_data( '_is_non_returnable', wc_bool_to_string( $is_non_returnable ) );
	}

	public function get_image_url( $size = 'full' ) {
		$image_id = $this->product->get_image_id() ? $this->product->get_image_id() : 0;

		return $image_id ? wp_get_attachment_image_url( $image_id, $size ) : '';
	}

	/**
	 * Call child methods if the method does not exist.
	 *
	 * @param $method
	 * @param $args
	 *
	 * @return bool|mixed
	 */
	public function __call( $method, $args ) {
		if ( method_exists( $this->product, $method ) ) {
			return call_user_func_array( array( $this->product, $method ), $args );
		}

		return false;
	}
}
