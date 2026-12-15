<?php

namespace Vendidero\Shiptastic;

use Automattic\WooCommerce\Utilities\I18nUtil;
use Exception;
use Vendidero\Shiptastic\API\Helper;
use Vendidero\Shiptastic\Registry\Container;
use Vendidero\Shiptastic\ShippingMethod\MethodHelper;

defined( 'ABSPATH' ) || exit;

/**
 * Main package class.
 */
class Package {
	/**
	 * Version.
	 *
	 * @var string
	 */
	const VERSION = '6.0.0';

	public static $upload_dir_suffix = '';

	protected static $iso = null;

	protected static $holidays = null;

	protected static $street_formats = null;

	protected static $locale = array();

	/**
	 * Init the package
	 */
	public static function init() {
		if ( ! self::has_dependencies() ) {
			return;
		}

		self::define_tables();
		self::maybe_set_upload_dir();
		self::init_hooks();
		self::includes();

		/**
		 * Defer loading compatibilities until the plugins_loaded hooks has "fully" traversed.
		 */
		if ( doing_action( 'plugins_loaded' ) ) {
			add_action( 'plugins_loaded', array( __CLASS__, 'load_compatibilities' ), 9999 );
		} else {
			self::load_compatibilities();
		}

		do_action( 'woocommerce_shiptastic_init' );
	}

	protected static function init_hooks() {
		add_filter( 'woocommerce_data_stores', array( __CLASS__, 'register_data_stores' ), 10, 1 );
		add_action( 'after_setup_theme', array( __CLASS__, 'include_template_functions' ), 11 );
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_feature_compatibility' ) );

		add_filter( 'woocommerce_locate_template', array( __CLASS__, 'filter_templates' ), 50, 3 );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'register_endpoints' ), 10, 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_styles' ) );

		if ( ! did_action( 'woocommerce_loaded' ) ) {
			add_action( 'woocommerce_loaded', array( __CLASS__, 'inject_endpoints' ), 10 );
		} else {
			self::inject_endpoints();
		}

		// Guest returns
		add_filter( 'wc_get_template', array( __CLASS__, 'add_return_shipment_guest_endpoints' ), 10, 2 );

		add_action( 'init', array( __CLASS__, 'register_shortcodes' ) );
		add_action( 'init', array( __CLASS__, 'check_version' ), 10 );
		add_action( 'init', array( '\Vendidero\Shiptastic\Warehouse\Migration', 'maybe_migrate' ), 15 );
		add_action( 'init', array( __CLASS__, 'load_plugin_textdomain' ) );
		add_action( 'init', array( __CLASS__, 'load_fallback_compatibility' ) );

		/**
		 * Webhooks
		 */
		add_filter( 'woocommerce_webhook_topic_hooks', array( __CLASS__, 'register_webhooks' ), 10, 2 );
		add_filter( 'woocommerce_webhook_topics', array( __CLASS__, 'register_webhook_topics' ), 10, 2 );

		add_action( 'woocommerce_shiptastic_oauth_refresh_token', array( __CLASS__, 'refresh_oauth_token' ), 10 );

		/**
		 * Fallback product customs data support
		 */
		add_filter( 'woocommerce_product_get_customs_commodity_code', array( __CLASS__, 'add_customs_commodity_code_fallback' ), 10, 2 );
		add_filter( 'woocommerce_product_variation_get_customs_commodity_code', array( __CLASS__, 'add_customs_commodity_code_fallback' ), 10, 2 );

