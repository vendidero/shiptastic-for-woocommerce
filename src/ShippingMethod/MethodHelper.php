<?php

namespace Vendidero\Shiptastic\ShippingMethod;

use Vendidero\Shiptastic\Extensions;
use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Packing\CartItem;
use Vendidero\Shiptastic\Packing\ItemList;
use Vendidero\Shiptastic\ShippingProvider\Helper;
use Vendidero\Shiptastic\Utilities\NumberUtil;

defined( 'ABSPATH' ) || exit;

class MethodHelper {

	protected static $provider_method_settings = null;

	protected static $methods = array();

	/**
	 * Registered shipping method (class) instances per shipping provider.
	 *
	 * @var ShippingMethod[]
	 */
	protected static $registered_methods = array();

	/**
	 * Provider-specific instance form field adjustments per (builtin) method.
	 *
	 * @var array
	 */
	protected static $builtin_method_form_field_titles = array();

	/**
	 * Whether shipping method settings have been saved (processed) during the current request.
	 *
	 * @var bool
	 */
	protected static $method_settings_saved = false;

	/**
	 * Hook in methods.
	 */
	public static function init() {
		// Use a high priority here to make sure we are hooking even after plugins such as flexible shipping
		add_filter( 'woocommerce_shipping_methods', array( __CLASS__, 'set_method_filters' ), 5000, 1 );
		add_filter( 'woocommerce_package_rates', array( __CLASS__, 'maybe_disable_rates' ), 300, 2 );

		add_filter( 'woocommerce_generate_shipping_provider_method_tabs_html', array( __CLASS__, 'render_method_tabs' ), 10, 4 );
		add_filter( 'woocommerce_generate_shipping_provider_method_zone_override_open_html', array( __CLASS__, 'render_zone_override' ), 10, 4 );
		add_filter( 'woocommerce_generate_shipping_provider_method_zone_override_close_html', array( __CLASS__, 'render_zone_override_close' ), 10, 4 );
		add_filter( 'woocommerce_generate_shipping_provider_method_tabs_open_html', array( __CLASS__, 'render_method_tab_content' ), 10, 4 );
		add_filter( 'woocommerce_generate_shipping_provider_method_tabs_close_html', array( __CLASS__, 'render_method_tab_content_close' ), 10, 4 );
		add_filter( 'woocommerce_generate_shipping_provider_method_configuration_sets_html', array( __CLASS__, 'render_method_configuration_sets' ), 10 );
		add_filter( 'woocommerce_generate_shipping_provider_method_lazy_settings_html', array( __CLASS__, 'render_method_lazy_settings' ), 10, 4 );
		add_filter( 'woocommerce_generate_shipping_provider_method_settings_loaded_html', array( __CLASS__, 'render_method_settings_loaded' ), 10, 4 );

		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'split_cart_packages' ), 1 );
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'register_cart_items_to_pack' ), 1000 );
		add_filter( 'woocommerce_shipping_methods', array( __CLASS__, 'register_shipping_methods' ) );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'set_shipping_order_meta_hidden' ) );

		add_filter( 'woocommerce_shipping_method_add_rate', array( __CLASS__, 'register_rate_meta' ), 1000, 3 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'maybe_complete_rest_method_settings' ), 10, 3 );
	}

	/**
	 * The WC REST API (shipping zone methods) reads a stored value for each instance form field. Settings added later
	 * (e.g. the settings added to built-in methods, headings which are never saved) are missing within settings
	 * stored before and lead to PHP warnings (undefined array key): complete the stored settings with the defaults.
	 *
	 * @param mixed           $response
	 * @param array           $handler
	 * @param WP_REST_Request $request
	 *
	 * @return mixed
	 */
	public static function maybe_complete_rest_method_settings( $response, $handler, $request ) {
		if ( ! preg_match( '#^/wc/v\d+/shipping/zones/(?P<zone_id>\d+)/methods#', $request->get_route(), $matches ) ) {
			return $response;
		}

		$zone = \WC_Shipping_Zones::get_zone( absint( $matches['zone_id'] ) );

		if ( ! $zone ) {
			return $response;
		}

		foreach ( $zone->get_shipping_methods() as $method ) {
			if ( ! $method->instance_id ) {
				continue;
			}

			$fields   = $method->get_instance_form_fields();
			$defaults = array_fill_keys( array_keys( $fields ), '' );

			foreach ( $fields as $key => $field ) {
				if ( isset( $field['default'] ) ) {
					$defaults[ $key ] = $field['default'];
				}
			}

			add_filter(
				'option_' . $method->get_instance_option_key(),
				function ( $value ) use ( $defaults ) {
					return is_array( $value ) ? array_merge( $defaults, $value ) : $value;
				}
			);
		}

		return $response;
	}

	public static function register_rate_meta( $rate, $args, $method ) {
		/**
		 * Store a map of cart items with their corresponding quantity
		 * to allow retrieving packages after checkout.
		 */
		if ( $args['package'] ) {
			$items_in_package = array();

			foreach ( $args['package']['contents'] as $cart_item_key => $item ) {
				if ( $product = $item['data'] ) {
					/**
					 * The same product may be contained in multiple cart items (e.g. different custom options).
					 */
					if ( ! isset( $items_in_package[ $product->get_id() ] ) ) {
						$items_in_package[ $product->get_id() ] = array(
							'quantity' => 0,
						);
					}

					$items_in_package[ $product->get_id() ]['quantity'] += $item['quantity'];
				}
			}

			$rate->add_meta_data( '_packaged_items', $items_in_package );

			/**
			 * Store the location the package is shipped from. Rate meta is copied to the order
			 * shipping item during checkout.
			 */
			if ( ! empty( $args['package']['location'] ) ) {
				$rate->add_meta_data( '_location', $args['package']['location'] );
			}
		}

		if ( $method = wc_stc_get_shipping_provider_method( $method ) ) {
			$rate->add_meta_data( '_shipping_provider', $method->get_shipping_provider() );

			/**
			 * Need to register shipping_provider rate meta without _ prefix to show in rates within block-based checkout.
			 */
			$rate->add_meta_data( 'shipping_provider', $method->get_shipping_provider() );
		}

		return $rate;
	}

	public static function maybe_disable_rates( $rates, $package ) {
		$provider_map     = array();
		$excluded_map     = array();
		$package_provider = isset( $package['shipping_provider'] ) ? $package['shipping_provider'] : false;

		foreach ( $rates as $rate_key => $rate ) {
			if ( is_a( $rate, 'WC_Shipping_Rate' ) ) {
				if ( $method = self::get_provider_method( $rate ) ) {
					if ( ! isset( $provider_map[ $method->get_shipping_provider() ] ) ) {
						$provider_map[ $method->get_shipping_provider() ] = array();
					}

					if ( $package_provider && $method->get_shipping_provider() !== $package_provider ) {
						if ( self::is_local_pickup_method( $method->get_id() ) && apply_filters( 'woocommerce_shiptastic_allow_local_pickup_for_separate_package', true, $package_provider, $method ) ) {
							continue;
						}

						unset( $rates[ $rate_key ] );
					} else {
						$provider_map[ $method->get_shipping_provider() ][] = $rate_key;

						if ( $method->is_builtin_method() ) {
							if ( $disable_if = $method->get_method()->get_disable_if_providers_available() ) {
								$excluded_map[ $rate_key ] = array(
									'provider'   => $method->get_shipping_provider(),
									'disable_if' => $disable_if,
								);
							}
						}
					}
				}
			}
		}

		foreach ( $excluded_map as $rate_key => $exclude ) {
			$has_intersect = array_intersect( $exclude['disable_if'], array_keys( $provider_map ) );

			if ( ! empty( $has_intersect ) && array_key_exists( $rate_key, $rates ) ) {
				unset( $rates[ $rate_key ] );

				$provider_map[ $exclude['provider'] ] = array_diff( $provider_map[ $exclude['provider'] ], array( $rate_key ) );

				if ( empty( $provider_map[ $exclude['provider'] ] ) ) {
					unset( $provider_map[ $exclude['provider'] ] );
				}
			}
		}

		return $rates;
	}

	public static function set_shipping_order_meta_hidden( $meta ) {
		$meta = array_merge(
			$meta,
			array(
				'_packed_items',
				'_packed_item_map',
				'_packaging_ids',
				'_rule_ids',
				'_packages',
			)
		);

		return $meta;
	}

	public static function register_shipping_methods( $methods ) {
		if ( ! Package::is_packing_supported() ) {
			return $methods;
		}

		$providers = Helper::instance()->get_selectable_shipping_providers();

		/**
		 * Load the (global) method settings for all providers within a single query.
		 */
		if ( function_exists( 'wp_prime_option_caches' ) && ! empty( $providers ) ) {
			$option_names = array();

			foreach ( $providers as $provider ) {
				$option_names[] = "woocommerce_shipping_provider_{$provider->get_name()}_settings";
			}

			wp_prime_option_caches( $option_names );
		}

		foreach ( $providers as $provider ) {
			$method_id = "shipping_provider_{$provider->get_name()}";

			/**
			 * The filter is applied every time WC loads its shipping methods. Re-use the method instance
			 * (used by WC to detect the method class name) as long as the provider instance does not change.
			 */
			$cache_key = $method_id . '_' . spl_object_hash( $provider );

			if ( ! array_key_exists( $cache_key, self::$registered_methods ) ) {
				self::$registered_methods[ $cache_key ] = new ShippingMethod( 0, $provider );
			}

			$methods[ $method_id ] = self::$registered_methods[ $cache_key ];
		}

		return $methods;
	}

	/**
	 * Splits cart packages based on locations (warehouse groups or ungrouped warehouses) and,
	 * within each location package, based on products shipped separately via a certain provider.
	 *
	 * Package keys: '' (default location), `{location}`, `{location}:{provider}` or `:{provider}`.
	 * Equal keys are merged across original packages.
	 *
	 * @param array $packages
	 *
	 * @return array
	 */
	public static function split_cart_packages( $packages ) {
		$new_packages = array();
		// Quantities allocated to warehouses by previous lines (e.g. variations sharing their parent's stock).
		$reserved = array();

		foreach ( $packages as $index => $package_details ) {
			// Warehouses ship to certain shipping zones: allocate against the package's destination.
			$zone_id = \Vendidero\Shiptastic\Warehouse\Allocation::get_zone_id( isset( $package_details['destination'] ) ? $package_details['destination'] : array() );

			foreach ( $package_details['contents'] as $content_key => $item ) {
				$product = $item['data'];

				if ( ! is_a( $product, 'WC_Product' ) ) {
					continue;
				} elseif ( ! $product->needs_shipping() ) {
					continue;
				}

				$s_product      = wc_shiptastic_get_product( $product );
				$quantity       = isset( $item['quantity'] ) ? $item['quantity'] : 1;
				$warehouse_name = \Vendidero\Shiptastic\Warehouse\Stock::with_reserved(
					$reserved,
					function () use ( $product, $quantity, $zone_id ) {
						return \Vendidero\Shiptastic\Warehouse\Allocation::get_warehouse_name( $product, $quantity, $zone_id );
					}
				);

				if ( $stock_product = \Vendidero\Shiptastic\Warehouse\Stock::get_stock_product( $product ) ) {
					$reserved[ $stock_product->get_id() ][ $warehouse_name ] = ( isset( $reserved[ $stock_product->get_id() ][ $warehouse_name ] ) ? $reserved[ $stock_product->get_id() ][ $warehouse_name ] : 0 ) + $quantity;
				}

				$location_name = \Vendidero\Shiptastic\Warehouse\Helper::get_location_name( $warehouse_name );

				/** This filter is documented in src/Warehouse/Helper.php */
				$location_name = apply_filters( 'woocommerce_shiptastic_product_location_name', $location_name, $s_product );
				$provider_name = $s_product->is_shipped_separately() ? $s_product->get_ship_separately_via() : '';
				$package_key   = self::get_cart_package_key( $location_name, $provider_name );

				if ( '' === $package_key ) {
					continue;
				}

				if ( ! isset( $new_packages[ $package_key ] ) ) {
					$new_packages[ $package_key ] = $package_details;

					$new_packages[ $package_key ]['contents']      = array();
					$new_packages[ $package_key ]['contents_cost'] = 0.0;
					$new_packages[ $package_key ]['location']      = $location_name;

					/**
					 * Coupons (e.g. free shipping) are not applied to packages shipped separately via a certain provider.
					 */
					if ( ! empty( $provider_name ) ) {
						$new_packages[ $package_key ]['shipping_provider'] = $provider_name;
						$new_packages[ $package_key ]['applied_coupons']   = array();
					}
				}

				$line_total = isset( $item['line_total'] ) ? (float) $item['line_total'] : 0.0;

				$new_packages[ $package_key ]['contents'][ $content_key ] = $item;
				$new_packages[ $package_key ]['contents_cost']           += $line_total;

				$packages[ $index ]['contents_cost'] -= $line_total;
				unset( $packages[ $index ]['contents'][ $content_key ] );

				if ( empty( $packages[ $index ]['contents'] ) ) {
					unset( $packages[ $index ] );
				}
			}
		}

		if ( ! empty( $new_packages ) ) {
			$packages = array_merge( $packages, array_values( $new_packages ) );
		}

		return $packages;
	}

	/**
	 * @param string $location_name
	 * @param string $provider_name
	 *
	 * @return string
	 */
	protected static function get_cart_package_key( $location_name, $provider_name = '' ) {
		$key = (string) $location_name;

		if ( ! empty( $provider_name ) ) {
			$key .= ':' . $provider_name;
		}

		return $key;
	}

	public static function register_cart_items_to_pack( $packages ) {
		if ( ! Package::is_packing_supported() || apply_filters( 'woocommerce_shiptastic_disable_cart_packing', false ) ) {
			return $packages;
		}

		$original_packages = $packages;
		$max_qty_to_pack   = \Vendidero\Shiptastic\Packing\Helper::get_max_qty_to_pack();

		$cart_data = array(
			'total'                        => 0.0,
			'subtotal'                     => 0.0,
			'weight'                       => 0.0,
			'volume'                       => 0.0,
			'products'                     => array(),
			'shipping_classes'             => array(),
			'has_missing_shipping_classes' => false,
			'has_calculated_totals'        => false,
			'item_count'                   => 0,
		);

		$package_subtotal = 0.0;
		$total_qty        = 0;
		$skip_packing     = false;

		foreach ( $packages as $index => $package_details ) {
			$package_data = array(
				'total'                             => 0.0,
				'subtotal'                          => 0.0,
				'weight'                            => 0.0,
				'volume'                            => 0.0,
				'products'                          => array(),
				'shipping_classes'                  => array(),
				'has_missing_shipping_classes'      => false,
				'item_count'                        => 0,
				'shipping_package_total'            => 0.0,
				'shipping_package_subtotal'         => 0.0,
				'shipping_package_weight'           => 0.0,
				'shipping_package_volume'           => 0.0,
				'shipping_package_products'         => array(),
				'shipping_package_shipping_classes' => array(),
				'shipping_package_has_missing_shipping_classes' => false,
				'shipping_package_item_count'       => 0,
			);

			$items = new ItemList();

			do_action( 'woocommerce_shiptastic_before_prepare_cart_contents' );

			foreach ( $package_details['contents'] as $content_key => $item ) {
				$item    = apply_filters( 'woocommerce_shiptastic_cart_item', $item, $content_key );
				$product = $item['data'];

				if ( ! is_a( $product, 'WC_Product' ) ) {
					continue;
				} elseif ( ! $product->needs_shipping() ) {
					continue;
				}

				$s_product = wc_shiptastic_get_product( $product );

				if ( isset( $item['line_total'] ) ) {
					$cart_data['has_calculated_totals'] = true;
				}

				$line_total    = (float) isset( $item['line_total'] ) ? $item['line_total'] : 0.0;
				$line_subtotal = (float) isset( $item['line_subtotal'] ) ? $item['line_subtotal'] : 0.0;

				if ( wc()->cart->display_prices_including_tax() ) {
					$line_total    += (float) isset( $item['line_tax'] ) ? $item['line_tax'] : 0.0;
					$line_subtotal += (float) isset( $item['line_subtotal_tax'] ) ? $item['line_subtotal_tax'] : 0.0;
				}

				$quantity   = (int) ceil( (float) $item['quantity'] );
				$total_qty += $quantity;

				if ( $total_qty > $max_qty_to_pack ) {
					$skip_packing = true;
					break 2;
				}

				$inner_boxes = \Vendidero\Shiptastic\Packing\InnerBoxes::get_cart_item_boxes( $item );

				if ( ! empty( $inner_boxes ) ) {
					$weight = 0.0;
					$volume = 0.0;

					foreach ( $inner_boxes as $inner_box ) {
						$weight += $inner_box['weight'] * $quantity;
						$volume += ( $inner_box['width'] * $inner_box['length'] * $inner_box['height'] ) * $quantity;
					}
				} else {
					$width  = ( empty( $s_product->get_shipping_width() ) ? 0 : (float) wc_format_decimal( $s_product->get_shipping_width() ) ) * $quantity;
					$length = ( empty( $s_product->get_shipping_length() ) ? 0 : (float) wc_format_decimal( $s_product->get_shipping_length() ) ) * $quantity;
					$height = ( empty( $s_product->get_shipping_height() ) ? 0 : (float) wc_format_decimal( $s_product->get_shipping_height() ) ) * $quantity;
					$weight = ( empty( $s_product->get_shipping_weight() ) ? 0 : (float) wc_format_decimal( $s_product->get_shipping_weight() ) ) * $quantity;
					$volume = ( $width * $length * $height );
				}

				$package_data['shipping_package_total']      += $line_total;
				$package_data['shipping_package_subtotal']   += $line_subtotal;
				$package_data['shipping_package_weight']     += $weight;
				$package_data['shipping_package_volume']     += $volume;
				$package_data['shipping_package_item_count'] += $quantity;

				if ( $product && ! array_key_exists( $product->get_id(), $package_data['shipping_package_products'] ) ) {
					$package_data['shipping_package_products'][ $product->get_id() ] = $product;

					if ( ! array_key_exists( $product->get_id(), $cart_data['products'] ) ) {
						$cart_data['products'][ $product->get_id() ] = $product;
					}

					if ( ! empty( $product->get_shipping_class_id() ) ) {
						$package_data['shipping_package_shipping_classes'][] = $product->get_shipping_class_id();
						$cart_data['shipping_classes'][]                     = $product->get_shipping_class_id();
					} else {
						$package_data['shipping_package_has_missing_shipping_classes'] = true;
						$cart_data['has_missing_shipping_classes']                     = true;
					}
				}

				$cart_data['total']      += $line_total;
				$cart_data['subtotal']   += $line_subtotal;
				$cart_data['weight']     += $weight;
				$cart_data['volume']     += $volume;
				$cart_data['item_count'] += $quantity;

				if ( ! empty( $inner_boxes ) ) {
					foreach ( $inner_boxes as $inner_box ) {
						$items->insert( new CartItem( $item, wc()->cart->display_prices_including_tax(), $inner_box ), $quantity );
					}
				} else {
					$cart_item = new CartItem( $item, wc()->cart->display_prices_including_tax() );
					$items->insert( $cart_item, $quantity );
				}
			}

			/**
			 * There can only exist one cart subtotal - most packages won't probably contain custom calculated cart subtotal.
			 */
			if ( isset( $package_details['cart_subtotal'] ) && 0 !== $package_details['cart_subtotal'] ) {
				$package_subtotal = (float) $package_details['cart_subtotal'];
			}

			$package_data['shipping_package_shipping_classes'] = array_unique( $package_data['shipping_package_shipping_classes'] );

			do_action( 'woocommerce_shiptastic_after_prepare_cart_contents' );

			$packages[ $index ]['items_to_pack'] = $items;
			$packages[ $index ]['package_data']  = $package_data;
		}

		/**
		 * Skip packing due to potential quantity overload.
		 */
		if ( $skip_packing ) {
			return $original_packages;
		}

		/**
		 * In case prices have already been calculated, maybe prefer the official
		 * Woo API for improved compatibility with extensions, e.g. unassembled, individually priced bundled items.
		 *
		 * This may cause problems with plugins that add additional carts and calculate shipping (e.g. Subscriptions) based on these separate carts
		 * as Woo does not pass the current $cart object to the filter used here. Within the shipping package data there is unfortunately
		 * no item total amount (incl taxes) available.
		 */
		if ( 0.0 !== $package_subtotal && apply_filters( 'shiptastic_prefer_cart_totals_over_cart_item_totals', false, $packages ) ) {
			$cart  = WC()->cart;
			$total = (float) $cart->get_cart_contents_total();

			if ( $cart->display_prices_including_tax() ) {
				$total += (float) $cart->get_cart_contents_tax();
			}

			$cart_data['total']    = NumberUtil::round_to_precision( $total ); // item total after discounts
			$cart_data['subtotal'] = NumberUtil::round_to_precision( (float) $package_subtotal ); // item total before discounts
		}

		$cart_data['shipping_classes'] = array_unique( $cart_data['shipping_classes'] );

		foreach ( $packages as $index => $package ) {
			$package_data                       = array_merge( (array) $package['package_data'], $cart_data );
			$packages[ $index ]['package_data'] = $package_data;
		}

		return $packages;
	}

	public static function render_method_configuration_sets() {
		return '';
	}

	public static function set_method_filters( $methods ) {
		foreach ( $methods as $method => $class ) {
			if ( self::method_is_excluded( $method ) ) {
				continue;
			}

			/**
			 * Update during save
			 */
			add_filter( 'woocommerce_shipping_' . $method . '_instance_settings_values', array( __CLASS__, 'filter_method_settings' ), 10, 2 );
			/**
			 * Register additional setting fields by injecting the instance form fields once.
			 *
			 * @note: We inject the method settings only once as using the woocommerce_shipping_instance_form_fields_{method_id} has performance
			 * implications (e.g. the WC_Shipping_Method::get_instance_form_fields() is called on every option retrieval).
			 */
			add_filter( 'woocommerce_shipping_' . $method . '_instance_option', array( __CLASS__, 'inject_method_instance_settings' ), 10, 3 );
			add_filter(
				'woocommerce_shipping_instance_form_fields_' . $method,
				function ( $p_settings ) use ( $method ) {
					$p_settings = self::add_method_settings( $p_settings );

					if ( isset( $p_settings['label_configuration_set_shipping_provider_title'] ) && self::is_builtin_method( $method ) ) {
						if ( ! array_key_exists( $method, self::$builtin_method_form_field_titles ) ) {
							self::$builtin_method_form_field_titles[ $method ] = false;

							if ( $provider_method = MethodHelper::get_provider_method( $method ) ) {
								if ( $provider = $provider_method->get_shipping_provider_instance() ) {
									self::$builtin_method_form_field_titles[ $method ] = array(
										'title'       => _x( 'Additional Settings', 'shipments', 'shiptastic-for-woocommerce' ),
										'description' => sprintf( _x( 'Adjust additional settings and configure %s labels.', 'shipments', 'shiptastic-for-woocommerce' ), $provider->get_title() ),
									);
								}
							}
						}

						if ( $titles = self::$builtin_method_form_field_titles[ $method ] ) {
							$p_settings['label_configuration_set_shipping_provider_title'] = array_merge( $p_settings['label_configuration_set_shipping_provider_title'], $titles );
						}
					}

					return $p_settings;
				},
				10,
				1
			);

			/**
			 * Lazy-load option values
			 */
			add_filter( 'woocommerce_shipping_' . $method . '_instance_option', array( __CLASS__, 'filter_method_option_value' ), 10, 3 );

			/**
			 * Use this filter as a backup to support plugins like Flexible Shipping which may override methods
			 */
			add_filter( 'woocommerce_settings_api_form_fields_' . $method, array( __CLASS__, 'add_method_settings' ), 10, 1 );
		}

		$wc = wc();

		/**
		 * Prevent undefined index notices during REST API calls.
		 *
		 * @see WC_REST_Shipping_Zone_Methods_V2_Controller::get_settings()
		 */
		if ( is_callable( array( $wc, 'is_rest_api_request' ) ) && $wc->is_rest_api_request() ) {
			$is_shipping_endpoint = isset( $_SERVER['REQUEST_URI'] ) ? false !== strpos( wp_unslash( $_SERVER['REQUEST_URI'] ), 'shipping/zones' ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			if ( $is_shipping_endpoint ) {
				add_filter(
					'pre_option',
					function ( $pre, $option, $default_value ) {
						if ( strstr( $option, 'woocommerce_' ) && '_settings' === substr( $option, -9 ) ) {
							$option_clean = explode( '_', substr( $option, 0, -9 ) );
							$last_part    = $option_clean[ count( $option_clean ) - 1 ];

							/**
							 * Do only filter settings for shipping methods with an instance
							 */
							if ( absint( $last_part ) > 0 && ! strstr( $option, '_shipping_provider_' ) ) {
								add_filter(
									"option_{$option}",
									function ( $option_value, $option_name ) {
										if ( is_array( $option_value ) ) {
											foreach ( self::get_method_settings() as $setting_id => $setting ) {
												if ( ! array_key_exists( $setting_id, $option_value ) ) {
													$option_value[ $setting_id ] = '';
												}
											}
										}

										return $option_value;
									},
									9999,
									2
								);
							}
						}

						return $pre;
					},
					9999,
					3
				);
			}
		}

		return $methods;
	}

	/**
	 * @param \WC_Shipping_Method|string|integer $method
	 *
	 * @return ProviderMethod|false
	 */
	public static function get_provider_method( $maybe_method ) {
		$original_id = $maybe_method;
		$method      = false;
		$method_id   = '';
		$instance_id = 0;

		if ( is_a( $original_id, 'WC_Shipping_Rate' ) ) {
			$instance_id = $original_id->get_instance_id();
			$method_id   = $original_id->get_method_id();
		} elseif ( is_a( $original_id, 'WC_Shipping_Method' ) ) {
			$instance_id = $original_id->get_instance_id();
			$method_id   = $original_id->id;
			$method      = $original_id;
		} elseif ( ! is_numeric( $original_id ) && is_string( $original_id ) ) {
			if ( strpos( $original_id, ':' ) !== false ) {
				$expl        = explode( ':', $original_id );
				$instance_id = ( ( ! empty( $expl ) && count( $expl ) > 1 ) ? (int) $expl[1] : 0 );
				$method_id   = ( ! empty( $expl ) ) ? $expl[0] : $original_id;
			} else {
				/**
				 * Plugins like Flexible Shipping use underscores to separate instance ids.
				 * Example: flexible_shipping_4_1. In this case, 4 ist the instance id.
				 * method_id: flexible_shipping
				 * instance_id: 4
				 *
				 * On the other hand legacy shipping methods may be string only, e.g. an instance id might not exist.
				 * Example: local_pickup_plus
				 * method: local_pickup_plus
				 * instance_id: 0
				 */
				$expl      = explode( '_', $original_id );
				$numbers   = array_values( array_filter( $expl, 'is_numeric' ) );
				$method_id = rtrim( preg_replace( '/[0-9]+/', '', $original_id ), '_' );

				if ( ! empty( $numbers ) ) {
					$instance_id = absint( $numbers[0] );
				} else {
					$instance_id = 0;
				}
			}
		} elseif ( is_numeric( $original_id ) ) {
			$instance_id = absint( $original_id );
		}

		$method_key = $method_id . '_' . $instance_id;

		if ( array_key_exists( $method_key, self::$methods ) ) {
			return self::$methods[ $method_key ];
		} else {
			if ( ! is_a( $method, 'WC_Shipping_Method' ) && ! empty( $instance_id ) ) {
				// Make sure shipping zones are loaded
				include_once WC_ABSPATH . 'includes/class-wc-shipping-zones.php';

				$method = \WC_Shipping_Zones::get_shipping_method( $instance_id );
			}

			/**
			 * Fallback for legacy shipping methods that do not support instance ids.
			 */
			if ( ! $method && empty( $instance_id ) && ! empty( $method_id ) ) {
				$shipping_methods = WC()->shipping()->get_shipping_methods();

				if ( array_key_exists( $method_id, $shipping_methods ) ) {
					$method = $shipping_methods[ $method_id ];
				}
			}

			if ( ! is_a( $method, 'WC_Shipping_Method' ) ) {
				self::$methods[ $method_key ] = new ProviderMethodPlaceholder(
					array(
						'id'          => $method_id,
						'instance_id' => $instance_id,
					)
				);
			} else {
				self::$methods[ $method_key ] = new ProviderMethod( $method );
			}
		}

		return self::$methods[ $method_key ];
	}

	public static function is_builtin_method( $method ) {
		return 'shipping_provider_' === substr( $method, 0, 18 ) ? true : false;
	}

	public static function get_local_pickup_methods() {
		/**
		 * Filters which shipping methods are considered local pickup method
		 * which by default do not require shipment.
		 *
		 * @param string[] $pickup_methods Array of local pickup shipping method ids.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_local_pickup_shipping_methods', array( 'local_pickup', 'pickup_location', 'legacy_local_pickup' ) );
	}

	public static function is_local_pickup_method( $method_id ) {
		return in_array( $method_id, self::get_local_pickup_methods(), true );
	}

	public static function method_is_excluded( $method ) {
		$is_excluded = false;
		$excluded    = apply_filters( 'woocommerce_shiptastic_get_methods_excluded_from_provider_settings', array_merge( array( 'pr_dhl_paket', 'flexible_shipping_info', 'flexible_shipping_ups' ), self::get_local_pickup_methods() ) );

		if ( in_array( $method, $excluded, true ) ) {
			$is_excluded = true;
		}

		return apply_filters( 'woocommerce_shiptastic_shipping_method_is_excluded_from_provider_settings', $is_excluded, $method );
	}

	public static function validate_method_zone_override( $value ) {
		return ! is_null( $value ) ? 'yes' : 'no';
	}

	/**
	 * @param mixed $value
	 * @param mixed $setting_id
	 * @param \WC_Shipping_Method $method
	 *
	 * @return mixed
	 */
	public static function filter_method_option_value( $value, $setting_id, $method ) {
		$shipping_method = self::get_provider_method( $method );

		if ( $shipping_method->is_builtin_method() && 'shipping_provider' === $setting_id ) {
			$value = $shipping_method->get_shipping_provider();
		}

		if ( $shipping_method->is_configuration_set_setting( $setting_id ) ) {
			if ( $configuration_set = $shipping_method->get_configuration_set( $setting_id ) ) {
				$suffix = $shipping_method->get_configuration_setting_suffix( $setting_id );

				if ( 'override' === $suffix ) {
					return 'yes';
				} else {
					return $configuration_set->has_setting( $setting_id ) ? $configuration_set->get_setting( $setting_id ) : $value;
				}
			}
		}

		return $value;
	}

	/**
	 * @param array $p_settings
	 * @param \WC_Shipping_Method $shipping_method
	 *
	 * @return array
	 */
	public static function filter_method_settings( $p_settings, $shipping_method ) {
		$shipping_provider = isset( $p_settings['shipping_provider'] ) ? $p_settings['shipping_provider'] : '';
		$return_costs      = isset( $p_settings['return_costs'] ) ? $p_settings['return_costs'] : '';
		$method            = self::get_provider_method( $shipping_method );

		/**
		 * Provider settings are lazy-loaded within the shipping method modal. In case the modal was submitted
		 * before the provider settings have been loaded, the posted data does not contain these settings.
		 * Do not update configuration sets in that case to prevent resetting them.
		 */
		$update_configuration_sets = true;

		if ( doing_action( 'wp_ajax_woocommerce_shipping_zone_methods_save_settings' ) && is_callable( array( $shipping_method, 'get_post_data' ) ) && is_callable( array( $shipping_method, 'get_field_key' ) ) ) {
			$post_data = (array) $shipping_method->get_post_data();

			if ( ! isset( $post_data[ $shipping_method->get_field_key( 'shipping_provider_settings_loaded' ) ] ) ) {
				$update_configuration_sets = false;
			}
		}

		unset( $p_settings['shipping_provider_settings_loaded'], $p_settings['shipping_provider_lazy_settings'] );

		$method->set_shipping_provider( $shipping_provider );
		$method->set_return_costs( $return_costs );

		foreach ( $p_settings as $setting_id => $setting_val ) {
			if ( 'configuration_sets' === $setting_id ) {
				unset( $p_settings[ $setting_id ] );
			} elseif ( $method->is_configuration_set_setting( $setting_id ) ) {
				$args = $method->get_configuration_set_args_by_id( $setting_id );

				if ( $update_configuration_sets && ! empty( $args['shipping_provider_name'] ) && $args['shipping_provider_name'] === $method->get_shipping_provider() ) {
					if ( 'override' === $args['setting_name'] ) {
						if ( wc_string_to_bool( $setting_val ) ) {
							if ( $config_set = $method->get_or_create_configuration_set( $args ) ) {
								$config_set->update_setting( $setting_id, $setting_val );
							}
						} else {
							$method->reset_configuration_sets( $args );
						}
					} elseif ( $config_set = $method->get_configuration_set( $args ) ) {
						$config_set->update_setting( $setting_id, $setting_val );
					}
				}

				unset( $p_settings[ $setting_id ] );
			}
		}

		$p_settings['configuration_sets'] = $method->get_configuration_sets();

		/**
		 * Force reloading instance default settings to prevent cached values
		 */
		$shipping_method->instance_settings = array();

		self::$method_settings_saved = true;

		return $p_settings;
	}

	public static function inject_method_instance_settings( $value, $key, $method ) {
		if ( ! empty( $method->instance_form_fields ) ) {
			if ( ! isset( $method->instance_form_fields['shipping_provider'] ) ) {
				$method->instance_form_fields = array_merge( $method->instance_form_fields, self::get_method_settings() );
			}
		}

		return $value;
	}

	public static function add_method_settings( $p_settings ) {
		if ( ! empty( $p_settings ) && ! isset( $p_settings['shipping_provider'] ) ) {
			$shipping_provider_settings = self::get_method_settings();
			$p_settings                 = array_merge( $p_settings, $shipping_provider_settings );
		}

		return $p_settings;
	}

	/**
	 * Determines which provider-specific method settings to load:
	 *
	 * - all: Load all provider settings, e.g. while saving settings or rendering legacy method settings pages.
	 * - lazy: Load a placeholder only. Provider settings are lazy-loaded via AJAX when opening the shipping method modal.
	 *         This prevents rendering (large) provider settings for each method, e.g. while listing shipping zones.
	 * - none: Do not load provider settings.
	 *
	 * @return string
	 */
	protected static function get_method_settings_load_mode() {
		$mode = 'none';

		if ( doing_action( 'wp_ajax_woocommerce_stc_get_shipping_method_provider_settings' ) ) {
			$mode = 'all';
		} elseif ( doing_action( 'wp_ajax_woocommerce_shipping_zone_methods_save_settings' ) ) {
			/**
			 * Load all settings to process (validate) the posted data. Afterward, the (re-rendered)
			 * shipping methods returned to the modal only need to include the placeholder.
			 */
			$mode = self::$method_settings_saved ? 'lazy' : 'all';
		} elseif (
			doing_action( 'wp_ajax_woocommerce_shipping_zone_add_method' ) ||
			doing_action( 'wp_ajax_woocommerce_shipping_zone_remove_method' ) ||
			doing_action( 'wp_ajax_woocommerce_shipping_zone_methods_save_changes' )
		) {
			$mode = 'lazy';
		} else {
			$screen          = function_exists( 'get_current_screen' ) ? get_current_screen() : false;
			$is_shipping_tab = isset( $_GET['tab'] ) && 'shipping' === wc_clean( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			if ( $screen && isset( $screen->id ) && 'woocommerce_page_wc-settings' === $screen->id && $is_shipping_tab ) {
				/**
				 * Legacy method settings (e.g. methods not supporting instances) are rendered within a separate
				 * section (or instance) page instead of a modal.
				 */
				if ( isset( $_GET['section'] ) || isset( $_GET['instance_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$mode = 'all';
				} else {
					$mode = 'lazy';
				}
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipping_provider_method_settings_load_mode', $mode );
	}

	/**
	 * Returns the provider-specific settings HTML (which is lazy-loaded within the shipping method modal) for a certain method.
	 *
	 * @param \WC_Shipping_Method $shipping_method
	 *
	 * @return string
	 */
	public static function get_method_provider_settings_html( $shipping_method ) {
		$provider_settings = array_diff_key( self::get_method_settings( 'all' ), self::get_method_settings( 'lazy' ) );

		if ( empty( $provider_settings ) ) {
			return '';
		}

		// Make sure the method has its instance settings including provider settings loaded.
		$shipping_method->get_instance_form_fields();

		return '<table class="form-table">' . $shipping_method->generate_settings_html( $provider_settings, false ) . '</table>';
	}

	public static function render_method_lazy_settings( $html, $key, $setting, $method ) {
		$instance_id = isset( $method->instance_id ) ? absint( $method->instance_id ) : 0;

		return '</table><div class="wc-stc-shipping-provider-method-lazy-settings" data-instance-id="' . esc_attr( $instance_id ) . '"><p class="wc-stc-shipping-provider-method-lazy-settings-loading"><span class="spinner is-active" style="float: none; margin: 0 5px 0 0;"></span>' . esc_html_x( 'Loading service provider settings…', 'shipments', 'shiptastic-for-woocommerce' ) . '</p></div><table class="form-table">';
	}

	/**
	 * Marks the posted data as containing the (lazy-loaded) provider settings.
	 */
	public static function render_method_settings_loaded( $html, $key, $setting, $method ) {
		return '</table><input type="hidden" name="' . esc_attr( $method->get_field_key( $key ) ) . '" value="yes" /><table class="form-table">';
	}

	/**
	 * @param bool|string $load_mode Pass true to force loading all settings or a specific load mode (all, lazy, none).
	 *
	 * @return array
	 */
	public static function get_method_settings( $load_mode = false ) {
		if ( true === $load_mode ) {
			$load_mode = 'all';
		} elseif ( ! in_array( $load_mode, array( 'all', 'lazy', 'none' ), true ) ) {
			$load_mode = self::get_method_settings_load_mode();
		}

		$load_all_settings = 'all' === $load_mode;
		$method_settings   = array(
			'label_configuration_set_shipping_provider_title' => array(
				'title'       => _x( 'Service Provider Settings', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'        => 'title',
				'id'          => 'label_configuration_set_shipping_provider_title',
				'default'     => '',
				'description' => _x( 'Adjust shipping service provider settings used for managing shipments.', 'shipments', 'shiptastic-for-woocommerce' ),
			),
			'shipping_provider'  => array(
				'title'       => _x( 'Shipping Service Provider', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'        => 'select',
				/**
				 * Filter to adjust default shipping provider pre-selected within shipping provider method settings.
				 *
				 * @param string $provider_name The shipping provider name e.g. dhl.
				 *
				 * @package Vendidero/Shiptastic
				 */
				'default'     => apply_filters( 'woocommerce_shiptastic_shipping_provider_method_default_provider', '' ),
				'options'     => wc_stc_get_shipping_provider_select(),
				'description' => _x( 'Choose a shipping service provider which will be selected by default for an eligible shipment.', 'shipments', 'shiptastic-for-woocommerce' ),
			),
			'return_costs'       => array(
				'title'       => _x( 'Return costs', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'        => 'text',
				'class'       => 'wc_input_decimal',
				'default'     => '',
				'description' => _x( 'Choose whether returns are subject to a fee for your customers. Leave empty to use the return costs configured for the shipping provider instead.', 'shipments', 'shiptastic-for-woocommerce' ),
			),
			'configuration_sets' => array(
				'title'   => '',
				'type'    => 'shipping_provider_method_configuration_sets',
				'default' => array(),
			),
		);

		if ( $load_all_settings ) {
			if ( is_null( self::$provider_method_settings ) ) {
				self::$provider_method_settings = array();

				$supported_zones = array_keys( wc_stc_get_shipping_label_zones() );

				foreach ( Helper::instance()->get_selectable_shipping_providers() as $provider => $provider_instance ) {
					$zone_settings           = $provider_instance->get_shipping_method_settings();
					$provider_tabs           = array();
					$provider_inner_settings = array();

					foreach ( $zone_settings as $zone => $shipment_type_settings ) {
						if ( ! in_array( $zone, $supported_zones, true ) ) {
							continue;
						}

						foreach ( $shipment_type_settings as $shipment_type => $settings ) {
							if ( ! isset( $provider_inner_settings[ $shipment_type ] ) ) {
								$provider_inner_settings[ $shipment_type ] = array();
							}

							$provider_inner_settings[ $shipment_type ]         = array_merge( $provider_inner_settings[ $shipment_type ], $settings );
							$provider_tabs[ $provider . '_' . $shipment_type ] = wc_stc_get_shipment_label_title( $shipment_type );
						}
					}

					if ( ! empty( $provider_inner_settings ) ) {
						$tabs_open_id = "label_config_set_tabs_{$provider}";

						self::$provider_method_settings = array_merge(
							self::$provider_method_settings,
							array(
								$tabs_open_id => array(
									'id'           => $tabs_open_id,
									'tabs'         => $provider_tabs,
									'type'         => 'shipping_provider_method_tabs',
									'default'      => '',
									'display_only' => true,
									'provider'     => $provider,
								),
							)
						);

						$count = 0;

						foreach ( $provider_inner_settings as $shipment_type => $settings ) {
							++$count;

							$tabs_open_id  = "label_config_set_tabs_{$provider}_{$shipment_type}_open";
							$tabs_close_id = "label_config_set_tabs_{$provider}_{$shipment_type}_close";

							self::$provider_method_settings = array_merge(
								self::$provider_method_settings,
								array(
									$tabs_open_id => array(
										'id'       => $tabs_open_id,
										'type'     => 'shipping_provider_method_tabs_open',
										'tab'      => $provider . '_' . $shipment_type,
										'default'  => '',
										'provider' => $provider,
										'active'   => 1 === $count ? true : false,
									),
								)
							);

							self::$provider_method_settings = array_merge( self::$provider_method_settings, $settings );

							self::$provider_method_settings = array_merge(
								self::$provider_method_settings,
								array(
									$tabs_close_id => array(
										'id'       => $tabs_close_id,
										'type'     => 'shipping_provider_method_tabs_close',
										'tab'      => $provider . '_' . $shipment_type,
										'default'  => '',
										'provider' => $provider,
									),
								)
							);
						}
					}
				}
			}

			$method_settings = array_merge(
				$method_settings,
				self::$provider_method_settings,
				array(
					'shipping_provider_settings_loaded' => array(
						'id'      => 'shipping_provider_settings_loaded',
						'type'    => 'shipping_provider_method_settings_loaded',
						'default' => '',
					),
				)
			);
		} elseif ( 'lazy' === $load_mode ) {
			$method_settings = array_merge(
				$method_settings,
				array(
					'shipping_provider_lazy_settings' => array(
						'id'      => 'shipping_provider_lazy_settings',
						'type'    => 'shipping_provider_method_lazy_settings',
						'default' => '',
					),
				)
			);
		}

		/**
		 * Append a stop title to make sure the table is closed within settings.
		 */
		$method_settings = array_merge(
			apply_filters( 'woocommerce_shiptastic_shipping_provider_method_admin_settings', $method_settings, $load_all_settings ),
			array(
				'label_configuration_set_shipping_provider_stop_title' => array(
					'title'   => '',
					'id'      => 'label_configuration_set_shipping_provider_stop_title',
					'type'    => 'title',
					'default' => '',
				),
			)
		);

		return $method_settings;
	}

	public static function render_method_tab_content_close( $html, $key, $value, $method ) {
		return '</table></div>';
	}

	public static function render_method_tab_content( $html, $key, $setting, $method ) {
		$setting = wp_parse_args(
			$setting,
			array(
				'active' => false,
				'id'     => '',
				'tab'    => '',
			)
		);

		return '</table><div class="wc-stc-shipping-provider-method-tab-content ' . ( $setting['active'] ? 'tab-content-active' : '' ) . '" id="' . esc_attr( $setting['id'] ) . '" data-tab="' . esc_attr( $setting['tab'] ) . '">';
	}

	public static function render_zone_override_close( $html, $key, $setting, $method ) {
		return '</table></div></div>';
	}

	public static function render_zone_override( $html, $key, $setting, $method ) {
		$setting     = wp_parse_args(
			$setting,
			array(
				'active'   => false,
				'id'       => '',
				'tab'      => '',
				'class'    => '',
				'disabled' => false,
				'desc_tip' => '',
				'css'      => '',
			)
		);
		$field_key   = $method->get_field_key( $key );
		$field_value = $method->get_option( $key );
		ob_start();
		?>
		</table>
		<div class="wc-stc-shipping-provider-override-wrapper">
		<div class="wc-stc-shipping-provider-override-title-wrapper">
			<h3 class="wc-settings-sub-title <?php echo esc_attr( $setting['class'] ); ?>"><?php echo wp_kses_post( $setting['title'] ); ?></h3>

			<p class="override-checkbox">
				<label for="<?php echo esc_attr( $field_key ); ?>">
					<input <?php disabled( $setting['disabled'], true ); ?> class="<?php echo esc_attr( $setting['class'] ); ?>" type="checkbox" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" style="<?php echo esc_attr( $setting['css'] ); ?>" value="1" <?php checked( $field_value, 'yes' ); ?> <?php echo $method->get_custom_attribute_html( $setting ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> />
					<?php echo wp_kses_post( _x( 'Override?', 'shipments', 'shiptastic-for-woocommerce' ) ); ?>
					<?php echo $method->get_tooltip_html( $setting ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
			</p>
		</div>
		<div class="wc-stc-shipping-provider-override-inner-wrapper <?php echo esc_attr( 'yes' === $field_value ? 'has-override' : '' ); ?>">
		<table class="form-table">
		<?php
		$html = ob_get_clean();

		return $html;
	}

	public static function render_method_tabs( $html, $key, $setting, $method ) {
		$setting = wp_parse_args(
			$setting,
			array(
				'id'       => '',
				'tabs'     => array(),
				'provider' => '',
			)
		);
		$count   = 0;
		ob_start();
		?>
		</table>
		<div class="wc-stc-shipping-provider-method-tabs <?php echo esc_attr( Extensions::compare_versions( Extensions::get_plugin_version( 'woocommerce' ), '9.9.0', '>=' ) ? 'provider-method-modern' : '' ); ?>" id="<?php echo esc_attr( $setting['id'] ); ?>" data-provider="<?php echo esc_attr( $setting['provider'] ); ?>">
			<nav class="nav-tab-wrapper woo-nav-tab-wrapper shipments-nav-tab-wrapper">
				<?php
				foreach ( $setting['tabs'] as $tab => $tab_title ) :
					++$count;
					?>
					<a class="nav-tab <?php echo 1 === $count ? esc_attr( 'nav-tab-active' ) : ''; ?>" href="#<?php echo esc_attr( $tab ); ?>" data-tab="<?php echo esc_attr( $tab ); ?>"><?php echo esc_html( $tab_title ); ?></a>
				<?php endforeach; ?>
			</nav>
		</div>
		<table>
		<?php
		$html = ob_get_clean();

		return $html;
	}
}
