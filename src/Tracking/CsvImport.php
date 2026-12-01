<?php

namespace Vendidero\Shiptastic\Tracking;

use Vendidero\Shiptastic\Warehouse\Handoff;

defined( 'ABSPATH' ) || exit;

/**
 * Imports tracking numbers from CSV files of any layout (shipment reports of fulfillment partners, exports of label
 * tools or carriers): the delimiter, encoding and header row are detected, columns are mapped to fields by their
 * names (or by hand, see the admin import screen).
 *
 * Rows sharing the same order (or shipment) and tracking number belong to one shipment - files listing one row per
 * item (SKU/GTIN + quantity) ship exactly those items.
 */
class CsvImport {

	/**
	 * @return array field => label
	 */
	public static function get_fields() {
		return apply_filters(
			'woocommerce_shiptastic_tracking_import_fields',
			array(
				'order'        => _x( 'Order number', 'shipments', 'shiptastic-for-woocommerce' ),
				'shipment'     => _x( 'Shipment number', 'shipments', 'shiptastic-for-woocommerce' ),
				'tracking'     => _x( 'Tracking number', 'shipments', 'shiptastic-for-woocommerce' ),
				'provider'     => _x( 'Shipping provider', 'shipments', 'shiptastic-for-woocommerce' ),
				'tracking_url' => _x( 'Tracking link', 'shipments', 'shiptastic-for-woocommerce' ),
				'date_shipped' => _x( 'Date shipped', 'shipments', 'shiptastic-for-woocommerce' ),
				'sku'          => _x( 'Item SKU or GTIN', 'shipments', 'shiptastic-for-woocommerce' ),
				'quantity'     => _x( 'Item quantity', 'shipments', 'shiptastic-for-woocommerce' ),
			)
		);
	}

	/**
	 * Column names (normalized: lowercase, separators as spaces) per field. Exact names win over partial matches.
	 *
	 * @return array field => array( exact => string[], partial => regex, exclude => regex )
	 */
	protected static function get_aliases() {
		return apply_filters(
			'woocommerce_shiptastic_tracking_import_column_aliases',
			array(
				'tracking_url' => array(
					'exact'   => array( 'tracking url', 'tracking link', 'url', 'link', 'tracking page', 'sendungsverfolgung', 'sendungsverfolgung link', 'tracking urls' ),
					'partial' => '/(track|sendungsverfolgung).*(url|link)|\b(url|link)\b/',
				),
				'tracking'     => array(
					'exact'   => array( 'tracking', 'tracking number', 'tracking numbers', 'tracking no', 'tracking nr', 'tracking id', 'tracking code', 'trackingnumber', 'trackingcode', 'tracking ref', 'tracking reference', 'shipment tracking number', 'sendungsnummer', 'paketnummer', 'trackingnummer', 'sendungsverfolgungsnummer', 'waybill', 'waybill number', 'awb', 'awb number', 'consignment number', 'parcel number', 'label number' ),
					'partial' => '/\b(track|tracking|waybill|awb)|sendungsnummer|paketnummer|trackingnummer|consignment/',
					'exclude' => '/url|link|carrier|provider|date|datum|status/',
				),
				'provider'     => array(
					'exact'   => array( 'carrier', 'carrier name', 'carrier code', 'provider', 'shipping provider', 'tracking provider', 'shipping carrier', 'courier', 'courier name', 'versanddienstleister', 'dienstleister', 'paketdienst', 'logistiker' ),
					'partial' => '/carrier|courier|provider|dienstleister|paketdienst/',
				),
				'date_shipped' => array(
					'exact'   => array( 'date shipped', 'ship date', 'shipped date', 'shipping date', 'shipped at', 'shipped on', 'dispatch date', 'dispatched', 'versanddatum', 'versandt am', 'versendet am', 'date' ),
					'partial' => '/(ship|versand|versend|dispatch|sent).*(date|datum| on| at)|(date|datum).*(ship|versand|dispatch)/',
				),
				'quantity'     => array(
					'exact'   => array( 'quantity', 'qty', 'qty shipped', 'quantity shipped', 'shipped quantity', 'menge', 'anzahl', 'units' ),
					'partial' => '/\bqty\b|quantity|menge|anzahl/',
				),
				'sku'          => array(
					'exact'   => array( 'sku', 'product sku', 'item sku', 'artikelnummer', 'art nr', 'artikel nr', 'gtin', 'ean', 'upc', 'barcode', 'product code', 'item code' ),
					'partial' => '/\bsku\b|\bgtin\b|\bean\b|artikelnummer|barcode/',
				),
				'shipment'     => array(
					'exact'   => array( 'shipment', 'sendung', 'sendungs id', 'sendung id', 'shipment number', 'shipment no', 'shipment nr', 'shipment id', 'lieferschein', 'lieferscheinnummer', 'delivery note', 'delivery note number' ),
					'partial' => '/\bshipment\b|\bsendung\b|lieferschein/',
					'exclude' => '/date|status|method|carrier|provider|weight|cost/',
				),
				'order'        => array(
					'exact'   => array( 'order', 'order number', 'order no', 'order nr', 'order id', 'orderid', 'ordernumber', 'order reference', 'order ref', 'bestellnummer', 'bestellung', 'bestell nr', 'bestellung nr', 'auftragsnummer', 'auftrag', 'reference', 'referenz', 'ref', 'external order id', 'shop order id' ),
					'partial' => '/\b(order|bestell|auftrag)/',
					'exclude' => '/date|datum|total|status|amount|summe|mail|name|note|item|line|qty|quantity|value|currency|weight/',
				),
			)
		);
	}

