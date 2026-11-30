<?php

namespace Vendidero\Shiptastic\Warehouse;

defined( 'ABSPATH' ) || exit;

/**
 * Warehouse columns of the WooCommerce product CSV export/import, two per warehouse:
 *
 * - "Warehouse: {title}" (stc_warehouse__{name}): whether/how the product lives in the warehouse. Empty: not in the
 *   warehouse, "yes": in the warehouse (stock not tracked), a number: in the warehouse with that stock. The default
 *   warehouse: "yes"/"no" (its stock is the share of the WooCommerce stock left), exported in case several
 *   warehouses exist. Variations: a number overrides the stock within the warehouse, empty/"yes": no own stock
 *   (membership follows the parent).
 * - "Storage location: {title}" (stc_warehouse_location__{name}): the storage location within the warehouse
 *   (internal fulfillment warehouses only; variations: empty inherits the parent's location).
 *
 * Columns of a warehouse missing within an imported file leave the product's entry of that warehouse untouched.
 */
class ProductCsv {

	const STOCK_PREFIX = 'stc_warehouse__';

	const LOCATION_PREFIX = 'stc_warehouse_location__';

	public static function init() {
		add_filter( 'woocommerce_product_export_product_default_columns', array( __CLASS__, 'export_columns' ) );
		add_filter( 'woocommerce_product_export_row_data', array( __CLASS__, 'export_row' ), 10, 2 );

		add_filter( 'woocommerce_csv_product_import_mapping_options', array( __CLASS__, 'import_mapping_options' ) );
		add_filter( 'woocommerce_csv_product_import_mapping_default_columns', array( __CLASS__, 'import_default_columns' ) );
		add_filter( 'woocommerce_product_import_pre_insert_product_object', array( __CLASS__, 'import' ), 10, 2 );
	}

	/**
	 * @return string[] column id => column name
	 */
	public static function get_columns() {
		$columns  = array();
		$list     = Helper::get_warehouse_list();
		$multiple = count( $list ) > 1;

		foreach ( $list as $warehouse ) {
			if ( ! $warehouse->is_default() || $multiple ) {
				/* translators: %s: warehouse title */
				$columns[ self::STOCK_PREFIX . $warehouse->get_name() ] = sprintf( _x( 'Warehouse: %s', 'shipments-csv', 'shiptastic-for-woocommerce' ), $warehouse->get_title() );
			}

			if ( $warehouse->is_internal() ) {
				/* translators: %s: warehouse title */
				$columns[ self::LOCATION_PREFIX . $warehouse->get_name() ] = sprintf( _x( 'Storage location: %s', 'shipments-csv', 'shiptastic-for-woocommerce' ), $warehouse->get_title() );
			}
		}

		return $columns;
	}

	public static function export_columns( $columns ) {
		return array_merge( $columns, self::get_columns() );
	}

	/**
	 * @param array $row
	 * @param \WC_Product $product
	 *
	 * @return array
	 */
	public static function export_row( $row, $product ) {
		$s_product = wc_shiptastic_get_product( $product );

		if ( ! $s_product ) {
			return $row;
		}

		$is_variation = (bool) $product->get_parent_id();
		$entries      = $s_product->get_warehouses( 'edit' );
		$in_default   = $s_product->is_in_default_warehouse( 'edit' );

		foreach ( Helper::get_warehouse_list() as $warehouse ) {
			$name       = $warehouse->get_name();
			$entry      = isset( $entries[ $name ] ) ? $entries[ $name ] : null;
			$stock_key  = self::STOCK_PREFIX . $name;
			$location   = self::LOCATION_PREFIX . $name;
			$is_default = $warehouse->is_default();

			// Columns exported only (the exporter adds an empty value for each column part of the export).
			if ( array_key_exists( $stock_key, $row ) ) {
				if ( $is_variation ) {
					$row[ $stock_key ] = $entry && ! is_null( $entry['stock'] ) && ! $is_default ? $entry['stock'] : '';
				} elseif ( $is_default ) {
					$row[ $stock_key ] = $in_default ? 'yes' : 'no';
				} elseif ( $entry ) {
					$row[ $stock_key ] = is_null( $entry['stock'] ) ? 'yes' : $entry['stock'];
				} else {
					$row[ $stock_key ] = '';
				}
			}

			if ( array_key_exists( $location, $row ) ) {
				$row[ $location ] = $entry ? $entry['location'] : '';
			}
		}

		return $row;
	}

