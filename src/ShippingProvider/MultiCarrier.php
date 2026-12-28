<?php
/**
 * Base class for multi-carrier shipping platforms (e.g. Sendcloud, ShipStation, EasyPost, Shippo) offering labels of
 * multiple carriers via a single API account.
 *
 * The carriers and services (products) available to the account are retrieved from the API (see
 * MultiCarrier::fetch_remote_products()) and cached. Each product carries the carrier transporting the parcel. Labels
 * are created and cancelled via MultiCarrier::fetch_label() and MultiCarrier::cancel_label() and store the carrier, the
 * tracking number and the tracking URL returned by the platform.
 *
 * @package Vendidero/Shiptastic
 */
namespace Vendidero\Shiptastic\ShippingProvider;

use Vendidero\Shiptastic\Labels\Label;
use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\ShipmentError;

defined( 'ABSPATH' ) || exit;

abstract class MultiCarrier extends Auto {

	/**
	 * @var null|array
	 */
	protected $remote_products = null;

	/**
	 * Retrieves the products (carrier services) available to the account from the API.
	 *
	 * Each product is an array of product args (see Product::__construct()) and requires an id (unique and stable, e.g.
	 * the service code of the platform), a label and the carrier (code). Optionally a carrier_title, zones,
	 * countries, shipment_types, weight, length, width, height and meta.
	 *
	 * @return array[]|\WP_Error
	 */
	abstract protected function fetch_remote_products();

	/**
	 * Creates the label via the API: set the number (tracking number), the tracking URL and upload or download the
	 * label file(s).
	 *
	 * @param Label $label
	 *
	 * @return true|\WP_Error|ShipmentError
	 */
	abstract public function fetch_label( $label );

	/**
	 * Cancels the label via the API.
	 *
	 * @param Label $label
	 *
	 * @return true|\WP_Error|ShipmentError
	 */
	abstract public function cancel_label( $label );

	/**
	 * @return bool Whether API credentials have been provided.
	 */
	abstract public function has_api_credentials();

	public function is_multi_carrier() {
		return true;
	}

	public function get_label_classname( $type ) {
		if ( 'return' === $type ) {
			return '\Vendidero\Shiptastic\Labels\MultiCarrier\ReturnLabel';
		}

		return '\Vendidero\Shiptastic\Labels\MultiCarrier\Simple';
	}

	/**
	 * Tracking URLs are returned by the platform per label (carrier).
	 *
	 * @return string
	 */
	public function get_default_tracking_url_placeholder() {
		return '';
	}

	/**
	 * @return int Number of seconds products retrieved from the API are cached.
	 */
	protected function get_remote_products_cache_ttl() {
		return (int) apply_filters( "{$this->get_general_hook_prefix()}remote_products_cache_ttl", DAY_IN_SECONDS, $this );
	}

	protected function get_remote_products_option_name() {
		return "woocommerce_shiptastic_{$this->get_name()}_remote_products";
	}

	/**
	 * @return array Cached products, incl. the time of the last (successful) update.
	 */
	protected function get_remote_products_cache() {
		$cache = get_option( $this->get_remote_products_option_name(), array() );

		return wp_parse_args(
			is_array( $cache ) ? $cache : array(),
			array(
				'updated'  => 0,
				'products' => array(),
			)
		);
	}

	/**
	 * Products available to the account. Retrieved from the API in case the cache expired - a failed update keeps the
	 * cached products and is retried an hour later at the earliest.
	 *
	 * @param bool $force_refresh
	 *
	 * @return array[]
	 */
	public function get_remote_products( $force_refresh = false ) {
		if ( ! is_null( $this->remote_products ) && ! $force_refresh ) {
			return $this->remote_products;
		}

		$cache = $this->get_remote_products_cache();

		if ( $this->has_api_credentials() && ( $force_refresh || ( absint( $cache['updated'] ) + $this->get_remote_products_cache_ttl() ) < time() ) ) {
			$lock = "{$this->get_general_hook_prefix()}remote_products_lock";

			if ( $force_refresh || false === get_transient( $lock ) ) {
				set_transient( $lock, 'yes', HOUR_IN_SECONDS );

				$result = $this->refresh_remote_products();

				if ( ! is_wp_error( $result ) ) {
					$cache = $this->get_remote_products_cache();
					delete_transient( $lock );
				}
			}
		}

		$this->remote_products = (array) $cache['products'];

		return $this->remote_products;
	}

