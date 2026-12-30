<?php

namespace Vendidero\Shiptastic\ShippingProvider;

use Vendidero\Shiptastic\Extensions;
use Vendidero\Shiptastic\Interfaces\ShippingProvider;
use Vendidero\Shiptastic\Package;
use WC_Data_Store;

defined( 'ABSPATH' ) || exit;

class Helper {

	/**
	 * The single instance of the class
	 *
	 * @var Helper
	 */
	protected static $_instance = null;

	/**
	 * Stores shipping providers loaded.
	 *
	 * @var Simple[]|null
	 */
	public $shipping_providers = null;

	/**
	 * @var null|\Vendidero\Shiptastic\ShippingProvider\Placeholder[]
	 */
	private $integrations = null;

	/**
	 * Stores shipping providers loaded.
	 *
	 * @var Simple[]|null
	 */
	private $available_shipping_providers = null;

	/**
	 * @var null|\Vendidero\Shiptastic\ShippingProvider\Placeholder[]
	 */
	private $known_providers = null;

	/**
	 * Main Helper Instance.
	 *
	 * Ensures only one instance of the Shipping Provider Helper is loaded or can be loaded.
	 *
	 * @return Helper Main instance
	 */
	public static function instance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * Cloning is forbidden.
	 *
	 */
	public function __clone() {
		wc_doing_it_wrong( __FUNCTION__, 'Cloning is forbidden.', '1.0.5' );
	}

	/**
	 * Unserializing instances of this class is forbidden.
	 *
	 */
	public function __wakeup() {
		wc_doing_it_wrong( __FUNCTION__, 'Unserializing instances of this class is forbidden.', '1.0.5' );
	}

	/**
	 * Initialize.
	 */
	public function __construct() {
		/**
		 * This action fires as soon as the shipping provider wrapper instance is loaded.
		 *
		 * @package Vendidero/Shiptastic
		 */
		do_action( 'woocommerce_shiptastic_shipping_providers_init' );

		/**
		 * Upon plugin installation, make sure to force reloading shipping providers as
		 * the activate_plugin hook may be fired lately, e.g. after plugins_loaded hooks.
		 * In this case newly introduced shipping providers might not be available while installing plugins.
		 */
		add_action(
			'activate_plugin',
			function () {
				$this->reset_providers();
			}
		);

		add_action(
			'update_option_woocommerce_shiptastic_shipper_address_country',
			function () {
				$this->reset_providers();
			}
		);

		add_action(
			'update_option_woocommerce_default_country',
			function () {
				$this->reset_providers();
			}
		);
	}

	public function reset_providers() {
		$this->shipping_providers = null;
		if ( $cache = \Vendidero\Shiptastic\Caches\Helper::get_cache_object( 'shipping-providers' ) ) {
			$cache->flush();
		}
	}

	/**
	 * @param $name
	 *
	 * @return false|Placeholder
	 */
	public function get_known_shipping_provider( $name ) {
		$known_providers = $this->get_known_shipping_providers();

		if ( array_key_exists( $name, $known_providers ) ) {
			return $known_providers[ $name ];
		}

		return false;
	}

