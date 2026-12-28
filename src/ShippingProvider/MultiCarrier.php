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
	 * The carrier (code) in case this instance is the provider of a single carrier of the platform (carrier provider,
	 * named {platform}_{carrier}, e.g. sendcloud_dhl_de), empty for the platform itself. The platform serves as
	 * connection (API credentials, carrier services) only, its carriers are offered as providers of their own.
	 *
	 * @var string
	 */
	protected $carrier = '';

	/**
	 * @param int|object|ShippingProvider $data
	 * @param string $name The provider name, e.g. sendcloud_dhl_de for carrier providers.
	 */
	public function __construct( $data = 0, $name = '' ) {
		if ( is_a( $data, '\Vendidero\Shiptastic\Interfaces\ShippingProvider' ) ) {
			$name = $data->get_name();
		} elseif ( is_object( $data ) && isset( $data->shipping_provider_name ) ) {
			$name = $data->shipping_provider_name;
		}

		$this->carrier = self::get_carrier_by_provider_name( $this->get_platform_name(), (string) $name );

		parent::__construct( $data );
	}

	/**
	 * @return string The name of the platform, e.g. sendcloud.
	 */
	abstract public function get_platform_name();

	/**
	 * @return string The title of the platform, e.g. Sendcloud.
	 */
	abstract public function get_platform_title();

	/**
	 * Settings (unprefixed keys) of the platform shared by its carrier providers, e.g. the API credentials.
	 *
	 * @return string[]
	 */
	protected function get_platform_setting_keys() {
		return array();
	}

	/**
	 * Settings of the platform connection (e.g. API credentials) shown within the general settings of the platform.
	 *
	 * @return array
	 */
	protected function get_platform_settings() {
		return array();
	}

	protected static function get_carrier_by_provider_name( $platform_name, $provider_name ) {
		$prefix = $platform_name . '_';

		return 0 === strpos( $provider_name, $prefix ) ? substr( $provider_name, strlen( $prefix ) ) : '';
	}

	/**
	 * Provider names of the carriers available to the platform account (cached carrier services), to be registered as
	 * providers via the woocommerce_shiptastic_shipping_provider_class_names filter.
	 *
	 * @param string $platform_name
	 * @param string $classname The class of the platform (used for its carrier providers too).
	 *
	 * @return array Provider name => class name
	 */
	public static function get_carrier_provider_class_names( $platform_name, $classname ) {
		$cache       = get_option( "woocommerce_shiptastic_{$platform_name}_remote_products", array() );
		$class_names = array();

		if ( is_array( $cache ) && ! empty( $cache['products'] ) ) {
			foreach ( (array) $cache['products'] as $product ) {
				if ( ! empty( $product['carrier'] ) ) {
					$class_names[ $platform_name . '_' . sanitize_key( $product['carrier'] ) ] = $classname;
				}
			}
		}

		return $class_names;
	}

	public function get_name( $context = 'view' ) {
		return $this->get_platform_name() . ( '' !== $this->carrier ? '_' . $this->carrier : '' );
	}

	/**
	 * @return string The carrier (code) of a carrier provider, empty for the platform.
	 */
	public function get_carrier() {
		return $this->carrier;
	}

	public function is_carrier_provider() {
		return '' !== $this->carrier;
	}

	/**
	 * The platform serves as connection only: shipments and shipping methods use the carrier providers.
	 *
	 * @return bool
	 */
	public function is_selectable() {
		return $this->is_carrier_provider();
	}

	/**
	 * @param string $provider_name
	 *
	 * @return bool Whether the provider is the platform or one of its carrier providers.
	 */
	public function is_platform_provider_name( $provider_name ) {
		return $provider_name === $this->get_platform_name() || '' !== self::get_carrier_by_provider_name( $this->get_platform_name(), (string) $provider_name );
	}

	/**
	 * @return MultiCarrier|false The platform provider (connection).
	 */
	public function get_platform() {
		if ( ! $this->is_carrier_provider() ) {
			return $this;
		}

		$platform = wc_stc_get_shipping_provider( $this->get_platform_name() );

		return is_a( $platform, __CLASS__ ) ? $platform : false;
	}

	/**
	 * @return string The title of the carrier (carrier providers), e.g. DHL Germany.
	 */
	public function get_carrier_title() {
		if ( ! $this->is_carrier_provider() ) {
			return $this->get_platform_title();
		}

		foreach ( $this->get_remote_products() as $product ) {
			if ( ! empty( $product['carrier_title'] ) ) {
				return $product['carrier_title'];
			}
		}

		return strtoupper( str_replace( '_', ' ', $this->carrier ) );
	}

	public function get_title( $context = 'view' ) {
		if ( $this->is_carrier_provider() ) {
			// The platform's own services, e.g. Sendcloud letters.
			if ( strtolower( $this->get_carrier_title() ) === strtolower( $this->get_platform_title() ) ) {
				/* translators: %s: platform */
				return sprintf( _x( '%s (own services)', 'shipments-multi-carrier', 'shiptastic-for-woocommerce' ), $this->get_platform_title() );
			}

			/* translators: 1: carrier, 2: platform */
			return sprintf( _x( '%1$s (%2$s)', 'shipments-multi-carrier', 'shiptastic-for-woocommerce' ), $this->get_carrier_title(), $this->get_platform_title() );
		}

		return $this->get_platform_title();
	}

	/**
	 * Platform settings (e.g. API credentials) are read from the platform for carrier providers.
	 */
	public function get_setting( $key, $default_value = null, $context = 'view' ) {
		if ( $this->is_carrier_provider() && in_array( $this->unprefix_setting_key( $key ), $this->get_platform_setting_keys(), true ) && ( $platform = $this->get_platform() ) ) {
			return $platform->get_setting( $key, $default_value, $context );
		}

		return parent::get_setting( $key, $default_value, $context );
	}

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
		return "woocommerce_shiptastic_{$this->get_platform_name()}_remote_products";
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

		// Carrier providers: the services of their carrier retrieved by the platform.
		if ( $this->is_carrier_provider() ) {
			$platform = $this->get_platform();
			$products = array();

			if ( $platform ) {
				foreach ( $platform->get_remote_products( $force_refresh ) as $id => $product ) {
					if ( isset( $product['carrier'] ) && sanitize_key( $product['carrier'] ) === $this->carrier ) {
						$products[ $id ] = $product;
					}
				}
			}

			$this->remote_products = $products;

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
		if ( $this->is_carrier_provider() ) {
			$platform = $this->get_platform();
			$result   = $platform ? $platform->refresh_remote_products() : new \WP_Error( 'platform', 'The platform is not available.' );

			$this->remote_products = null;
			$this->products        = null;

			return $result;
		}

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

		$this->activate_carrier_providers();

		return true;
	}

	/**
	 * Activates the carrier providers of carriers available to the account for the first time (carriers deactivated
	 * afterwards stay deactivated).
	 */
	protected function activate_carrier_providers() {
		$option   = "woocommerce_shiptastic_{$this->get_platform_name()}_known_carriers";
		$known    = (array) get_option( $option, array() );
		$carriers = array();

		foreach ( (array) $this->remote_products as $product ) {
			if ( ! empty( $product['carrier'] ) ) {
				$carriers[ sanitize_key( $product['carrier'] ) ] = true;
			}
		}

		$new = array_diff( array_keys( $carriers ), $known );

		if ( empty( $new ) ) {
			return;
		}

		foreach ( $new as $carrier ) {
			$name     = $this->get_platform_name() . '_' . $carrier;
			$provider = wc_stc_get_shipping_provider( $name );

			// Not yet registered within the current request.
			if ( ! $provider || ! is_a( $provider, __CLASS__ ) ) {
				$provider = new static( 0, $name );
			}

			if ( ! $provider->is_activated() ) {
				$provider->activate();
			}
		}

		update_option( $option, array_values( array_unique( array_merge( $known, $new ) ) ), false );

		// Register the new carrier providers.
		Helper::instance()->load_shipping_providers();
	}

	public function clear_remote_products() {
		if ( $this->is_carrier_provider() ) {
			$this->remote_products = null;
			$this->products        = null;

			return;
		}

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
			$title = $this->is_carrier_provider() ? $this->get_carrier_title() : $this->get_title();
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

		if ( ! $this->is_carrier_provider() && ( '' === $section || 'general' === $section ) ) {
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

	/**
	 * The platform offers the connection (general settings) and the shipment status webhooks (tracking) only.
	 *
	 * @return array
	 */
	public function get_setting_sections() {
		$sections = parent::get_setting_sections();

		if ( ! $this->is_carrier_provider() ) {
			$sections = array_intersect_key( $sections, array_flip( $this->supports_remote_shipment_status( 'push' ) ? array( '', 'tracking' ) : array( '' ) ) );
		}

		return $sections;
	}

	protected function get_general_settings( $for_shipping_method = false ) {
		if ( $this->is_carrier_provider() ) {
			$platform = $this->get_platform();

			$connection = array(
				array(
					'title' => '',
					'type'  => 'title',
					'id'    => 'multi_carrier_connection',
					'desc'  => sprintf(
						/* translators: 1: carrier, 2: platform, 3: link start, 4: link end */
						_x( '%1$s labels are created via your %2$s account. %3$sManage the %2$s connection%4$s', 'shipments', 'shiptastic-for-woocommerce' ),
						esc_html( $this->get_carrier_title() ),
						esc_html( $this->get_platform_title() ),
						'<a href="' . esc_url( $platform ? $platform->get_edit_link() : '' ) . '">',
						'</a>'
					),
				),
				array(
					'type' => 'sectionend',
					'id'   => 'multi_carrier_connection',
				),
			);

			return array_merge( $connection, parent::get_general_settings() );
		}

		$settings = $this->get_platform_settings();

		if ( $for_shipping_method || ! $this->has_api_credentials() ) {
			return $settings;
		}

		$carriers = array();

		foreach ( $this->get_carriers() as $carrier => $title ) {
			$provider   = wc_stc_get_shipping_provider( $this->get_platform_name() . '_' . $carrier );
			$carriers[] = $provider ? '<a href="' . esc_url( $provider->get_edit_link() ) . '">' . esc_html( $title ) . '</a>' . ( $provider->is_activated() ? '' : ' (' . esc_html_x( 'deactivated', 'shipments', 'shiptastic-for-woocommerce' ) . ')' ) : esc_html( $title );
		}

		$info = array(
			array(
				'title' => _x( 'Carriers', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'multi_carrier_options',
				'desc'  => empty( $carriers ) ? _x( 'No services are available yet - please check your credentials and the carriers activated within your account.', 'shipments', 'shiptastic-for-woocommerce' ) : sprintf(
					/* translators: 1: carriers, 2: number of services */
					_nx( 'The following carriers are available as shipping service providers of their own: %1$s (%2$d service). Services are updated daily and while saving the settings.', 'The following carriers are available as shipping service providers of their own: %1$s (%2$d services). Services are updated daily and while saving the settings.', $this->get_products()->count(), 'shipments', 'shiptastic-for-woocommerce' ),
					implode( ', ', $carriers ),
					$this->get_products()->count()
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
