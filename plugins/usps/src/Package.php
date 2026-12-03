<?php

namespace Vendidero\Shiptastic\USPS;

use Vendidero\Shiptastic\ShippingProvider\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Main package class.
 */
class Package {

	const VERSION = '1.0.0';

	public static function init() {
		if ( self::has_dependencies() ) {
			add_filter( 'woocommerce_shiptastic_shipping_provider_class_names', array( __CLASS__, 'add_shipping_provider_class_name' ), 20, 1 );

			if ( ! did_action( 'woocommerce_shiptastic_init' ) ) {
				add_action( 'woocommerce_shiptastic_init', array( __CLASS__, 'on_init' ), 20 );
			} else {
				self::on_init();
			}
		}
	}

	public static function on_init() {
		add_action( 'init', array( __CLASS__, 'check_version' ), 10 );

		add_filter(
			'shiptastic_register_api_instance_usps',
			function () {
				return new \Vendidero\Shiptastic\USPS\Api\Api();
			}
		);
	}

	public static function check_version() {
		if ( self::has_dependencies() && ! defined( 'IFRAME_REQUEST' ) && ( get_option( 'woocommerce_shiptastic_usps_version' ) !== self::get_version() ) ) {
			Install::install();
		}
	}

	public static function has_dependencies() {
		return apply_filters( 'woocommerce_shiptastic_usps_enabled', true ) && version_compare( PHP_VERSION, '7.4.0', '>=' ) && class_exists( '\Vendidero\Shiptastic\Package' ) && self::base_country_is_supported();
	}

	public static function base_country_is_supported() {
		return self::is_force_enabled() || in_array( self::get_base_country(), self::get_supported_countries(), true );
	}

	/**
	 * Whether the integration is force-enabled via wp-config.php, regardless of the store's base country. Intended for
	 * development/testing on non-US stores:
	 *
	 *     define( 'WC_STC_USPS_FORCE_ENABLE', true );
	 *
	 * @return bool
	 */
	public static function is_force_enabled() {
		return defined( 'WC_STC_USPS_FORCE_ENABLE' ) && WC_STC_USPS_FORCE_ENABLE;
	}

	public static function get_supported_countries() {
		return array( 'US' );
	}

	public static function is_enabled() {
		return self::is_usps_enabled();
	}

	public static function is_usps_enabled() {
		$is_enabled = false;

		if ( method_exists( '\Vendidero\Shiptastic\ShippingProvider\Helper', 'is_shipping_provider_activated' ) ) {
			$is_enabled = Helper::instance()->is_shipping_provider_activated( 'usps' );
		} elseif ( $provider = self::get_usps_shipping_provider() ) {
			$is_enabled = $provider->is_activated();
		}

		return $is_enabled;
	}

	public static function get_api_language() {
		return 'en_US';
	}

	/**
	 * @return false|\Vendidero\Shiptastic\Interfaces\Api|Api\Api
	 */
	public static function get_api() {
		return \Vendidero\Shiptastic\API\Helper::get_api( 'usps', self::is_sandbox_mode() );
	}

	/**
	 * @return false|\Vendidero\Shiptastic\USPS\ShippingProvider\USPS
	 */
	public static function get_usps_shipping_provider() {
		$provider = wc_stc_get_shipping_provider( 'usps' );

		if ( ! is_a( $provider, '\Vendidero\Shiptastic\USPS\ShippingProvider\USPS' ) ) {
			return false;
		}

		return $provider;
	}

	public static function add_shipping_provider_class_name( $class_names ) {
		if ( class_exists( '\Vendidero\Shiptastic\USPS\ShippingProvider\USPS' ) ) {
			$class_names['usps'] = '\Vendidero\Shiptastic\USPS\ShippingProvider\USPS';
		}

		return $class_names;
	}

