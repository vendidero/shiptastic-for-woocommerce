<?php

namespace Vendidero\Shiptastic\BulkFulfillments;

defined( 'ABSPATH' ) || exit;

/**
 * Settings of the fulfillment app which are not specific to a workflow, e.g. how items are shown (product images,
 * SKU, weight). Global (one set for the whole shop, stored as an option), changed by managers within the app's
 * settings sheet. Extensions may add fields (filter woocommerce_shiptastic_fulfillment_app_settings_fields), the sheet
 * renders toggles and choices (segmented) of each section.
 */
class AppSettings {

	const OPTION = 'woocommerce_shiptastic_fulfillment_app_settings';

	/**
	 * @return array[] id => title, description (optional)
	 */
	public static function get_sections() {
		$sections = array(
			'items' => array(
				'title'       => _x( 'Items', 'shipments-app-settings', 'shiptastic-for-woocommerce' ),
				'description' => _x( 'How items are shown while picking, packing and editing shipments.', 'shipments-app-settings', 'shiptastic-for-woocommerce' ),
			),
		);

		/**
		 * Filter the sections of the fulfillment app settings.
		 *
		 * @param array[] $sections id => title, description
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (array) apply_filters( 'woocommerce_shiptastic_fulfillment_app_settings_sections', $sections );
	}

	/**
	 * @return array[] id => type (toggle|choice), section, title, description, default, options (choice: value => label),
	 *                 depends (optional: shown while this toggle is enabled)
	 */
	public static function get_fields() {
		$fields = array(
			'item_images'     => array(
				'type'        => 'toggle',
				'section'     => 'items',
				'title'       => _x( 'Product images', 'shipments-app-settings', 'shiptastic-for-woocommerce' ),
				'description' => _x( 'Show the product image next to each item.', 'shipments-app-settings', 'shiptastic-for-woocommerce' ),
				'default'     => true,
			),
			'item_image_size' => array(
				'type'    => 'choice',
				'section' => 'items',
				'title'   => _x( 'Image size', 'shipments-app-settings', 'shiptastic-for-woocommerce' ),
				'options' => array(
					'small' => _x( 'Small', 'shipments-app-settings-image-size', 'shiptastic-for-woocommerce' ),
					'large' => _x( 'Large', 'shipments-app-settings-image-size', 'shiptastic-for-woocommerce' ),
				),
				'default' => 'small',
				'depends' => 'item_images',
			),
			'item_sku'        => array(
				'type'        => 'toggle',
				'section'     => 'items',
				'title'       => _x( 'SKU', 'shipments-app-settings', 'shiptastic-for-woocommerce' ),
				'description' => _x( 'Show the SKU below the item name.', 'shipments-app-settings', 'shiptastic-for-woocommerce' ),
				'default'     => true,
			),
			'item_weight'     => array(
				'type'        => 'toggle',
				'section'     => 'items',
				'title'       => _x( 'Weight', 'shipments-app-settings', 'shiptastic-for-woocommerce' ),
				'description' => _x( 'Show the weight of the counted units below the item name.', 'shipments-app-settings', 'shiptastic-for-woocommerce' ),
				'default'     => true,
			),
		);

		/**
		 * Filter the fields of the fulfillment app settings (not workflow specific, e.g. how items are shown).
		 *
		 * @param array[] $fields id => type (toggle|choice), section, title, description, default, options, depends
		 *
		 * @package Vendidero/Shiptastic
		 */
		$fields   = (array) apply_filters( 'woocommerce_shiptastic_fulfillment_app_settings_fields', $fields );
		$sections = self::get_sections();

		foreach ( $fields as $id => $field ) {
			$field = wp_parse_args(
				(array) $field,
				array(
					'type'        => 'toggle',
					'section'     => 'items',
					'title'       => $id,
					'description' => '',
					'default'     => false,
					'options'     => array(),
					'depends'     => '',
				)
			);

			if ( ! in_array( $field['type'], array( 'toggle', 'choice' ), true ) || ! isset( $sections[ $field['section'] ] ) || ( 'choice' === $field['type'] && empty( $field['options'] ) ) ) {
				unset( $fields[ $id ] );
				continue;
			}

			$fields[ $id ] = $field;
		}

		return $fields;
	}

	/**
	 * @return array id => default value
	 */
	public static function get_defaults() {
		return wp_list_pluck( self::get_fields(), 'default' );
	}

	/**
	 * @return array id => value (all fields, defaults for values not stored yet)
	 */
	public static function get() {
		$stored = get_option( self::OPTION, array() );

		return self::sanitize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * @param array $values
	 *
	 * @return array id => value of all fields: valid values of $values, defaults otherwise.
	 */
	public static function sanitize( $values ) {
		$sanitized = array();

		foreach ( self::get_fields() as $id => $field ) {
			$value = array_key_exists( $id, (array) $values ) ? $values[ $id ] : $field['default'];

			if ( 'toggle' === $field['type'] ) {
				$value = wc_string_to_bool( $value );
			} else {
				$value = (string) $value;
				$value = array_key_exists( $value, $field['options'] ) ? $value : (string) $field['default'];
			}

			$sanitized[ $id ] = $value;
		}

		return $sanitized;
	}

	/**
	 * @param array $values Values to change (others are kept).
	 *
	 * @return array The settings after saving.
	 */
	public static function update( $values ) {
		$settings = self::sanitize( array_merge( self::get(), (array) $values ) );

		update_option( self::OPTION, $settings, false );

		return $settings;
	}
}
