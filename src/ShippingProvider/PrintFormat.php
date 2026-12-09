<?php

namespace Vendidero\Shiptastic\ShippingProvider;

use Vendidero\Shiptastic\Labels\ConfigurationSet;
use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Shipment;

defined( 'ABSPATH' ) || exit;

class PrintFormat {

	protected $id = '';

	protected $label = '';

	protected $description = '';

	protected $shipping_provider = null;

	protected $shipping_provider_name = '';

	protected $products = null;

	protected $shipment_types = array();

	/**
	 * @var string The file format the label is created in with this print format, e.g. pdf or zpl.
	 */
	protected $file_format = 'pdf';

	/**
	 * @var string The (label) media size, e.g. 4x6 or A4. Informational.
	 */
	protected $media = '';

	public function __construct( $shipping_provider, $args = array() ) {
		if ( is_a( $shipping_provider, 'Vendidero\Shiptastic\Interfaces\ShippingProvider' ) ) {
			$this->shipping_provider      = $shipping_provider;
			$this->shipping_provider_name = $shipping_provider->get_name();
		} else {
			$this->shipping_provider_name = $shipping_provider;
		}

		$args = wp_parse_args(
			$args,
			array(
				'id'             => '',
				'name'           => '',
				'label'          => '',
				'description'    => '',
				'products'       => null,
				'shipment_types' => wc_stc_get_shipment_label_types(),
				'file_format'    => 'pdf',
				'media'          => '',
			)
		);

		if ( empty( $args['id'] ) ) {
			$args['id'] = sanitize_key( $args['label'] );
		}

		if ( empty( $args['id'] ) ) {
			throw new \Exception( esc_html_x( 'A print format needs an id.', 'shipments', 'shiptastic-for-woocommerce' ), 500 );
		}

		$this->id             = $args['id'];
		$this->label          = $args['label'];
		$this->description    = $args['description'];
		$this->products       = is_null( $args['products'] ) ? null : array_filter( (array) $args['products'] );
		$this->shipment_types = array_filter( (array) $args['shipment_types'] );
		$this->file_format    = array_key_exists( $args['file_format'], wc_stc_get_label_file_formats() ) ? $args['file_format'] : 'pdf';
		$this->media          = $args['media'];
	}

	public function get_file_format() {
		return $this->file_format;
	}

	/**
	 * @return bool Whether labels are created as raw printer commands (e.g. ZPL) for thermal printers.
	 */
	public function is_raw() {
		return wc_stc_is_raw_label_file_format( $this->get_file_format() );
	}

	public function get_media() {
		return $this->media;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_label() {
		return $this->label;
	}

	public function get_description() {
		return $this->description;
	}

	public function get_products() {
		return is_null( $this->products ) ? array() : $this->products;
	}

	public function get_shipment_types() {
		return $this->shipment_types;
	}

	public function supports_product( $product ) {
		return is_null( $this->products ) ? true : in_array( $product, $this->get_products(), true );
	}

	public function supports_shipment_type( $type ) {
		// Inbound label settings: the products of the provider's inbound label type (e.g. return products).
		if ( 'inbound' === $type ) {
			$provider = $this->get_shipping_provider();
			$type     = $provider && is_callable( array( $provider, 'get_inbound_label_type' ) ) ? $provider->get_inbound_label_type() : 'return';
		}

		return in_array( $type, $this->shipment_types, true );
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return boolean
	 */
	public function supports_shipment( $shipment ) {
		$supports_shipment = true;

		if ( ! $this->supports_shipment_type( wc_stc_get_label_type_by_shipment( $shipment ) ) ) {
			$supports_shipment = false;
		}

		return $supports_shipment;
	}

	public function supports( $filter_args = array() ) {
		$filter_args = wp_parse_args(
			$filter_args,
			array(
				'shipment'      => false,
				'shipment_type' => '',
				'product'       => '',
				'products'      => array(),
				'product_id'    => '',
			)
		);

		if ( ! empty( $filter_args['product_id'] ) ) {
			$filter_args['products'] = array_merge( $filter_args['products'], (array) $filter_args['product_id'] );
		}

		if ( ! empty( $filter_args['product'] ) && is_a( $filter_args['product'], '\Vendidero\Shiptastic\ShippingProvider\Product' ) ) {
			$filter_args['products'] = array_merge( $filter_args['products'], (array) $filter_args['product']->get_id() );
		}

		$include = true;

		if ( $include && ! empty( $filter_args['shipment'] ) && ( $shipment = wc_stc_get_shipment( $filter_args['shipment'] ) ) ) {
			$include = $this->supports_shipment( $shipment );

			$filter_args['shipment_type'] = '';
		}

		if ( $include && ! empty( $filter_args['shipment_type'] ) && ! $this->supports_shipment_type( $filter_args['shipment_type'] ) ) {
			$include = false;
		}

		if ( $include && ! empty( $filter_args['products'] ) ) {
			$supports_product = false;

			foreach ( $filter_args['products'] as $product_id ) {
				if ( $this->supports_product( $product_id ) ) {
					$supports_product = true;
					break;
				}
			}

			if ( ! $supports_product ) {
				$include = false;
			}
		}

		return $include;
	}

	public function get_shipping_provider() {
		if ( is_null( $this->shipping_provider ) ) {
			$this->shipping_provider = wc_stc_get_shipping_provider( $this->shipping_provider_name );
		}

		return $this->shipping_provider;
	}
}
