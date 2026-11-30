<?php

namespace Vendidero\Shiptastic\Admin;

use Vendidero\Shiptastic\Admin\Tabs\General;
use Vendidero\Shiptastic\Warehouse;
use Vendidero\Shiptastic\Warehouse\LocationSchema;

defined( 'ABSPATH' ) || exit;

/**
 * Warehouse management within the Pick & Pack settings tab (list) and a separate edit page per warehouse.
 */
class WarehouseSettings {

	const PAGE = 'shipment-warehouse';

	public static function init() {
		add_action( 'woocommerce_admin_field_warehouse_list', array( __CLASS__, 'output_warehouse_list' ) );
		add_action( 'woocommerce_shiptastic_admin_settings_after_save_packaging_warehouses', array( __CLASS__, 'save_warehouse_list' ), 10 );

		add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 25 );
		add_action( 'admin_head', array( __CLASS__, 'hide_page_from_menu' ) );
		add_action( 'admin_post_woocommerce_stc_save_warehouse_settings', array( __CLASS__, 'save_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ), 20 );

		add_action( 'woocommerce_admin_field_warehouse_location_levels', array( __CLASS__, 'output_location_levels' ) );
		add_action( 'woocommerce_admin_field_warehouse_location_lists', array( __CLASS__, 'output_location_lists' ) );
		add_action( 'wp_ajax_woocommerce_stc_preview_warehouse_locations', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'woocommerce_admin_field_warehouse_location_overrides', array( __CLASS__, 'output_location_overrides' ) );
		add_action( 'woocommerce_admin_field_warehouse_location_preview', array( __CLASS__, 'output_location_preview' ) );
		add_action( 'woocommerce_admin_field_warehouse_location_guide', array( __CLASS__, 'output_location_guide' ) );
	}

	public static function enqueue_scripts() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( $screen && 'woocommerce_page_' . self::PAGE === $screen->id ) {
			// Show/hide dependent settings, e.g. address fields.
			wp_enqueue_script( 'wc-shiptastic-admin-settings' );
			wp_enqueue_script( 'wc-shiptastic-admin-warehouse', \Vendidero\Shiptastic\Package::get_assets_url( 'static/admin-warehouse.js' ), array( 'wc-shiptastic-admin-settings', 'jquery-ui-sortable' ), \Vendidero\Shiptastic\Package::get_version(), true );
			wp_localize_script(
				'wc-shiptastic-admin-warehouse',
				'wc_shiptastic_admin_warehouse_params',
				array(
					'ajax_url'          => admin_url( 'admin-ajax.php' ),
					'preview_nonce'     => wp_create_nonce( 'wc-stc-warehouse-location-preview' ),
					/* translators: %d level number */
					'i18n_level_number' => _x( 'Level %d', 'shipments-location-level', 'shiptastic-for-woocommerce' ),
				)
			);
		}
	}

	public static function get_settings_url( $warehouse_id ) {
		return esc_url_raw( add_query_arg( array( 'warehouse' => absint( $warehouse_id ) ), admin_url( 'admin.php?page=' . self::PAGE ) ) );
	}

	public static function get_list_url() {
		return Settings::get_settings_url( 'packaging', 'warehouses' );
	}

	/**
	 * Settings shown within the Pick & Pack > Warehouses section.
	 *
	 * @return array
	 */
	public static function get_section_settings() {
		return array(
			array(
				'title' => '',
				'type'  => 'title',
				'id'    => 'warehouse_list_options',
			),
			array(
				'type' => 'warehouse_list',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'warehouse_list_options',
			),
		);
	}

	/**
	 * Shipping zones a warehouse may serve (zone 0: locations not covered by other zones).
	 *
	 * @return string[] zone id => name
	 */
	public static function get_zone_options() {
		$options = array();

		if ( class_exists( 'WC_Shipping_Zones' ) ) {
			foreach ( \WC_Shipping_Zones::get_zones( 'admin' ) as $zone ) {
				$options[ absint( $zone['id'] ) ] = $zone['zone_name'];
			}

			$options[0] = _x( 'Locations not covered by your other zones', 'shipments', 'shiptastic-for-woocommerce' );
		}

		return $options;
	}

	/**
	 * @param Warehouse $warehouse
	 *
	 * @return string E.g. "Germany, Austria" or "All zones".
	 */
	protected static function get_zones_text( $warehouse ) {
		$options = self::get_zone_options();
		$names   = array();

		foreach ( $warehouse->get_zones() as $zone_id ) {
			if ( isset( $options[ $zone_id ] ) ) {
				$names[] = $options[ $zone_id ];
			}
		}

		return empty( $names ) ? _x( 'All zones', 'shipments', 'shiptastic-for-woocommerce' ) : implode( ', ', $names );
	}

