<?php
/**
 * Plugin Name: Shiptastic for WooCommerce
 * Plugin URI: https://vendidero.com/doc/shiptastic/home-shiptastic
 * Description: Create and manage shipments for orders and use shipping rules to build extensive shipping scenarios.
 * Author: vendidero
 * Author URI: https://vendidero.com
 * Text Domain: shiptastic-for-woocommerce
 * Domain Path: /i18n/languages/
 * Version: 5.1.8
 * Requires at least: 5.4
 * Requires PHP: 5.6
 * License: GPLv3
 * Requires Plugins: woocommerce
 * WC requires at least: 3.9
 * WC tested up to: 11.3
 */
defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WC_STC_IS_STANDALONE_PLUGIN' ) ) {
	define( 'WC_STC_IS_STANDALONE_PLUGIN', true );
}

if ( version_compare( PHP_VERSION, '5.6.0', '<' ) ) {
	return;
}

$autoloader = __DIR__ . '/vendor/autoload_packages.php';

if ( is_readable( $autoloader ) ) {
	require $autoloader;
} else {
	return;
}

register_activation_hook( __FILE__, array( '\Vendidero\Shiptastic\Package', 'install' ) );
register_deactivation_hook( __FILE__, array( '\Vendidero\Shiptastic\Package', 'deactivate' ) );
add_action( 'plugins_loaded', array( '\Vendidero\Shiptastic\Package', 'init' ) );

/**
 * Load the plugins maintained within the monorepo (development only), e.g. plugins/ups. The plugins are released as
 * standalone plugins (e.g. Shiptastic integration for UPS) and are not shipped with Shiptastic (plugins/ is excluded
 * from releases). While developing, their classes are autoloaded via autoload-dev (see composer.json).
 *
 * Each plugin declares its Package class within plugins/{plugin}/composer.json (extra.shiptastic-plugin.package).
 * A plugin may be disabled by defining SHIPTASTIC_DISABLE_{PLUGIN}, e.g. SHIPTASTIC_DISABLE_UPS.
 */
foreach ( (array) glob( __DIR__ . '/plugins/*/composer.json' ) as $shiptastic_plugin_composer_file ) {
	$shiptastic_plugin_composer = json_decode( (string) file_get_contents( $shiptastic_plugin_composer_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$shiptastic_plugin_slug     = basename( dirname( $shiptastic_plugin_composer_file ) );
	$shiptastic_plugin_flag     = 'SHIPTASTIC_DISABLE_' . strtoupper( str_replace( '-', '_', $shiptastic_plugin_slug ) );
	$shiptastic_plugin_meta     = isset( $shiptastic_plugin_composer['extra']['shiptastic-plugin'] ) ? $shiptastic_plugin_composer['extra']['shiptastic-plugin'] : array();

	if ( empty( $shiptastic_plugin_meta['package'] ) || ( defined( $shiptastic_plugin_flag ) && constant( $shiptastic_plugin_flag ) ) ) {
		continue;
	}

	$shiptastic_plugin_class = '\\' . ltrim( $shiptastic_plugin_meta['package'], '\\' );

	/**
	 * Include the main plugin file to define the plugin's constants (e.g. whether the plugin runs as a standalone
	 * plugin). The main file returns early as the plugin has no /vendor directory within the monorepo.
	 */
	if ( ! empty( $shiptastic_plugin_meta['main-file'] ) && file_exists( dirname( $shiptastic_plugin_composer_file ) . '/' . $shiptastic_plugin_meta['main-file'] ) ) {
		include_once dirname( $shiptastic_plugin_composer_file ) . '/' . $shiptastic_plugin_meta['main-file'];
	}

	register_activation_hook( __FILE__, array( $shiptastic_plugin_class, 'install' ) );

	add_action(
		'plugins_loaded',
		function () use ( $shiptastic_plugin_class ) {
			/**
			 * Skip in case the plugin is (additionally) active as a standalone plugin installation to prevent
			 * initializing it twice.
			 */
			foreach ( array( $shiptastic_plugin_class, ltrim( $shiptastic_plugin_class, '\\' ) ) as $class_name ) {
				if ( has_action( 'plugins_loaded', array( $class_name, 'init' ) ) ) {
					return;
				}
			}

			call_user_func( array( $shiptastic_plugin_class, 'init' ) );
		},
		10
	);
}

unset( $shiptastic_plugin_composer_file, $shiptastic_plugin_composer, $shiptastic_plugin_slug, $shiptastic_plugin_flag, $shiptastic_plugin_meta, $shiptastic_plugin_class );