	/**
	 * @param string $name
	 *
	 * @return string
	 */
	protected static function normalize( $name ) {
		$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $name, 'UTF-8' ) : strtolower( (string) $name );
		$name = preg_replace( '/[\s_\-#.:\/()]+/u', ' ', $name );

		return trim( preg_replace( '/\s+/', ' ', $name ) );
	}

	/**
	 * Converts the file to UTF-8 and removes the BOM. Autodetect: UTF-8 or Windows-1252 (exports of spreadsheet apps).
	 *
	 * @param string $content
	 * @param string $encoding The file's character encoding, empty to detect.
	 *
	 * @return string
	 */
	protected static function to_utf8( $content, $encoding = '' ) {
		$content = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $content );

		if ( ! function_exists( 'mb_convert_encoding' ) ) {
			return $content;
		}

		if ( '' !== $encoding && 'UTF-8' !== strtoupper( $encoding ) && in_array( $encoding, self::get_encodings(), true ) ) {
			return mb_convert_encoding( $content, 'UTF-8', $encoding );
		}

		if ( '' === $encoding && ! mb_check_encoding( $content, 'UTF-8' ) ) {
			$content = mb_convert_encoding( $content, 'UTF-8', 'Windows-1252' );
		}

		return $content;
	}

	/**
	 * @return string[] Character encodings supported (mbstring).
	 */
	public static function get_encodings() {
		if ( ! function_exists( 'mb_list_encodings' ) ) {
			return array();
		}

		$encodings = array_values( array_diff( mb_list_encodings(), array( 'pass', 'auto', 'wchar', 'BASE64', 'UUENCODE', 'HTML-ENTITIES', 'Quoted-Printable', '7bit', '8bit' ) ) );
		sort( $encodings, SORT_NATURAL );

		return $encodings;
	}

	/**
	 * @return string[] delimiter => label
	 */
	public static function get_delimiters() {
		return array(
			','  => _x( 'Comma (,)', 'shipments', 'shiptastic-for-woocommerce' ),
			';'  => _x( 'Semicolon (;)', 'shipments', 'shiptastic-for-woocommerce' ),
			"\t" => _x( 'Tab', 'shipments', 'shiptastic-for-woocommerce' ),
			'|'  => _x( 'Pipe (|)', 'shipments', 'shiptastic-for-woocommerce' ),
		);
	}

	/**
	 * @param string $content
	 * @param array $args delimiter ('' detects), has_header (null detects), limit (rows, 0: all)
	 *
	 * @return array delimiter, has_header, headers (column names, empty without header row), rows, columns (count)
	 */
	public static function parse( $content, $args = array() ) {
		$args    = wp_parse_args(
			$args,
			array(
				'delimiter'  => '',
				'has_header' => null,
				'limit'      => 0,
				'encoding'   => '',
			)
		);
		$content = trim( self::to_utf8( $content, $args['encoding'] ) );
		$result  = array(
			'delimiter'  => ',',
			'has_header' => false,
			'headers'    => array(),
			'rows'       => array(),
			'columns'    => 0,
		);

		if ( '' === $content ) {
			return $result;
		}

		$delimiter = $args['delimiter'];

		if ( ! array_key_exists( $delimiter, self::get_delimiters() ) ) {
			$first_line = strtok( $content, "\r\n" );
			$counts     = array();

			foreach ( array_keys( self::get_delimiters() ) as $candidate ) {
				$counts[ $candidate ] = substr_count( $first_line, $candidate );
			}

			arsort( $counts );
			$delimiter = (string) key( $counts );
			$delimiter = $counts[ $delimiter ] > 0 ? $delimiter : ',';
		}

		$result['delimiter'] = $delimiter;

		// fgetcsv supports values containing line breaks (quoted).
		$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $handle, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $handle );

		$rows = array();

		while ( false !== ( $row = fgetcsv( $handle, 0, $delimiter, '"', '\\' ) ) ) {
			$row = array_map(
				function ( $value ) {
					return trim( (string) $value );
				},
				(array) $row
			);

			if ( '' === implode( '', $row ) ) {
				continue;
			}

			$rows[] = $row;

			if ( $args['limit'] > 0 && count( $rows ) > $args['limit'] ) {
				break;
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( empty( $rows ) ) {
			return $result;
		}

		$has_header = is_null( $args['has_header'] ) ? self::is_header_row( $rows[0] ) : (bool) $args['has_header'];

		if ( $has_header ) {
			$result['headers'] = array_shift( $rows );
		}

		$result['has_header'] = $has_header;
		$result['rows']       = $args['limit'] > 0 ? array_slice( $rows, 0, $args['limit'] ) : $rows;
		$result['columns']    = max( array_map( 'count', array_merge( array( $result['headers'] ), $rows ) ) );

		return $result;
	}

	/**
	 * A header row contains known column names (exact names only, values like TRACK-1 match partially) - or no digits
	 * at all (data rows contain numbers).
	 *
	 * @param array $row
	 *
	 * @return bool
	 */
	protected static function is_header_row( $row ) {
		foreach ( $row as $value ) {
			$guess = self::guess_field( $value );

			if ( $guess && 2 === $guess['score'] ) {
				return true;
			}
		}

		return ! preg_match( '/\d/', implode( '', $row ) );
	}

	/**
	 * @param string $name
	 *
	 * @return array field, score (2: exact name, 1: partial match) - empty if unknown.
	 */
	protected static function guess_field( $name ) {
		$name = self::normalize( $name );

		if ( '' === $name ) {
			return array();
		}

		$best = array();

		foreach ( self::get_aliases() as $field => $alias ) {
			if ( in_array( $name, $alias['exact'], true ) ) {
				return array(
					'field' => $field,
					'score' => 2,
				);
			}

			if ( ! $best && ! empty( $alias['partial'] ) && preg_match( $alias['partial'], $name ) && ( empty( $alias['exclude'] ) || ! preg_match( $alias['exclude'], $name ) ) ) {
				$best = array(
					'field' => $field,
					'score' => 1,
				);
			}
		}

		return $best;
	}

	/**
	 * @param array $parsed The result of parse().
	 *
	 * @return array column index => field ('' to skip)
	 */
	public static function guess_mapping( $parsed ) {
		$columns = max( 1, absint( $parsed['columns'] ) );
		$mapping = array_fill( 0, $columns, '' );

		if ( empty( $parsed['has_header'] ) ) {
			// Files without column names: shipment (or order) number, tracking number, provider.
			foreach ( array( 'shipment', 'tracking', 'provider' ) as $index => $field ) {
				if ( $index < $columns ) {
					$mapping[ $index ] = $field;
				}
			}

			return $mapping;
		}

		$candidates = array();

		foreach ( $parsed['headers'] as $index => $name ) {
			if ( $guess = self::guess_field( $name ) ) {
				$candidates[] = array_merge( $guess, array( 'index' => $index ) );
			}
		}

		// Exact names first, columns from left to right.
		usort(
			$candidates,
			function ( $a, $b ) {
				if ( $a['score'] !== $b['score'] ) {
					return $a['score'] > $b['score'] ? -1 : 1;
				}

				return $a['index'] < $b['index'] ? -1 : 1;
			}
		);

		foreach ( $candidates as $candidate ) {
			if ( ! in_array( $candidate['field'], $mapping, true ) && '' === $mapping[ $candidate['index'] ] ) {
				$mapping[ $candidate['index'] ] = $candidate['field'];
			}
		}

		return $mapping;
	}

	/**
	 * @param string $content
	 * @param array $args delimiter, has_header, encoding, mapping (column index => field, guessed if empty),
	 *                    notify (customers), update_existing (replace tracking numbers of shipped shipments)
	 *
	 * @return array shipped (count), updated, skipped (tracking numbers known already), errors (messages per line)
	 */
	public static function import( $content, $args = array() ) {
		$args   = wp_parse_args(
			$args,
			array(
				'delimiter'       => '',
				'has_header'      => null,
				'encoding'        => '',
				'mapping'         => array(),
				'notify'          => true,
				'update_existing' => false,
			)
		);
		$result = array(
			'shipped'       => 0,
			'updated'       => 0,
			'skipped'       => 0,
			'errors'        => array(),
			'mapping_error' => false,
		);
		$parsed = self::parse(
			$content,
			array(
				'delimiter'  => $args['delimiter'],
				'has_header' => $args['has_header'],
				'encoding'   => $args['encoding'],
			)
		);

		if ( empty( $parsed['rows'] ) ) {
			return $result;
		}

		$mapping = ! empty( $args['mapping'] ) ? array_map( 'strval', (array) $args['mapping'] ) : self::guess_mapping( $parsed );
		$fields  = array_flip( array_filter( $mapping ) );

		if ( ! isset( $fields['tracking'] ) || ( ! isset( $fields['order'] ) && ! isset( $fields['shipment'] ) ) ) {
			$result['errors'][]      = _x( 'Please assign the tracking number and the order (or shipment) number to a column.', 'shipments', 'shiptastic-for-woocommerce' );
			$result['mapping_error'] = true;

			return $result;
		}

		// Group rows: one shipment per order/shipment and tracking number.
		$groups = array();
		$offset = $parsed['has_header'] ? 2 : 1;

		foreach ( $parsed['rows'] as $index => $row ) {
			$get = function ( $field ) use ( $row, $fields ) {
				return isset( $fields[ $field ], $row[ $fields[ $field ] ] ) ? trim( (string) $row[ $fields[ $field ] ] ) : '';
			};

			$line     = $index + $offset;
			$shipment = ltrim( $get( 'shipment' ), '#' );
			$order    = ltrim( $get( 'order' ), '#' );
			$tracking = $get( 'tracking' );

			if ( '' === $tracking ) {
				/* translators: %d line number */
				$result['errors'][] = sprintf( _x( 'Line %d: The tracking number is missing.', 'shipments', 'shiptastic-for-woocommerce' ), $line );
				continue;
			}

			if ( '' === $shipment && '' === $order ) {
				/* translators: %d line number */
				$result['errors'][] = sprintf( _x( 'Line %d: The order or shipment number is missing.', 'shipments', 'shiptastic-for-woocommerce' ), $line );
				continue;
			}

			$key = ( '' !== $shipment ? 's:' . $shipment : 'o:' . $order ) . '|' . strtolower( $tracking );

			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'line'         => $line,
					'shipment'     => $shipment,
					'order'        => $order,
					'tracking'     => $tracking,
					'provider'     => $get( 'provider' ),
					'tracking_url' => $get( 'tracking_url' ),
					'date_shipped' => self::parse_date( $get( 'date_shipped' ) ),
					'items'        => array(),
					'codes'        => array(),
				);
			}

			if ( '' !== $get( 'sku' ) ) {
				$sku      = strtolower( $get( 'sku' ) );
				$quantity = '' !== $get( 'quantity' ) ? absint( $get( 'quantity' ) ) : 1;

				$groups[ $key ]['items'][ $sku ] = ( isset( $groups[ $key ]['items'][ $sku ] ) ? $groups[ $key ]['items'][ $sku ] : 0 ) + $quantity;
				$groups[ $key ]['codes'][ $sku ] = $get( 'sku' );
			}
		}

		$callback = function () use ( $groups, $args, &$result ) {
			foreach ( $groups as $group ) {
				$imported = self::import_group( $group, $args['update_existing'] );

				if ( is_wp_error( $imported ) ) {
					/* translators: 1: line number 2: error message */
					$result['errors'][] = sprintf( _x( 'Line %1$d: %2$s', 'shipments', 'shiptastic-for-woocommerce' ), $group['line'], $imported->get_error_message() );
				} elseif ( 'skipped' === $imported ) {
					++$result['skipped'];
				} elseif ( 'updated' === $imported ) {
					++$result['updated'];
				} else {
					++$result['shipped'];
				}
			}
		};

		if ( $args['notify'] ) {
			call_user_func( $callback );
		} else {
			ExternalTracking::run_silently( $callback );
		}

		return $result;
	}

	/**
	 * @param string $date
	 *
	 * @return int|null Timestamp
	 */
	protected static function parse_date( $date ) {
		$date = trim( (string) $date );

		if ( '' === $date ) {
			return null;
		}

		if ( is_numeric( $date ) && strlen( $date ) >= 9 ) {
			return absint( $date );
		}

		// European formats (31.12.2026, 31/12/2026) - strtotime reads slashes as US dates.
		if ( preg_match( '/^(\d{1,2})\.(\d{1,2})\.(\d{2,4})(.*)$/', $date, $matches ) ) {
			$date = sprintf( '%04d-%02d-%02d%s', strlen( $matches[3] ) === 2 ? 2000 + (int) $matches[3] : (int) $matches[3], $matches[2], $matches[1], $matches[4] );
		} elseif ( preg_match( '/^(\d{1,2})\/(\d{1,2})\/(\d{4})(.*)$/', $date, $matches ) && (int) $matches[1] > 12 ) {
			$date = sprintf( '%04d-%02d-%02d%s', $matches[3], $matches[2], $matches[1], $matches[4] );
		}

		try {
			$datetime = new \WC_DateTime( $date, new \DateTimeZone( wc_timezone_string() ) );

			return $datetime->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $shipment_order
	 * @param array $items sku/gtin (lowercase) => quantity
	 * @param array $labels sku/gtin (lowercase) => sku/gtin as listed
	 *
	 * @return array|\WP_Error order item id => quantity
	 */
	protected static function get_order_items( $shipment_order, $items, $labels = array() ) {
		$order_items = array();

		foreach ( $items as $code => $quantity ) {
			$found = false;

			foreach ( $shipment_order->get_order()->get_items( 'line_item' ) as $order_item ) {
				$product = is_callable( array( $order_item, 'get_product' ) ) ? $order_item->get_product() : false;

				if ( ! $product ) {
					continue;
				}

				$codes = array( $product->get_sku() );

				if ( is_callable( array( $product, 'get_global_unique_id' ) ) ) {
					$codes[] = $product->get_global_unique_id();
				}

				$codes = apply_filters( 'woocommerce_shiptastic_tracking_import_item_codes', $codes, $product, $order_item );

				if ( in_array( $code, array_map( 'strtolower', array_filter( array_map( 'strval', $codes ) ) ), true ) ) {
					$order_items[ $order_item->get_id() ] = ( isset( $order_items[ $order_item->get_id() ] ) ? $order_items[ $order_item->get_id() ] : 0 ) + $quantity;
					$found                                = true;
					break;
				}
			}

			if ( ! $found ) {
				/* translators: %s SKU */
				return new \WP_Error( 'unknown_item', sprintf( _x( 'The order contains no item with the SKU or GTIN %s.', 'shipments', 'shiptastic-for-woocommerce' ), isset( $labels[ $code ] ) ? $labels[ $code ] : $code ) );
			}
		}

		return $order_items;
	}

	/**
	 * @param array $group
	 * @param bool $update_existing Whether to replace the tracking number of shipments shipped already.
	 *
	 * @return true|string|\WP_Error true (shipped), updated, skipped (tracking number known already) or the error.
	 */
	protected static function import_group( $group, $update_existing = false ) {
		$args = array(
			'provider'     => $group['provider'],
			'tracking_url' => $group['tracking_url'],
			'date_shipped' => $group['date_shipped'],
			'source'       => 'tracking-import',
		);

		if ( '' !== $group['shipment'] ) {
			$shipment = self::find_shipment( $group['shipment'] );

			if ( is_wp_error( $shipment ) ) {
				return $shipment;
			}

			if ( 0 === strcasecmp( $shipment->get_tracking_id(), $group['tracking'] ) && $shipment->is_shipped() ) {
				return 'skipped';
			}

			if ( $shipment->is_shipped() && $update_existing ) {
				return self::update_shipped( $shipment, $group['tracking'], $args );
			}

			if ( $shipment->is_shipped() ) {
				return new \WP_Error( 'already_shipped', _x( 'The shipment has been shipped already.', 'shipments', 'shiptastic-for-woocommerce' ) );
			}

			ExternalTracking::apply( $shipment, $group['tracking'], $args );
			self::add_order_note( $shipment, $group['tracking'] );

			return true;
		}

		$order_id       = absint( apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $group['order'] ) );
		$shipment_order = $order_id ? wc_stc_get_shipment_order( $order_id ) : false;

		if ( ! $shipment_order ) {
			/* translators: %s order number */
			return new \WP_Error( 'unknown_order', sprintf( _x( 'Order %s does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), $group['order'] ) );
		}

		foreach ( $shipment_order->get_simple_shipments() as $shipment ) {
			if ( 0 === strcasecmp( $shipment->get_tracking_id(), $group['tracking'] ) ) {
				return 'skipped';
			}
		}

		// Items listed: the open shipment containing them or a new shipment for exactly these items.
		if ( ! empty( $group['items'] ) ) {
			$items = self::get_order_items( $shipment_order, $group['items'], $group['codes'] );

			if ( is_wp_error( $items ) ) {
				return $items;
			}

			$shipment = ExternalTracking::add( $shipment_order->get_order(), $group['tracking'], array_merge( $args, array( 'items' => $items ) ) );

			if ( is_wp_error( $shipment ) ) {
				return $shipment;
			}

			self::add_order_note( $shipment, $group['tracking'] );

			return true;
		}

		$open = array_values(
			array_filter(
				$shipment_order->get_simple_shipments(),
				function ( $shipment ) {
					return ! $shipment->is_shipped();
				}
			)
		);

		// Shipments handed off to external warehouses take precedence (e.g. the report of a fulfillment partner).
		$external = array_values(
			array_filter(
				$open,
				function ( $shipment ) {
					return Handoff::get_external_warehouse( $shipment );
				}
			)
		);

		if ( 1 === count( $external ) ) {
			$open = $external;
		}

		if ( count( $open ) > 1 ) {
			/* translators: %s order number */
			return new \WP_Error( 'ambiguous_order', sprintf( _x( 'Order %s has several open shipments, use the shipment number or list the items (SKU) shipped.', 'shipments', 'shiptastic-for-woocommerce' ), $group['order'] ) );
		}

		$shipments = $shipment_order->get_simple_shipments();

		// Fully shipped orders with a single shipment: replace its tracking number.
		if ( empty( $open ) && $update_existing && 1 === count( $shipments ) && ! $shipment_order->needs_shipping() ) {
			return self::update_shipped( current( $shipments ), $group['tracking'], $args );
		}

		if ( 1 === count( $open ) ) {
			$shipment = ExternalTracking::apply( $open[0], $group['tracking'], $args );
		} else {
			// No open shipment: a new shipment for the items left to ship.
			$shipment = ExternalTracking::add( $shipment_order->get_order(), $group['tracking'], $args );

			if ( is_wp_error( $shipment ) ) {
				return $shipment;
			}
		}

		self::add_order_note( $shipment, $group['tracking'] );

		return true;
	}

	/**
	 * Replaces the tracking number of a shipment shipped already (without notifying the customer again).
	 *
	 * @return string updated
	 */
	protected static function update_shipped( $shipment, $tracking, $args ) {
		$previous = $shipment->get_tracking_id();

		$shipment->set_tracking_url( '' );
		ExternalTracking::apply( $shipment, $tracking, $args );

		if ( $order = $shipment->get_order() ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: shipment number 2: previous tracking number 3: new tracking number */
					_x( 'Tracking number of shipment %1$s updated from %2$s to %3$s (tracking import).', 'shipments', 'shiptastic-for-woocommerce' ),
					$shipment->get_shipment_number(),
					'' !== $previous ? $previous : '-',
					$tracking
				)
			);
		}

		return 'updated';
	}

	protected static function add_order_note( $shipment, $tracking ) {
		if ( $order = $shipment->get_order() ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: shipment number 2: tracking number */
					_x( 'Shipment %1$s marked shipped with tracking number %2$s (tracking import).', 'shipments', 'shiptastic-for-woocommerce' ),
					$shipment->get_shipment_number(),
					$tracking
				)
			);
		}
	}

	/**
	 * @param string $shipment_number The shipment number (as shown, e.g. formatted via filter) or id.
	 *
	 * @return \Vendidero\Shiptastic\Shipment|\WP_Error
	 */
	protected static function find_shipment( $shipment_number ) {
		$number = ltrim( $shipment_number, '#' );

		// The shipment id or any number within the formatted shipment number matching it exactly.
		preg_match_all( '/\d+/', $number, $matches );

		foreach ( $matches[0] as $candidate ) {
			$found = wc_stc_get_shipment( absint( $candidate ) );

			if ( $found && 'simple' === $found->get_type() && ( (string) $found->get_id() === $number || (string) $found->get_shipment_number() === $number ) ) {
				return $found;
			}
		}

		/* translators: %s shipment number */
		return new \WP_Error( 'unknown_shipment', sprintf( _x( 'Shipment %s does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), $shipment_number ) );
	}
}