	/**
	 * @return Placeholder[]
	 */
	public function get_known_shipping_providers() {
		if ( is_null( $this->known_providers ) ) {
			$this->known_providers = $this->get_available_shipping_provider_integrations();
			$woo_known_providers   = array();

			if ( defined( 'WC_ABSPATH' ) && file_exists( WC_ABSPATH . 'src/Internal/Fulfillments/ShippingProviders.php' ) ) {
				$woo_known_providers = include WC_ABSPATH . 'src/Internal/Fulfillments/ShippingProviders.php';
			} elseif ( defined( 'WC_ABSPATH' ) && file_exists( WC_ABSPATH . 'src/Admin/Features/Fulfillments/ShippingProviders.php' ) ) {
				$woo_known_providers = include WC_ABSPATH . 'src/Admin/Features/Fulfillments/ShippingProviders.php';
			}

			if ( ! empty( $woo_known_providers ) ) {
				ksort( $woo_known_providers );

				foreach ( $woo_known_providers as $slug => $provider ) {
					if ( class_exists( $provider ) ) {
						try {
							$woo_provider_instance = wc_get_container()->get( $provider );
						} catch ( \Throwable $e ) {
							$logger = wc_get_logger();
							$logger->error(
								sprintf(
									'Error instantiating shipping provider class %s: %s',
									$provider,
									$e->getMessage()
								),
								array( 'source' => 'woocommerce-fulfillments' )
							);
							continue; // Skip if the provider class cannot be instantiated.
						}

						$provider_title           = $woo_provider_instance->get_name();
						$provider_icon            = $woo_provider_instance->get_icon();
						$tracking_url_placeholder = $woo_provider_instance->get_tracking_url( '1234' );
						$tracking_url_placeholder = str_replace( '1234', '{tracking_id}', $tracking_url_placeholder );

						if ( 'dhl' === $slug && 'DE' === Package::get_base_country() ) {
							$slug           = 'dhl_express';
							$provider_title = _x( 'DHL Express', 'shipments', 'shiptastic-for-woocommerce' );
							$provider_icon  = add_query_arg( array( 'ver' => Package::get_version() ), Package::get_url( 'assets/icons/dhl.svg' ) );
						}

						/**
						 * In case the provider exists as an integration, register a fallback icon but skip override.
						 */
						if ( array_key_exists( $slug, $this->known_providers ) ) {
							$this->known_providers[ $slug ]->set_placeholder_args( array( 'icon' => $woo_provider_instance->get_icon() ) );
							continue;
						}

						$provider_instance = new Placeholder(
							0,
							array(
								'title'                    => $provider_title,
								'tracking_url_placeholder' => $tracking_url_placeholder,
								'icon'                     => $provider_icon,
								'countries_supported'      => $woo_provider_instance->get_shipping_from_countries(),
							)
						);

						// Tracking-only carriers are not limited to the base country (e.g. dropship warehouses abroad).
						$this->known_providers[ $slug ] = $provider_instance;
					}
				}
			}

			// Carriers missing within WooCommerce's list (e.g. older WooCommerce versions).
			foreach ( self::get_fallback_providers() as $slug => $args ) {
				if ( ! array_key_exists( $slug, $this->known_providers ) ) {
					$this->known_providers[ $slug ] = new Placeholder( 0, $args );
				}
			}
		}

		return (array) $this->known_providers;
	}

