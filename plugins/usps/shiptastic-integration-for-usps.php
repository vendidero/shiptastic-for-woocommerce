<?php
/**
 * Plugin Name: Shiptastic integration for USPS – WooCommerce Shipping Labels & Tracking
 * Plugin URI: https://vendidero.com/doc/shiptastic/integrate-with-usps
 * Description: Create USPS domestic, international and return labels and track your shipments via Shiptastic and the official USPS APIs.
 * Author: vendidero
 * Author URI: https://vendidero.com
 * Version: 1.0.0
 * Requires at least: 6.7
 * Requires PHP: 7.4
 * License: GPLv3
 * Requires Plugins: shiptastic-for-woocommerce
 *
 * Text Domain: shiptastic-integration-for-usps
 * Domain Path: /i18n/languages/
 */
defined( 'ABSPATH' ) || exit;

if ( version_compare( PHP_VERSION, '7.4.0', '<' ) ) {
	return;
}

$autoloader = __DIR__ . '/vendor/autoload_packages.php';

if ( is_readable( $autoloader ) ) {
	require $autoloader;
} else {
	return;
}

register_activation_hook( __FILE__, array( '\Vendidero\Shiptastic\USPS\Package', 'install' ) );
add_action( 'plugins_loaded', array( '\Vendidero\Shiptastic\USPS\Package', 'init' ) );
