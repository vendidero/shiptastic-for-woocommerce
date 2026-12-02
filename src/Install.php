<?php

namespace Vendidero\Shiptastic;

use Vendidero\Shiptastic\Admin\Tabs\Tabs;
use Vendidero\Shiptastic\Interfaces\ShippingProvider;
use Vendidero\Shiptastic\Labels\ConfigurationSetTrait;
use Vendidero\Shiptastic\ShippingMethod\MethodHelper;
use Vendidero\Shiptastic\ShippingProvider\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Main package class.
 */
class Install {

	public static function install() {
		$current_version    = get_option( 'woocommerce_shiptastic_version', null );
		$current_db_version = get_option( 'woocommerce_shiptastic_db_version', null );

		self::create_upload_dir();
		self::create_tables();
		self::create_default_options();
		self::create_autoloaded_options();
		self::maybe_create_return_reasons();
		self::maybe_insert_encryption_key();
		self::maybe_create_packaging();
		self::maybe_set_default_bank_account();
		self::update_providers();

		// Multi-warehouse products: default warehouse, warehouse groups removed, product warehouse entries.
		\Vendidero\Shiptastic\Warehouse\Migration::maybe_migrate();

		// Queue tags (workflow filters): fill them for the queued orders once.
		\Vendidero\Shiptastic\BulkFulfillments\QueueTags::maybe_backfill();

		if ( ! $current_version ) {
			self::maybe_sync_fulfillments();
		}

		if ( self::is_new_install() && ! Package::is_integration() ) {
			set_transient( '_wc_shiptastic_setup_wizard_redirect', 1, 60 * 60 );
		}

		if ( $current_db_version ) {
			self::update( $current_db_version );
		}

		update_option( 'woocommerce_shiptastic_version', Package::get_version() );
		update_option( 'woocommerce_shiptastic_db_version', Package::get_version() );

		/**
		 * Need to flush rewrite rules after registering custom endpoints
		 */
		if ( function_exists( 'WC' ) && WC()->query ) {
			add_filter( 'woocommerce_get_query_vars', array( 'Vendidero\Shiptastic\Package', 'register_endpoints' ), 10, 1 );

			WC()->query->init_query_vars();
			WC()->query->add_endpoints();

			do_action( 'woocommerce_flush_rewrite_rules' );
		}

		\Vendidero\Shiptastic\Tracking\Helper::setup_recurring_actions();

		do_action( 'shiptastic_installed' );
	}

	/**
	 * Is this a brand new Shiptastic install?
	 *
	 * @return boolean
	 */
	public static function is_new_install() {
		return is_null( get_option( 'woocommerce_shiptastic_version', null ) )
				|| (
					-1 === wc_get_page_id( 'returns' )
					&& 0 === array_sum( (array) wc_stc_get_shipment_counts( 'simple' ) )
				);
	}

	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			$hooks = array(
				'woocommerce_shiptastic_daily_cleanup',
				'woocommerce_shiptastic_shipments_tracking',
			);