	/**
	 * Tracking-only carriers (WooCommerce's slugs) used in case WooCommerce does not provide them.
	 *
	 * @return array[] slug => title, tracking_url_placeholder, countries_supported
	 */
	protected static function get_fallback_providers() {
		$providers = array(
			'usps'             => array( 'USPS', 'https://tools.usps.com/go/TrackConfirmAction?tLabels={tracking_id}', array( 'US', 'PR', 'VI', 'GU', 'AS', 'MP' ) ),
			'fedex'            => array( 'FedEx', 'https://www.fedex.com/fedextrack/?trknbr={tracking_id}', array( 'US', 'CA', 'GB', 'AU' ) ),
			'dhl'              => array( 'DHL Express', 'https://www.dhl.com/global-en/home/tracking/tracking-express.html?submit=1&tracking-id={tracking_id}', array( 'US', 'CA', 'GB', 'AU' ) ),
			'lasership-ontrac' => array( 'OnTrac', 'https://www.ontrac.com/tracking/?number={tracking_id}', array( 'US' ) ),
			'royal-mail'       => array( 'Royal Mail', 'https://www.royalmail.com/track-your-item#/tracking-results/{tracking_id}', array( 'GB' ) ),
			'parcelforce'      => array( 'Parcelforce Worldwide', 'https://www.parcelforce.com/track-trace?trackNumber={tracking_id}', array( 'GB' ) ),
			'evri-hermes'      => array( 'Evri', 'https://www.evri.com/track/parcel/{tracking_id}', array( 'GB' ) ),
			'dpd'              => array( 'DPD', 'https://track.dpd.co.uk/parcels/{tracking_id}', array( 'GB' ) ),
			'yodel'            => array( 'Yodel', 'https://www.yodel.co.uk/track/{tracking_id}', array( 'GB' ) ),
			'canada-post'      => array( 'Canada Post', 'https://www.canadapost-postescanada.ca/track-reperage/en#/search?searchFor={tracking_id}', array( 'CA' ) ),
			'purolator'        => array( 'Purolator', 'https://www.purolator.com/en/shipping/tracker?pin={tracking_id}', array( 'CA' ) ),
			'australia-post'   => array( 'Australia Post', 'https://auspost.com.au/mypost/track/details/{tracking_id}', array( 'AU' ) ),
			'startrack'        => array( 'StarTrack', 'https://startrack.com.au/track/details/{tracking_id}', array( 'AU' ) ),
		);

		$fallbacks = array();

		foreach ( $providers as $slug => $provider ) {
			$fallbacks[ $slug ] = array(
				'title'                    => $provider[0],
				'name'                     => str_replace( '-', '_', $slug ),
				'tracking_url_placeholder' => $provider[1],
				'countries_supported'      => $provider[2],
			);
		}

		/**
		 * Filter the tracking-only carriers used in case WooCommerce does not provide them.
		 *
		 * @param array[] $fallbacks slug => title, name, tracking_url_placeholder, countries_supported
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_fallback_shipping_providers', $fallbacks );
	}

	/**
	 * Popular carriers of a country (WooCommerce's slugs), suggested within the setup wizard. Carriers having an
	 * integration (e.g. UPS, DHL in Germany) are suggested as integrations instead.
	 *
	 * @param string $country
	 *
	 * @return string[]
	 */
	public static function get_popular_provider_slugs( $country ) {
		$popular = array(
			'US' => array( 'usps', 'fedex', 'dhl', 'lasership-ontrac' ),
			'GB' => array( 'royal-mail', 'evri-hermes', 'dpd', 'parcelforce', 'yodel', 'dhl', 'fedex' ),
			'CA' => array( 'canada-post', 'purolator', 'fedex', 'dhl' ),
			'AU' => array( 'australia-post', 'startrack', 'dhl', 'fedex' ),
		);

		/**
		 * Filter the popular carriers of a country suggested within the setup wizard.
		 *
		 * @param string[] $slugs
		 * @param string $country
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (array) apply_filters( 'woocommerce_shiptastic_popular_shipping_providers', isset( $popular[ $country ] ) ? $popular[ $country ] : array(), $country );
	}

	/**
	 * Popular carriers of the base country which do not exist yet (tracking-only), see get_popular_provider_slugs().
	 *
	 * @return Placeholder[] slug => carrier
	 */
	public function get_suggested_shipping_providers() {
		$known       = $this->get_known_shipping_providers();
		$integration = $this->get_available_shipping_provider_integrations();
		$existing    = array();
		$suggested   = array();

		foreach ( $this->get_shipping_providers() as $provider ) {
			$existing[] = $provider->get_name();
			$existing[] = (string) $provider->get_original_name();
		}

		foreach ( self::get_popular_provider_slugs( Package::get_base_country() ) as $slug ) {
			if ( ! isset( $known[ $slug ] ) || isset( $integration[ $slug ] ) || ! $known[ $slug ]->is_base_country_supported() ) {
				continue;
			}

			$name = str_replace( '-', '_', $slug );

			if ( in_array( $slug, $existing, true ) || in_array( $name, $existing, true ) || in_array( $known[ $slug ]->get_original_name(), $existing, true ) ) {
				continue;
			}

			$suggested[ $slug ] = $known[ $slug ];
		}

		return $suggested;
	}

	/**
	 * @param $name
	 *
	 * @return Placeholder|false
	 */
	public function get_shipping_provider_integration( $name ) {
		$available = $this->get_available_shipping_provider_integrations();

		return array_key_exists( $name, $available ) ? $available[ $name ] : false;
	}

	public function get_features() {
		$features = array(
			'tracking'              => _x( 'Tracking', 'shipments-provider-feature', 'shiptastic-for-woocommerce' ),
			'remote_status_updates' => _x( 'Remote status updates', 'shipments-provider-feature', 'shiptastic-for-woocommerce' ),
			'pickup_locations'      => _x( 'Pickup locations', 'shipments-provider-feature', 'shiptastic-for-woocommerce' ),
		);

		foreach ( wc_stc_get_shipment_label_types() as $type ) {
			$features[ "labels_{$type}" ] = wc_stc_get_shipment_label_title( $type, true );
		}

		return $features;
	}

	/**
	 * @return Placeholder[]
	 */
	public function get_available_shipping_provider_integrations( $inactive_only = false ) {
		if ( is_null( $this->integrations ) ) {
			$this->integrations = array();
			$available          = apply_filters(
				'woocommerce_shiptastic_available_shipping_provider_integrations',
				array(
					'ups'           => array(
						'title'                     => _x( 'UPS', 'shipments', 'shiptastic-for-woocommerce' ),
						'is_builtin'                => false,
						'is_pro'                    => false,
						'tracking_url_placeholder'  => 'https://wwwapps.ups.com/tracking/tracking.cgi?tracknum={tracking_id}',
						'extension_name'            => 'shiptastic-integration-for-ups',
						'label_types_supported'     => array( 'simple', 'return' ),
						'remote_shipment_status_types_supported' => array( 'pull' ),
						'supports_pickup_locations' => true,
					),
					'dhl'           => array(
						'title'                     => _x( 'DHL', 'shipments', 'shiptastic-for-woocommerce' ),
						'countries_supported'       => array( 'DE' ),
						'is_builtin'                => false,
						'is_pro'                    => false,
						'tracking_url_placeholder'  => 'https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html?lang=de&idc={tracking_id}&rfn=&extendedSearch=true',
						'extension_name'            => 'shiptastic-integration-for-dhl',
						'label_types_supported'     => array( 'simple', 'return' ),
						'remote_shipment_status_types_supported' => array( 'pull' ),
						'supports_pickup_locations' => true,
					),
					'deutsche_post' => array(
						'title'                     => _x( 'Deutsche Post', 'shipments', 'shiptastic-for-woocommerce' ),
						'countries_supported'       => array( 'DE' ),
						'is_builtin'                => false,
						'is_pro'                    => false,
						'tracking_url_placeholder'  => 'https://deutschepost.de/de/s/sendungsverfolgung.html?piececode={tracking_id}',
						'extension_name'            => 'shiptastic-integration-for-dhl',
						'label_types_supported'     => array( 'simple', 'return' ),
						'supports_pickup_locations' => true,
					),
				)
			);

			foreach ( $available as $key => $placeholder_args ) {
				$this->integrations[ $key ] = new Placeholder( 0, $placeholder_args );
			}
		}

		$filtered_integrations = array();

		foreach ( $this->integrations as $key => $integration ) {
			if ( ! $integration->is_base_country_supported() ) {
				continue;
			} elseif ( $inactive_only && ! empty( $integration->get_extension_name() ) && Extensions::is_provider_integration_active( $integration->get_original_name(), $integration->get_extension_name() ) ) {
				continue;
			}

			$filtered_integrations[ $key ] = $integration;
		}

		return $filtered_integrations;
	}

	/**
	 * Register a shipping provider.
	 *
	 * @param ShippingProvider|string $provider Either the name of the provider's class, or an instance of the provider's class.
	 * @param string $name The provider name the class has been registered with, passed to the constructor (e.g. classes
	 *                     registered for multiple providers, see MultiCarrier).
	 *
	 * @return bool|void
	 */
	public function register_shipping_provider( $provider, $name = '' ) {
		$classes = $this->get_shipping_provider_class_names();

		if ( ! is_object( $provider ) ) {
			if ( ! class_exists( $provider ) ) {
				return false;
			}

			$provider = new $provider( 0, $name );
		} else {
			$classname = '\Vendidero\Shiptastic\ShippingProvider\Simple';

			if ( array_key_exists( $provider->shipping_provider_name, $classes ) ) {
				$classname = $classes[ $provider->shipping_provider_name ];
			}

			$classname = apply_filters( 'woocommerce_shiptastic_shipping_provider_class_name', $classname, $provider->shipping_provider_name, $provider );

			if ( ! class_exists( $classname ) ) {
				$classname = '\Vendidero\Shiptastic\ShippingProvider\Simple';
			}

			$provider = new $classname( $provider );
		}

		if ( ! $provider || ! is_a( $provider, '\Vendidero\Shiptastic\Interfaces\ShippingProvider' ) ) {
			return false;
		}

		if ( is_null( $this->shipping_providers ) ) {
			$this->shipping_providers = array();
		}

		$this->shipping_providers[ $provider->get_name() ] = $provider;

		if ( $cache = \Vendidero\Shiptastic\Caches\Helper::get_cache_object( 'shipping-providers' ) ) {
			$cache->set( $provider, $provider->get_name() );
		}
	}

	/**
	 * Shipping providers register themselves by returning their main class name through the woocommerce_stc_shipping_provider_integrations filter.
	 *
	 * @return array
	 */
	public function get_shipping_provider_class_names() {
		$class_names = array();

		/**
		 * This filter may be used to register additional shipping providers
		 * by adding a unique name as key and the classname to be loaded as value of the array.
		 *
		 * @param array $shipping_providers The shipping provider array
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipping_provider_class_names', $class_names );
	}

	public function is_shipping_provider_activated( $name ) {
		/**
		 * Make sure that the plugin has initialised, e.g. during installs of shipping provider
		 */
		if ( ! did_action( 'woocommerce_shiptastic_init' ) ) {
			Package::init();
		}

		return WC_Data_Store::load( 'shipping-provider' )->is_activated( $name );
	}

	/**
	 * Loads all shipping providers which are hooked in.
	 *
	 * @return ShippingProvider[]
	 */
	public function load_shipping_providers() {
		if ( ! did_action( 'plugins_loaded' ) || doing_action( 'plugins_loaded' ) ) {
			wc_doing_it_wrong( __FUNCTION__, _x( 'Loading shipping service providers should only be triggered after the plugins_loaded action has fully been executed', 'shipments', 'shiptastic-for-woocommerce' ), '2.2.3' );
			return array();
		}

		$this->shipping_providers           = array();
		$this->available_shipping_providers = null;
		$shipping_providers                 = WC_Data_Store::load( 'shipping-provider' )->get_shipping_providers();
		$registered_providers               = $this->get_shipping_provider_class_names();

		foreach ( $registered_providers as $k => $provider ) {
			if ( ! array_key_exists( $k, $shipping_providers ) ) {
				$shipping_providers[ $k ] = $provider;
			}
		}

		/**
		 * Prime provider rows and meta data for all providers stored in DB at once.
		 */
		$provider_rows = array();
		$cache         = \Vendidero\Shiptastic\Caches\Helper::get_cache_object( 'shipping-providers' );

		foreach ( $shipping_providers as $provider_name => $provider_data ) {
			if ( is_object( $provider_data ) && isset( $provider_data->shipping_provider_id ) ) {
				if ( $cache && is_a( $cache->get( $provider_name ), '\Vendidero\Shiptastic\Interfaces\ShippingProvider' ) ) {
					continue;
				}

				$provider_rows[ absint( $provider_data->shipping_provider_id ) ] = $provider_data;
			}
		}

		if ( ! empty( $provider_rows ) ) {
			$data_store = WC_Data_Store::load( 'shipping-provider' );
			$data_store->prime_rows( $provider_rows, 'shipping_provider_id' );
			$data_store->prime_meta_cache( array_keys( $provider_rows ) );
		}

		// For the settings in the backend, and for non-shipping zone methods, we still need to load any registered classes here.
		foreach ( $shipping_providers as $provider_name => $provider_class ) {
			if ( $cache = \Vendidero\Shiptastic\Caches\Helper::get_cache_object( 'shipping-providers' ) ) {
				if ( $provider = $cache->get( $provider_name ) ) {
					if ( is_a( $provider, '\Vendidero\Shiptastic\Interfaces\ShippingProvider' ) ) {
						$this->shipping_providers[ $provider_name ] = $provider;

						continue;
					}
				}
			}

			$this->register_shipping_provider( $provider_class, is_string( $provider_class ) ? $provider_name : '' );
		}

		/**
		 * This hook fires as soon as shipping providers are loaded.
		 * Additional shipping provider may be registered manually afterwards.
		 *
		 * @param Helper $providers The shipping providers instance
		 *
		 * @package Vendidero/Shiptastic
		 */
		do_action( 'woocommerce_shiptastic_load_shipping_providers', $this );

		// Return loaded methods.
		return $this->get_shipping_providers();
	}

	/**
	 * Returns all registered shipping providers for usage.
	 *
	 * @return Simple|Auto|ShippingProvider[]
	 */
	public function get_shipping_providers() {
		if ( is_null( $this->shipping_providers ) ) {
			$this->load_shipping_providers();
		}

		if ( is_null( $this->shipping_providers ) ) {
			return array();
		}

		return $this->shipping_providers;
	}

	/**
	 * Returns all available shipping providers for usage.
	 *
	 * @return Simple|Auto|ShippingProvider[]
	 */
	public function get_available_shipping_providers() {
		if ( is_null( $this->available_shipping_providers ) || is_null( $this->shipping_providers ) ) {
			/**
			 * Load the providers first: (re-)loading providers resets the available providers.
			 */
			$shipping_providers = $this->get_shipping_providers();
			$available          = array();

			foreach ( $shipping_providers as $name => $shipping_provider ) {
				if ( $shipping_provider->is_activated() ) {
					$available[ $name ] = $shipping_provider;
				}
			}

			$this->available_shipping_providers = $available;
		}

		return (array) $this->available_shipping_providers;
	}

	/**
	 * Available shipping providers which may be chosen for shipments and shipping methods - e.g. multi-carrier shipping
	 * platforms offer their carriers as providers of their own and serve as connection (settings) only.
	 *
	 * @return Simple|Auto|ShippingProvider[]
	 */
	public function get_selectable_shipping_providers() {
		return array_filter(
			$this->get_available_shipping_providers(),
			function ( $provider ) {
				return ! is_callable( array( $provider, 'is_selectable' ) ) || $provider->is_selectable();
			}
		);
	}

	/**
	 * @param string|ShippingProvider $title
	 *
	 * @return false|Simple|Auto|ShippingProvider
	 */
	public function get_shipping_provider_by_title( $title ) {
		if ( is_a( $title, 'Vendidero\Shiptastic\Interfaces\ShippingProvider' ) ) {
			$title = $title->get_title();
		}

		$title           = sanitize_title( $title );
		$providers       = $this->get_shipping_providers();
		$the_provider    = false;
		$alternate_match = false;

		foreach ( $providers as $provider ) {
			$provider_title = sanitize_title( $provider->get_title() );

			if ( $provider_title === $title ) {
				$the_provider = $provider;
				break;
			} elseif ( strstr( $provider_title, $title ) || strstr( $title, $provider_title ) ) {
				$alternate_match = $provider;
			}
		}

		if ( ! $the_provider && $alternate_match ) {
			$the_provider = $alternate_match;
		}

		return $the_provider;
	}

	/**
	 * @param string|ShippingProvider $name
	 *
	 * @return false|Simple|Auto|ShippingProvider
	 */
	public function get_shipping_provider( $name ) {
		if ( is_a( $name, 'Vendidero\Shiptastic\Interfaces\ShippingProvider' ) ) {
			$name = $name->get_name();
		}

		$providers = $this->get_shipping_providers();

		return ( array_key_exists( $name, $providers ) ? $providers[ $name ] : false );
	}
}