	protected static function render_select( $name, $options, $selected = '' ) {
		?>
		<select name="<?php echo esc_attr( $name ); ?>">
			<?php foreach ( $options as $option => $option_title ) : ?>
				<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $selected, $option ); ?>><?php echo esc_html( $option_title ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	public static function output_warehouse_list( $value ) {
		$types   = wc_stc_get_warehouse_types();
		$default = wc_stc_get_default_warehouse();
		$running = \Vendidero\Shiptastic\Warehouse\DefaultSwitch::get_running();
		ob_start();
		?>
		<?php if ( $running && ( $switch_to = \Vendidero\Shiptastic\Warehouse\Helper::get_warehouse_by_name( $running['to'] ) ) ) : ?>
			<tr valign="top">
				<td colspan="2" class="forminp">
					<div class="notice notice-info inline wc-stc-default-switch-running">
						<p>
							<?php
							/* translators: 1: warehouse title 2: number of products */
							echo esc_html( sprintf( _x( '%1$s becomes the default warehouse: the products are being updated in the background (%2$d done so far). Until then, the current default warehouse stays active.', 'shipments', 'shiptastic-for-woocommerce' ), $switch_to->get_title(), absint( $running['processed'] ) ) );
							?>
						</p>
					</div>
				</td>
			</tr>
		<?php endif; ?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html_x( 'Warehouses', 'shipments', 'shiptastic-for-woocommerce' ); ?> <?php echo wc_help_tip( _x( 'Products live in the default warehouse (holding the WooCommerce stock not assigned to other warehouses) and may be added to further warehouses within the product shipping settings. Orders ship from the first warehouse (by priority, drag & drop) serving the customer\'s shipping zone and having the quantity in stock.', 'shipments', 'shiptastic-for-woocommerce' ) ); ?></th>
			<td class="forminp" id="warehouse_list_wrapper">
				<div class="wc_input_table_wrapper">
					<table class="widefat wc_input_table sortable" cellspacing="0">
						<thead>
						<tr>
							<th class="sort">&nbsp;</th>
							<th><?php echo esc_html_x( 'Title', 'shipments', 'shiptastic-for-woocommerce' ); ?></th>
							<th style="width: 20ch;"><?php echo esc_html_x( 'Fulfillment', 'shipments', 'shiptastic-for-woocommerce' ); ?></th>
							<th><?php echo esc_html_x( 'Shipping zones', 'shipments', 'shiptastic-for-woocommerce' ); ?></th>
							<th style="width: 9ch;"><?php echo esc_html_x( 'Default', 'shipments-warehouse', 'shiptastic-for-woocommerce' ); ?> <?php echo wc_help_tip( _x( 'The default warehouse holds the WooCommerce stock not assigned to other warehouses and ships orders no other warehouse serves.', 'shipments', 'shiptastic-for-woocommerce' ) ); ?></th>
							<th class="actions" style="width: 5ch;"><?php echo esc_html_x( 'Actions', 'shipments', 'shiptastic-for-woocommerce' ); ?></th>
						</tr>
						</thead>
						<tbody class="warehouse_list">
						<?php
						$count = 0;
						foreach ( wc_stc_get_warehouse_list() as $warehouse ) :
							?>
							<tr class="item">
								<td class="sort"></td>
								<td>
									<input type="text" name="warehouse[<?php echo esc_attr( $count ); ?>][title]" value="<?php echo esc_attr( wp_unslash( $warehouse->get_title() ) ); ?>" />
									<input type="hidden" name="warehouse[<?php echo esc_attr( $count ); ?>][warehouse_id]" value="<?php echo esc_attr( $warehouse->get_id() ); ?>" />
								</td>
								<td style="width: 20ch;"><?php self::render_select( "warehouse[{$count}][type]", $types, $warehouse->get_type() ); ?></td>
								<td class="text"><?php echo esc_html( self::get_zones_text( $warehouse ) ); ?></td>
								<td style="width: 9ch; text-align: center;"><input type="radio" name="warehouse_default" value="<?php echo esc_attr( $warehouse->get_id() ); ?>" <?php checked( $default && $default->get_id() === $warehouse->get_id() ); ?> <?php disabled( (bool) $running ); ?> /></td>
								<td class="actions" style="width: 5ch;">
									<a class="button wc-stc-shipment-action-button wc-stc-warehouse-edit edit tip" aria-label="<?php echo esc_attr_x( 'Edit warehouse', 'shipments', 'shiptastic-for-woocommerce' ); ?>" href="<?php echo esc_url( self::get_settings_url( $warehouse->get_id() ) ); ?>"><?php echo esc_html_x( 'Edit warehouse', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
								</td>
							</tr>
							<?php
							++$count;
						endforeach;
						?>
						</tbody>
						<tfoot>
						<tr>
							<th colspan="6"><a href="#" class="add button"><?php echo esc_html_x( '+ Add warehouse', 'shipments', 'shiptastic-for-woocommerce' ); ?></a> <a href="#" class="remove_rows button"><?php echo esc_html_x( 'Remove selected warehouse(s)', 'shipments', 'shiptastic-for-woocommerce' ); ?></a></th>
						</tr>
						<tr class="template item" style="display: none">
							<td class="sort"></td>
							<td><input type="text" name="warehouse[size][title]" value="" /></td>
							<td style="width: 20ch;"><?php self::render_select( 'warehouse[size][type]', $types ); ?></td>
							<td class="text"><?php echo esc_html_x( 'All zones', 'shipments', 'shiptastic-for-woocommerce' ); ?></td>
							<td style="width: 9ch;"></td>
							<td style="width: 5ch;"></td>
						</tr>
						</tfoot>
					</table>
				</div>
				<div class="notice notice-warning inline wc-stc-default-switch-warning" style="display: none;">
					<p><strong><?php echo esc_html_x( 'You are about to change the default warehouse.', 'shipments', 'shiptastic-for-woocommerce' ); ?></strong> <?php echo esc_html_x( 'The default warehouse holds the WooCommerce stock not assigned to other warehouses and every product not explicitly leaving it. Choose how to handle your products:', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
					<p>
						<label>
							<input type="radio" name="warehouse_default_migrate" value="no" checked="checked" />
							<strong><?php echo esc_html_x( 'Only change the default warehouse', 'shipments', 'shiptastic-for-woocommerce' ); ?></strong>
						</label><br />
						<span class="description"><?php echo esc_html_x( 'Products living in the current default warehouse only move to the new default warehouse. The stock tracked for the new default warehouse is ignored from now on (its share is derived from the WooCommerce stock), the current default warehouse does not track stock afterwards.', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					</p>
					<p>
						<label>
							<input type="radio" name="warehouse_default_migrate" value="yes" />
							<strong><?php echo esc_html_x( 'Keep the products and stock of the current default warehouse', 'shipments', 'shiptastic-for-woocommerce' ); ?></strong>
						</label><br />
						<span class="description"><?php echo esc_html_x( 'The current default warehouse keeps its products and its share of the stock (tracked as its own stock from now on). Products live in the new default warehouse in case they did so before. Products are updated in the background after saving, which may take a while for many products - the current default warehouse stays active until then.', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					</p>
				</div>
				<script>
					( function() {
						var wrapper = document.getElementById( 'warehouse_list_wrapper' );
						var checked = wrapper ? wrapper.querySelector( 'input[name="warehouse_default"]:checked' ) : null;
						var initial = checked ? checked.value : '';

						if ( ! wrapper ) {
							return;
						}

						wrapper.addEventListener( 'change', function( event ) {
							if ( 'warehouse_default' === event.target.name ) {
								wrapper.querySelector( '.wc-stc-default-switch-warning' ).style.display = event.target.value !== initial ? '' : 'none';
							}
						} );
					} )();
				</script>
			</td>
		</tr>
		<?php
		$html = ob_get_clean();

		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Saves the warehouse list (titles, types, priority, default). Rows without a title are removed, existing
	 * warehouses missing from the list are deleted. The default warehouse cannot be removed (it is kept).
	 *
	 * @return void
	 */
	public static function save_warehouse_list() {
		// Nonce is verified by WC_Admin_Settings before saving.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$posted         = isset( $_POST['warehouse'] ) && is_array( $_POST['warehouse'] ) ? wc_clean( wp_unslash( $_POST['warehouse'] ) ) : array();
		$posted_default = isset( $_POST['warehouse_default'] ) ? absint( wp_unslash( $_POST['warehouse_default'] ) ) : 0;
		$migrate        = isset( $_POST['warehouse_default_migrate'] ) && 'yes' === wc_clean( wp_unslash( $_POST['warehouse_default_migrate'] ) );
		// phpcs:enable
		$existing_ids    = array();
		$saved_ids       = array();
		$order           = 0;
		$available_types = array_keys( wc_stc_get_warehouse_types() );
		$default         = wc_stc_get_default_warehouse();

		foreach ( wc_stc_get_warehouse_list() as $warehouse ) {
			$existing_ids[] = $warehouse->get_id();
		}

		foreach ( $posted as $key => $data ) {
			// Skip the hidden template row.
			if ( 'size' === $key || ! is_array( $data ) ) {
				continue;
			}

			$warehouse_id = isset( $data['warehouse_id'] ) ? absint( $data['warehouse_id'] ) : 0;
			$title        = isset( $data['title'] ) ? trim( $data['title'] ) : '';

			if ( empty( $title ) && ! ( $default && $warehouse_id === $default->get_id() ) ) {
				continue;
			}

			$warehouse = $warehouse_id && in_array( $warehouse_id, $existing_ids, true ) ? wc_stc_get_warehouse( $warehouse_id ) : new Warehouse();

			if ( ! $warehouse ) {
				continue;
			}

			$warehouse->set_props(
				array(
					'title' => empty( $title ) ? $warehouse->get_title() : $title,
					'order' => ++$order,
					'type'  => isset( $data['type'] ) && in_array( $data['type'], $available_types, true ) ? $data['type'] : 'self',
				)
			);
			$warehouse->save();
			$saved_ids[] = $warehouse->get_id();
		}

		// The default warehouse is kept.
		if ( $default && ! in_array( $default->get_id(), $saved_ids, true ) ) {
			$saved_ids[] = $default->get_id();
		}

		foreach ( array_diff( $existing_ids, $saved_ids ) as $delete_id ) {
			if ( $warehouse = wc_stc_get_warehouse( $delete_id ) ) {
				$warehouse->delete( true );
			}
		}

		\Vendidero\Shiptastic\Warehouse\Helper::clear_cache();

		/*
		 * Switching the default warehouse: either right away or keeping the products and stock of the current default
		 * (products are updated in the background, see DefaultSwitch).
		 */
		if ( $posted_default && in_array( $posted_default, $saved_ids, true ) && ( $new_default = wc_stc_get_warehouse( $posted_default ) ) && ( ! $default || $default->get_name() !== $new_default->get_name() ) && ! \Vendidero\Shiptastic\Warehouse\DefaultSwitch::is_running() ) {
			if ( $migrate ) {
				\Vendidero\Shiptastic\Warehouse\DefaultSwitch::start( $new_default->get_name() );
			} else {
				\Vendidero\Shiptastic\Warehouse\DefaultSwitch::set_default( $new_default->get_name() );
			}
		}
	}

	/**
	 * Settings shown on the single warehouse edit page.
	 *
	 * @param Warehouse $warehouse
	 *
	 * @return array
	 */
	public static function get_settings( $warehouse ) {
		$settings = array(
			array(
				'title' => '',
				'type'  => 'title',
				'id'    => 'warehouse_general_options',
			),
			array(
				'title' => _x( 'Title', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'  => 'text',
				'id'    => 'warehouse_title',
				'value' => $warehouse->get_title( 'edit' ),
			),
			array(
				'title'    => _x( 'Description', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'     => 'text',
				'id'       => 'warehouse_description',
				'desc_tip' => _x( 'An internal description, e.g. to identify the warehouse.', 'shipments', 'shiptastic-for-woocommerce' ),
				'value'    => $warehouse->get_description( 'edit' ),
			),
			array(
				'title'    => _x( 'Fulfillment', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'     => 'select',
				'id'       => 'warehouse_type',
				'desc_tip' => _x( 'Internal fulfillment: your team picks and packs (fulfillment app, pick lists, storage locations). External fulfillment (e.g. a 3PL) and dropship (your supplier ships): shipments are handed off by e-mail and are not part of the fulfillment queue.', 'shipments', 'shiptastic-for-woocommerce' ),
				'options'  => wc_stc_get_warehouse_types(),
				'value'    => $warehouse->get_type( 'edit' ),
			),
			array(
				'title'             => _x( 'Hand-off recipients', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'              => 'text',
				'id'                => 'warehouse_handoff_recipients',
				'desc'              => _x( 'Comma separated. Shipments from this warehouse are sent to these addresses (items and shipping address) once the order needs fulfillment, see the "Warehouse hand-off" e-mail. Leave empty to hand off manually.', 'shipments', 'shiptastic-for-woocommerce' ),
				'value'             => $warehouse->get_handoff_recipients( 'edit' ),
				'placeholder'       => 'fulfillment@example.com',
				'custom_attributes' => array(
					'data-show_if_warehouse_type' => 'external,dropship',
				),
			),
			array(
				'title'             => _x( 'Shipping zones', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'              => 'multiselect',
				'class'             => 'wc-enhanced-select',
				'id'                => 'warehouse_zones',
				'desc_tip'          => _x( 'The shipping zones this warehouse ships to. Leave empty to ship to all zones.', 'shipments', 'shiptastic-for-woocommerce' ),
				'options'           => self::get_zone_options(),
				'value'             => array_map( 'strval', $warehouse->get_zones( 'edit' ) ),
				'custom_attributes' => array(
					'data-placeholder' => _x( 'All zones', 'shipments', 'shiptastic-for-woocommerce' ),
				),
			),
			array(
				'title' => _x( 'Custom address', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'  => _x( 'Use a different sender address for shipments from this warehouse.', 'shipments', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . _x( 'By default, your shipper address is used.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'type'  => 'shiptastic_toggle',
				'id'    => 'warehouse_override_address',
				'value' => $warehouse->get_override_address( 'edit' ),
			),
			array(
				'title'             => _x( 'Returns', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'              => _x( 'Returns go to this warehouse.', 'shipments', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . _x( 'Returns of items shipped from this warehouse are addressed to it (e.g. your fulfillment partner handles returns). By default, returns go to your return address, also for dropship.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'type'              => 'shiptastic_toggle',
				'id'                => 'warehouse_returns_to_warehouse',
				'value'             => $warehouse->get_returns_to_warehouse( 'edit' ),
				'custom_attributes' => array(
					'data-show_if_warehouse_override_address' => '',
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'warehouse_general_options',
			),
			array(
				'title' => '',
				'type'  => 'title',
				'id'    => 'warehouse_address_options',
			),
		);

		foreach ( Warehouse::get_address_props() as $prop ) {
			$settings[] = array(
				'title'             => General::get_address_label_by_prop( $prop ),
				'type'              => 'country' === $prop ? 'shipments_country_select' : 'text',
				'id'                => "warehouse_address_{$prop}",
				// The country select does not offer an empty option - default to the store country.
				'value'             => ( 'country' === $prop && '' === $warehouse->get_address_prop( $prop, 'edit' ) ) ? get_option( 'woocommerce_default_country', '' ) : $warehouse->get_address_prop( $prop, 'edit' ),
				'custom_attributes' => array(
					'data-show_if_warehouse_override_address' => '',
				),
			);
		}

		$settings[] = array(
			'type' => 'sectionend',
			'id'   => 'warehouse_address_options',
		);

		// Storage locations: internal fulfillment only (others manage their own storage).
		if ( $warehouse->is_internal() ) {
			$settings = array_merge( $settings, self::get_storage_location_settings( $warehouse ) );
		}

		return apply_filters( 'woocommerce_shiptastic_warehouse_settings', $settings, $warehouse );
	}

	/**
	 * Storage location schema settings (warehouses only).
	 *
	 * @param Warehouse $warehouse
	 *
	 * @return array
	 */
	protected static function get_storage_location_settings( $warehouse ) {
		$schema = $warehouse->get_location_schema_instance();

		return array(
			array(
				'title' => _x( 'Storage locations', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'  => _x( 'Describe how storage location codes (e.g. A-03-2-B) are structured in this warehouse. Locations are sorted level by level to order pick lists along the walking path. Without levels, location codes are sorted naturally.', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'warehouse_storage_location_options',
			),
			array(
				'type' => 'warehouse_location_guide',
				'id'   => 'warehouse_location_guide',
			),
			array(
				'title'    => _x( 'Separator', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'     => 'text',
				'id'       => 'warehouse_location_separator',
				'css'      => 'max-width: 60px;',
				'desc_tip' => _x( 'The character(s) separating the levels within a location code.', 'shipments', 'shiptastic-for-woocommerce' ),
				'value'    => $schema->get_separator(),
			),
			array(
				'type'   => 'warehouse_location_levels',
				'id'     => 'warehouse_location_levels',
				'schema' => $schema,
			),
			array(
				'type'   => 'warehouse_location_lists',
				'id'     => 'warehouse_location_lists',
				'schema' => $schema,
			),
			array(
				'type'   => 'warehouse_location_overrides',
				'id'     => 'warehouse_location_overrides',
				'schema' => $schema,
			),
			array(
				'type'      => 'warehouse_location_preview',
				'id'        => 'warehouse_location_preview',
				'warehouse' => $warehouse,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'warehouse_storage_location_options',
			),
		);
	}

	/**
	 * Illustrated explanation of the storage location options (levels, direction, snake, zones, overrides).
	 *
	 * @param array $value
	 */
	public static function output_location_guide( $value ) {
		$figures = array(
			'levels'    => array(
				_x( 'Levels', 'shipments-storage-location-guide', 'shiptastic-for-woocommerce' ),
				_x( 'A location code consists of levels, from coarse to fine: e.g. zone KUEHL, aisle 03, rack 2. Pick lists are sorted by the first level, then within it by the second level and so on.', 'shipments', 'shiptastic-for-woocommerce' ),
			),
			'direction' => array(
				_x( 'Direction', 'shipments-storage-location-guide', 'shiptastic-for-woocommerce' ),
				_x( 'Ascending walks from the lowest to the highest value. Choose descending in case the numbering starts at the back, so that pickers still start at the front.', 'shipments', 'shiptastic-for-woocommerce' ),
			),
			'snake'     => array(
				_x( 'Snake', 'shipments-storage-location-guide', 'shiptastic-for-woocommerce' ),
				_x( 'Without snake, every aisle is walked from the front, pickers walk back empty (left). With snake on the rack level, every second aisle is walked backwards: one continuous path (right).', 'shipments', 'shiptastic-for-woocommerce' ),
			),
			'zones'     => array(
				_x( 'Zones (list)', 'shipments-storage-location-guide', 'shiptastic-for-woocommerce' ),
				_x( 'A level of type list (first level only) uses names in an order you define by drag & drop, e.g. walk the cold storage first. Unknown values are sorted last.', 'shipments', 'shiptastic-for-woocommerce' ),
			),
			'overrides' => array(
				_x( 'Overrides', 'shipments-storage-location-guide', 'shiptastic-for-woocommerce' ),
				_x( 'Spots outside the pattern (e.g. a pallet space) are sorted like a regular location, so they are picked on the way.', 'shipments', 'shiptastic-for-woocommerce' ),
			),
		);
		?>
		<?php // Outside the settings table (full width, like WooCommerce's notice field): close it and open a new one. ?>
		</table>
		<div class="wc-shiptastic-additional-desc wc-stc-location-guide">
			<?php foreach ( $figures as $figure => $texts ) : ?>
				<figure class="wc-stc-location-guide-figure">
					<img src="<?php echo esc_url( add_query_arg( 'ver', \Vendidero\Shiptastic\Package::get_version(), \Vendidero\Shiptastic\Package::get_url( 'assets/images/storage-locations/' . $figure . '.svg' ) ) ); ?>" alt="" width="280" height="170" loading="lazy" />
					<figcaption>
						<strong><?php echo esc_html( $texts[0] ); ?></strong>
						<span><?php echo esc_html( $texts[1] ); ?></span>
					</figcaption>
				</figure>
			<?php endforeach; ?>
		</div>
		<table class="form-table">
		<?php
	}

	protected static function render_input_table_start( $title, $tip, $wrapper_id, $columns ) {
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $title ); ?> <?php echo wc_help_tip( $tip ); ?></th>
			<td class="forminp" id="<?php echo esc_attr( $wrapper_id ); ?>">
				<div class="wc_input_table_wrapper">
					<table class="widefat wc_input_table sortable" cellspacing="0">
						<thead>
						<tr>
							<th class="sort">&nbsp;</th>
							<?php
							foreach ( $columns as $column => $column_args ) :
								$column_args = is_array( $column_args ) ? $column_args : array( $column_args, '' );
								?>
								<th class="<?php echo esc_attr( isset( $column_args[2] ) ? $column_args[2] : '' ); ?>" <?php echo $column_args[0] ? 'style="width: ' . esc_attr( $column_args[0] ) . ';"' : ''; ?>><?php echo esc_html( $column ); ?><?php echo $column_args[1] ? ' ' . wc_help_tip( $column_args[1] ) : ''; ?></th>
							<?php endforeach; ?>
						</tr>
						</thead>
		<?php
	}

	protected static function render_input_table_end( $add_label, $remove_label, $colspan, $template_cells ) {
		?>
						<tfoot>
						<tr>
							<th colspan="<?php echo esc_attr( $colspan ); ?>"><a href="#" class="add button"><?php echo esc_html( $add_label ); ?></a> <a href="#" class="remove_rows button"><?php echo esc_html( $remove_label ); ?></a></th>
						</tr>
						<tr class="template item" style="display: none">
							<td class="sort"></td>
							<?php echo $template_cells; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</tr>
						</tfoot>
					</table>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * @param int|string $index
	 * @param array $level
	 * @param string $key A key identifying the level row (to assign list values), independent of its position.
	 *
	 * @return string
	 */
	protected static function get_level_cells( $index, $level = array(), $key = '' ) {
		$level = wp_parse_args(
			$level,
			array(
				'name'      => '',
				'type'      => 'numeric',
				'direction' => 'asc',
				'snake'     => false,
			)
		);

		ob_start();
		?>
		<td>
			<input type="text" name="warehouse_location_levels[<?php echo esc_attr( $index ); ?>][name]" value="<?php echo esc_attr( $level['name'] ); ?>" placeholder="<?php echo esc_attr_x( 'e.g. Aisle', 'shipments', 'shiptastic-for-woocommerce' ); ?>" />
			<input type="hidden" class="wc-stc-location-level-key" name="warehouse_location_levels[<?php echo esc_attr( $index ); ?>][key]" value="<?php echo esc_attr( $key ); ?>" />
		</td>
		<td style="width: 18ch;"><?php self::render_select( "warehouse_location_levels[{$index}][type]", LocationSchema::get_level_types(), $level['type'] ); ?></td>
		<td style="width: 20ch;"><?php self::render_select( "warehouse_location_levels[{$index}][direction]", LocationSchema::get_directions(), $level['direction'] ); ?></td>
		<td style="width: 8ch;" class="toggle wc-stc-location-level-snake">
			<?php
			Admin::render_toggle_field(
				array(
					'id'    => 'warehouse_location_level_snake_' . $index,
					'name'  => "warehouse_location_levels[{$index}][snake]",
					'value' => $level['snake'],
				)
			);
			?>
		</td>
		<?php
		return ob_get_clean();
	}

	protected static function get_level_key( $index ) {
		return 'level-' . $index;
	}

	public static function output_location_levels( $value ) {
		/**
		 * @var LocationSchema $schema
		 */
		$schema = $value['schema'];

		self::render_input_table_start(
			_x( 'Levels', 'shipments', 'shiptastic-for-woocommerce' ),
			_x( 'The parts of a storage location code, from coarse to fine, in the order they appear in the code. Example: with the levels Aisle and Rack, the code 3-12 means aisle 3, rack 12. Pickers are routed through the warehouse level by level: first by the first level, then within it by the second level and so on.', 'shipments', 'shiptastic-for-woocommerce' ),
			'warehouse_location_levels_wrapper',
			array(
				_x( 'Level', 'shipments', 'shiptastic-for-woocommerce' )     => array( '', _x( 'A name to identify the level, e.g. Aisle. Only used for display and error messages.', 'shipments', 'shiptastic-for-woocommerce' ) ),
				_x( 'Type', 'shipments', 'shiptastic-for-woocommerce' )      => array( '18ch', _x( 'Number: 1, 2, 10 (sorted numerically, leading zeros are ignored). Letters: A, B, Z, AA. List: any names (e.g. zones like COLD or BULK) in an order you define below - only available for the first level.', 'shipments', 'shiptastic-for-woocommerce' ) ),
				_x( 'Direction', 'shipments', 'shiptastic-for-woocommerce' ) => array( '14ch', _x( 'Ascending walks from the lowest to the highest value (1, 2, 3), descending the other way round (3, 2, 1), e.g. in case your racks are numbered from the back.', 'shipments', 'shiptastic-for-woocommerce' ) ),
				_x( 'Snake', 'shipments', 'shiptastic-for-woocommerce' )     => array( '8ch', _x( 'Serpentine walking path: reverse this level\'s direction for every second value of the previous level. Example (Aisle, Rack with snake): walk aisle 1 from rack 1 to 10, then aisle 2 from rack 10 back to 1, so pickers do not walk back to the start of each aisle.', 'shipments', 'shiptastic-for-woocommerce' ), 'toggle' ),
			)
		);
		?>
		<tbody class="warehouse_location_levels">
			<?php foreach ( $schema->get_levels() as $index => $level ) : ?>
				<tr class="item">
					<td class="sort"></td>
					<?php echo self::get_level_cells( $index, $level, self::get_level_key( $index ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</tr>
			<?php endforeach; ?>
		</tbody>
		<?php
		self::render_input_table_end( _x( '+ Add level', 'shipments', 'shiptastic-for-woocommerce' ), _x( 'Remove selected level(s)', 'shipments', 'shiptastic-for-woocommerce' ), 5, self::get_level_cells( 'size' ) );
	}

	/**
	 * Renders one sortable value table per list level (named after the level) plus a template
	 * used to create tables for levels switched to type list in the browser.
	 *
	 * @param array $value
	 *
	 * @return void
	 */
	public static function output_location_lists( $value ) {
		/**
		 * @var LocationSchema $schema
		 */
		$schema = $value['schema'];

		foreach ( $schema->get_levels() as $index => $level ) {
			if ( 'list' === $level['type'] ) {
				self::render_location_list( self::get_level_key( $index ), $schema->get_level_name( $index ), $level['values'] );
			}
		}

		self::render_location_list( '__KEY__', '', array(), true );
	}

	protected static function render_location_list( $key, $level_name, $values, $is_template = false ) {
		$name = 'warehouse_location_level_values[' . $key . '][]';
		?>
		<tr valign="top" class="wc-stc-location-list <?php echo esc_attr( $is_template ? 'wc-stc-location-list-template' : '' ); ?>" data-level-key="<?php echo esc_attr( $key ); ?>" <?php echo $is_template ? 'style="display: none;"' : ''; ?>>
			<th scope="row" class="titledesc">
				<?php /* translators: %s level name, e.g. Zone */ ?>
				<span class="wc-stc-location-list-title" data-title="<?php echo esc_attr_x( 'Order: %s', 'shipments-location-list', 'shiptastic-for-woocommerce' ); ?>"><?php echo esc_html( sprintf( _x( 'Order: %s', 'shipments-location-list', 'shiptastic-for-woocommerce' ), $level_name ) ); ?></span>
				<?php echo wc_help_tip( _x( 'The values of this level (type List) in walking order, e.g. zones or floors. Drag & drop to reorder. Codes with a value missing from this list are sorted last.', 'shipments', 'shiptastic-for-woocommerce' ) ); ?>
			</th>
			<td class="forminp">
				<div class="wc_input_table_wrapper">
					<table class="widefat wc_input_table sortable wc-stc-location-list-values" cellspacing="0">
						<thead>
						<tr>
							<th class="sort">&nbsp;</th>
							<th><?php echo esc_html_x( 'Value', 'shipments', 'shiptastic-for-woocommerce' ); ?> <?php echo wc_help_tip( _x( 'As used within your location codes, e.g. COLD for COLD-3-12. Case-insensitive.', 'shipments', 'shiptastic-for-woocommerce' ) ); ?></th>
						</tr>
						</thead>
						<tbody>
						<?php foreach ( $values as $list_value ) : ?>
							<tr class="item">
								<td class="sort"></td>
								<td><input type="text" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $list_value ); ?>" /></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
						<tfoot>
						<tr>
							<th colspan="2"><a href="#" class="add button"><?php echo esc_html_x( '+ Add value', 'shipments', 'shiptastic-for-woocommerce' ); ?></a> <a href="#" class="remove_rows button"><?php echo esc_html_x( 'Remove selected value(s)', 'shipments', 'shiptastic-for-woocommerce' ); ?></a></th>
						</tr>
						<tr class="template item" style="display: none">
							<td class="sort"></td>
							<td><input type="text" name="<?php echo esc_attr( $name ); ?>" value="" placeholder="<?php echo esc_attr_x( 'e.g. A', 'shipments', 'shiptastic-for-woocommerce' ); ?>" /></td>
						</tr>
						</tfoot>
					</table>
				</div>
			</td>
		</tr>
		<?php
	}

	public static function output_location_overrides( $value ) {
		/**
		 * @var LocationSchema $schema
		 */
		$schema = $value['schema'];

		self::render_input_table_start(
			_x( 'Exceptions', 'shipments', 'shiptastic-for-woocommerce' ),
			_x( 'For storage spots which do not follow your levels, e.g. a packing table, goods receipt or a pallet spot. Without an exception they are sorted last. Assign the position of a regular location instead, e.g. sort GOODS-RECEIPT like 1-1 to pick from it first.', 'shipments', 'shiptastic-for-woocommerce' ),
			'warehouse_location_overrides_wrapper',
			array(
				_x( 'Location', 'shipments', 'shiptastic-for-woocommerce' ) => array( '', _x( 'The storage location code as entered for your products, e.g. GOODS-RECEIPT.', 'shipments', 'shiptastic-for-woocommerce' ) ),
				_x( 'Sort like', 'shipments', 'shiptastic-for-woocommerce' ) => array( '', _x( 'A regular location code whose position in the walking path is used, e.g. 1-1.', 'shipments', 'shiptastic-for-woocommerce' ) ),
			)
		);
		?>
		<tbody class="warehouse_location_overrides">
			<?php
			$index = 0;
			foreach ( $schema->get_overrides() as $code => $sort_as ) :
				?>
				<tr class="item">
					<td class="sort"></td>
					<td><input type="text" name="warehouse_location_overrides[<?php echo esc_attr( $index ); ?>][code]" value="<?php echo esc_attr( $code ); ?>" /></td>
					<td><input type="text" name="warehouse_location_overrides[<?php echo esc_attr( $index ); ?>][sort_as]" value="<?php echo esc_attr( $sort_as ); ?>" /></td>
				</tr>
				<?php
				++$index;
			endforeach;
			?>
		</tbody>
		<?php
		self::render_input_table_end( _x( '+ Add exception', 'shipments', 'shiptastic-for-woocommerce' ), _x( 'Remove selected exception(s)', 'shipments', 'shiptastic-for-woocommerce' ), 3, '<td><input type="text" name="warehouse_location_overrides[size][code]" value="" /></td><td><input type="text" name="warehouse_location_overrides[size][sort_as]" value="" /></td>' );
	}

	/**
	 * Preview field: not saved, refreshed via AJAX whenever the storage location settings change.
	 *
	 * @param array $value
	 *
	 * @return void
	 */
	public static function output_location_preview( $value ) {
		/**
		 * @var Warehouse $warehouse
		 */
		$warehouse = $value['warehouse'];
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="warehouse_location_test_codes"><?php echo esc_html_x( 'Preview', 'shipments', 'shiptastic-for-woocommerce' ); ?> <?php echo wc_help_tip( _x( 'Shows the walking path for example locations generated from your levels - based on the current (unsaved) settings. Enter location codes (one per line) to add them to the walking path. This field is not saved.', 'shipments', 'shiptastic-for-woocommerce' ) ); ?></label></th>
			<td class="forminp">
				<textarea id="warehouse_location_test_codes" data-warehouse-id="<?php echo esc_attr( $warehouse->get_id() ); ?>" rows="3" style="width: 100%; max-width: 400px;" placeholder="<?php echo esc_attr_x( 'Enter location codes to try, one per line', 'shipments', 'shiptastic-for-woocommerce' ); ?>"></textarea>
				<div id="warehouse_location_preview" class="wc-shiptastic-additional-desc"><?php echo self::get_preview_html( $warehouse->get_location_schema_instance() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
			</td>
		</tr>
		<?php
	}

	/**
	 * Renders the walking path (sample codes + entered codes).
	 *
	 * @param LocationSchema $schema
	 * @param string[] $entered_codes
	 *
	 * @return string
	 */
	protected static function get_preview_html( $schema, $entered_codes = array() ) {
		$entries = array();

		foreach ( $schema->get_sample_codes() as $code ) {
			$entries[ $code ] = false;
		}

		foreach ( array_slice( array_filter( array_map( 'trim', $entered_codes ) ), 0, 50 ) as $code ) {
			$entries[ LocationSchema::normalize_code( $code ) ] = true;
		}

		$path = array();

		foreach ( $entries as $code => $is_entered ) {
			$validation = $schema->validate( $code );
			$path[]     = array(
				'code'     => (string) $code,
				'entered'  => $is_entered,
				'sequence' => $schema->get_pick_sequence( $code ),
				'error'    => is_wp_error( $validation ) ? $validation->get_error_message() : '',
			);
		}

		usort(
			$path,
			function ( $a, $b ) {
				$compare = strcmp( $a['sequence'], $b['sequence'] );

				return 0 !== $compare ? $compare : strcmp( $a['code'], $b['code'] );
			}
		);

		ob_start();
		?>
		<h4 class="wc-stc-location-preview-title"><?php echo esc_html_x( 'Walking path', 'shipments', 'shiptastic-for-woocommerce' ); ?></h4>
		<div class="wc-stc-location-preview-wrapper">
			<ol class="wc-stc-location-preview">
				<?php foreach ( $path as $entry ) : ?>
					<li class="<?php echo esc_attr( implode( ' ', array_filter( array( $entry['error'] ? 'invalid' : '', $entry['entered'] ? 'entered' : '' ) ) ) ); ?>">
						<code><?php echo esc_html( $entry['code'] ); ?></code>
						<?php if ( $entry['entered'] ) : ?>
							<span class="description"><?php echo esc_html_x( '(entered)', 'shipments-storage-location-preview', 'shiptastic-for-woocommerce' ); ?></span>
						<?php endif; ?>
						<?php if ( $entry['error'] ) : ?>
							<span class="description"><?php echo esc_html( $entry['error'] ); ?> <?php echo esc_html_x( 'Sorted after all valid values of this level.', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
		</div>

		<?php
		return ob_get_clean();
	}

	/**
	 * Builds the storage location schema data from posted settings.
	 *
	 * @param array $posted Unslashed request data.
	 *
	 * @return array
	 */
	protected static function get_posted_location_schema( $posted ) {
		$posted_levels    = isset( $posted['warehouse_location_levels'] ) ? wc_clean( (array) $posted['warehouse_location_levels'] ) : array();
		$posted_values    = isset( $posted['warehouse_location_level_values'] ) ? wc_clean( (array) $posted['warehouse_location_level_values'] ) : array();
		$posted_overrides = isset( $posted['warehouse_location_overrides'] ) ? wc_clean( (array) $posted['warehouse_location_overrides'] ) : array();
		$levels           = array();
		$overrides        = array();

		unset( $posted_levels['size'], $posted_overrides['size'] );

		foreach ( $posted_levels as $level ) {
			if ( ! is_array( $level ) ) {
				continue;
			}

			$key             = isset( $level['key'] ) ? $level['key'] : '';
			$level['values'] = ( '' !== $key && '__KEY__' !== $key && isset( $posted_values[ $key ] ) ) ? array_values( (array) $posted_values[ $key ] ) : array();

			unset( $level['key'] );

			$levels[] = $level;
		}

		foreach ( $posted_overrides as $override ) {
			if ( is_array( $override ) && ! empty( $override['code'] ) && ! empty( $override['sort_as'] ) ) {
				$overrides[ $override['code'] ] = $override['sort_as'];
			}
		}

		return LocationSchema::sanitize(
			array(
				'separator' => isset( $posted['warehouse_location_separator'] ) ? wc_clean( $posted['warehouse_location_separator'] ) : '-',
				'levels'    => $levels,
				'overrides' => $overrides,
			)
		);
	}

	public static function ajax_preview() {
		check_ajax_referer( 'wc-stc-warehouse-location-preview', 'security' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( -1 );
		}

		$warehouse_id = isset( $_POST['warehouse_id'] ) ? absint( $_POST['warehouse_id'] ) : 0;
		$warehouse    = wc_stc_get_warehouse( $warehouse_id );

		if ( ! $warehouse || $warehouse->is_group() ) {
			wp_send_json_error();
		}

		$posted        = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$schema        = new LocationSchema( self::get_posted_location_schema( $posted ) );
		$entered_codes = isset( $posted['test_codes'] ) ? explode( "\n", sanitize_textarea_field( $posted['test_codes'] ) ) : array();

		wp_send_json_success(
			array(
				'html' => self::get_preview_html( $schema, $entered_codes ),
			)
		);
	}

	/**
	 * @param Warehouse $warehouse
	 *
	 * @return void
	 */
	public static function save_settings( $warehouse ) {
		// Nonce verified in save_page().
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$get_posted = function ( $key ) {
			return isset( $_POST[ $key ] ) ? wc_clean( wp_unslash( $_POST[ $key ] ) ) : '';
		};

		$title = $get_posted( 'warehouse_title' );

		if ( ! empty( $title ) ) {
			$warehouse->set_title( $title );
		}

		$warehouse->set_description( $get_posted( 'warehouse_description' ) );

		$type = $get_posted( 'warehouse_type' );

		if ( array_key_exists( $type, wc_stc_get_warehouse_types() ) ) {
			$warehouse->set_type( $type );
		}

		$warehouse->set_handoff_recipients( $get_posted( 'warehouse_handoff_recipients' ) );
		$warehouse->set_zones( isset( $_POST['warehouse_zones'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['warehouse_zones'] ) ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		// Storage location schema.
		if ( isset( $_POST['warehouse_location_separator'] ) ) {
			$warehouse->set_location_schema( self::get_posted_location_schema( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}

		$warehouse->set_override_address( ! empty( $_POST['warehouse_override_address'] ) );
		$warehouse->set_returns_to_warehouse( ! empty( $_POST['warehouse_returns_to_warehouse'] ) );

		$address = array();

		foreach ( Warehouse::get_address_props() as $prop ) {
			$address[ $prop ] = $get_posted( "warehouse_address_{$prop}" );
		}

		// The country is always posted (select without empty option) - do not store an address consisting of the country only.
		if ( '' === implode( '', array_diff_key( $address, array( 'country' => '' ) ) ) ) {
			$address = array();
		}

		$warehouse->set_address( $address );
		// phpcs:enable

		do_action( 'woocommerce_shiptastic_before_save_warehouse_settings', $warehouse );

		$warehouse->save();
	}

	public static function add_page() {
		$hook = add_submenu_page( 'woocommerce', _x( 'Warehouse', 'shipments', 'shiptastic-for-woocommerce' ), _x( 'Warehouse', 'shipments', 'shiptastic-for-woocommerce' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render_page' ) );

		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'maybe_redirect_to_list' ) );
		}
	}

	/**
	 * The page without (an existing) warehouse: the warehouse list.
	 */
	public static function maybe_redirect_to_list() {
		$warehouse_id = isset( $_GET['warehouse'] ) ? absint( wp_unslash( $_GET['warehouse'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $warehouse_id || ! wc_stc_get_warehouse( $warehouse_id ) ) {
			wp_safe_redirect( self::get_list_url() );
			exit;
		}
	}

	public static function hide_page_from_menu() {
		remove_submenu_page( 'woocommerce', self::PAGE );
	}

	public static function render_page() {
		$warehouse_id = isset( $_GET['warehouse'] ) ? absint( wp_unslash( $_GET['warehouse'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $warehouse_id || ! ( $warehouse = wc_stc_get_warehouse( $warehouse_id ) ) ) {
			return;
		}
		?>
		<div class="wrap woocommerce woocommerce_page_wc-settings wc-shiptastic-warehouse warehouse-<?php echo esc_attr( $warehouse->get_id() ); ?>">
			<h1 class="wp-heading-inline"><?php echo esc_html( $warehouse->get_title() ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( self::get_list_url() ); ?>"><?php echo esc_html_x( 'All warehouses', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
			<hr class="wp-header-end" />

			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success inline"><p><?php echo esc_html_x( 'Your settings have been saved.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<div class="wc-shiptastic-admin-settings">
					<?php \WC_Admin_Settings::output_fields( self::get_settings( $warehouse ) ); ?>
				</div>

				<p class="submit">
					<input type="hidden" name="action" value="woocommerce_stc_save_warehouse_settings" />
					<input type="hidden" name="warehouse_id" value="<?php echo esc_attr( $warehouse->get_id() ); ?>" />
					<button name="save" class="button-primary woocommerce-save-button" type="submit" value="<?php echo esc_attr_x( 'Save changes', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><?php echo esc_html_x( 'Save changes', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					<?php wp_nonce_field( 'woocommerce-stc-warehouse-settings' ); ?>
				</p>
			</form>
		</div>
		<?php
	}

	public static function save_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wc_clean( wp_unslash( $_POST['_wpnonce'] ) ), 'woocommerce-stc-warehouse-settings' ) ) {
			wp_die( '', 400 );
		}

		$warehouse_id = isset( $_POST['warehouse_id'] ) ? absint( wp_unslash( $_POST['warehouse_id'] ) ) : 0;

		if ( ! $warehouse = wc_stc_get_warehouse( $warehouse_id ) ) {
			wp_die( '', 400 );
		}

		self::save_settings( $warehouse );

		wp_safe_redirect( esc_url_raw( add_query_arg( 'updated', 1, self::get_settings_url( $warehouse->get_id() ) ) ) );
		exit;
	}
}