		add_filter( 'woocommerce_product_get_customs_country_of_origin', array( __CLASS__, 'add_customs_country_of_origin_fallback' ), 10, 2 );
		add_filter( 'woocommerce_product_variation_get_customs_country_of_origin', array( __CLASS__, 'add_customs_country_of_origin_fallback' ), 10, 2 );
	}

	/**
	 * Falls back to the Shiptastic HS code (meta) in case the product has no Woo core commodity code.
	 *
	 * @param string|null $commodity_code
	 * @param \WC_Product $product
	 *
	 * @return string|null
	 */
	public static function add_customs_commodity_code_fallback( $commodity_code, $product ) {
		if ( empty( $commodity_code ) && ! self::inherits_customs_prop( $product, 'customs_commodity_code' ) ) {
			$fallback = wc_shiptastic_get_product( $product )->get_hs_code( 'edit' );

			if ( ! empty( $fallback ) ) {
				$commodity_code = $fallback;
			}
		}

		return $commodity_code;
	}

	/**
	 * Falls back to the Shiptastic country of manufacture (meta) in case the product has no Woo core country of origin.
	 *
	 * @param string|null $country
	 * @param \WC_Product $product
	 *
	 * @return string|null
	 */
	public static function add_customs_country_of_origin_fallback( $country, $product ) {
		if ( empty( $country ) && ! self::inherits_customs_prop( $product, 'customs_country_of_origin' ) ) {
			$fallback = wc_shiptastic_get_product( $product )->get_manufacture_country( 'edit' );

			if ( ! empty( $fallback ) ) {
				$country = $fallback;
			}
		}

		return $country;
	}

	/**
	 * Variations without a value of their own inherit the value of their parent within Woo core, but only in case the
	 * value passed through the getter filter stays null: the Shiptastic fallback must neither replace the parent's
	 * value with an outdated (or empty) meta value nor turn null into an empty string.
	 *
	 * @param \WC_Product $product
	 * @param string $prop
	 *
	 * @return bool
	 */
	protected static function inherits_customs_prop( $product, $prop ) {
		if ( ! is_a( $product, 'WC_Product_Variation' ) || ! is_callable( array( $product, 'get_parent_data' ) ) ) {
			return false;
		}

		$parent_data = $product->get_parent_data();

		return ! empty( $parent_data[ $prop ] );
	}

	public static function refresh_oauth_token( $api_name ) {
		if ( $api = Helper::get_api( $api_name ) ) {
			if ( $auth = $api->get_auth_api() ) {
				if ( $auth->is_connected() ) {
					$auth->auth();
				}
			}
		}
	}

	public static function register_webhook_topics( $topics ) {
		foreach ( wc_stc_get_shipment_type_data() as $shipment_type => $shipment_type_data ) {
			$hook_suffix = "{$shipment_type}_";

			if ( 'simple' === $shipment_type ) {
				$hook_suffix = '';
			}

			$labels = $shipment_type_data['labels'];

			$topics[ "{$hook_suffix}shipment.deleted" ] = sprintf( _x( 'Deleted %s', 'shipments-webhook-topic', 'shiptastic-for-woocommerce' ), $labels['singular'] );
			$topics[ "{$hook_suffix}shipment.created" ] = sprintf( _x( 'Created %s', 'shipments-webhook-topic', 'shiptastic-for-woocommerce' ), $labels['singular'] );
			$topics[ "{$hook_suffix}shipment.updated" ] = sprintf( _x( 'Updated %s', 'shipments-webhook-topic', 'shiptastic-for-woocommerce' ), $labels['singular'] );

			$topics[ "{$hook_suffix}shipment_label.created" ] = sprintf( _x( 'Created %s label', 'shipments-webhook-topic', 'shiptastic-for-woocommerce' ), $labels['singular'] );
			$topics[ "{$hook_suffix}shipment_label.deleted" ] = sprintf( _x( 'Deleted %s label', 'shipments-webhook-topic', 'shiptastic-for-woocommerce' ), $labels['singular'] );
		}

		return $topics;
	}

	public static function register_webhooks( $topic_hooks, $webhook_handler ) {
		foreach ( wc_stc_get_shipment_type_data() as $shipment_type => $shipment_type_data ) {
			$hook_suffix = "{$shipment_type}_";

			if ( 'simple' === $shipment_type ) {
				$hook_suffix = '';
			}

			$topic_hooks[ "{$hook_suffix}shipment.deleted" ]       = array(
				"woocommerce_shiptastic_{$hook_suffix}shipment_deleted",
			);
			$topic_hooks[ "{$hook_suffix}shipment.updated" ]       = array(
				"woocommerce_shiptastic_{$hook_suffix}shipment_updated",
			);
			$topic_hooks[ "{$hook_suffix}shipment.created" ]       = array(
				"woocommerce_shiptastic_new_{$hook_suffix}shipment",
			);
			$topic_hooks[ "{$hook_suffix}shipment_label.created" ] = array(
				"woocommerce_shiptastic_{$hook_suffix}shipment_created_label",
			);
			$topic_hooks[ "{$hook_suffix}shipment_label.deleted" ] = array(
				"woocommerce_shiptastic_{$hook_suffix}shipment_deleted_label",
			);
		}

		return $topic_hooks;
	}

	public static function load_plugin_textdomain() {
		if ( ! self::is_standalone() ) {
			return;
		}

		if ( function_exists( 'determine_locale' ) ) {
			$locale = determine_locale();
		} else {
			// @todo Remove when start supporting WP 5.0 or later.
			$locale = is_admin() ? get_user_locale() : get_locale();
		}

		$locale = apply_filters( 'plugin_locale', $locale, 'shiptastic-for-woocommerce' );

		$custom_translation_path = WP_LANG_DIR . '/shiptastic-for-woocommerce/shiptastic-for-woocommerce-' . $locale . '.mo';
		$plugin_translation_path = WP_LANG_DIR . '/plugins/shiptastic-for-woocommerce-' . $locale . '.mo';

		// If a custom translation exists (by default it will not, as it is not a standard WordPress convention)
		// we unload the existing translation, then essentially layer the custom translation on top of the canonical
		// translation. Otherwise, we simply step back and let WP manage things.
		if ( is_readable( $custom_translation_path ) ) {
			unload_textdomain( 'shiptastic-for-woocommerce' );
			load_textdomain( 'shiptastic-for-woocommerce', $custom_translation_path );
			load_textdomain( 'shiptastic-for-woocommerce', $plugin_translation_path );
		}
	}

	public static function get_locale_info( $country = '' ) {
		if ( function_exists( 'WC' ) && empty( self::$locale ) ) {
			self::$locale = include WC()->plugin_path() . '/i18n/locale-info.php';
		}

		if ( empty( $country ) ) {
			if ( function_exists( 'WC' ) && WC()->customer ) {
				$country = WC()->customer->get_shipping_country() ? WC()->customer->get_shipping_country() : WC()->customer->get_billing_country();
			} else {
				$country = self::get_base_country();
			}
		}

		$locale_info = array_key_exists( $country, self::$locale ) ? self::$locale[ $country ] : array();
		$locale_info = wp_parse_args(
			$locale_info,
			array(
				'weight_unit'    => '',
				'dimension_unit' => '',
				'direction'      => '',
				'default_locale' => '',
			)
		);

		return $locale_info;
	}

	/**
	 * Some label-related plugins, e.g. Swiss Post may have a built-in compatibility
	 * for the WooCommerce Shipment Tracking plugin. Let's mimic/add those basic API functions
	 * to make sure tracking-related info gets updates within shipments too.
	 *
	 * @return void
	 */
	public static function load_fallback_compatibility() {
		if ( ! function_exists( 'wc_st_add_tracking_number' ) ) {
			function wc_st_add_tracking_number( $order_id, $tracking_number, $provider, $date_shipped = null, $custom_url = false ) {
				$tracking_item = array(
					'tracking_provider'    => $provider,
					'custom_tracking_link' => $custom_url,
					'tracking_number'      => $tracking_number,
				);

				Compatibility\ShipmentTracking::transfer_tracking_to_shipment( $tracking_item, $order_id );
			}
		}

		if ( ! function_exists( 'wc_st_delete_tracking_number' ) ) {
			function wc_st_delete_tracking_number( $order_id, $tracking_number, $provider = false ) {
				$tracking_item = array(
					'tracking_number' => $tracking_number,
				);

				Compatibility\ShipmentTracking::remove_tracking_from_shipment( $tracking_item, $order_id );
			}
		}
	}

	/**
	 * Loads the dependency injection container for woocommerce blocks.
	 *
	 * @param boolean $reset Used to reset the container to a fresh instance.
	 *                       Note: this means all dependencies will be
	 *                       reconstructed.
	 */
	public static function container( $reset = false ) {
		static $container;
		if (
			! $container instanceof Container
			|| $reset
		) {
			$container = new Container();

			// register Bootstrap.
			$container->register(
				Bootstrap::class,
				function ( $container ) {
					return new Bootstrap(
						$container
					);
				}
			);
		}
		return $container;
	}

	public static function load_compatibilities() {
		$compatibilities = apply_filters(
			'woocommerce_shiptastic_compatibilities',
			array(
				'bundles'                 => '\Vendidero\Shiptastic\Compatibility\Bundles',
				'shipment-tracking'       => '\Vendidero\Shiptastic\Compatibility\ShipmentTracking',
				'tracking-plugins'        => '\Vendidero\Shiptastic\Compatibility\TrackingPlugins',
				'wpml'                    => '\Vendidero\Shiptastic\Compatibility\WPML',
				'translatepress'          => '\Vendidero\Shiptastic\Compatibility\TranslatePress',
				'sendcloud'               => '\Vendidero\Shiptastic\Compatibility\Sendcloud',
				'order-withdrawal-button' => '\Vendidero\Shiptastic\Compatibility\OrderWithdrawalButton',
			)
		);

		foreach ( $compatibilities as $compatibility ) {
			if ( is_a( $compatibility, '\Vendidero\Shiptastic\Interfaces\Compatibility', true ) ) {
				if ( $compatibility::is_active() ) {
					$compatibility::init();
				}
			}
		}
	}

	public static function add_return_shipment_guest_endpoints( $template, $template_name ) {
		global $wp;

		if ( 'myaccount/form-login.php' === $template_name ) {
			try {
				$key      = ( isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$order_id = false;
				$callback = false;

				if ( isset( $wp->query_vars['add-return-shipment'] ) ) {
					$callback = 'woocommerce_shiptastic_template_add_return_shipment';
					$order_id = absint( $wp->query_vars['add-return-shipment'] );
				}

				if ( $callback && $order_id && ( $order_shipment = wc_stc_get_shipment_order( $order_id ) ) && ! empty( $key ) ) {
					// Order return key is invalid.
					if ( ! wc_stc_customer_can_add_return_shipment( $order_id ) ) {
						throw new Exception( esc_html_x( 'Sorry, this order is invalid and cannot be returned.', 'shipments', 'shiptastic-for-woocommerce' ) );
					} else {
						call_user_func_array( $callback, array( 'order_id' => $order_id ) );
						$template = self::get_path() . '/templates/global/empty.php';
					}
				}
			} catch ( Exception $e ) {
				wc_add_notice( $e->getMessage(), 'error' );
			}
		}

		return $template;
	}

	public static function register_shortcodes() {
		add_shortcode( 'shiptastic_return_request_form', array( __CLASS__, 'return_request_form' ) );

		/**
		 * Mark the return page as a Woo page to make sure default form styles work.
		 */
		add_filter(
			'is_woocommerce',
			function ( $is_woocommerce ) {
				if ( wc_post_content_has_shortcode( 'shiptastic_return_request_form' ) ) {
					$is_woocommerce = true;
				}

				return $is_woocommerce;
			}
		);
	}

	public static function return_request_form( $args = array() ) {
		$defaults = array(
			'message' => '',
			'hidden'  => false,
		);

		$args    = wp_parse_args( $args, $defaults );
		$notices = function_exists( 'wc_print_notices' ) ? wc_print_notices( true ) : '';
		$html    = '';

		// Output notices in case notices have not been outputted yet.
		if ( ! empty( $notices ) ) {
			$html .= '<div class="woocommerce">' . $notices . '</div>';
		}

		$html .= wc_get_template_html( 'global/form-return-request.php', $args );

		return $html;
	}

	public static function get_method_settings( $force_load_all = false ) {
		wc_deprecated_function( __FUNCTION__, '3.0.0', 'MethodHelper::get_method_settings()' );

		return MethodHelper::get_method_settings( $force_load_all );
	}

	public static function get_excluded_methods() {
		wc_deprecated_function( __FUNCTION__, '3.0.0', 'MethodHelper::get_excluded_methods()' );

		return array();
	}

	/**
	 * Indicates whether the BoxPack library for improved packing calculation is supported
	 *
	 * @return bool
	 */
	public static function is_packing_supported() {
		return version_compare( phpversion(), '7.4', '>=' ) && apply_filters( 'woocommerce_shiptastic_enable_rucksack_packaging', true );
	}

	public static function is_integration() {
		return apply_filters( 'woocommerce_shiptastic_is_integration', false );
	}

	public static function is_pro() {
		return apply_filters( 'woocommerce_shiptastic_is_pro', false );
	}

	/**
	 * @return int[]
	 */
	public static function get_shipping_classes() {
		$term_args = array(
			'taxonomy'     => 'product_shipping_class',
			'hide_empty'   => 0,
			'orderby'      => 'name',
			'hierarchical' => 0,
			'fields'       => 'id=>name',
		);

		$terms = get_terms( $term_args );

		if ( is_wp_error( $terms ) ) {
			return array();
		} else {
			return $terms;
		}
	}

	public static function is_hpos_enabled() {
		if ( ! is_callable( array( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) ) {
			return false;
		}

		return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	public static function get_current_payment_gateway() {
		$current_gateway = WC()->session ? WC()->session->get( 'chosen_payment_method' ) : '';

		return $current_gateway;
	}

	public static function inject_endpoints() {
		if ( function_exists( 'WC' ) && WC()->query ) {
			foreach ( self::get_endpoints() as $endpoint ) {
				if ( ! array_key_exists( $endpoint, WC()->query->query_vars ) ) {
					$option_name                         = str_replace( '-', '_', $endpoint );
					WC()->query->query_vars[ $endpoint ] = get_option( "woocommerce_shiptastic_{$option_name}_endpoint", $endpoint );
				}
			}
		}
	}

	public static function get_country_iso_alpha3( $country_code ) {
		$country_code = strtoupper( $country_code );
		$iso          = self::get_countries_iso_alpha3();

		if ( isset( $iso[ $country_code ] ) ) {
			return $iso[ $country_code ];
		}

		return $country_code;
	}

	protected static function get_countries_iso_alpha3() {
		if ( is_null( self::$iso ) ) {
			self::$iso = include self::get_path() . '/i18n/iso-3.php';
		}

		return (array) self::$iso;
	}

	protected static function get_countries_street_formats() {
		if ( is_null( self::$street_formats ) ) {
			self::$street_formats = include self::get_path() . '/i18n/street-formats.php';
		}

		return (array) self::$street_formats;
	}

	public static function get_country_iso_alpha2( $country_code ) {
		$country_code = strtoupper( $country_code );
		$iso          = self::get_countries_iso_alpha3();

		if ( in_array( $country_code, $iso, true ) ) {
			return array_search( $country_code, $iso, true );
		}

		return $country_code;
	}

	public static function get_country_street_format( $country_code ) {
		$country_code   = strtoupper( $country_code );
		$street_formats = self::get_countries_street_formats();

		if ( array_key_exists( $country_code, $street_formats ) ) {
			return $street_formats[ $country_code ];
		}

		return null;
	}

	public static function get_base_country() {
		if ( ! function_exists( 'wc_get_base_location' ) ) {
			return '';
		}

		$default_country  = wc_get_base_location()['country'];
		$shipment_country = wc_format_country_state_string( self::get_setting( 'shipper_address_country' ) )['country'];

		if ( empty( $shipment_country ) ) {
			$shipment_country = $default_country;
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_base_country', $shipment_country );
	}

	public static function get_base_postcode() {
		$default_postcode  = WC()->countries->get_base_postcode();
		$shipment_postcode = self::get_setting( 'shipper_address_postcode' );

		if ( empty( $shipment_postcode ) ) {
			$shipment_postcode = $default_postcode;
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_base_postcode', $shipment_postcode );
	}

	/**
	 * Public holidays (Y-m-d): the dated list (i18n/holidays.php) and holidays calculated by rule (US, GB, CA, AU, see
	 * Holidays) for the previous, current and next two years. GB: the region (bank holidays differ) of the base
	 * postcode in case of the base country.
	 *
	 * @param string $country Empty: all countries of the dated list.
	 *
	 * @return array
	 */
	public static function get_holidays( $country ) {
		if ( is_null( self::$holidays ) ) {
			self::$holidays = include self::get_path() . '/i18n/holidays.php';
		}

		$holidays = (array) self::$holidays;

		if ( empty( $country ) ) {
			return $holidays;
		}

		$country  = strtoupper( $country );
		$holidays = array_key_exists( $country, $holidays ) ? (array) $holidays[ $country ] : array();

		if ( in_array( $country, Holidays::get_countries(), true ) ) {
			$region = 'GB' === $country && self::get_base_country() === 'GB' ? Holidays::get_gb_region( self::get_base_postcode() ) : '';
			$year   = (int) gmdate( 'Y' );

			for ( $i = $year - 1; $i <= $year + 2; $i++ ) {
				$holidays = array_merge( $holidays, Holidays::get( $country, $i, $region ) );
			}

			$holidays = array_values( array_unique( $holidays ) );
			sort( $holidays );
		}

		/**
		 * Filter the public holidays (Y-m-d) of a country, e.g. to add regional holidays.
		 *
		 * @param string[] $holidays
		 * @param string $country
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_holidays', $holidays, $country );
	}

	public static function get_current_weight_unit() {
		return get_option( 'woocommerce_weight_unit', 'kg' );
	}

	public static function get_current_dimension_unit() {
		return get_option( 'woocommerce_dimension_unit', 'cm' );
	}

	/**
	 * @param \WC_DateTime $datetime
	 *
	 * @return bool
	 */
	public static function is_holiday( $datetime, $country = '' ) {
		$country = empty( $country ) ? self::get_base_country() : $country;

		return ( in_array( $datetime->date_i18n( 'Y-m-d' ), self::get_holidays( $country ), true ) ) ? true : false;
	}

	/**
	 * @param \WC_DateTime $datetime
	 * @param string $country
	 *
	 * @return bool
	 */
	public static function is_working_day( $datetime, $country = '' ) {
		$country        = empty( $country ) ? self::get_base_country() : $country;
		$is_working_day = ! self::is_holiday( $datetime, $country );

		if ( $is_working_day ) {
			/**
			 * Filter to decide whether Shiptastic should consider saturday as a working day
			 * for preferred day calculation or not.
			 *
			 * @param boolean $is_working_day True if saturday should be considered a working day.
			 *
			 * @since 3.0.0
			 */
			if ( apply_filters( 'woocommerce_shiptastic_consider_saturday_as_working_day', true ) ) {
				$is_working_day = $datetime->date_i18n( 'N' ) > 6 ? false : true;
			} else {
				$is_working_day = $datetime->date_i18n( 'N' ) > 5 ? false : true;
			}
		}

		return $is_working_day;
	}

	public static function base_country_belongs_to_eu_customs_area() {
		return self::country_belongs_to_eu_customs_area( self::get_base_country(), self::get_base_postcode() );
	}

	public static function country_belongs_to_eu_customs_area( $country, $postcode = '' ) {
		// WooCommerce loads its countries on init (e.g. updating providers during an early install).
		$country            = wc_strtoupper( $country );
		$countries          = WC()->countries ? WC()->countries : new \WC_Countries();
		$eu_countries       = $countries->get_european_union_countries();
		$belongs            = false;
		$postcode           = wc_normalize_postcode( $postcode );
		$postcode_wildcards = wc_get_wildcard_postcodes( $postcode, $country );

		if ( in_array( $country, $eu_countries, true ) ) {
			$belongs = true;
		} elseif ( 'MC' === $country ) {
			// Monaco belongs to the EU customs territory (customs union with France).
			$belongs = true;
		} elseif ( 'GB' === $country && in_array( 'BT*', $postcode_wildcards, true ) ) {
			// Northern Ireland (BT postcodes): goods follow the EU customs rules (Windsor Framework).
			$belongs = true;
		}

		if ( $belongs ) {
			$exemptions = array(
				'DE' => array(
					'27498', // Helgoland
					'78266', // Büsingen am Hochrhein
				),
				'ES' => array(
					'35*', // Canary Islands
					'38*', // Canary Islands
					'51*', // Ceuta
					'52*', // Melilla
				),
				'GR' => array(
					'63086', // Mount Athos
					'63087', // Mount Athos
				),
				'IT' => array(
					'22060', // Livigno, Campione d’Italia
					'23030', // Lake Lugano
				),
				'FI' => array(
					'AX*', // Åland Islands
				),
				'CY' => array(
					'9*', // Northern Cyprus
					'5*', // Northern Cyprus
				),
			);

			if ( array_key_exists( $country, $exemptions ) ) {
				foreach ( $exemptions[ $country ] as $exempt_postcode ) {
					if ( in_array( $exempt_postcode, $postcode_wildcards, true ) ) {
						$belongs = false;
						break;
					}
				}
			}
		}

		return apply_filters( 'woocommerce_shiptastic_country_belongs_to_eu_customs_area', $belongs, $country, $postcode );
	}

	public static function base_country_supports_export_reference_number() {
		$base_country = self::get_base_country();

		return apply_filters( 'woocommerce_shiptastic_base_country_supports_export_reference_number', self::country_belongs_to_eu_customs_area( $base_country ) || 'GB' === $base_country );
	}

	public static function base_country_supports_abd_document() {
		return apply_filters( 'woocommerce_shiptastic_base_country_supports_abd_document', self::base_country_supports_export_reference_number() );
	}

	public static function get_available_incoterms() {
		return apply_filters(
			'woocommerce_shiptastic_available_incoterms',
			array(
				'DAP' => _x( 'Delivered at Place (DAP)', 'shipments', 'shiptastic-for-woocommerce' ),
				'DPU' => _x( 'Delivered at Place Unloaded (DPU)', 'shipments', 'shiptastic-for-woocommerce' ),
				'DDP' => _x( 'Delivered Duty Paid (DDP)', 'shipments', 'shiptastic-for-woocommerce' ),
				'DDU' => _x( 'Delivered Duty Unpaid (DDU)', 'shipments', 'shiptastic-for-woocommerce' ),
				'EXW' => _x( 'ExWorks (EXW)', 'shipments', 'shiptastic-for-woocommerce' ),
				'FCA' => _x( 'Free Carrier (FCA)', 'shipments', 'shiptastic-for-woocommerce' ),
				'CPT' => _x( 'Carriage Paid To (CPT)', 'shipments', 'shiptastic-for-woocommerce' ),
				'CIP' => _x( 'Carriage and Insurance Paid To (CIP)', 'shipments', 'shiptastic-for-woocommerce' ),
				'FAS' => _x( 'Free Alongside Ship (FAS)', 'shipments', 'shiptastic-for-woocommerce' ),
				'FOB' => _x( 'Free on Board (FOB)', 'shipments', 'shiptastic-for-woocommerce' ),
				'CFR' => _x( 'Cost and Freight (CFR)', 'shipments', 'shiptastic-for-woocommerce' ),
				'CIF' => _x( 'Cost, Insurance and Freight (CIF)', 'shipments', 'shiptastic-for-woocommerce' ),
				'DAF' => _x( 'Delivered at Frontier (DAF)', 'shipments', 'shiptastic-for-woocommerce' ),
				'DAT' => _x( 'Delivered at Terminal (DAT)', 'shipments', 'shiptastic-for-woocommerce' ),
				'DEQ' => _x( 'Delivery ex Quay (DEQ)', 'shipments', 'shiptastic-for-woocommerce' ),
				'DES' => _x( 'Delivered ex Ship (DES)', 'shipments', 'shiptastic-for-woocommerce' ),
			)
		);
	}

	public static function get_shipping_zone( $country, $args = array() ) {
		$zone = 'int';

		if ( self::is_shipping_domestic( $country, $args ) ) {
			$zone = 'dom';
		} elseif ( self::is_shipping_inner_eu_country( $country, $args ) ) {
			$zone = 'eu';
		}

		return $zone;
	}

	/**
	 * Whether a shipment needs a customs declaration: shipping to a third country (outside the EU customs area for
	 * senders within it) or to domestic territories with customs formalities (see requires_domestic_customs()).
	 *
	 * @param string $country
	 * @param array $args postcode, state, sender_country, sender_postcode, sender_state
	 *
	 * @return bool
	 */
	public static function is_shipping_international( $country, $args = array() ) {
		$args = self::parse_location_data( $args );

		if ( self::is_shipping_domestic( $country, $args ) ) {
			return self::requires_domestic_customs( $country, $args );
		}

		/**
		 * In case the sender country belongs to EU customs area, a third country needs to lie outside of the EU customs area
		 */
		if ( self::country_belongs_to_eu_customs_area( $args['sender_country'], $args['sender_postcode'] ) ) {
			return ! self::country_belongs_to_eu_customs_area( $country, $args['postcode'] );
		}

		return true;
	}

	/**
	 * Territories which count as domestic destinations of a country (separate countries within WooCommerce), e.g.
	 * US territories (domestic mail) or the Isle of Man (UK customs territory).
	 *
	 * @return array country => territories (country codes)
	 */
	public static function get_domestic_territories() {
		return apply_filters(
			'woocommerce_shiptastic_domestic_territories',
			array(
				'US' => array( 'PR', 'VI', 'GU', 'AS', 'MP', 'UM' ),
				'GB' => array( 'IM' ),
				'FR' => array( 'MC' ),
			)
		);
	}

	/**
	 * @param string $country
	 *
	 * @return string The country a territory belongs to (see get_domestic_territories()), the country itself otherwise.
	 */
	public static function get_domestic_country( $country ) {
		$country = wc_strtoupper( (string) $country );

		foreach ( self::get_domestic_territories() as $main_country => $territories ) {
			if ( in_array( $country, (array) $territories, true ) ) {
				return $main_country;
			}
		}

		return $country;
	}

	/**
	 * Domestic shipments which still need a customs declaration, e.g. US territories outside the US customs territory
	 * (Virgin Islands, Guam, American Samoa, Northern Mariana Islands) and military mail (APO/FPO/DPO: states AA, AE,
	 * AP).
	 *
	 * @param string $country
	 * @param array $args
	 *
	 * @return bool
	 */
	public static function requires_domestic_customs( $country, $args = array() ) {
		$args     = self::parse_location_data( $args );
		$country  = wc_strtoupper( (string) $country );
		$sender   = wc_strtoupper( (string) $args['sender_country'] );
		$requires = false;

		if ( 'US' === self::get_domestic_country( $country ) ) {
			$customs_territories = array( 'VI', 'GU', 'AS', 'MP', 'UM' );
			$military_states     = array( 'AA', 'AE', 'AP' );

			if ( $country !== $sender && ( in_array( $country, $customs_territories, true ) || in_array( $sender, $customs_territories, true ) ) ) {
				$requires = true;
			} elseif ( ( 'US' === $country && in_array( wc_strtoupper( (string) $args['state'] ), $military_states, true ) ) || ( 'US' === $sender && in_array( wc_strtoupper( (string) $args['sender_state'] ), $military_states, true ) ) ) {
				$requires = true;
			}
		}

		/**
		 * Filter whether a domestic shipment needs a customs declaration.
		 *
		 * @param bool $requires
		 * @param string $country
		 * @param array $args
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_requires_domestic_customs', $requires, $country, $args );
	}

	public static function is_shipping_domestic( $country, $args = array() ) {
		$args        = self::parse_location_data( $args );
		$is_domestic = self::get_domestic_country( $country ) === self::get_domestic_country( $args['sender_country'] );

		/**
		 * If the sender country belongs to EU customs area but the postcode (e.g. Helgoland in DE) not, do not consider domestic shipping
		 */
		$countries = WC()->countries ? WC()->countries : new \WC_Countries();

		if ( $is_domestic && in_array( wc_strtoupper( (string) $args['sender_country'] ), $countries->get_european_union_countries(), true ) && self::country_belongs_to_eu_customs_area( $args['sender_country'], $args['sender_postcode'] ) ) {
			if ( ! self::country_belongs_to_eu_customs_area( $country, $args['postcode'] ) ) {
				$is_domestic = false;
			}
		}

		return $is_domestic;
	}

	private static function parse_location_data( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'postcode'        => '',
				'state'           => '',
				'sender_country'  => self::get_base_country(),
				'sender_postcode' => self::get_base_postcode(),
				'sender_state'    => '',
			)
		);

		return $args;
	}

	/**
	 * Whether shipping is inner EU (from one EU country to another) shipment or not.
	 *
	 * @param $country
	 * @param array $args
	 *
	 * @return mixed|void
	 */
	public static function is_shipping_inner_eu_country( $country, $args = array() ) {
		$args = self::parse_location_data( $args );

		if ( self::is_shipping_domestic( $country, $args ) || ! self::country_belongs_to_eu_customs_area( $args['sender_country'], $args['sender_postcode'] ) ) {
			return false;
		}

		return self::country_belongs_to_eu_customs_area( $country, $args['postcode'] );
	}

	public static function get_endpoints() {
		return array(
			'view-shipment',
			'add-return-shipment',
			'view-shipments',
		);
	}

	public static function is_customer_return_page() {
		$is_customer_return = function_exists( 'is_wc_endpoint_url' ) ? is_wc_endpoint_url( 'add-return-shipment' ) : false;

		if ( function_exists( 'wc_post_content_has_shortcode' ) && wc_post_content_has_shortcode( 'shiptastic_return_request_form' ) ) {
			$is_customer_return = true;
		}

		return $is_customer_return;
	}

	public static function register_styles() {
		wp_register_style( 'woocommerce_shiptastic_returns', self::get_assets_url( 'static/returns-styles.css' ), array(), self::get_version() );

		if ( self::is_customer_return_page() ) {
			wp_enqueue_style( 'woocommerce_shiptastic_returns' );
		}
	}

	public static function register_endpoints( $query_vars ) {
		foreach ( self::get_endpoints() as $endpoint ) {
			if ( ! array_key_exists( $endpoint, $query_vars ) ) {
				$option_name             = str_replace( '-', '_', $endpoint );
				$query_vars[ $endpoint ] = get_option( "woocommerce_shiptastic_{$option_name}_endpoint", $endpoint );
			}
		}

		return $query_vars;
	}

	public static function deactivate() {
		Install::deactivate();
	}

	public static function install() {
		self::init();

		if ( ! self::has_dependencies() ) {
			return;
		}

		Install::install();
	}

	public static function install_integration() {
		self::install();
	}

	public static function maybe_set_upload_dir() {
		// Create a dir suffix
		if ( ! get_option( 'woocommerce_shiptastic_upload_dir_suffix', false ) ) {
			self::$upload_dir_suffix = substr( self::generate_key(), 0, 10 );
			update_option( 'woocommerce_shiptastic_upload_dir_suffix', self::$upload_dir_suffix );
		} else {
			self::$upload_dir_suffix = get_option( 'woocommerce_shiptastic_upload_dir_suffix' );
		}
	}

	public static function is_standalone() {
		return defined( 'WC_STC_IS_STANDALONE_PLUGIN' ) && WC_STC_IS_STANDALONE_PLUGIN;
	}

	public static function check_version() {
		if ( self::is_standalone() && self::has_dependencies() && ! defined( 'IFRAME_REQUEST' ) && ( get_option( 'woocommerce_shiptastic_version' ) !== self::get_version() ) ) {
			Install::install();

			do_action( 'woocommerce_shiptastic_updated' );
		}
	}

	public static function get_dimensions_unit_label( $unit ) {
		return class_exists( 'Automattic\WooCommerce\Utilities\I18nUtil' ) ? I18nUtil::get_dimensions_unit_label( $unit ) : $unit;
	}

	public static function get_weight_unit_label( $unit ) {
		return class_exists( 'Automattic\WooCommerce\Utilities\I18nUtil' ) ? I18nUtil::get_weight_unit_label( $unit ) : $unit;
	}

	/**
	 * Generate a unique key.
	 *
	 * @return string
	 */
	protected static function generate_key() {
		$key       = array( ABSPATH, time() );
		$constants = array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT', 'SECRET_KEY' );

		foreach ( $constants as $constant ) {
			if ( defined( $constant ) ) {
				$key[] = constant( $constant );
			}
		}

		shuffle( $key );

		return md5( serialize( $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	public static function is_debug_mode() {
		$is_debug_mode = 'yes' === self::get_setting( 'enable_debug_mode', 'no' );

		return apply_filters( 'woocommerce_shiptastic_is_debug_mode', $is_debug_mode );
	}

	public static function is_shipping_debug_mode() {
		return apply_filters( 'woocommerce_shiptastic_is_shipping_debug_mode', 'yes' === get_option( 'woocommerce_shipping_debug_mode', 'no' ) );
	}

	public static function is_constant_defined( $constant ) {
		return class_exists( 'Automattic\Jetpack\Constants' ) ? \Automattic\Jetpack\Constants::is_defined( $constant ) : defined( $constant );
	}

	public static function log( $message, $type = 'info', $source = '' ) {
		/**
		 * Filter that allows adjusting whether to enable or disable
		 * logging for the shipments package
		 *
		 * @param boolean $enable_logging True if logging should be enabled. False otherwise.
		 *
		 * @package Vendidero/Shiptastic
		 */
		if ( ! apply_filters( 'woocommerce_shiptastic_enable_logging', self::is_debug_mode() ) ) {
			return;
		}

		$logger = wc_get_logger();

		if ( ! $logger ) {
			return;
		}

		if ( ! is_callable( array( $logger, $type ) ) ) {
			$type = 'info';
		}

		$logger->{$type}( $message, array( 'source' => 'wc-shiptastic' . ( ! empty( $source ) ? '-' . $source : '' ) ) );
	}

	public static function get_upload_dir_suffix() {
		return self::$upload_dir_suffix;
	}

	public static function get_upload_dir() {
		self::set_upload_dir_filter();
		$upload_dir = wp_upload_dir();
		self::unset_upload_dir_filter();

		/**
		 * Filter to adjust the upload directory used to store shipment related files. By default
		 * files are stored in a custom directory under wp-content/uploads.
		 *
		 * @param array $upload_dir Array containing `wp_upload_dir` data.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_upload_dir', $upload_dir );
	}

	public static function get_relative_upload_dir( $path ) {
		self::set_upload_dir_filter();
		$path = _wp_relative_upload_path( $path );
		self::unset_upload_dir_filter();

		/**
		 * Filter to retrieve the relative upload path used for storing shipment related files.
		 *
		 * @param array $path Relative path.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_relative_upload_dir', $path );
	}

	/**
	 * Check whether an absolute path resolves to a location inside the upload directory.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return bool
	 */
	public static function path_is_inside_upload_dir( $file ) {
		if ( empty( $file ) || ! is_string( $file ) || ! path_is_absolute( $file ) ) {
			return false;
		}

		$file    = realpath( $file );
		$uploads = self::get_upload_dir();

		if ( false !== $uploads['error'] ) {
			return false;
		}

		$basedir = realpath( $uploads['basedir'] );

		if ( false === $basedir ) {
			return false;
		}

		/**
		 * WIN systems have a backslash dir separator. Appending a forward slash via
		 * trailingslashit may cause a different upload base dir, e.g. C:\\public\wp-content\uploads\storeabill-1234/.
		 * Comparing that with the absolute file path which contains a backslash, e.g. C:\\public\wp-content\uploads\storeabill-1234\file.pdf will fail.
		 * Tweak: Convert all backslashes to forward slashes for comparison instead.
		 */
		if ( defined( 'DIRECTORY_SEPARATOR' ) && '\\' === DIRECTORY_SEPARATOR ) {
			$basedir = str_replace( '\\', '/', $basedir );
			$file    = str_replace( '\\', '/', $file );
		}

		return 0 === strpos( trailingslashit( $file ), trailingslashit( $basedir ) );
	}

	public static function set_upload_dir_filter() {
		add_filter( 'upload_dir', array( __CLASS__, 'filter_upload_dir' ), 150, 1 );
	}

	public static function unset_upload_dir_filter() {
		remove_filter( 'upload_dir', array( __CLASS__, 'filter_upload_dir' ), 150 );
	}

	public static function get_file_by_path( $file ) {
		// If the file is relative, prepend upload dir.
		if ( $file && 0 !== strpos( $file, '/' ) && ( ( $uploads = self::get_upload_dir() ) && false === $uploads['error'] ) ) {
			$file = $uploads['basedir'] . "/$file";
		}

		if ( ! self::path_is_inside_upload_dir( $file ) ) {
			return false;
		}

		return $file;
	}

	public static function get_upload_dir_name() {
		return apply_filters( 'woocommerce_shiptastic_upload_dir_name', 'wc-shiptastic-' . self::get_upload_dir_suffix() );
	}

	public static function filter_upload_dir( $args ) {
		$upload_base = trailingslashit( $args['basedir'] );
		$upload_url  = trailingslashit( $args['baseurl'] );

		/**
		 * Filter to adjust the upload path used to store shipment related files. By default
		 * files are stored in a custom directory under wp-content/uploads.
		 *
		 * @param string $path Path to the upload directory.
		 *
		 * @package Vendidero/Shiptastic
		 */
		$args['basedir'] = apply_filters( 'woocommerce_shiptastic_upload_path', $upload_base . self::get_upload_dir_name() );
		/**
		 * Filter to adjust the upload URL used to retrieve shipment related files. By default
		 * files are stored in a custom directory under wp-content/uploads.
		 *
		 * @param string $url URL to the upload directory.
		 *
		 * @package Vendidero/Shiptastic
		 */
		$args['baseurl'] = apply_filters( 'woocommerce_shiptastic_upload_url', $upload_url . self::get_upload_dir_name() );

		$args['path'] = $args['basedir'] . $args['subdir'];
		$args['url']  = $args['baseurl'] . $args['subdir'];

		return $args;
	}

	public static function has_dependencies() {
		return class_exists( 'WooCommerce' );
	}

	private static function includes() {
		self::container()->get( Bootstrap::class );

		if ( self::is_frontend_request() ) {
			include_once self::get_path() . '/includes/wc-stc-template-hooks.php';
		}

		include_once self::get_path() . '/includes/wc-stc-shipment-functions.php';
		include_once self::get_path() . '/includes/wc-stc-label-functions.php';
		include_once self::get_path() . '/includes/wc-stc-packaging-functions.php';
		include_once self::get_path() . '/includes/wc-stc-warehouse-functions.php';
	}

	private static function is_frontend_request() {
		return ( ! is_admin() || defined( 'DOING_AJAX' ) ) && ! defined( 'DOING_CRON' );
	}

	/**
	 * Function used to Init WooCommerce Template Functions - This makes them pluggable by plugins and themes.
	 */
	public static function include_template_functions() {
		include_once self::get_path() . '/includes/wc-stc-template-functions.php';
	}

	/**
	 * Return the path to the package.
	 *
	 * @return string
	 */
	public static function get_template_path() {
		return apply_filters( 'woocommerce_shiptastic_template_path', 'shiptastic/' );
	}

	/**
	 * Filter WooCommerce Templates to look into /templates before looking within theme folder
	 *
	 * @param string $template
	 * @param string $template_name
	 * @param string $template_path
	 *
	 * @return string
	 */
	public static function filter_templates( $template, $template_name, $template_path ) {
		$default_template_path = apply_filters( 'shiptastic_default_template_path', self::get_path() . '/templates/' . $template_name, $template_name );

		if ( file_exists( $default_template_path ) ) {
			$template_path = self::get_template_path();

			if ( 'myaccount/add-return-shipment.php' === $template_name ) {
				self::register_script( 'wc-shiptastic-returns', 'static/returns.js', array( 'jquery', 'woocommerce' ) );

				wp_localize_script(
					'wc-shiptastic-returns',
					'wc_shiptastic_returns_params',
					array(
						'wc_ajax_url' => \WC_AJAX::get_endpoint( '%%endpoint%%' ),
					)
				);

				wp_enqueue_script( 'wc-shiptastic-returns' );
			}

			// Check for Theme overrides
			$theme_template = locate_template(
				apply_filters(
					'woocommerce_shiptastic_locate_theme_template_locations',
					array(
						trailingslashit( $template_path ) . $template_name,
					),
					$template_name
				)
			);

			if ( ! $theme_template ) {
				$template = $default_template_path;
			} else {
				$template = $theme_template;
			}
		}

		return $template;
	}

	/**
	 * Register custom tables within $wpdb object.
	 */
	private static function define_tables() {
		global $wpdb;

		// List of tables without prefixes.
		$tables = array(
			'stc_shipment_itemmeta'        => 'woocommerce_stc_shipment_itemmeta',
			'stc_shipmentmeta'             => 'woocommerce_stc_shipmentmeta',
			'stc_shipments'                => 'woocommerce_stc_shipments',
			'stc_shipment_labelmeta'       => 'woocommerce_stc_shipment_labelmeta',
			'stc_shipment_labels'          => 'woocommerce_stc_shipment_labels',
			'stc_shipment_attachmentmeta'  => 'woocommerce_stc_shipment_attachmentmeta',
			'stc_shipment_attachments'     => 'woocommerce_stc_shipment_attachments',
			'stc_shipment_items'           => 'woocommerce_stc_shipment_items',
			'stc_shipping_provider'        => 'woocommerce_stc_shipping_provider',
			'stc_shipping_providermeta'    => 'woocommerce_stc_shipping_providermeta',
			'stc_packaging'                => 'woocommerce_stc_packaging',
			'stc_packagingmeta'            => 'woocommerce_stc_packagingmeta',
			'stc_warehouses'               => 'woocommerce_stc_warehouses',
			'stc_warehousemeta'            => 'woocommerce_stc_warehousemeta',
			'stc_fulfillment_queue'        => 'woocommerce_stc_fulfillment_queue',
			'stc_fulfillment_queue_tags'   => 'woocommerce_stc_fulfillment_queue_tags',
			'stc_fulfillment_steps'        => 'woocommerce_stc_fulfillment_steps',
			'stc_fulfillment_workflows'    => 'woocommerce_stc_fulfillment_workflows',
			'stc_fulfillment_workflowmeta' => 'woocommerce_stc_fulfillment_workflowmeta',
			'stc_fulfillment_runs'         => 'woocommerce_stc_fulfillment_runs',
			'stc_fulfillment_run_items'    => 'woocommerce_stc_fulfillment_run_items',
			'stc_fulfillment_run_steps'    => 'woocommerce_stc_fulfillment_run_steps',
			'stc_handovers'                => 'woocommerce_stc_handovers',
			'stc_handovermeta'             => 'woocommerce_stc_handovermeta',
		);

		foreach ( $tables as $name => $table ) {
			$wpdb->$name    = $wpdb->prefix . $table;
			$wpdb->tables[] = $table;
		}
	}

	public static function declare_feature_compatibility() {
		if ( ! self::is_standalone() ) {
			return;
		}

		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', trailingslashit( self::get_path() ) . 'shiptastic-for-woocommerce.php', true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', trailingslashit( self::get_path() ) . 'shiptastic-for-woocommerce.php', true );
		}
	}

	public static function woo_supports_providers() {
		return defined( 'WC_ABSPATH' ) && ( file_exists( WC_ABSPATH . 'src/Internal/Fulfillments/ShippingProviders.php' ) || file_exists( WC_ABSPATH . 'src/Admin/Features/Fulfillments/ShippingProviders.php' ) );
	}

	public static function register_data_stores( $stores ) {
		$stores['shipment']             = 'Vendidero\Shiptastic\DataStores\Shipment';
		$stores['shipment-label']       = 'Vendidero\Shiptastic\DataStores\Label';
		$stores['packaging']            = 'Vendidero\Shiptastic\DataStores\Packaging';
		$stores['warehouse']            = 'Vendidero\Shiptastic\DataStores\Warehouse';
		$stores['handover']             = 'Vendidero\Shiptastic\DataStores\Handover';
		$stores['shipment-item']        = 'Vendidero\Shiptastic\DataStores\ShipmentItem';
		$stores['shipping-provider']    = 'Vendidero\Shiptastic\DataStores\ShippingProvider';
		$stores['shipment-attachment']  = 'Vendidero\Shiptastic\DataStores\ShipmentAttachment';
		$stores['fulfillment-workflow'] = 'Vendidero\Shiptastic\DataStores\FulfillmentWorkflow';

		do_action( 'woocommerce_shiptastic_registered_data_stores' );

		return $stores;
	}

	/**
	 * Return the version of the package.
	 *
	 * @return string
	 */
	public static function get_version() {
		return self::VERSION;
	}

	/**
	 * Return the path to the package.
	 *
	 * @return string
	 */
	public static function get_path( $rel_path = '' ) {
		return trailingslashit( dirname( __DIR__ ) ) . $rel_path;
	}

	/**
	 * Return the path to the package.
	 *
	 * @return string
	 */
	public static function get_url( $rel_path = '' ) {
		return trailingslashit( plugins_url( '', __DIR__ ) ) . $rel_path;
	}

	public static function load_blocks() {
		$woo_version = defined( 'WC_VERSION' ) ? WC_VERSION : '1.0.0';

		return version_compare( $woo_version, '8.2.0', '>=' );
	}

	public static function woo_has_customs_fields() {
		$woo_version = defined( 'WC_VERSION' ) ? WC_VERSION : '1.0.0';

		return version_compare( $woo_version, '11.3.0', '>=' );
	}

	public static function register_script( $handle, $path, $dep = array(), $ver = '', $in_footer = array( 'strategy' => 'defer' ) ) {
		global $wp_version;

		if ( version_compare( $wp_version, '6.3', '<' ) ) {
			$in_footer = true;
		}

		$ver = empty( $ver ) ? self::get_version() : $ver;

		wp_register_script(
			$handle,
			self::get_assets_url( $path ),
			$dep,
			$ver,
			$in_footer
		);
	}

	public static function get_assets_url( $script_or_style ) {
		$assets_url = self::get_url( 'build' );
		$is_debug   = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG;
		$is_style   = '.css' === substr( $script_or_style, -4 );
		$is_static  = strstr( $script_or_style, 'static/' );

		if ( $is_debug && $is_static && ! $is_style ) {
			$assets_url = self::get_url( 'assets/js' );
		}

		return trailingslashit( $assets_url ) . $script_or_style;
	}

	public static function get_setting( $name, $default_value = false ) {
		$option_name = "woocommerce_shiptastic_{$name}";

		return get_option( $option_name, $default_value );
	}

	public static function get_store_address_country() {
		$default = get_option( 'woocommerce_store_country' );

		return $default;
	}

	public static function get_store_address_street() {
		$store_address = wc_stc_split_shipment_street( get_option( 'woocommerce_store_address' ) );

		return $store_address['street'];
	}

	public static function get_store_address_street_number() {
		$store_address = wc_stc_split_shipment_street( get_option( 'woocommerce_store_address' ) );

		return $store_address['number'];
	}

	public static function is_valid_datetime( $maybe_datetime, $format = 'Y-m-d' ) {
		if ( ! is_a( $maybe_datetime, 'DateTime' && ! is_numeric( $maybe_datetime ) ) ) {
			if ( ! \DateTime::createFromFormat( $format, $maybe_datetime ) ) {
				return false;
			}
		}

		return true;
	}

	public static function is_valid_mysql_date( $mysql_date ) {
		return ( '0000-00-00 00:00:00' === $mysql_date || null === $mysql_date ) ? false : true;
	}

	public static function extract_args_from_id( $id ) {
		$args = array(
			'shipping_provider_name' => '',
			'shipment_type'          => '',
			'zone'                   => '',
			'setting_group'          => '',
			'setting_name'           => '',
			'meta'                   => '',
		);

		$data = preg_split( '/-([a-z]-[a-zA-Z_0-9]+)-{0,1}/', $id, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );

		if ( false !== $data ) {
			foreach ( $data as $d ) {
				$arg = substr( $d, 0, 2 );
				$val = substr( $d, 2 );

				if ( 'p-' === $arg ) {
					$args['shipping_provider_name'] = $val;
				} elseif ( 's-' === $arg ) {
					$args['shipment_type'] = $val;
				} elseif ( 'z-' === $arg ) {
					$args['zone'] = $val;
				} elseif ( 'g-' === $arg ) {
					$args['setting_group'] = $val;
				} elseif ( 'n-' === $arg ) {
					$args['setting_name'] = $val;
				} elseif ( 'm-' === $arg ) {
					$args['meta'] = $val;
				}
			}
		}

		return $args;
	}

	/**
	 * Return the path to the package.
	 *
	 * @return string
	 */
	public static function get_i18n_path() {
		return self::is_standalone() ? self::get_path( 'i18n/languages' ) : apply_filters( 'woocommerce_shiptastic_get_i18n_path', self::get_path( 'i18n/languages' ) );
	}

	/**
	 * Return the path to the package.
	 *
	 * @return string
	 */
	public static function get_i18n_textdomain() {
		return self::is_standalone() ? 'shiptastic-for-woocommerce' : apply_filters( 'woocommerce_shiptastic_get_i18n_textdomain', 'shiptastic-for-woocommerce' );
	}
}
