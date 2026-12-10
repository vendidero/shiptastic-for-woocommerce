<?php

namespace Vendidero\Shiptastic\BulkFulfillments;

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Rest\FulfillmentController;
use Vendidero\Shiptastic\DataStores\FulfillmentWorkflow;

defined( 'ABSPATH' ) || exit;

/**
 * The fulfillment app: a standalone single page (no wp-admin chrome, styles or scripts) rendered once per load.
 * The shell and all action templates are rendered server-side (Interactivity API directives, filterable via PHP),
 * afterwards navigating between screens, orders and steps is client-side state only. Data is loaded via the REST API.
 */
class App {

	const PAGE = 'wc-shiptastic-fulfillment';

	const NAMESPACE = 'shiptastic/fulfillment';

	public static function init() {
		add_action(
			'after_setup_theme',
			function () {
				// The app prints its own script modules.
				if ( self::is_active() ) {
					remove_action( 'after_setup_theme', array( wp_script_modules(), 'add_hooks' ) );
				}
			},
			1
		);

		add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 60 );
		// Late, after other plugins added their WooCommerce submenu items.
		add_action( 'admin_menu', array( __CLASS__, 'move_page_below_orders' ), 9999 );
		add_action( 'admin_init', array( __CLASS__, 'render' ), 20 );

		// Service worker (offline support): served below /wp-admin/ so that it may control the app page.
		add_action( 'wp_ajax_stc_fulfillment_sw', array( __CLASS__, 'service_worker' ) );
		add_action( 'wp_ajax_nopriv_stc_fulfillment_sw', array( __CLASS__, 'service_worker' ) );

