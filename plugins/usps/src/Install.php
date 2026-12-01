<?php

namespace Vendidero\Shiptastic\USPS;

defined( 'ABSPATH' ) || exit;

class Install {

	public static function install() {
		$current_version = get_option( 'woocommerce_shiptastic_usps_version', null );

		if ( ! is_null( $current_version ) ) {
			self::update( $current_version );
		} elseif ( ( $provider = Package::get_usps_shipping_provider() ) ) {
			$provider->activate();
		}

		update_option( 'woocommerce_shiptastic_usps_version', Package::get_version() );
	}

	private static function update( $current_version ) {
		// Reserved for future data migrations.
	}
}