	/**
	 * Credential accessors. Values are sourced in this order of precedence:
	 * 1. an overridable PHP constant (useful for sandbox/CI),
	 * 2. the ShippingProvider setting.
	 *
	 * @param string $setting_key Provider setting id.
	 * @param string $constant    Constant name.
	 *
	 * @return string
	 */
	protected static function get_credential( $setting_key, $constant ) {
		if ( defined( $constant ) && '' !== (string) constant( $constant ) ) {
			return (string) constant( $constant );
		}

		if ( $provider = self::get_usps_shipping_provider() ) {
			$value = $provider->get_setting( $setting_key );

			if ( '' !== $value && null !== $value ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * OAuth consumer key.
	 */
	public static function get_client_id() {
		return self::get_credential( 'api_client_id', 'WC_STC_USPS_CLIENT_ID' );
	}

	/**
	 * OAuth consumer secret.
	 */
	public static function get_client_secret() {
		return self::get_credential( 'api_client_secret', 'WC_STC_USPS_CLIENT_SECRET' );
	}

	/**
	 * Customer Registration ID (CRID) from the Business Customer Gateway, used for the payment authorization.
	 */
	public static function get_crid() {
		return self::get_credential( 'crid', 'WC_STC_USPS_CRID' );
	}

	/**
	 * Mailer ID (MID) from the Business Customer Gateway, used for the payment authorization.
	 */
	public static function get_mid() {
		return self::get_credential( 'mid', 'WC_STC_USPS_MID' );
	}

	/**
	 * Manifest MID used in the payment authorization roles. Defaults to the regular MID when not set separately.
	 */
	public static function get_manifest_mid() {
		$manifest_mid = self::get_credential( 'manifest_mid', 'WC_STC_USPS_MANIFEST_MID' );

		return '' !== $manifest_mid ? $manifest_mid : self::get_mid();
	}

	/**
	 * EPS (or PERMIT) account number used to pay for the labels.
	 */
	public static function get_account_number() {
		return self::get_credential( 'account_number', 'WC_STC_USPS_ACCOUNT_NUMBER' );
	}

	/**
	 * Account type used for the payment authorization: EPS or PERMIT.
	 */
	/**
	 * @return string The ZIP Code of the permit (account type PERMIT).
	 */
	public static function get_permit_zip() {
		return self::get_credential( 'permit_zip', 'WC_STC_USPS_PERMIT_ZIP' );
	}

	public static function get_account_type() {
		$type = self::get_credential( 'account_type', 'WC_STC_USPS_ACCOUNT_TYPE' );

		return '' !== $type ? strtoupper( $type ) : 'EPS';
	}

	public static function install() {
		if ( self::has_dependencies() ) {
			self::init();
			Install::install();
		}
	}

	public static function install_integration() {
		self::install();
	}

	public static function get_version() {
		return self::VERSION;
	}

	public static function get_path() {
		return dirname( __DIR__ );
	}

	public static function get_template_path() {
		return \Vendidero\Shiptastic\Package::get_template_path();
	}

	public static function get_url() {
		return plugins_url( '', __DIR__ );
	}

	public static function get_assets_url() {
		return self::get_url() . '/assets';
	}

	public static function is_sandbox_mode() {
		if ( defined( 'WC_STC_USPS_SANDBOX' ) ) {
			return (bool) WC_STC_USPS_SANDBOX;
		}

		if ( $provider = self::get_usps_shipping_provider() ) {
			return 'yes' === $provider->get_setting( 'sandbox_mode', 'no' );
		}

		return false;
	}

	public static function log( $message, $type = 'info' ) {
		\Vendidero\Shiptastic\Package::log( $message, $type, 'usps' );
	}

	public static function get_base_country() {
		$base_country = \Vendidero\Shiptastic\Package::get_base_country();

		/**
		 * When force-enabled on a non-US store (development/testing), behave as a US-based shop so zone calculations and
		 * products work as expected.
		 */
		if ( self::is_force_enabled() && ! in_array( $base_country, self::get_supported_countries(), true ) ) {
			$base_country = 'US';
		}

		return apply_filters( 'woocommerce_shiptastic_usps_base_country', $base_country );
	}

	/**
	 * Returns a weight in pounds (decimal), as expected by the USPS Labels API (weightUOM = lb).
	 *
	 * @param float  $weight
	 * @param string $base_unit
	 *
	 * @return float
	 */
	public static function to_lb( $weight, $base_unit = 'kg' ) {
		if ( 'lbs' !== $base_unit ) {
			$weight = wc_get_weight( $weight, 'lbs', $base_unit );
		}

		return (float) \Automattic\WooCommerce\Utilities\NumberUtil::round( $weight, 2 );
	}

	/**
	 * Returns a dimension in inches (decimal), as expected by the USPS Labels API (dimensionsUOM = in).
	 *
	 * @param float  $dimension
	 * @param string $base_unit
	 *
	 * @return float
	 */
	public static function to_in( $dimension, $base_unit = 'cm' ) {
		if ( 'in' !== $base_unit ) {
			$dimension = wc_get_dimension( $dimension, 'in', $base_unit );
		}

		return (float) \Automattic\WooCommerce\Utilities\NumberUtil::round( $dimension, 2 );
	}
}