		// Web app manifest: the app may be added to the home screen and opens without the browser UI (like a native app).
		add_action( 'wp_ajax_stc_fulfillment_manifest', array( __CLASS__, 'manifest' ) );
		add_action( 'wp_ajax_nopriv_stc_fulfillment_manifest', array( __CLASS__, 'manifest' ) );
	}

	/**
	 * @return string The URL of the web app manifest.
	 */
	protected static function get_manifest_url() {
		return add_query_arg(
			array(
				'action' => 'stc_fulfillment_manifest',
				'v'      => Package::get_version(),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * @param int $size
	 *
	 * @return string The site icon (if set) as app icon, e.g. on the home screen.
	 */
	protected static function get_icon_url( $size = 512 ) {
		return (string) get_site_icon_url( $size );
	}

	/**
	 * Outputs the web app manifest: opened from the home screen, the app runs standalone (without the browser UI). Not
	 * user specific.
	 */
	public static function manifest() {
		$icons = array(
			array(
				'src'     => Package::get_url( 'assets/icons/fulfillment-app.svg' ),
				'sizes'   => 'any',
				'type'    => 'image/svg+xml',
				'purpose' => 'any',
			),
		);

		foreach ( array( 192, 512 ) as $size ) {
			if ( $url = self::get_icon_url( $size ) ) {
				$icons[] = array(
					'src'   => $url,
					'sizes' => $size . 'x' . $size,
				);
			}
		}

		$manifest = array(
			'name'             => sprintf( /* translators: %s: site name */ _x( 'Fulfillment – %s', 'shipments', 'shiptastic-for-woocommerce' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'short_name'       => _x( 'Fulfillment', 'shipments', 'shiptastic-for-woocommerce' ),
			'id'               => self::get_url(),
			'start_url'        => self::get_url(),
			'scope'            => admin_url(),
			'display'          => 'standalone',
			'orientation'      => 'any',
			'background_color' => '#f0f0f1',
			'theme_color'      => '#ffffff',
			'icons'            => $icons,
		);

		/**
		 * Filter to adjust the web app manifest of the fulfillment app (e.g. name, icons, colors).
		 *
		 * @param array $manifest
		 *
		 * @package Vendidero/Shiptastic
		 */
		$manifest = apply_filters( 'woocommerce_shiptastic_fulfillment_app_manifest', $manifest );

		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );

		echo wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit();
	}

	/**
	 * Removes the data the app stored in the browser after logging out (login screen with `loggedout`): the cached
	 * app page (service worker) and the stored runs (IndexedDB). Changes not synced yet (outbox) are kept, they are
	 * synced once the user opens the app again.
	 */
	public static function maybe_clear_local_data() {
		if ( ! isset( $_GET['loggedout'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		/**
		 * Filter to keep the data of the fulfillment app stored in the browser after logging out.
		 *
		 * @param bool $clear
		 *
		 * @package Vendidero/Shiptastic
		 */
		if ( ! apply_filters( 'woocommerce_shiptastic_fulfillment_clear_local_data_on_logout', true ) ) {
			return;
		}

		$script = <<<'JS'
( function() {
	try {
		if ( window.caches ) {
			window.caches.keys().then( function( keys ) {
				keys.filter( function( key ) { return 0 === key.indexOf( 'stc-fulfillment-' ); } ).forEach( function( key ) { window.caches.delete( key ); } );
			} ).catch( function() {} );
		}

		if ( ! window.indexedDB ) {
			return;
		}

		var request = window.indexedDB.open( 'shiptastic-fulfillment', 1 );

		request.onupgradeneeded = function() {
			if ( ! request.result.objectStoreNames.contains( 'kv' ) ) {
				request.result.createObjectStore( 'kv' );
			}
		};

		request.onsuccess = function() {
			var db = request.result;
			var transaction = db.transaction( 'kv', 'readwrite' );
			var cursorRequest = transaction.objectStore( 'kv' ).openCursor();

			cursorRequest.onsuccess = function() {
				var cursor = cursorRequest.result;

				if ( ! cursor ) {
					return;
				}

				var key = String( cursor.key );

				if ( 0 === key.indexOf( 'run-' ) || ( 0 === key.indexOf( 'outbox-' ) && ( ! Array.isArray( cursor.value ) || 0 === cursor.value.length ) ) ) {
					cursor.delete();
				}

				cursor.continue();
			};

			transaction.oncomplete = function() {
				db.close();
			};
		};
	} catch ( e ) {}
} )();
JS;

		wp_print_inline_script_tag( $script );
	}

	/**
	 * Whether the app registers its service worker (offline support, see assets/js/fulfillment/service-worker.js).
	 * Browsers only support service workers in secure contexts (HTTPS, localhost).
	 *
	 * @return bool
	 */
	public static function has_service_worker() {
		/**
		 * Filter to disable the service worker of the fulfillment app.
		 *
		 * @param bool $enabled
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (bool) apply_filters( 'woocommerce_shiptastic_fulfillment_service_worker', true );
	}

	/**
	 * @return array|null url, scope
	 */
	protected static function get_service_worker_config() {
		if ( ! self::has_service_worker() ) {
			return null;
		}

		return array(
			'url'   => esc_url_raw(
				add_query_arg(
					array(
						'action' => 'stc_fulfillment_sw',
						'v'      => Package::get_version(),
					),
					admin_url( 'admin-ajax.php' )
				)
			),
			'scope' => esc_url_raw( self::get_url() ),
		);
	}

	/**
	 * Outputs the service worker script. Not user specific (also served without login, e.g. update checks after
	 * the session expired).
	 */
	public static function service_worker() {
		$file = self::get_module_path( 'service-worker.js' );

		if ( ! self::has_service_worker() || ! file_exists( $file ) ) {
			status_header( 404 );
			exit();
		}

		nocache_headers();
		header( 'Content-Type: application/javascript; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );

		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit();
	}

	public static function is_active() {
		return isset( $_GET['page'] ) && self::PAGE === wc_clean( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * @param string $name run|workflow
	 *
	 * @return string A route (query) arg of the app's URL, e.g. to render deep links without showing the overview first.
	 */
	protected static function get_route_param( $name ) {
		return isset( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	public static function get_url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * Whether fulfillment automations (background workflows, steps running automatically) are available, i.e. an
	 * extension (Shiptastic Pro) added the background workflow mode. Otherwise the automation options are presented
	 * as pro features.
	 *
	 * @return bool
	 */
	public static function has_automation() {
		return array_key_exists( 'background', Workflow::get_modes() );
	}

	/**
	 * Steps (actions) available with Shiptastic Pro: presented with a pro marker (not selectable) within the workflow
	 * editor in case they are not registered.
	 *
	 * @return array[] name => title, description
	 */
	public static function get_pro_actions() {
		$actions = array(
			'create_invoice'       => array(
				'title'       => _x( 'Create invoice', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
				'description' => _x( 'Create and finalize the invoice of the order (Germanized Pro).', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
			),
			'create_picking_list'  => array(
				'title'       => _x( 'Create picking list', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
				'description' => _x( 'One picking list for the batch, sorted along the walking path.', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
			),
			'create_handover_list' => array(
				'title'       => _x( 'Create handover lists', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
				'description' => _x( 'One handover list per shipping provider at the end of the run, signed on pickup.', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
			),
			'hand_over'            => array(
				'title'       => _x( 'Hand over', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
				'description' => _x( 'Book the pickup and/or close the handovers incl. the manifest at the end of the run.', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
			),
			'print_documents'      => array(
				'title'       => _x( 'Print documents', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
				'description' => _x( 'Print labels and documents to your printers (cloud printing).', 'shipments-pro-action', 'shiptastic-for-woocommerce' ),
			),
		);

		/**
		 * Filter the steps presented as Shiptastic Pro features within the workflow editor.
		 *
		 * @param array[] $actions name => title, description
		 *
		 * @package Vendidero/Shiptastic
		 */
		$actions = (array) apply_filters( 'woocommerce_shiptastic_fulfillment_pro_actions', $actions );

		// Registered (e.g. Shiptastic Pro is active): regular steps.
		return array_diff_key( $actions, ActionRegistry::get_action_classes() );
	}

	/**
	 * Pro marker (badge linking to Shiptastic Pro), like the pro markers within the settings.
	 *
	 * @param array $attributes Additional HTML attributes.
	 *
	 * @return string
	 */
	public static function get_pro_badge( $attributes = array() ) {
		$attributes = array_merge(
			array(
				'class'  => 'stc-pro-badge',
				'href'   => self::get_pro_url(),
				'target' => '_blank',
				'rel'    => 'noopener noreferrer',
				'title'  => _x( 'Available with Shiptastic Pro', 'shipments', 'shiptastic-for-woocommerce' ),
			),
			$attributes
		);

		$html = '';

		foreach ( $attributes as $name => $value ) {
			$html .= ' ' . esc_attr( $name ) . '="' . ( 'href' === $name ? esc_url( $value ) : esc_attr( $value ) ) . '"';
		}

		return '<a' . $html . '>' . esc_html_x( 'pro', 'shipments', 'shiptastic-for-woocommerce' ) . '</a>';
	}

	/**
	 * @return string URL to learn more about/upgrade to Shiptastic Pro.
	 */
	public static function get_pro_url() {
		/**
		 * Filter to adjust the URL of the pro markers shown for pro features within the fulfillment app.
		 *
		 * @param string $url
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_fulfillment_pro_url', 'https://vendidero.com/shiptastic-pro' );
	}

	public static function add_page() {
		add_submenu_page( 'woocommerce', _x( 'Fulfillment', 'shipments', 'shiptastic-for-woocommerce' ), _x( 'Fulfillment', 'shipments', 'shiptastic-for-woocommerce' ), 'edit_shop_orders', self::PAGE, '__return_null' );
	}

	/**
	 * Places the fulfillment link right beneath the orders within the WooCommerce menu (HPOS: wc-orders, legacy:
	 * edit.php?post_type=shop_order). The menu stays as is in case one of the items is not available.
	 */
	public static function move_page_below_orders() {
		global $submenu;

		if ( empty( $submenu['woocommerce'] ) || ! is_array( $submenu['woocommerce'] ) ) {
			return;
		}

		$orders = array( 'wc-orders', 'edit.php?post_type=shop_order' );
		$page   = null;
		$found  = false;

		foreach ( $submenu['woocommerce'] as $key => $item ) {
			if ( isset( $item[2] ) && self::PAGE === $item[2] ) {
				$page = $item;
				unset( $submenu['woocommerce'][ $key ] );
			} elseif ( isset( $item[2] ) && in_array( $item[2], $orders, true ) ) {
				$found = true;
			}
		}

		if ( ! $page ) {
			return;
		}

		$items = array();

		foreach ( $submenu['woocommerce'] as $item ) {
			$items[] = $item;

			if ( $found && isset( $item[2] ) && in_array( $item[2], $orders, true ) ) {
				$items[] = $page;
				$found   = false;
			}
		}

		// Orders not available (e.g. missing capabilities): keep the link at the end.
		if ( ! in_array( $page, $items, true ) ) {
			$items[] = $page;
		}

		$submenu['woocommerce'] = $items; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * The directory the app's script modules are served from (relative to the plugin): the minified copies within
	 * build/fulfillment/ (see webpack.config.js), the sources within assets/js/fulfillment/ in case SCRIPT_DEBUG is
	 * enabled or the assets have not been built.
	 *
	 * @return string
	 */
	public static function get_module_dir() {
		static $dir = null;

		if ( null === $dir ) {
			/**
			 * Filter whether the fulfillment app loads its unminified script modules (assets/js/fulfillment/).
			 *
			 * @param bool $use_sources Defaults to true in case SCRIPT_DEBUG is enabled.
			 *
			 * @package Vendidero/Shiptastic
			 */
			$use_sources = apply_filters( 'woocommerce_shiptastic_fulfillment_use_module_sources', defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG );
			$use_sources = $use_sources || ! file_exists( Package::get_path( 'build/fulfillment/app.js' ) );
			$dir         = $use_sources ? 'assets/js/fulfillment/' : 'build/fulfillment/';
		}

		return $dir;
	}

	/**
	 * @param string $file Path relative to the module directory, e.g. actions/pick.js
	 *
	 * @return string Absolute path of the module file.
	 */
	public static function get_module_path( $file ) {
		return Package::get_path( self::get_module_dir() . $file );
	}

	public static function get_module_url( $file ) {
		return Package::get_url( self::get_module_dir() . $file );
	}

	/**
	 * @param string $file Path relative to the module directory.
	 *
	 * @return string Version of a module file: plugin version + file modification time (changes with each edit/build).
	 */
	public static function get_module_version( $file ) {
		$path = self::get_module_path( $file );

		return Package::get_version() . ( file_exists( $path ) ? '-' . filemtime( $path ) : '' );
	}

	/**
	 * @return array Module URL (as resolved for relative imports, without version) => versioned URL, for all modules
	 *               of the app (see FulfillmentScriptModules::print_import_map()).
	 */
	public static function get_versioned_module_urls() {
		$dir  = Package::get_path( self::get_module_dir() );
		$urls = array();

		if ( ! is_dir( $dir ) ) {
			return $urls;
		}

		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			if ( 'js' !== $file->getExtension() || 'service-worker.js' === $file->getFilename() ) {
				continue;
			}

			$relative     = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) ) ), '/' );
			$url          = self::get_module_url( $relative );
			$urls[ $url ] = add_query_arg( 'ver', self::get_module_version( $relative ), $url );
		}

		return $urls;
	}

	protected static function register_modules() {
		Scripts::init();

		// Creating the scripts instance registers the default (script) modules, e.g. @wordpress/interactivity.
		Scripts::scripts();

		$version = Package::get_version();

		Scripts::register_script_module( self::NAMESPACE, self::get_module_url( 'app.js' ), array( '@wordpress/interactivity' ), self::get_module_version( 'app.js' ) );
		Scripts::enqueue_script_module( self::NAMESPACE );

		foreach ( ActionRegistry::get_all() as $name => $action ) {
			$module = $action::get_script_module();

			if ( is_array( $module ) && ! empty( $module['id'] ) && ! empty( $module['src'] ) ) {
				$module_file = 0 === strpos( $module['src'], self::get_module_url( '' ) ) ? substr( $module['src'], strlen( self::get_module_url( '' ) ) ) : '';

				Scripts::register_script_module( $module['id'], $module['src'], array( '@wordpress/interactivity', self::NAMESPACE ), isset( $module['version'] ) ? $module['version'] : ( $module_file ? self::get_module_version( $module_file ) : $version ) );
				Scripts::enqueue_script_module( $module['id'] );
			}
		}

		do_action( 'woocommerce_shiptastic_fulfillment_app_register_modules' );
	}

	/**
	 * @return array
	 */
	protected static function get_config() {
		return apply_filters(
			'woocommerce_shiptastic_fulfillment_app_config',
			array(
				'restUrl'           => esc_url_raw( rest_url( 'wc/v3/shiptastic/fulfillment' ) ),
				'restRoot'          => esc_url_raw( rest_url() ),
				'nonce'             => wp_create_nonce( 'wp_rest' ),
				'nonceUrl'          => esc_url_raw( admin_url( 'admin-ajax.php?action=rest-nonce' ) ),
				'adminUrl'          => esc_url_raw( admin_url() ),
				'orderUrl'          => esc_url_raw( admin_url( 'post.php?action=edit&post=' ) ),
				'userId'            => get_current_user_id(),
				'canManage'         => current_user_can( 'manage_woocommerce' ),
				'heartbeatInterval' => 120,
				'refillAt'          => 5,
				'serviceWorker'     => self::get_service_worker_config(),
				'weightUnit'        => get_option( 'woocommerce_weight_unit', 'kg' ),
				'dimensionUnit'     => get_option( 'woocommerce_dimension_unit', 'cm' ),
				// Packaging suggestions (packing.js): default packaging (setting), units packed in 3D at most.
				'packing'           => array(
					'defaultPackaging' => absint( Package::get_setting( 'default_packaging' ) ),
					/**
					 * Filter to adjust the number of units packed in 3D for packaging suggestions within the fulfillment
					 * app, above only volume and weight are checked.
					 *
					 * @param int $max_items
					 *
					 * @package Vendidero/Shiptastic
					 */
					'maxItems'         => absint( apply_filters( 'woocommerce_shiptastic_fulfillment_packing_max_items', 100 ) ),
					'dimensionUnit'    => wc_stc_get_packaging_dimension_unit(),
				),
				// Pro features (automations) are presented with a pro marker in case they are not available.
				'pro'               => array(
					'automation' => self::has_automation(),
					// Including/excluding filters (queue tags): their choices are loaded separately.
					'tagFilters' => QueueTags::has_editor_filters(),
					'url'        => esc_url_raw( self::get_pro_url() ),
				),
				'i18n'              => array(
					'title'             => _x( 'Fulfillment', 'shipments', 'shiptastic-for-woocommerce' ),
					'continue'          => _x( 'Continue', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %d number of items */
					'items'             => array( _nx( '%d item', '%d items', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d item', '%d items', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
					'defaultLocation'   => _x( 'Default location', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %d quantity */
					'backordered'       => _x( '%d on backorder', 'shipments', 'shiptastic-for-woocommerce' ),
					'offline'           => _x( 'You are offline.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: 1: position of the shipment within the order 2: number of shipments */
					'shipmentStep'      => _x( 'Shipment %1$d/%2$d', 'shipments', 'shiptastic-for-woocommerce' ),
					'newShipmentStep'   => _x( 'New shipment', 'shipments', 'shiptastic-for-woocommerce' ),
					'loading'           => _x( 'Loading…', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s order number */
					'savedOffline'      => _x( 'Order #%s is saved on this device and will be synced once you are back online.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s order number */
					'movedWaiting'      => _x( 'Order #%s needs a connection for its next step and continues once you are back online.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %d number of changes */
					'syncPending'       => array( _nx( '%d change waiting to sync', '%d changes waiting to sync', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d change waiting to sync', '%d changes waiting to sync', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
					'syncRunning'       => _x( 'Syncing…', 'shipments', 'shiptastic-for-woocommerce' ),
					'syncDone'          => _x( 'All changes are synced.', 'shipments', 'shiptastic-for-woocommerce' ),
					'syncAuth'          => _x( 'Your session expired. Please log in again in another tab, your changes are kept on this device.', 'shipments', 'shiptastic-for-woocommerce' ),
					'userChanged'       => _x( 'Another user is logged in on this device now. Please reload the app - changes made before are kept for the previous user and are synced once they log in again.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s order number */
					'syncAttention'     => _x( 'Order #%s is ready to finish.', 'shipments', 'shiptastic-for-woocommerce' ),
					'syncConflict'      => _x( 'Your changes could not be saved: the order is no longer reserved for you (e.g. the reservation expired while you were offline and someone else took it).', 'shipments', 'shiptastic-for-woocommerce' ),
					'requiresNetwork'   => _x( 'This requires a connection.', 'shipments', 'shiptastic-for-woocommerce' ),
					'stopPending'       => _x( 'Some changes are not synced yet. Please wait until you are back online before ending the run.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %d number of orders */
					'waitingOrders'     => array( _nx( '%d order waiting for the connection', '%d orders waiting for the connection', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d order waiting for the connection', '%d orders waiting for the connection', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
					/* translators: %d number of orders */
					'readyOrders'       => array( _nx( '%d order ready to finish', '%d orders ready to finish', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d order ready to finish', '%d orders ready to finish', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
					'waitingStatus'     => _x( 'Waiting for the connection', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s step title */
					'readyStatus'       => _x( 'Ready to finish: %s', 'shipments', 'shiptastic-for-woocommerce' ),
					'error'             => _x( 'Something went wrong. Please try again.', 'shipments', 'shiptastic-for-woocommerce' ),
					// Confirmation dialogs (in-app, e.g. an action sheet on phones).
					'dialog'            => array(
						'discard'     => _x( 'Discard changes', 'shipments', 'shiptastic-for-woocommerce' ),
						'keepEditing' => _x( 'Keep editing', 'shipments', 'shiptastic-for-woocommerce' ),
						'delete'      => _x( 'Delete', 'shipments', 'shiptastic-for-woocommerce' ),
						'cancel'      => _x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ),
					),
					// More actions of the current order (action bar on phones).
					'actionMenu'        => array(
						/* translators: %s order number */
						'title'   => _x( 'Order #%s', 'shipments', 'shiptastic-for-woocommerce' ),
						'back'    => _x( 'Back to the previous step', 'shipments', 'shiptastic-for-woocommerce' ),
						'putBack' => _x( 'Put back', 'shipments', 'shiptastic-for-woocommerce' ),
					),
					'settings'          => array(
						'saved'          => _x( 'Settings saved.', 'shipments', 'shiptastic-for-woocommerce' ),
						'discardChanges' => _x( 'Discard your changes to the settings?', 'shipments', 'shiptastic-for-woocommerce' ),
					),
					/* translators: %s time */
					'lockUntil'         => _x( 'until %s', 'shipments-lock', 'shiptastic-for-woocommerce' ),
					/* translators: %s user who started the automation */
					'lockAutomation'    => _x( 'Automation (%s)', 'shipments-lock', 'shiptastic-for-woocommerce' ),
					'lockExpired'       => _x( 'Reservation expired, available again shortly', 'shipments-lock', 'shiptastic-for-woocommerce' ),
					'lockLost'          => _x( 'This order is no longer reserved for you and has been removed from your list.', 'shipments', 'shiptastic-for-woocommerce' ),
					'noItems'           => _x( 'No orders left for this workflow.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %d number of orders */
					'runSummary'        => array( _nx( '%d order processed in this run.', '%d orders processed in this run.', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d order processed in this run.', '%d orders processed in this run.', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
					'confirmStop'       => _x( 'Stop? Unfinished orders are put back into the queue.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s scanned code */
					'unknownCode'       => _x( 'No item matches the scanned code %s.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s item names */
					'ambiguousCode'     => _x( 'The scanned code matches several items (%s). Please count the right item with +.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s item name */
					'alreadyComplete'   => _x( '%s is complete already.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: 1: current order 2: number of orders */
					'orderProgress'     => _x( 'Order %1$d of %2$d', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: 1: current step 2: number of steps */
					'stepCount'         => _x( 'Step %1$d of %2$d', 'shipments', 'shiptastic-for-woocommerce' ),
					'autoNext'          => _x( 'Then automatically: %s', 'shipments', 'shiptastic-for-woocommerce' ),
					'autoDone'          => _x( 'Done automatically: %s', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: 1: shipment number 2: order number */
					'labelCreated'      => _x( 'Label for shipment %1$s (order #%2$s)', 'shipments', 'shiptastic-for-woocommerce' ),
					'createLabel'       => _x( 'Create label', 'shipments', 'shiptastic-for-woocommerce' ),
					// Document steps (uploads).
					'documentUpload'    => _x( 'Upload', 'shipments-document', 'shiptastic-for-woocommerce' ),
					'documentReplace'   => _x( 'Replace', 'shipments-document', 'shiptastic-for-woocommerce' ),
					'documentUploading' => _x( 'Uploading…', 'shipments-document', 'shiptastic-for-woocommerce' ),
					'documentsBusy'     => _x( 'Please wait until the document is uploaded.', 'shipments-document', 'shiptastic-for-woocommerce' ),
					'documentSave'      => _x( 'Save', 'shipments-document', 'shiptastic-for-woocommerce' ),
					'documentSaving'    => _x( 'Saving…', 'shipments-document', 'shiptastic-for-woocommerce' ),
					/* translators: %s document title */
					'documentSaved'     => _x( '%s saved.', 'shipments-document', 'shiptastic-for-woocommerce' ),
					/* translators: %s document titles */
					'documentsMissing'  => _x( 'Please upload: %s.', 'shipments-document', 'shiptastic-for-woocommerce' ),
					'labelFormLoading'  => _x( 'Loading label settings…', 'shipments', 'shiptastic-for-woocommerce' ),
					'autoRunTitle'      => _x( 'Running automatically…', 'shipments', 'shiptastic-for-woocommerce' ),
					'autoRunDone'       => _x( 'Done', 'shipments', 'shiptastic-for-woocommerce' ),
					'autoPaused'        => _x( 'Paused: a step failed', 'shipments', 'shiptastic-for-woocommerce' ),
					'autoOpenStep'      => _x( 'Open step', 'shipments', 'shiptastic-for-woocommerce' ),
					'autoShowError'     => _x( 'Show details', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s error message */
					'manualStep'        => _x( 'This step failed while running automatically: %s Check it and continue, the remaining steps run automatically afterwards.', 'shipments', 'shiptastic-for-woocommerce' ),
					'backReleases'      => _x( 'End and back to overview (unfinished orders are put back into the queue)', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %d number of files */
					'downloadFiles'     => _x( 'Download files (%d)', 'shipments', 'shiptastic-for-woocommerce' ),
					'workflowEditor'    => array(
						'backordersHints'  => array(
							'any'     => _x( 'Orders are included regardless of backordered items.', 'shipments', 'shiptastic-for-woocommerce' ),
							'exclude' => _x( 'Orders containing backordered items are left out.', 'shipments', 'shiptastic-for-woocommerce' ),
							'only'    => _x( 'Only orders containing backordered items are included.', 'shipments', 'shiptastic-for-woocommerce' ),
						),
						'newTitle'         => _x( 'New workflow', 'shipments', 'shiptastic-for-woocommerce' ),
						'editTitle'        => _x( 'Edit workflow', 'shipments', 'shiptastic-for-woocommerce' ),
						'saved'            => _x( 'Workflow saved.', 'shipments', 'shiptastic-for-woocommerce' ),
						'deleted'          => _x( 'Workflow deleted.', 'shipments', 'shiptastic-for-woocommerce' ),
						'confirmDelete'    => _x( 'Delete this workflow? Orders are not affected.', 'shipments', 'shiptastic-for-woocommerce' ),
						'discardChanges'   => _x( 'Discard your changes to the workflow?', 'shipments', 'shiptastic-for-woocommerce' ),
						'rangeAny'         => _x( 'All orders, no limit.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s minimum incl. unit */
						'rangeMin'         => _x( 'Orders with at least %s.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s maximum incl. unit */
						'rangeMax'         => _x( 'Orders with at most %s.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: 1: minimum 2: maximum incl. unit */
						'rangeBetween'     => _x( 'Orders with %1$s to %2$s.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s list of steps */
						'requires'         => _x( 'Requires %s (added automatically).', 'shipments', 'shiptastic-for-woocommerce' ),
						'modes'            => array(
							'background'  => _x( 'Automatically', 'shipments', 'shiptastic-for-woocommerce' ),
							'interactive' => _x( 'Interactive', 'shipments', 'shiptastic-for-woocommerce' ),
						),
						'modeHints'        => array(
							'background'  => _x( 'Automatically', 'shipments', 'shiptastic-for-woocommerce' ),
							'interactive' => _x( 'Interactive', 'shipments', 'shiptastic-for-woocommerce' ),
						),
						'proMode'          => _x( 'Available with Shiptastic Pro', 'shipments', 'shiptastic-for-woocommerce' ),
						// Tooltips of the mode badges.
						'modeDescriptions' => array(
							'background'  => _x( 'Runs automatically, without user interaction.', 'shipments', 'shiptastic-for-woocommerce' ),
							'interactive' => _x( 'Staff completes this step within the app.', 'shipments', 'shiptastic-for-woocommerce' ),
						),
					),
					'orderDetails'      => array(
						'saved'          => _x( 'Address saved.', 'shipments', 'shiptastic-for-woocommerce' ),
						'discardChanges' => _x( 'Discard your changes to the address?', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s list of fields */
						'required'       => _x( 'Please fill in: %s', 'shipments', 'shiptastic-for-woocommerce' ),
						'emailLabel'     => _x( 'Email', 'shipments', 'shiptastic-for-woocommerce' ),
						'selectOption'   => _x( 'Select an option…', 'shipments', 'shiptastic-for-woocommerce' ),
						'statuses'       => array_combine(
							array_map(
								function ( $status ) {
									return 'wc-' === substr( $status, 0, 3 ) ? substr( $status, 3 ) : $status;
								},
								array_keys( wc_get_order_statuses() )
							),
							array_values( wc_get_order_statuses() )
						),
					),
					// Runs (e.g. the report of a finished interactive run with files).
					// Steps of run level phases (start of batch, end of run).
					'runSteps'          => array(
						'status'  => array(
							'pending' => _x( 'Pending', 'shipments-run-step', 'shiptastic-for-woocommerce' ),
							'done'    => _x( 'Done', 'shipments-run-step', 'shiptastic-for-woocommerce' ),
							'error'   => _x( 'Failed', 'shipments-run-step', 'shiptastic-for-woocommerce' ),
							'skipped' => _x( 'Skipped', 'shipments-run-step', 'shiptastic-for-woocommerce' ),
						),
						/* translators: %d batch number */
						'batch'   => _x( 'Start of batch %d', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %d number of orders */
						'orders'  => array( _nx( '%d order', '%d orders', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d order', '%d orders', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
						/* translators: %s step title */
						'failed'  => _x( '%s failed (start of batch):', 'shipments', 'shiptastic-for-woocommerce' ),
						'resumed' => _x( 'The orders of this batch continue.', 'shipments', 'shiptastic-for-woocommerce' ),
					),
					'handovers'         => array(
						/* translators: %d number of shipments */
						'shipments'  => array( _nx( '%d shipment', '%d shipments', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d shipment', '%d shipments', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
						'notClosed'  => _x( 'Not closed yet', 'shipments', 'shiptastic-for-woocommerce' ),
						'booked'     => _x( 'Pickup booked', 'shipments', 'shiptastic-for-woocommerce' ),
						'cancelled'  => _x( 'Pickup cancelled', 'shipments', 'shiptastic-for-woocommerce' ),
						'closed'     => _x( 'Handover closed', 'shipments', 'shiptastic-for-woocommerce' ),
						'confirm'    => _x( 'Cancel the booked pickup? The carrier will not collect the parcels.', 'shipments', 'shiptastic-for-woocommerce' ),
						'sharedOne'  => _x( 'Cancel the booked pickup? It is shared with another handover and is cancelled for it as well.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %d number of other handovers */
						'sharedMany' => _x( 'Cancel the booked pickup? It is shared with %d other handovers and is cancelled for them as well.', 'shipments', 'shiptastic-for-woocommerce' ),
					),
					'receiving'         => array(
						/* translators: %s unit or item, e.g. Unit 1 of Running Shoe */
						'decisionFor'        => _x( 'Decision for %s', 'shipments-receiving', 'shiptastic-for-woocommerce' ),
						/* translators: %s unit or item, e.g. Unit 1 of Running Shoe */
						'deductionFor'       => _x( 'Deduction for %s', 'shipments-receiving', 'shiptastic-for-woocommerce' ),
						/* translators: 1: unit, e.g. Unit 1 2: item name */
						'unitOf'             => _x( '%1$s of %2$s', 'shipments-receiving', 'shiptastic-for-woocommerce' ),
						'notPartOfReturn'    => _x( 'Not part of the return', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %d number of shipments */
						'pending'            => array( _nx( '%d parcel checked on this device, waiting for the connection.', '%d parcels checked on this device, waiting for the connection.', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d parcel checked on this device, waiting for the connection.', '%d parcels checked on this device, waiting for the connection.', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
						'pendingShipment'    => _x( 'This parcel was checked on this device and is synced once online.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s scanned code */
						'offlineNotFound'    => _x( 'Not found on this device: %s. Check it once online.', 'shipments', 'shiptastic-for-woocommerce' ),
						'offlineUnavailable' => _x( 'This parcel is not stored on this device. Check it once online.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s shipment title */
						'savedOffline'       => _x( '%s saved on this device. It is synced once online.', 'shipments', 'shiptastic-for-woocommerce' ),
						'photoLimit'         => _x( 'No more photos can be stored on this device. Please upload them once online.', 'shipments', 'shiptastic-for-woocommerce' ),
						'offlineCheck'       => _x( 'Offline: the check is saved on this device and synced once online.', 'shipments', 'shiptastic-for-woocommerce' ),
						'offlineOther'       => _x( 'Offline: this needs the connection.', 'shipments', 'shiptastic-for-woocommerce' ),
						'notPartOfShipment'  => _x( 'Not part of the shipment', 'shipments', 'shiptastic-for-woocommerce' ),
						'empty'              => array(
							'arrived'  => _x( 'No parcels waiting to be checked. Parcels delivered by the carrier show up here.', 'shipments', 'shiptastic-for-woocommerce' ),
							'expected' => _x( 'No returns or inbound shipments expected.', 'shipments', 'shiptastic-for-woocommerce' ),
							'on_hold'  => _x( 'No shipments on hold.', 'shipments', 'shiptastic-for-woocommerce' ),
						),
						/* translators: %s order number */
						'order'              => _x( 'Order #%s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s scanned code */
						'notFound'           => _x( 'No return or order found for "%s". Try the order number or the customer\'s name.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s reason, e.g. Damaged items */
						'holdReason'         => _x( 'On hold: %s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %d number of units */
						'expected'           => array( _nx( '%d expected', '%d expected', 1, 'shipments-receiving', 'shiptastic-for-woocommerce' ), _nx( '%d expected', '%d expected', 2, 'shipments-receiving', 'shiptastic-for-woocommerce' ) ),
						/* translators: %d number of units */
						'ok'                 => array( _nx( '%d OK', '%d OK', 1, 'shipments-receiving', 'shiptastic-for-woocommerce' ), _nx( '%d OK', '%d OK', 2, 'shipments-receiving', 'shiptastic-for-woocommerce' ) ),
						/* translators: %d number of units */
						'damaged'            => array( _nx( '%d damaged', '%d damaged', 1, 'shipments-receiving', 'shiptastic-for-woocommerce' ), _nx( '%d damaged', '%d damaged', 2, 'shipments-receiving', 'shiptastic-for-woocommerce' ) ),
						/* translators: %d number of units */
						'missing'            => array( _nx( '%d missing', '%d missing', 1, 'shipments-receiving', 'shiptastic-for-woocommerce' ), _nx( '%d missing', '%d missing', 2, 'shipments-receiving', 'shiptastic-for-woocommerce' ) ),
						'missingHint'        => _x( 'missing units stay open as a new expected return', 'shipments', 'shiptastic-for-woocommerce' ),
						'holdHint'           => _x( 'on hold, customer service decides', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s item name or scanned code */
						'unexpectedScan'     => _x( '%s is not part of this shipment: added as an unexpected item.', 'shipments', 'shiptastic-for-woocommerce' ),
						'checked'            => _x( 'Checked', 'shipments-receiving-action', 'shiptastic-for-woocommerce' ),
						/* translators: 1: number of units checked 2: number of units missing */
						'checkedRest'        => _x( 'Check %1$d, keep %2$d open', 'shipments-receiving-action', 'shiptastic-for-woocommerce' ),
						'noRefund'           => _x( 'No refund due', 'shipments', 'shiptastic-for-woocommerce' ),
						'autoRefund'         => _x( 'The refund is processed automatically in the background.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: 1: number of the unit 2: item name */
						'damagedUnit'        => _x( 'Damaged unit %1$d of %2$s', 'shipments', 'shiptastic-for-woocommerce' ),
						'saveDecision'       => _x( 'Save decision', 'shipments-receiving-action', 'shiptastic-for-woocommerce' ),
						'notReturned'        => _x( 'Mark these items as not returned? They are not refunded and returnable again.', 'shipments', 'shiptastic-for-woocommerce' ),
						'notReturnedYes'     => _x( 'Not returned', 'shipments-receiving-action', 'shiptastic-for-woocommerce' ),
						'notReturnedDone'    => _x( 'Marked as not returned.', 'shipments', 'shiptastic-for-woocommerce' ),
						'loading'            => _x( 'Loading…', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s item name */
						'missingMore'        => _x( 'One more missing unit of %s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s item name */
						'missingLess'        => _x( 'One missing unit less of %s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s item name */
						'missingDecision'    => _x( 'Missing units of %s', 'shipments', 'shiptastic-for-woocommerce' ),
						'nothingArrived'     => _x( 'nothing arrived, the return stays expected', 'shipments', 'shiptastic-for-woocommerce' ),
						'nothingNotReturned' => _x( 'the return is closed as not returned', 'shipments', 'shiptastic-for-woocommerce' ),
						'notReturnedHint'    => _x( 'missing units are not returned (no refund)', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s amount */
						'unitRefund'         => _x( 'Refund for this unit: %s', 'shipments', 'shiptastic-for-woocommerce' ),
						// Placeholder of amount fields in the shop's format (e.g. 0,00).
						'zeroPrice'          => wc_format_localized_price( wc_format_decimal( 0, wc_get_price_decimals() ) ),
						/* translators: %d number of the unit */
						'unit'               => _x( 'Unit %d', 'shipments-receiving', 'shiptastic-for-woocommerce' ),
						'decisionMissing'    => _x( 'Please decide on every damaged unit and unexpected item (incl. the number of the other order) or accept all.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s shipment title */
						'decisionRejected'   => _x( 'Rejected units: %s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s shipment title */
						'decisionExpected'   => _x( 'Still expected: %s', 'shipments', 'shiptastic-for-woocommerce' ),
						'discard'            => _x( 'Discard the counted items of this parcel?', 'shipments', 'shiptastic-for-woocommerce' ),
						'discardConfirm'     => _x( 'Discard', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: 1: shipment title 2: summary, e.g. 2 units restocked */
						'checkedToast'       => _x( '%1$s checked. %2$s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s item name */
						'okMore'             => _x( 'One more OK unit of %s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s item name */
						'okLess'             => _x( 'One OK unit less of %s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s item name */
						'damagedMore'        => _x( 'One more damaged unit of %s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s item name */
						'damagedLess'        => _x( 'One damaged unit less of %s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s item name */
						'alreadyComplete'    => _x( '%s is complete already: added as an unexpected item. Remove it below in case it was scanned twice.', 'shipments', 'shiptastic-for-woocommerce' ),
						'putOnHold'          => _x( 'Put on hold', 'shipments-receiving-action', 'shiptastic-for-woocommerce' ),
						'createReturn'       => _x( 'Create return', 'shipments-receiving-action', 'shiptastic-for-woocommerce' ),
						'refundNow'          => _x( 'Refund now', 'shipments-receiving-action', 'shiptastic-for-woocommerce' ),
						/* translators: %s amount */
						'refundAmount'       => _x( 'Refund %s', 'shipments-receiving-action', 'shiptastic-for-woocommerce' ),
						/* translators: %s payment method */
						'refundGateway'      => _x( 'Refunded automatically via %s.', 'shipments', 'shiptastic-for-woocommerce' ),
						'refundManual'       => _x( 'The payment method does not support automatic refunds: the refund is recorded, please pay it back manually.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s amount */
						'refunded'           => _x( '%s refunded (recorded).', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s amount */
						'refundedGateway'    => _x( '%s refunded to the customer.', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %d number of units */
						'restocked'          => array( _nx( '%d unit restocked', '%d units restocked', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d unit restocked', '%d units restocked', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
						/* translators: %d number of items */
						'notRestocked'       => array( _nx( '%d item not restocked (stock not managed or not reduced by the order)', '%d items not restocked (stock not managed or not reduced by the order)', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d item not restocked (stock not managed or not reduced by the order)', '%d items not restocked (stock not managed or not reduced by the order)', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
						/* translators: %s shipment title */
						'split'              => _x( 'Missing units stay expected: %s', 'shipments', 'shiptastic-for-woocommerce' ),
						'onHold'             => _x( 'On hold: shop managers decide, within the app or the order.', 'shipments', 'shiptastic-for-woocommerce' ),
						'done'               => _x( 'Done', 'shipments', 'shiptastic-for-woocommerce' ),
						'later'              => _x( 'Later', 'shipments', 'shiptastic-for-woocommerce' ),
						'cancel'             => _x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ),
						'error'              => _x( 'Something went wrong. Please try again.', 'shipments', 'shiptastic-for-woocommerce' ),
					),
					'runs'              => array(
						'listTitle'         => _x( 'History', 'shipments-runs', 'shiptastic-for-woocommerce' ),
						/* translators: %d shipment id */
						'shipment'          => _x( 'Shipment #%d', 'shipments', 'shiptastic-for-woocommerce' ),
						'moreRuns'          => _x( 'Show more', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s user name */
						'by'                => _x( 'by %s', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: 1: start date 2: end time */
						'period'            => _x( '%1$s – %2$s', 'shipments', 'shiptastic-for-woocommerce' ),
						'ordersTitle'       => _x( 'Orders', 'shipments', 'shiptastic-for-woocommerce' ),
						'noOrders'          => _x( 'No orders are recorded for this run.', 'shipments', 'shiptastic-for-woocommerce' ),
						'noTabOrders'       => _x( 'No orders.', 'shipments', 'shiptastic-for-woocommerce' ),
						'filesExpired'      => _x( 'The files of this run were removed after the retention period.', 'shipments', 'shiptastic-for-woocommerce' ),
						'backOverview'      => _x( 'Back to overview', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %s scope, e.g. a step title */
						'screenTitle'       => _x( 'Run: %s', 'shipments', 'shiptastic-for-woocommerce' ),
						'sessionTitle'      => _x( 'Session', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: 1: run number 2: start date and time */
						'runTitle'          => _x( 'Run #%1$d · %2$s', 'shipments', 'shiptastic-for-woocommerce' ),
						'startSession'      => _x( 'Start', 'shipments', 'shiptastic-for-woocommerce' ),
						'continueSession'   => _x( 'Continue', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %d number of files */
						'files'             => array( _nx( '%d file', '%d files', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d file', '%d files', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
						/* translators: 1: processed orders 2: total orders */
						'progress'          => _x( '%1$d of %2$d orders', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: 1: succeeded orders 2: failed orders */
						'counts'            => _x( '%1$d done, %2$d failed', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: 1: succeeded orders 2: failed orders 3: orders put back */
						'countsReleased'    => _x( '%1$d done, %2$d failed, %3$d put back', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %d number of orders put back */
						'putBack'           => _x( '%d put back', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: %d number of files */
						'exportFiles'       => array( _nx( '%d file created by the steps.', '%d files created by the steps.', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d file created by the steps.', '%d files created by the steps.', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
						/* translators: %d number of files */
						'exportFilesActive' => array( _nx( '%d file created so far, more are added while the run continues.', '%d files created so far, more are added while the run continues.', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d file created so far, more are added while the run continues.', '%d files created so far, more are added while the run continues.', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
						/* translators: %d number of errors */
						'errors'            => array( _nx( '%d error', '%d errors', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d error', '%d errors', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
						'status'            => array(
							'running'   => _x( 'Running', 'shipments-run-status', 'shiptastic-for-woocommerce' ),
							'paused'    => _x( 'Paused', 'shipments-run-status', 'shiptastic-for-woocommerce' ),
							'stopped'   => _x( 'Stopped on an error', 'shipments-run-status', 'shiptastic-for-woocommerce' ),
							'completed' => _x( 'Finished', 'shipments-run-status', 'shiptastic-for-woocommerce' ),
							'cancelled' => _x( 'Cancelled', 'shipments-run-status', 'shiptastic-for-woocommerce' ),
						),
						'modes'             => array(
							'interactive' => _x( 'Worked in the app', 'shipments', 'shiptastic-for-woocommerce' ),
							// Runs in the background (e.g. of Shiptastic Pro, which names its modes itself).
							'automation'  => _x( 'Automation', 'shipments', 'shiptastic-for-woocommerce' ),
						),
					),
					/* translators: 1: checked items 2: total items */
					'checklistProgress' => _x( '%1$d/%2$d items', 'shipments', 'shiptastic-for-woocommerce' ),
					'orderReloaded'     => _x( 'The order was changed in the meantime and has been reloaded.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s weight, e.g. 0.5 kg */
					'weightEach'        => _x( '%s each', 'shipments-weight', 'shiptastic-for-woocommerce' ),
					/* translators: 1: quantity 2: weight of one unit 3: total weight */
					'weightTimes'       => _x( '%1$s × %2$s = %3$s', 'shipments-weight', 'shiptastic-for-woocommerce' ),
					/* translators: %s list of items */
					'notPicked'         => _x( 'Not picked yet: %s', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s list of items */
					'notPacked'         => _x( 'Not packed yet: %s. Remove missing items from the shipment in case they are not available.', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %d number of orders */
					'openOrders'        => array( _nx( '%d order waiting', '%d orders waiting', 1, 'shipments', 'shiptastic-for-woocommerce' ), _nx( '%d order waiting', '%d orders waiting', 2, 'shipments', 'shiptastic-for-woocommerce' ) ),
					/* translators: 1: first item 2: last item 3: total */
					'queueRange'        => _x( '%1$d–%2$d of %3$d', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %d number of shipments */
					'shipmentsCount'    => _x( 'Shipments (%d)', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %d shipment number */
					'shipmentTitle'     => _x( 'Shipment %d', 'shipments', 'shiptastic-for-woocommerce' ),
					/* translators: %s weight incl. unit */
					'totalWeight'       => _x( 'Total weight incl. packaging: %s', 'shipments', 'shiptastic-for-woocommerce' ),
					'discardChanges'    => _x( 'Discard your changes to the shipments?', 'shipments', 'shiptastic-for-woocommerce' ),
					// Packaging suggestions
					'packaging'         => array(
						'suggested'         => _x( 'Suggested', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
						'none'              => _x( 'No packaging', 'shipments', 'shiptastic-for-woocommerce' ),
						/* translators: 1: packaging title 2: fill rate, e.g. 72 % */
						'option'            => _x( '%1$s · %2$s full', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
						/* translators: %s packaging title */
						'doesNotFit'        => _x( '%s (does not fit)', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
						/* translators: 1: packaging title 2: packaging title */
						'changed'           => _x( '%1$s no longer fits, changed to %2$s.', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
						'noneFits'          => _x( 'No packaging fits the items.', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
						'chooseManually'    => _x( 'No packaging fits the items. Please choose a packaging.', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
						/* translators: %s list of items */
						'tooLarge'          => _x( 'Item too large for all packaging: %s', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
						/* translators: %s list of items */
						'missingDimensions' => _x( 'Without dimensions (checked by weight only): %s', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
						'proposed'          => _x( 'Suggested shipments based on the packaging. Adjust them if needed and save.', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
					),
				),
			)
		);
	}

	/**
	 * @return array
	 */
	/**
	 * Tabs of the overview, in display order: handovers (last) only in case a provider supports them.
	 *
	 * @return string[]
	 */
	public static function get_overview_tabs() {
		$tabs = array( 'workflows', 'queue', 'receiving', 'runs' );

		if ( ! empty( \Vendidero\Shiptastic\Handovers\Helper::get_providers() ) ) {
			$tabs[] = 'handovers';
		}

		return apply_filters( 'woocommerce_shiptastic_fulfillment_app_overview_tabs', $tabs );
	}

	protected static function get_initial_state() {
		$workflows = array();
		$tabs      = self::get_overview_tabs();
		$tab       = self::get_route_param( 'tab' );

		foreach ( FulfillmentWorkflow::get_workflow_ids() as $workflow_id ) {
			$workflows[] = FulfillmentController::prepare_workflow( new Workflow( $workflow_id ) );
		}

		// Overview order: most orders waiting first, then the priority and the id (the stored order, see workflows.js sortWorkflows()).
		usort(
			$workflows,
			function ( $a, $b ) {
				if ( (int) $a['open_count'] !== (int) $b['open_count'] ) {
					return (int) $b['open_count'] - (int) $a['open_count'];
				}

				if ( (int) $a['priority'] !== (int) $b['priority'] ) {
					return (int) $b['priority'] - (int) $a['priority'];
				}

				return (int) $a['id'] - (int) $b['id'];
			}
		);

		return apply_filters(
			'woocommerce_shiptastic_fulfillment_app_state',
			array(
				// Deep links (run, workflow editor): a loading screen instead of the overview until the client opened them.
				'screen'            => self::get_route_param( 'run' ) ? 'loading' : 'overview',
				// Plain flag (getters are not available while rendering on the server): the loading view shows right away.
				'routeLoading'      => '' !== self::get_route_param( 'run' ),
				// Overview tabs (workflows, queue, handovers, runs), the current one follows the URL (&tab=).
				'overviewTabs'      => $tabs,
				'overviewTab'       => in_array( $tab, $tabs, true ) ? $tab : 'workflows',
				// Active interactive runs of the user (continued instead of started anew).
				'sessions'          => array_map(
					function ( $run ) {
						return array(
							'id'          => $run->get_id(),
							'workflow_id' => $run->workflow_id,
						);
					},
					Run::query(
						array(
							'user_id' => get_current_user_id(),
							'source'  => 'interactive',
							'status'  => array( 'running' ),
						)
					)
				),
				'workflows'         => $workflows,
				'counts'            => Queue::count_by_status(),
				'queue'             => array(
					'status'     => 'pending',
					'items'      => array(),
					'page'       => 1,
					'pages'      => 0,
					'total'      => 0,
					'perPage'    => 25,
					'loading'    => true,
					'workflowId' => 0,
				),
				'run'               => array(
					'workflowId' => 0,
					'items'      => array(),
					'total'      => 0,
					'done'       => 0,
					'exhausted'  => false,
					'skipped'    => array(),
					// Orders done offline, waiting for the outbox to be synced (outbox.js).
					'waiting'    => array(),
				),
				// Offline outbox (outbox.js): pending mutations, replay state, items which could not be synced.
				'sync'              => array(
					'pending'   => 0,
					'running'   => false,
					'authError' => false,
					'conflicts' => array(),
				),
				'currentKey'        => '',
				'showValidation'    => false,
				'stepListOpen'      => false,
				// Progress panel of the automatic steps (app.js actions.runAutomaticSteps()).
				'autoSteps'         => array(
					'active' => false,
					'paused' => false,
					'slow'   => false,
					'steps'  => array(),
				),
				// A failed step at the start of the current batch (run level): the batch's orders wait for retry/skip.
				'runStepError'      => array(
					'id'      => 0,
					'title'   => '',
					'message' => '',
				),
				// An automatic step handled interactively after it failed (key + error message).
				'manualStep'        => array(
					'key'     => '',
					'message' => '',
				),
				'workflowEditor'    => array(
					'open'    => '' !== self::get_route_param( 'workflow' ),
					'loading' => '' !== self::get_route_param( 'workflow' ),
					'saving'  => false,
					'dirty'   => false,
					'error'   => '',
					'limited' => new \stdClass(),
					'form'    => array(
						'id'      => 0,
						'title'   => '',
						'mode'    => 'interactive',
						'steps'   => array(),
						'filters' => Workflow::sanitize_filters( array() ),
					),
				),
				// Loaded on demand (workflow editor).
				// Labels of tags (including/excluding filters, autocomplete): value => label.
				'workflowTagLabels' => new \stdClass(),
				'workflowChoices'   => array(
					'loaded'    => false,
					'actions'   => array(),
					'locations' => array(),
					'providers' => array(),
					'methods'   => array(),
					'modes'     => array(),
				),
				// Loaded on demand (order details).
				'countries'         => array(),
				'orderDetails'      => array(
					'open'    => false,
					'loading' => false,
					'saving'  => false,
					'dirty'   => false,
					'error'   => '',
					'data'    => null,
					'form'    => new \stdClass(),
				),
				// Runs listed in the overview, the run shown on the report screen.
				'runs'              => array(),
				// Handovers of the overview (handovers.js): open ones and the ones closed today, the sheet booking a pickup/closing.
				'handovers'         => array(
					'enabled' => ! empty( \Vendidero\Shiptastic\Handovers\Helper::get_providers() ),
					'items'   => array(),
					'loading' => true,
					'notice'  => '',
					// The notice is an error (e.g. a failed cancellation).
					'error'   => false,
					// The handover asking to confirm the cancellation of its pickup.
					'confirm' => 0,
					'sheet'   => array(
						'open'   => false,
						'mode'   => '',
						'id'     => 0,
						'saving' => false,
						'error'  => '',
						'form'   => array(
							'date'         => '',
							'ready_time'   => '',
							'close_time'   => '',
							'location'     => '',
							'instructions' => '',
							'manifest'     => true,
						),
					),
				),
				// Receiving of the overview (receiving.js): incoming shipments, the search and the sheet checking a shipment.
				'receiving'         => array(
					'enabled'         => in_array( 'receiving', $tabs, true ),
					'loading'         => true,
					// Counts of the lists are shown once loaded.
					'loaded'          => false,
					// Shipments checked on this device, waiting for the connection (outbox).
					'pending'         => array(),
					'list'            => 'arrived',
					'lists'           => array(
						'arrived'  => array(),
						'expected' => array(),
						'on_hold'  => array(),
					),
					'code'            => '',
					'searching'       => false,
					'notice'          => '',
					'error'           => false,
					'results'         => array(),
					'order'           => null,
					'canRefund'       => \Vendidero\Shiptastic\Receiving::current_user_can_refund(),
					'canDecide'       => \Vendidero\Shiptastic\Receiving::current_user_can_decide(),
					'restockDefault'  => \Vendidero\Shiptastic\Receiving::restock_by_default(),
					// Missing units are split off within the app (still expected), not put on hold.
					'holdReasons'     => array_map(
						function ( $value, $label ) {
							return array(
								'value' => $value,
								'label' => $label,
							);
						},
						array_keys( array_diff_key( \Vendidero\Shiptastic\Receiving::get_hold_reasons(), array( 'missing' => '' ) ) ),
						array_values( array_diff_key( \Vendidero\Shiptastic\Receiving::get_hold_reasons(), array( 'missing' => '' ) ) )
					),
					'opening'         => 0,
					// Decisions while checking (admins/shop managers): per damaged unit and unexpected item.
					'decisionOptions' => array_map(
						function ( $type ) {
							$options = array();

							foreach ( \Vendidero\Shiptastic\Receiving::get_decision_options( $type ) as $value => $label ) {
								$options[] = array(
									'value' => $value,
									'label' => $label,
								);
							}

							return $options;
						},
						array(
							'damaged'    => 'damaged',
							'unexpected' => 'unexpected',
						)
					),
					// Deep links (&shipment=): rendered open (loading) so that a reload does not show the overview first.
					'sheet'           => array(
						'open'       => '' !== self::get_route_param( 'shipment' ),
						'mode'       => '' !== self::get_route_param( 'shipment' ) ? 'loading' : '',
						'shipment'   => array(
							'id'    => absint( self::get_route_param( 'shipment' ) ),
							'items' => array(),
							'check' => array( 'issues' => array() ),
						),
						'counts'     => new \stdClass(),
						'create'     => new \stdClass(),
						'unexpected' => array(),
						'photos'     => array(),
					),
				),
				'report'            => array(
					'run'           => null,
					'loading'       => false,
					// Orders processed within the run (GET runs/{id}/orders).
					'orders'        => array(),
					'ordersLoading' => false,
					// Order tab (completed, failed, released, claimed) and whether the user chose it.
					'tab'           => '',
					'tabChosen'     => false,
				),
				// Run history (overview): pagination.
				'runsPage'          => 1,
				'runsHasMore'       => false,
				// The history is loaded right after the app started (placeholder rows meanwhile).
				'runsLoading'       => true,
				'packaging'         => ShipmentLayout::get_packaging_data(),
				'providers'         => ShipmentLayout::get_provider_data(),
				'overlay'           => array(
					'open'      => false,
					'saving'    => false,
					'dirty'     => false,
					'activeKey' => '',
					'items'     => array(),
					'shipments' => array(),
					// Shipments proposed for items assigned for the first time (packaging suggestions).
					'proposed'  => false,
				),
				'view'              => new \stdClass(),
				'form'              => new \stdClass(),
				'busy'              => false,
				'online'            => true,
				'notice'            => array(
					'type'    => '',
					'message' => '',
				),
				// Labels created right now, offered for printing (key, title, url).
				'printLabels'       => array(),
				// Settings of the app which are not workflow specific (AppSettings), the settings sheet (managers).
				'appSettings'       => AppSettings::get(),
				'settingsSheet'     => array(
					'open'   => false,
					'saving' => false,
					'dirty'  => false,
					'error'  => '',
					'form'   => new \stdClass(),
				),
			)
		);
	}

	/**
	 * @return string The action templates, each shown while its action is the current step.
	 */
	protected static function get_action_templates() {
		$html = '';

		foreach ( ActionRegistry::get_all() as $name => $action ) {
			/**
			 * Filter to adjust the template (markup with Interactivity API directives) of a fulfillment action.
			 *
			 * @param string $template
			 * @param string $name
			 *
			 * @package Vendidero\Shiptastic
			 */
			$template = apply_filters( 'woocommerce_shiptastic_fulfillment_action_template', $action::get_template(), $name );

			// E.g. background-only actions.
			if ( empty( $template ) ) {
				continue;
			}

			$html .= sprintf(
				'<section class="stc-step stc-step-%1$s" data-wp-context=\'%2$s\' data-wp-bind--hidden="!state.isCurrentAction">%3$s</section>',
				esc_attr( $name ),
				wp_json_encode( array( 'action' => $name ) ),
				$template
			);
		}

		return $html;
	}

	public static function render_view( $view, $args = array() ) {
		$file = Package::get_path() . '/includes/admin/views/fulfillment/' . $view . '.php';

		if ( ! file_exists( $file ) ) {
			return '';
		}

		ob_start();
		extract( $args ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		include $file;

		return ob_get_clean();
	}

	public static function render() {
		if ( ! self::is_active() ) {
			return;
		}

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html_x( 'Sorry, you are not allowed to fulfill orders.', 'shipments', 'shiptastic-for-woocommerce' ), 403 );
		}

		self::register_modules();

		wp_interactivity_config( self::NAMESPACE, self::get_config() );
		wp_interactivity_state( self::NAMESPACE, self::get_initial_state() );

		$body = self::render_view( 'app', array( 'action_templates' => self::get_action_templates() ) );

		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
			<?php /* The browser UI (e.g. the status bar) blends with the light page header, like a native app. */ ?>
			<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
			<meta name="theme-color" content="#1c1c1e" media="(prefers-color-scheme: dark)">
			<meta name="color-scheme" content="light dark">
			<meta name="mobile-web-app-capable" content="yes">
			<meta name="apple-mobile-web-app-capable" content="yes">
			<meta name="apple-mobile-web-app-status-bar-style" content="default">
			<meta name="apple-mobile-web-app-title" content="<?php echo esc_attr_x( 'Fulfillment', 'shipments', 'shiptastic-for-woocommerce' ); ?>">
			<meta name="format-detection" content="telephone=no">
			<link rel="manifest" href="<?php echo esc_url( self::get_manifest_url() ); ?>">
			<?php if ( $touch_icon = self::get_icon_url( 180 ) ) : ?>
				<link rel="apple-touch-icon" href="<?php echo esc_url( $touch_icon ); ?>">
			<?php endif; ?>
			<title><?php echo esc_html_x( 'Fulfillment', 'shipments', 'shiptastic-for-woocommerce' ); ?></title>
			<?php $styles_path = Package::get_path( 'build/static/fulfillment-styles.css' ); ?>
			<?php /* Versioned by the file's modification time (like the modules): changed styles are never served from the cache. */ ?>
			<link rel="stylesheet" href="<?php echo esc_url( Package::get_assets_url( 'static/fulfillment-styles.css' ) . '?ver=' . Package::get_version() . ( file_exists( $styles_path ) ? '-' . filemtime( $styles_path ) : '' ) ); ?>" /><?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet ?>
			<?php do_action( 'woocommerce_shiptastic_fulfillment_head' ); ?>
		</head>
		<body class="stc-fulfillment">
			<?php echo wp_interactivity_process_directives( $body ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php do_action( 'woocommerce_shiptastic_fulfillment_print_footer_scripts' ); ?>
		</body>
		</html>
		<?php
		exit;
	}
}