	public static function import_mapping_options( $options ) {
		$columns = self::get_columns();

		if ( ! empty( $columns ) ) {
			$options['stc_warehouses'] = array(
				'name'    => _x( 'Warehouses', 'shipments-csv', 'shiptastic-for-woocommerce' ),
				'options' => $columns,
			);
		}

		return $options;
	}

	public static function import_default_columns( $columns ) {
		foreach ( self::get_columns() as $column_id => $column_name ) {
			$columns[ $column_name ] = $column_id;
		}

		// The default warehouse's membership column (also mapped in case a single warehouse exists).
		if ( $default = Helper::get_default_warehouse() ) {
			/* translators: %s: warehouse title */
			$columns[ sprintf( _x( 'Warehouse: %s', 'shipments-csv', 'shiptastic-for-woocommerce' ), $default->get_title() ) ] = self::STOCK_PREFIX . $default->get_name();
		}

		return $columns;
	}

	/**
	 * @param \WC_Product $product
	 * @param array $data
	 *
	 * @return \WC_Product
	 *
	 * @throws \Exception Invalid warehouse data (the row is skipped with the error message).
	 */
	public static function import( $product, $data ) {
		$s_product = is_a( $product, 'WC_Product' ) ? wc_shiptastic_get_product( $product ) : null;

		if ( ! $s_product ) {
			return $product;
		}

		$columns = array();

		foreach ( (array) $data as $key => $value ) {
			if ( 0 === strpos( $key, self::LOCATION_PREFIX ) ) {
				$columns[ substr( $key, strlen( self::LOCATION_PREFIX ) ) ]['location'] = trim( (string) $value );
			} elseif ( 0 === strpos( $key, self::STOCK_PREFIX ) ) {
				$columns[ substr( $key, strlen( self::STOCK_PREFIX ) ) ]['stock'] = trim( (string) $value );
			}
		}

		if ( empty( $columns ) ) {
			return $product;
		}

		$is_variation = (bool) $product->get_parent_id();
		$default      = Helper::get_default_warehouse();
		$in_default   = $is_variation || $s_product->is_in_default_warehouse( 'edit' );
		$entries      = array();

		foreach ( $s_product->get_warehouses( 'edit' ) as $name => $entry ) {
			$entries[ $name ] = array_merge( array( 'name' => $name ), $entry );
		}

		if ( $default && ! $is_variation && $in_default && ! isset( $entries[ $default->get_name() ] ) ) {
			$entries[ $default->get_name() ] = array(
				'name'     => $default->get_name(),
				'stock'    => null,
				'location' => '',
			);
		}

		$parent_warehouses = $is_variation ? Helper::get_product_warehouses( $product->get_parent_id() ) : array();

		if ( $is_variation ) {
			$entries = array_intersect_key( $entries, $parent_warehouses );
		}

		foreach ( $columns as $name => $column ) {
			$warehouse = Helper::get_warehouse_by_name( $name );

			if ( ! $warehouse ) {
				/* translators: %s: warehouse name */
				throw new \Exception( esc_html( sprintf( _x( 'The warehouse "%s" does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), $name ) ) );
			}

			// Variations live in the warehouses of their parent (columns of other warehouses are empty).
			if ( $is_variation && ! array_key_exists( $name, $parent_warehouses ) ) {
				continue;
			}

			$is_default = $default && $default->get_name() === $name;
			$entry      = isset( $entries[ $name ] ) ? $entries[ $name ] : array(
				'name'     => $name,
				'stock'    => null,
				'location' => '',
			);

			if ( array_key_exists( 'stock', $column ) ) {
				$value = strtolower( $column['stock'] );

				if ( $is_variation ) {
					$entry['stock'] = is_numeric( $value ) && ! $is_default ? $value : null;
				} elseif ( $is_default ) {
					$in_default = ! in_array( $value, array( 'no', '0', 'false' ), true );
				} elseif ( '' === $value ) {
					unset( $entries[ $name ] );
					continue;
				} else {
					$entry['stock'] = is_numeric( $value ) ? $value : null;
				}
			}

			if ( array_key_exists( 'location', $column ) ) {
				$entry['location'] = $column['location'];
			}

			$entries[ $name ] = $entry;
		}

		if ( $default && ! $is_variation && ! $in_default ) {
			unset( $entries[ $default->get_name() ] );
		}

		$result = ProductData::set_entries( $product, array_values( $entries ) );

		if ( is_wp_error( $result ) ) {
			throw new \Exception( esc_html( $result->get_error_message() ) );
		}

		return $product;
	}
}