			foreach ( $hooks as $hook ) {
				as_unschedule_all_actions( $hook );
			}
		}
	}

	private static function update_providers() {
		$providers = Helper::instance()->get_shipping_providers();

		foreach ( $providers as $provider ) {
			if ( ! $provider->is_activated() ) {
				continue;
			}

			$provider->update_settings_with_defaults();
			$provider->save();
		}
	}

	private static function update( $db_version ) {
		if ( version_compare( $db_version, '5.0.0', '<' ) ) {
			update_option( 'woocommerce_shiptastic_allow_customer_self_arranged_returns', 'no' );
		}

		if ( version_compare( $db_version, '5.1.7', '<' ) && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'woocommerce_shiptastic_shipments_tracking' );
		}
	}

	/**
	 * Seed the business bank account (account holder / IBAN / BIC) from the first
	 * WooCommerce BACS ("Direct bank transfer") account that has an IBAN, as a sane
	 * default. Runs on install/update, is idempotent and never overrides a bank
	 * account the merchant has already configured.
	 */
	protected static function maybe_set_default_bank_account() {
		$already_set = get_option( 'woocommerce_shiptastic_bank_account_iban', '' )
			|| get_option( 'woocommerce_shiptastic_bank_account_bic', '' )
			|| get_option( 'woocommerce_shiptastic_bank_account_holder', '' );

		if ( $already_set ) {
			return;
		}

		$accounts = get_option( 'woocommerce_bacs_accounts', array() );

		if ( empty( $accounts ) || ! is_array( $accounts ) ) {
			return;
		}

		foreach ( $accounts as $account ) {
			$iban = isset( $account['iban'] ) ? trim( (string) $account['iban'] ) : '';

			if ( '' === $iban ) {
				continue;
			}

			update_option( 'woocommerce_shiptastic_bank_account_iban', $iban );
			update_option( 'woocommerce_shiptastic_bank_account_bic', isset( $account['bic'] ) ? trim( (string) $account['bic'] ) : '' );
			update_option( 'woocommerce_shiptastic_bank_account_holder', isset( $account['account_name'] ) ? trim( (string) $account['account_name'] ) : '' );

			break;
		}
	}

	protected static function maybe_insert_encryption_key() {
		if ( ! SecretBox::has_valid_encryption_key() ) {
			SecretBox::maybe_insert_missing_key();
		}
	}

	protected static function create_default_options() {
		if ( ! class_exists( 'WC_Settings_Page' ) ) {
			include_once WC()->plugin_path() . '/includes/admin/settings/class-wc-settings-page.php';
		}

		$settings = false;

		if ( is_admin() ) {
			include_once WC()->plugin_path() . '/includes/admin/class-wc-admin-settings.php';

			foreach ( \WC_Admin_Settings::get_settings_pages() as $page ) {
				if ( is_a( $page, '\Vendidero\Shiptastic\Admin\Tabs\Tabs' ) ) {
					$settings = $page;
				}
			}
		}

		if ( ! $settings ) {
			$settings = new Tabs();
		}

		$options = $settings->get_settings_for_section_core( '' );

		foreach ( $options as $value ) {
			$value = wp_parse_args(
				$value,
				array(
					'id'           => '',
					'default'      => null,
					'skip_install' => false,
					'autoload'     => false,
				)
			);

			if ( $value['default'] && ! empty( $value['id'] ) && ! $value['skip_install'] ) {
				wp_cache_delete( $value['id'], 'options' );
				$autoload = (bool) $value['autoload'];

				add_option( $value['id'], $value['default'], '', ( $autoload ? 'yes' : 'no' ) );
			}
		}
	}

	/**
	 * Create options which are requested on (almost) every request as autoloaded options.
	 * Otherwise, non-existing options lead to a separate DB query per option and request.
	 */
	protected static function create_autoloaded_options() {
		$options = array(
			'woocommerce_shiptastic_packaging_reports_running' => array(),
			'woocommerce_shiptastic_enable_debug_mode' => 'no',
		);

		/**
		 * Email settings are loaded while registering emails. An empty settings array
		 * leads to the email defaults being used, same as for a non-existing option.
		 */
		foreach ( Emails::get_emails() as $email_id ) {
			$options[ "woocommerce_{$email_id}_settings" ] = array();
		}

		$autoloaded_options = wp_load_alloptions();

		foreach ( $options as $option_name => $default_value ) {
			$current_value = get_option( $option_name, null );

			/**
			 * Re-add existing options which are not yet autoloaded (e.g. stored by older versions) as autoloaded options.
			 */
			if ( ! is_null( $current_value ) && ! array_key_exists( $option_name, $autoloaded_options ) ) {
				delete_option( $option_name );
				add_option( $option_name, $current_value, '', true );
			} else {
				add_option( $option_name, $default_value, '', true );
			}
		}
	}

	private static function maybe_create_return_reasons() {
		$reasons = get_option( 'woocommerce_shiptastic_return_reasons', null );

		if ( is_null( $reasons ) ) {
			$default_reasons = array(
				array(
					'order'  => 1,
					'code'   => 'wrong-product',
					'reason' => _x( 'Wrong product or size ordered', 'shipments', 'shiptastic-for-woocommerce' ),
				),
				array(
					'order'  => 2,
					'code'   => 'not-needed',
					'reason' => _x( 'Product no longer needed', 'shipments', 'shiptastic-for-woocommerce' ),
				),
				array(
					'order'  => 3,
					'code'   => 'look',
					'reason' => _x( 'Don\'t like the look', 'shipments', 'shiptastic-for-woocommerce' ),
				),
			);

			update_option( 'woocommerce_shiptastic_return_reasons', $default_reasons );
		}
	}

	private static function get_db_version() {
		return get_option( 'woocommerce_shiptastic_db_version', null );
	}

	private static function maybe_create_packaging() {
		$packaging  = wc_stc_get_packaging_list();
		$db_version = self::get_db_version();

		if ( empty( $packaging ) && is_null( $db_version ) ) {
			$dimension_unit = wc_stc_get_packaging_dimension_unit();
			$base_country   = Package::get_base_country();

			// Imperial units (US, Liberia, Myanmar or inches/yards configured): US box sizes.
			if ( in_array( $dimension_unit, array( 'yd', 'in' ), true ) || in_array( $base_country, array( 'US', 'LR', 'MM' ), true ) ) {
				$defaults = array(
					array(
						'description'        => _x( 'Cardboard S', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 10,
						'width'              => 8,
						'height'             => 6,
						'weight'             => 0.375,
						'max_content_weight' => 30,
						'type'               => 'cardboard',
						'weight_unit'        => 'lbs',
						'dimension_unit'     => 'in',
					),
					array(
						'description'        => _x( 'Cardboard M', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 14,
						'width'              => 10,
						'height'             => 8,
						'weight'             => 0.5,
						'max_content_weight' => 30,
						'type'               => 'cardboard',
						'weight_unit'        => 'lbs',
						'dimension_unit'     => 'in',
					),
					array(
						'description'        => _x( 'Cardboard L', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 18,
						'width'              => 12,
						'height'             => 12,
						'weight'             => 0.6,
						'max_content_weight' => 30,
						'type'               => 'cardboard',
						'weight_unit'        => 'lbs',
						'dimension_unit'     => 'in',
					),
					array(
						'description'        => _x( 'Envelope', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 12.5,
						'width'              => 9.5,
						'height'             => 1,
						'weight'             => 0.01,
						'max_content_weight' => 1,
						'type'               => 'letter',
						'weight_unit'        => 'lbs',
						'dimension_unit'     => 'in',
					),
				);
			} elseif ( 'GB' === $base_country ) {
				// Royal Mail size formats.
				$defaults = array(
					array(
						'description'        => _x( 'Large Letter', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 35.3,
						'width'              => 25,
						'height'             => 2.5,
						'weight'             => 0.02,
						'max_content_weight' => 0.75,
						'type'               => 'letter',
						'weight_unit'        => 'kg',
						'dimension_unit'     => 'cm',
					),
					array(
						'description'        => _x( 'Small Parcel', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 45,
						'width'              => 35,
						'height'             => 16,
						'weight'             => 0.15,
						'max_content_weight' => 2,
						'type'               => 'cardboard',
						'weight_unit'        => 'kg',
						'dimension_unit'     => 'cm',
					),
					array(
						'description'        => _x( 'Medium Parcel', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 61,
						'width'              => 46,
						'height'             => 46,
						'weight'             => 0.4,
						'max_content_weight' => 20,
						'type'               => 'cardboard',
						'weight_unit'        => 'kg',
						'dimension_unit'     => 'cm',
					),
				);
			} else {
				$defaults = array(
					array(
						'description'        => _x( 'Cardboard S', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 25,
						'width'              => 17.5,
						'height'             => 10,
						'weight'             => 0.14,
						'max_content_weight' => 30,
						'type'               => 'cardboard',
						'weight_unit'        => 'kg',
						'dimension_unit'     => 'cm',
					),
					array(
						'description'        => _x( 'Cardboard M', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 37.5,
						'width'              => 30,
						'height'             => 13.5,
						'weight'             => 0.23,
						'max_content_weight' => 30,
						'type'               => 'cardboard',
						'weight_unit'        => 'kg',
						'dimension_unit'     => 'cm',
					),
					array(
						'description'        => _x( 'Cardboard L', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 45,
						'width'              => 35,
						'height'             => 20,
						'weight'             => 0.3,
						'max_content_weight' => 30,
						'type'               => 'cardboard',
						'weight_unit'        => 'kg',
						'dimension_unit'     => 'cm',
					),
					array(
						'description'        => _x( 'Letter C5/6', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 22,
						'width'              => 11,
						'height'             => 1,
						'weight'             => 0,
						'max_content_weight' => 0.05,
						'type'               => 'letter',
						'weight_unit'        => 'kg',
						'dimension_unit'     => 'cm',
					),
					array(
						'description'        => _x( 'Letter C4', 'shipments', 'shiptastic-for-woocommerce' ),
						'length'             => 32.4,
						'width'              => 22.9,
						'height'             => 2,
						'weight'             => 0.01,
						'max_content_weight' => 1,
						'type'               => 'letter',
						'weight_unit'        => 'kg',
						'dimension_unit'     => 'cm',
					),
				);
			}

			foreach ( $defaults as $default ) {
				$packaging = new Packaging();
				$packaging->set_props( $default );
				$packaging->save();
			}
		}
	}

	public static function maybe_sync_fulfillments() {
		if ( \Vendidero\Shiptastic\Fulfillments\Helper::has_fulfillments_feature_enabled() ) {
			$existing_fulfillments = \Vendidero\Shiptastic\Fulfillments\Helper::get_fulfillments( 1 );

			if ( ! empty( $existing_fulfillments ) ) {
				WC()->queue()->schedule_single(
					time() + MINUTE_IN_SECONDS * 5,
					'woocommerce_shiptastic_sync_fulfillments_callback',
					array( 'offset' => 0 ),
					'woocommerce-shiptastic-fulfillment-sync'
				);
			}
		}
	}

	protected static function get_configuration_set_data( $setting_name, $value ) {
		$is_service   = 'label_service_' === substr( $setting_name, 0, strlen( 'label_service_' ) );
		$services     = array();
		$products     = array();
		$service_meta = array();

		if ( ! empty( $value ) ) {
			if ( 'label_default_product_dom' === $setting_name ) {
				$products['dom'] = $value;
			} elseif ( 'label_default_product_eu' === $setting_name ) {
				$products['eu'] = $value;
			} elseif ( 'label_default_product_int' === $setting_name ) {
				$products['int'] = $value;
			} elseif ( $is_service ) {
				$service_name = substr( $setting_name, strlen( 'label_service_' ) );

				if ( 'no' !== $value ) {
					$services[ $service_name ] = $value;
				}
			} elseif ( 'label_visual_min_age' === $setting_name ) {
				$service_name              = 'VisualCheckOfAge';
				$services[ $service_name ] = 'yes';

				$service_meta[ $service_name ] = array(
					'min_age' => $value,
				);
			} elseif ( 'label_ident_min_age' === $setting_name ) {
				$service_name              = 'IdentCheck';
				$services[ $service_name ] = 'yes';

				$service_meta[ $service_name ] = array(
					'min_age' => $value,
				);
			} elseif ( 'label_auto_inlay_return_label' === $setting_name ) {
				if ( 'no' !== $value ) {
					$services['dhlRetoure'] = 'yes';
				}
			}
		}

		return array(
			'products'     => $products,
			'services'     => $services,
			'service_meta' => $service_meta,
		);
	}

	/**
	 * @param array $config_set_data
	 * @param ConfigurationSetTrait $handler
	 * @param ShippingProvider $provider
	 * @param string $shipment_type
	 *
	 * @return boolean
	 * @throws \Exception
	 */
	protected static function create_configuration_set_from_migration_data( $config_set_data, $handler, $provider, $shipment_type = 'simple' ) {
		foreach ( $config_set_data['products'] as $zone => $product ) {
			$config_set = $handler->get_or_create_configuration_set(
				array(
					'shipping_provider_name' => $provider->get_name(),
					'shipment_type'          => $shipment_type,
					'zone'                   => $zone,
				)
			);

			$config_set->update_product( $product );

			foreach ( $config_set_data['services'] as $service_name => $value ) {
				if ( $p_service = $provider->get_service( $service_name ) ) {
					if ( $p_service->supports(
						array(
							'product_id'    => $product,
							'zone'          => $zone,
							'shipment_type' => 'simple',
						)
					) ) {
						$config_set->update_service( $service_name, $value );

						if ( array_key_exists( $service_name, $config_set_data['service_meta'] ) ) {
							foreach ( $config_set_data['service_meta'][ $service_name ] as $k => $v ) {
								$config_set->update_service_meta( $service_name, $k, $v );
							}
						}
					}
				}
			}
		}

		return true;
	}

	public static function migrate_to_configuration_sets( $providers_to_migrate = array() ) {
		if ( ! function_exists( 'wc_stc_get_shipping_provider' ) ) {
			Package::init();
		}

		$providers    = empty( $providers_to_migrate ) ? Helper::instance()->get_shipping_providers() : (array) $providers_to_migrate;
		$provider_ids = array();

		foreach ( $providers as $provider ) {
			if ( ! is_a( $provider, '\Vendidero\Shiptastic\Interfaces\ShippingProvider' ) ) {
				$provider = wc_stc_get_shipping_provider( $provider );
			}

			if ( is_a( $provider, '\Vendidero\Shiptastic\ShippingProvider\Auto' ) && $provider->is_activated() ) {
				$provider_ids[] = $provider->get_id();

				if ( is_callable( array( $provider, 'get_configuration_sets' ) ) ) {
					$config_data = array();

					foreach ( $provider->get_meta_data() as $meta ) {
						$setting_name = $meta->key;
						$value        = $meta->value;

						if ( 'label_default_page_format' === $setting_name ) {
							$provider->set_label_print_format( $value );
						} else {
							$config_data = array_replace_recursive( $config_data, self::get_configuration_set_data( $setting_name, $value ) );
						}
					}

					if ( isset( $config_data['products'] ) ) {
						self::create_configuration_set_from_migration_data( $config_data, $provider, $provider );
					}

					$provider->save();
				}
			}
		}

		// Make sure shipping zones are loaded
		include_once WC_ABSPATH . 'includes/class-wc-shipping-zones.php';

		foreach ( \WC_Shipping_Zones::get_zones() as $zone_data ) {
			if ( $zone = \WC_Shipping_Zones::get_zone( $zone_data['id'] ) ) {
				foreach ( $zone->get_shipping_methods() as $method ) {
					if ( $shipment_method = MethodHelper::get_provider_method( $method ) ) {
						if ( $shipment_method->is_placeholder() || ! $shipment_method->get_method()->supports( 'instance-settings' ) ) {
							continue;
						}

						$shipment_method->get_method()->init_instance_settings();

						$settings = $shipment_method->get_method()->instance_settings;

						if ( isset( $settings['configuration_sets'] ) && ! empty( $settings['configuration_sets'] ) ) {
							continue;
						}

						if ( isset( $settings['shipping_provider'] ) && ! empty( $settings['shipping_provider'] ) ) {
							$provider_name = $settings['shipping_provider'];

							if ( $provider = wc_stc_get_shipping_provider( $provider_name ) ) {
								if ( ! in_array( $provider->get_id(), $provider_ids, true ) ) {
									continue;
								}

								$settings_prefix = "{$provider_name}_";
								$config_data     = array();

								foreach ( $settings as $setting_name => $value ) {
									if ( substr( $setting_name, 0, strlen( $settings_prefix ) ) === $settings_prefix ) {
										$setting_name = substr( $setting_name, strlen( $settings_prefix ) );
										$config_data  = array_replace_recursive( $config_data, self::get_configuration_set_data( $setting_name, $value ) );
									}
								}

								if ( isset( $config_data['products'] ) ) {
									self::create_configuration_set_from_migration_data( $config_data, $shipment_method, $provider );

									$configuration_sets = $shipment_method->get_configuration_sets();

									if ( ! empty( $configuration_sets ) ) {
										$current_settings = $shipment_method->get_method()->instance_settings;

										if ( ! empty( $current_settings ) ) {
											update_option( $shipment_method->get_method()->get_instance_option_key(), apply_filters( 'woocommerce_shipping_' . $shipment_method->get_method()->id . '_instance_settings_values', $current_settings, $shipment_method->get_method() ), 'yes' );
										}
									}
								}
							}
						}
					}
				}
			}
		}
	}

	private static function create_tables() {
		global $wpdb;

		$current_version    = get_option( 'woocommerce_shiptastic_version', null );
		$current_db_version = self::get_db_version();

		/**
		 * Make possible duplicate names unique.
		 */
		if ( null !== $current_version && isset( $wpdb->stc_shipping_provider ) ) {
			$providers          = $wpdb->get_results( "SELECT * FROM $wpdb->stc_shipping_provider" );
			$shipping_providers = array();

			foreach ( $providers as $provider ) {
				if ( in_array( $provider->shipping_provider_name, $shipping_providers, true ) ) {
					$unique_provider_name = sanitize_title( $provider->shipping_provider_name . '_' . wp_generate_password( 4, false, false ) );

					$wpdb->update(
						$wpdb->stc_shipping_provider,
						array(
							'shipping_provider_name' => $unique_provider_name,
						),
						array( 'shipping_provider_id' => $provider->shipping_provider_id )
					);
				} else {
					$shipping_providers[] = $provider->shipping_provider_name;
				}
			}
		}

		$wpdb->hide_errors();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$db_delta_result = dbDelta( self::get_schema() );

		/**
		 * Update MySQL datetime default to NULL for MySQL 8 compatibility.
		 */
		if ( ! empty( $current_db_version ) && version_compare( $current_db_version, '2.3.0', '<' ) ) {
			$date_fields = array(
				"{$wpdb->stc_shipments}"       => array(
					'shipment_date_created',
					'shipment_date_created_gmt',
					'shipment_date_sent',
					'shipment_date_sent_gmt',
					'shipment_est_delivery_date',
					'shipment_est_delivery_date_gmt',
				),
				"{$wpdb->stc_shipment_labels}" => array(
					'label_date_created',
					'label_date_created_gmt',
				),
				"{$wpdb->stc_packaging}"       => array(
					'packaging_date_created',
					'packaging_date_created_gmt',
				),
			);

			foreach ( $date_fields as $table => $columns ) {
				foreach ( $columns as $column ) {
					$result = $wpdb->query( "ALTER TABLE `$table` CHANGE $column $column datetime DEFAULT NULL;" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

					if ( true !== $result ) {
						$db_delta_result = false;
						Package::log( sprintf( 'Error while updating datetime field in %s for column %s', $table, $column ), 'error' );
					}
				}
			}
		}

		return $db_delta_result;
	}

	private static function create_upload_dir() {
		Package::maybe_set_upload_dir();

		$dir = Package::get_upload_dir();

		if ( ! @is_dir( $dir['basedir'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@mkdir( $dir['basedir'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		}

		$htaccess_file = trailingslashit( $dir['basedir'] ) . '.htaccess';

		if ( ! file_exists( $htaccess_file ) ) {
			$content = "# Apache 2.4+\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n# Apache 2.2\n<IfModule !mod_authz_core.c>\n\tdeny from all\n</IfModule>\n";

			@file_put_contents( $htaccess_file, $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		if ( ! file_exists( trailingslashit( $dir['basedir'] ) . 'index.php' ) ) {
			@touch( trailingslashit( $dir['basedir'] ) . 'index.php' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_touch
		}
	}

	private static function get_schema() {
		global $wpdb;

		$collate = '';

		if ( $wpdb->has_cap( 'collation' ) ) {
			$collate = $wpdb->get_charset_collate();
		}

		/**
		 * Use a varchar(191) for shipping_provider_name as the key length might overflow max key length for older MySQL (< 5.7).
		 * @see https://stackoverflow.com/a/31474509
		 */
		$tables = "
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipment_items (
  shipment_item_id bigint(20) unsigned NOT NULL auto_increment,
  shipment_id bigint(20) unsigned NOT NULL,
  shipment_item_name text NOT NULL,
  shipment_item_order_item_id bigint(20) unsigned NOT NULL,
  shipment_item_product_id bigint(20) unsigned NOT NULL,
  shipment_item_parent_id bigint(20) unsigned NOT NULL,
  shipment_item_item_parent_id bigint(20) unsigned NOT NULL,
  shipment_item_quantity smallint(4) unsigned NOT NULL DEFAULT '1',
  PRIMARY KEY  (shipment_item_id),
  KEY shipment_id (shipment_id),
  KEY shipment_item_order_item_id (shipment_item_order_item_id),
  KEY shipment_item_product_id (shipment_item_product_id),
  KEY shipment_item_parent_id (shipment_item_parent_id),
  KEY shipment_item_item_parent_id (shipment_item_item_parent_id)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipment_itemmeta (
  meta_id bigint(20) unsigned NOT NULL auto_increment,
  stc_shipment_item_id bigint(20) unsigned NOT NULL,
  meta_key varchar(255) default NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY stc_shipment_item_id (stc_shipment_item_id),
  KEY meta_key (meta_key(32))
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipments (
  shipment_id bigint(20) unsigned NOT NULL auto_increment,
  shipment_date_created datetime default NULL,
  shipment_date_created_gmt datetime default NULL,
  shipment_date_modified datetime default NULL,
  shipment_date_modified_gmt datetime default NULL,
  shipment_date_sent datetime default NULL,
  shipment_date_sent_gmt datetime default NULL,
  shipment_est_delivery_date datetime default NULL,
  shipment_est_delivery_date_gmt datetime default NULL,
  shipment_next_tracking_date_gmt datetime default NULL,
  shipment_status varchar(150) NOT NULL default 'draft',
  shipment_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  shipment_packaging_id bigint(20) unsigned NOT NULL DEFAULT 0,
  shipment_parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  shipment_country varchar(2) NOT NULL DEFAULT '',
  shipment_tracking_id varchar(200) NOT NULL DEFAULT '',
  shipment_type varchar(200) NOT NULL DEFAULT '',
  shipment_version varchar(200) NOT NULL DEFAULT '',
  shipment_search_index longtext NULL,
  shipment_shipping_provider varchar(200) NOT NULL DEFAULT '',
  shipment_shipping_method varchar(200) NOT NULL DEFAULT '',
  shipment_location varchar(200) NOT NULL DEFAULT '',
  PRIMARY KEY  (shipment_id),
  KEY shipment_order_id (shipment_order_id),
  KEY shipment_packaging_id (shipment_packaging_id),
  KEY shipment_location (shipment_location),
  KEY shipment_parent_id (shipment_parent_id),
  KEY shipment_tracking_due (shipment_shipping_provider(100),shipment_status(50),shipment_next_tracking_date_gmt)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipment_attachments (
  attachment_id bigint(20) unsigned NOT NULL auto_increment,
  attachment_type varchar(200) NOT NULL DEFAULT '',
  attachment_relative_path varchar(260) NOT NULL DEFAULT '',
  attachment_name text NOT NULL,
  attachment_extension varchar(260) NOT NULL DEFAULT '',
  attachment_date_created datetime default NULL,
  attachment_date_created_gmt datetime default NULL,
  attachment_shipment_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (attachment_id),
  KEY attachment_shipment_id (attachment_shipment_id)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipment_attachmentmeta (
  meta_id bigint(20) unsigned NOT NULL auto_increment,
  stc_shipment_attachment_id bigint(20) unsigned NOT NULL,
  meta_key varchar(255) default NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY stc_shipment_attachment_id (stc_shipment_attachment_id),
  KEY meta_key (meta_key(32))
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipment_labels (
  label_id bigint(20) unsigned NOT NULL auto_increment,
  label_date_created datetime default NULL,
  label_date_created_gmt datetime default NULL,
  label_shipment_id bigint(20) unsigned NOT NULL,
  label_parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  label_number varchar(200) NOT NULL DEFAULT '',
  label_product_id varchar(200) NOT NULL DEFAULT '',
  label_shipping_provider varchar(200) NOT NULL DEFAULT '',
  label_path varchar(200) NOT NULL DEFAULT '',
  label_type varchar(200) NOT NULL DEFAULT '',
  PRIMARY KEY  (label_id),
  KEY label_shipment_id (label_shipment_id),
  KEY label_parent_id (label_parent_id)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipment_labelmeta (
  meta_id bigint(20) unsigned NOT NULL auto_increment,
  stc_shipment_label_id bigint(20) unsigned NOT NULL,
  meta_key varchar(255) default NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY stc_shipment_label_id (stc_shipment_label_id),
  KEY meta_key (meta_key(32))
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipmentmeta (
  meta_id bigint(20) unsigned NOT NULL auto_increment,
  stc_shipment_id bigint(20) unsigned NOT NULL,
  meta_key varchar(255) default NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY stc_shipment_id (stc_shipment_id),
  KEY meta_key (meta_key(32))
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_packaging (
  packaging_id bigint(20) unsigned NOT NULL auto_increment,
  packaging_date_created datetime default NULL,
  packaging_date_created_gmt datetime default NULL,
  packaging_type varchar(200) NOT NULL DEFAULT '',
  packaging_description tinytext NULL,
  packaging_weight decimal(20,2) unsigned NOT NULL DEFAULT 0,
  packaging_weight_unit varchar(50) NOT NULL DEFAULT '',
  packaging_dimension_unit varchar(50) NOT NULL DEFAULT '',
  packaging_order bigint(20) unsigned NOT NULL DEFAULT 0,
  packaging_max_content_weight decimal(20,2) unsigned NOT NULL DEFAULT 0,
  packaging_length decimal(20,2) unsigned NOT NULL DEFAULT 0,
  packaging_width decimal(20,2) unsigned NOT NULL DEFAULT 0,
  packaging_height decimal(20,2) unsigned NOT NULL DEFAULT 0,
  packaging_inner_length decimal(20,2) unsigned NOT NULL DEFAULT 0,
  packaging_inner_width decimal(20,2) unsigned NOT NULL DEFAULT 0,
  packaging_inner_height decimal(20,2) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (packaging_id)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_handovers (
  handover_id bigint(20) unsigned NOT NULL auto_increment,
  handover_shipping_provider varchar(191) NOT NULL DEFAULT '',
  handover_location varchar(191) NOT NULL DEFAULT '',
  handover_address_key varchar(32) NOT NULL DEFAULT '',
  handover_method varchar(50) NOT NULL DEFAULT 'regular',
  handover_status varchar(50) NOT NULL DEFAULT 'open',
  handover_date_created datetime default NULL,
  handover_date_created_gmt datetime default NULL,
  handover_date datetime default NULL,
  handover_date_gmt datetime default NULL,
  handover_date_closed datetime default NULL,
  handover_date_closed_gmt datetime default NULL,
  PRIMARY KEY  (handover_id),
  KEY handover_shipping_provider (handover_shipping_provider),
  KEY handover_status (handover_status),
  KEY handover_address_key (handover_address_key),
  KEY handover_date (handover_date)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_handovermeta (
  meta_id bigint(20) unsigned NOT NULL auto_increment,
  stc_handover_id bigint(20) unsigned NOT NULL,
  meta_key varchar(255) default NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY stc_handover_id (stc_handover_id),
  KEY meta_key (meta_key(32))
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_packagingmeta (
  meta_id bigint(20) unsigned NOT NULL auto_increment,
  stc_packaging_id bigint(20) unsigned NOT NULL,
  meta_key varchar(255) default NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY stc_packaging_id (stc_packaging_id),
  KEY meta_key (meta_key(32))
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_warehouses (
  warehouse_id bigint(20) unsigned NOT NULL auto_increment,
  warehouse_date_created datetime default NULL,
  warehouse_date_created_gmt datetime default NULL,
  warehouse_type varchar(200) NOT NULL DEFAULT '',
  warehouse_name varchar(200) NOT NULL,
  warehouse_description tinytext NULL,
  warehouse_title tinytext NULL,
  warehouse_order bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (warehouse_id),
  UNIQUE KEY warehouse_name (warehouse_name)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_warehousemeta (
  meta_id bigint(20) unsigned NOT NULL auto_increment,
  stc_warehouse_id bigint(20) unsigned NOT NULL,
  meta_key varchar(255) default NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY stc_warehouse_id (stc_warehouse_id),
  KEY meta_key (meta_key(32))
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_fulfillment_queue (
  queue_id bigint(20) unsigned NOT NULL auto_increment,
  queue_order_id bigint(20) unsigned NOT NULL,
  queue_package_key varchar(191) NOT NULL DEFAULT '',
  queue_location varchar(191) NOT NULL DEFAULT '',
  queue_shipping_method varchar(191) NOT NULL DEFAULT '',
  queue_shipping_provider varchar(191) NOT NULL DEFAULT '',
  queue_country varchar(2) NOT NULL DEFAULT '',
  queue_item_count int(10) unsigned NOT NULL DEFAULT 0,
  queue_weight decimal(19,4) NOT NULL DEFAULT 0,
  queue_has_backorders tinyint(1) unsigned NOT NULL DEFAULT 0,
  queue_is_ready tinyint(1) unsigned NOT NULL DEFAULT 0,
  queue_status varchar(20) NOT NULL DEFAULT 'pending',
  queue_is_stale tinyint(1) unsigned NOT NULL DEFAULT 0,
  queue_workflow_id bigint(20) unsigned NOT NULL DEFAULT 0,
  queue_locked_by bigint(20) unsigned NOT NULL DEFAULT 0,
  queue_lock_source varchar(20) NOT NULL DEFAULT '',
  queue_lock_token varchar(64) NOT NULL DEFAULT '',
  queue_lock_expires_gmt datetime NULL,
  queue_version int(10) unsigned NOT NULL DEFAULT 0,
  queue_last_error text NULL,
  queue_date_queued_gmt datetime NULL,
  queue_date_modified_gmt datetime NULL,
  PRIMARY KEY  (queue_id),
  UNIQUE KEY queue_order_package (queue_order_id,queue_package_key),
  KEY queue_status_location (queue_status,queue_location,queue_date_queued_gmt),
  KEY queue_workflow_status (queue_workflow_id,queue_status),
  KEY queue_lock_token (queue_lock_token),
  KEY queue_lock_expires (queue_lock_expires_gmt)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_fulfillment_queue_tags (
  queue_tag_queue_id bigint(20) unsigned NOT NULL,
  queue_tag varchar(191) NOT NULL DEFAULT '',
  PRIMARY KEY  (queue_tag_queue_id,queue_tag),
  KEY queue_tag (queue_tag)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_fulfillment_steps (
  step_id bigint(20) unsigned NOT NULL auto_increment,
  step_queue_id bigint(20) unsigned NOT NULL,
  step_action varchar(100) NOT NULL DEFAULT '',
  step_shipment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  step_status varchar(20) NOT NULL DEFAULT 'open',
  step_data longtext NULL,
  step_workflow_id bigint(20) unsigned NOT NULL DEFAULT 0,
  step_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  step_error text NULL,
  step_date_modified_gmt datetime NULL,
  PRIMARY KEY  (step_id),
  UNIQUE KEY step_queue_action (step_queue_id,step_action,step_shipment_id)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_fulfillment_workflows (
  workflow_id bigint(20) unsigned NOT NULL auto_increment,
  workflow_title varchar(200) NOT NULL DEFAULT '',
  workflow_priority int(11) NOT NULL DEFAULT 0,
  workflow_mode varchar(20) NOT NULL DEFAULT 'interactive',
  workflow_filters longtext NULL,
  workflow_steps longtext NULL,
  workflow_date_created_gmt datetime NULL,
  workflow_date_modified_gmt datetime NULL,
  PRIMARY KEY  (workflow_id),
  KEY workflow_priority (workflow_priority)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_fulfillment_runs (
  run_id bigint(20) unsigned NOT NULL auto_increment,
  run_workflow_id bigint(20) unsigned NOT NULL DEFAULT 0,
  run_mode varchar(20) NOT NULL DEFAULT 'autonomous',
  run_source varchar(20) NOT NULL DEFAULT 'manual',
  run_status varchar(20) NOT NULL DEFAULT 'running',
  run_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  run_total int(10) unsigned NOT NULL DEFAULT 0,
  run_processed int(10) unsigned NOT NULL DEFAULT 0,
  run_succeeded int(10) unsigned NOT NULL DEFAULT 0,
  run_failed int(10) unsigned NOT NULL DEFAULT 0,
  run_released int(10) unsigned NOT NULL DEFAULT 0,
  run_current_queue_id bigint(20) unsigned NOT NULL DEFAULT 0,
  run_current_step varchar(120) NOT NULL DEFAULT '',
  run_lock_token varchar(64) NOT NULL DEFAULT '',
  run_message text NULL,
  run_export varchar(100) NOT NULL DEFAULT '',
  run_export_files int(10) unsigned NOT NULL DEFAULT 0,
  run_dismissed tinyint(1) unsigned NOT NULL DEFAULT 0,
  run_date_created_gmt datetime NULL,
  run_date_modified_gmt datetime NULL,
  run_date_finished_gmt datetime NULL,
  PRIMARY KEY  (run_id),
  KEY run_user_status (run_user_id,run_status),
  KEY run_workflow (run_workflow_id,run_status)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_fulfillment_run_items (
  run_item_id bigint(20) unsigned NOT NULL auto_increment,
  run_item_run_id bigint(20) unsigned NOT NULL,
  run_item_queue_id bigint(20) unsigned NOT NULL,
  run_item_batch int(10) unsigned NOT NULL DEFAULT 0,
  run_item_status varchar(20) NOT NULL DEFAULT 'claimed',
  run_item_steps longtext NULL,
  run_item_date_modified_gmt datetime NULL,
  PRIMARY KEY  (run_item_id),
  UNIQUE KEY run_item_queue (run_item_run_id,run_item_queue_id),
  KEY run_item_batch (run_item_run_id,run_item_batch)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_fulfillment_run_steps (
  run_step_id bigint(20) unsigned NOT NULL auto_increment,
  run_step_run_id bigint(20) unsigned NOT NULL,
  run_step_batch int(10) unsigned NOT NULL DEFAULT 0,
  run_step_phase varchar(20) NOT NULL DEFAULT '',
  run_step_action varchar(100) NOT NULL DEFAULT '',
  run_step_status varchar(20) NOT NULL DEFAULT 'pending',
  run_step_queue_ids longtext NULL,
  run_step_data longtext NULL,
  run_step_error text NULL,
  run_step_date_modified_gmt datetime NULL,
  PRIMARY KEY  (run_step_id),
  UNIQUE KEY run_step_batch_action (run_step_run_id,run_step_batch,run_step_phase,run_step_action)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_fulfillment_workflowmeta (
  meta_id bigint(20) unsigned NOT NULL auto_increment,
  stc_fulfillment_workflow_id bigint(20) unsigned NOT NULL,
  meta_key varchar(255) default NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY stc_fulfillment_workflow_id (stc_fulfillment_workflow_id),
  KEY meta_key (meta_key(32))
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipping_provider (
  shipping_provider_id bigint(20) unsigned NOT NULL auto_increment,
  shipping_provider_activated tinyint(1) NOT NULL default 1,
  shipping_provider_order smallint(10) NOT NULL DEFAULT 0,
  shipping_provider_title varchar(200) NOT NULL DEFAULT '',
  shipping_provider_name varchar(191) NOT NULL DEFAULT '',
  PRIMARY KEY  (shipping_provider_id),
  UNIQUE KEY shipping_provider_name (shipping_provider_name)
) $collate;
CREATE TABLE {$wpdb->prefix}woocommerce_stc_shipping_providermeta (
  meta_id bigint(20) unsigned NOT NULL auto_increment,
  stc_shipping_provider_id bigint(20) unsigned NOT NULL,
  meta_key varchar(255) default NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY stc_shipping_provider_id (stc_shipping_provider_id),
  KEY meta_key (meta_key(32))
) $collate;";

		return $tables;
	}
}