	/**
	 * Retrieves the products from the API and updates the cache.
	 *
	 * @return true|\WP_Error
	 */
	public function refresh_remote_products() {
		$products = $this->fetch_remote_products();

		if ( is_wp_error( $products ) ) {
			return $products;
		}

		$clean = array();

		foreach ( (array) $products as $product ) {
			if ( ! is_array( $product ) || empty( $product['id'] ) ) {
				continue;
			}

			$clean[ (string) $product['id'] ] = $product;
		}

		/**
		 * Filter the products (carrier services) retrieved from a multi-carrier shipping platform before caching.
		 *
		 * @param array[]      $products Product args by id.
		 * @param MultiCarrier $provider The shipping provider.
		 *
		 * @package Vendidero/Shiptastic
		 */
		$clean = (array) apply_filters( 'woocommerce_shiptastic_multi_carrier_remote_products', $clean, $this );

		update_option(
			$this->get_remote_products_option_name(),
			array(
				'updated'  => time(),
				'products' => $clean,
			),
			false
		);

		$this->remote_products = $clean;
		$this->products        = null;

		return true;
	}

	public function clear_remote_products() {
		delete_option( $this->get_remote_products_option_name() );
		delete_transient( "{$this->get_general_hook_prefix()}remote_products_lock" );

		$this->remote_products = null;
		$this->products        = null;
	}

	protected function register_products() {
		foreach ( $this->get_remote_products() as $id => $args ) {
			$args = wp_parse_args(
				$args,
				array(
					'id'            => $id,
					'label'         => $id,
					'carrier'       => '',
					'carrier_title' => '',
				)
			);

			$this->register_product( $args['id'], $args );
		}
	}

	/**
	 * @return string[] Carrier titles by carrier code of the products available.
	 */
	public function get_carriers() {
		$carriers = array();

		foreach ( $this->get_products() as $product ) {
			if ( '' !== $product->get_carrier() ) {
				$carriers[ $product->get_carrier() ] = $product->get_carrier_title();
			}
		}

		return $carriers;
	}

	/**
	 * Shipments (with labels) of a handover grouped by the carrier transporting them, e.g. to book a pickup per carrier.
	 *
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 *
	 * @return Shipment[][] Carrier => shipments.
	 */
	public function get_handover_shipments_by_carrier( $handover ) {
		$carriers = array();

		foreach ( $handover->get_shipments() as $shipment ) {
			$label = $shipment->get_label();

			if ( ! $label || ! is_callable( array( $label, 'get_carrier' ) ) || '' === $label->get_carrier() ) {
				continue;
			}

			$carriers[ $label->get_carrier() ][] = $shipment;
		}

		return $carriers;
	}

	/**
	 * The carrier transporting the shipment (of the current label), shown to customers instead of the platform.
	 *
	 * @param Shipment $shipment
	 *
	 * @return string
	 */
	public function get_title_by_shipment( $shipment ) {
		$title = '';

		if ( ( $label = $shipment->get_label() ) && is_callable( array( $label, 'get_carrier_title' ) ) ) {
			$title = $label->get_carrier_title();
		}

		if ( '' === $title ) {
			$title = $this->get_title();
		}

		return $title;
	}

	public function test_connection() {
		if ( ! $this->has_api_credentials() ) {
			return false;
		}

		$result = $this->refresh_remote_products();

		return ! is_wp_error( $result );
	}

	/**
	 * Updates the products right after saving the (general) settings, e.g. after the credentials changed.
	 */
	public function update_settings( $section = '', $data = null, $save = true ) {
		parent::update_settings( $section, $data, $save );

		if ( '' === $section || 'general' === $section ) {
			$this->clear_remote_products();

			if ( $this->has_api_credentials() ) {
				$result = $this->refresh_remote_products();

				if ( is_wp_error( $result ) && class_exists( '\WC_Admin_Settings' ) ) {
					foreach ( $result->get_error_messages() as $message ) {
						/* translators: 1: shipping provider title, 2: error message */
						\WC_Admin_Settings::add_error( sprintf( _x( 'The services of %1$s could not be retrieved: %2$s', 'shipments', 'shiptastic-for-woocommerce' ), $this->get_title(), $message ) );
					}
				}
			}
		}
	}

	protected function get_general_settings( $for_shipping_method = false ) {
		$settings = parent::get_general_settings();

		if ( $for_shipping_method || ! $this->has_api_credentials() ) {
			return $settings;
		}

		$carriers = $this->get_carriers();
		$count    = $this->get_products()->count();

		$info = array(
			array(
				'title' => _x( 'Carriers', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'multi_carrier_options',
				'desc'  => empty( $carriers ) ? _x( 'No services are available yet - please check your credentials and the carriers activated within your account.', 'shipments', 'shiptastic-for-woocommerce' ) : sprintf(
					/* translators: 1: number of services, 2: carriers */
					_nx( '%1$d service of the following carriers is available: %2$s. Services are updated daily and while saving the settings.', '%1$d services of the following carriers are available: %2$s. Services are updated daily and while saving the settings.', $count, 'shipments', 'shiptastic-for-woocommerce' ),
					$count,
					implode( ', ', array_map( 'esc_html', $carriers ) )
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'multi_carrier_options',
			),
		);

		return array_merge( $settings, $info );
	}
}
