<?php

use Vendidero\Shiptastic\Tracking\CsvImport;

/**
 * Tracking number CSV imports of different layouts.
 */
class CsvImportTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	/**
	 * @param array $products array( product, quantity )
	 *
	 * @return WC_Order
	 */
	protected function create_order( $products = array() ) {
		$order = wc_create_order();

		if ( empty( $products ) ) {
			$products = array( array( WC_Helper_Product::create_simple_product(), 2 ) );
		}

		foreach ( $products as $product ) {
			$order->add_product( $product[0], $product[1] );
		}

		$order->set_shipping_country( 'DE' );
		$order->set_shipping_postcode( '10115' );
		$order->set_billing_email( 'test@example.org' );
		$order->calculate_totals();
		$order->set_status( 'processing' );
		$order->save();

		return $order;
	}

	protected function get_shipments( $order ) {
		return wc_stc_get_shipment_order( $order->get_id() )->get_simple_shipments();
	}

	public function test_mapping_by_column_names() {
		$parsed = CsvImport::parse( "Order Date,Order #,Order Total,Tracking-Nr.,Shipping Carrier,Tracking URL,Ship Date,Customer Name\n2026-11-30,1001,49.90,1Z999,UPS,https://ups.com/1Z999,2026-12-01,Max" );

		$this->assertTrue( $parsed['has_header'] );
		$this->assertEquals( array( '', 'order', '', 'tracking', 'provider', 'tracking_url', 'date_shipped', '' ), CsvImport::guess_mapping( $parsed ) );

		// German column names, semicolon separated
		$parsed = CsvImport::parse( "Bestellnummer;Sendungsnummer;Versanddienstleister;Versanddatum;Artikelnummer;Menge\n1001;00340434;DHL;01.12.2026;ABC;1" );
		$this->assertEquals( ';', $parsed['delimiter'] );
		$this->assertEquals( array( 'order', 'tracking', 'provider', 'date_shipped', 'sku', 'quantity' ), CsvImport::guess_mapping( $parsed ) );

		// Tabs, no header row: shipment, tracking, provider
		$parsed = CsvImport::parse( "123\tTRACK-1\tUPS" );
		$this->assertFalse( $parsed['has_header'] );
		$this->assertEquals( "\t", $parsed['delimiter'] );
		$this->assertEquals( array( 'shipment', 'tracking', 'provider' ), CsvImport::guess_mapping( $parsed ) );

		// Quoted values incl. separators and line breaks, Windows-1252 encoding
		$parsed = CsvImport::parse( mb_convert_encoding( "Order;Tracking;Note\n1001;\"T-1\";\"Grüße;\nzweite Zeile\"", 'Windows-1252', 'UTF-8' ) );
		$this->assertCount( 1, $parsed['rows'] );
		$this->assertEquals( "Grüße;\nzweite Zeile", $parsed['rows'][0][2] );
	}

	public function test_import_by_order() {
		$order = $this->create_order();
		$csv   = "Order ID\tTracking Number\tCarrier\tTracking URL\tShip Date\n" . $order->get_order_number() . "\tLX123456789DE\tSome Carrier\thttps://example.org/track/LX123456789DE\t01.12.2026\n";

		$result = CsvImport::import( $csv );
		$this->assertEquals( 1, $result['shipped'], wc_print_r( $result, true ) );
		$this->assertEmpty( $result['errors'] );

		$shipment = current( $this->get_shipments( $order ) );
		$this->assertEquals( 'LX123456789DE', $shipment->get_tracking_id() );
		$this->assertEquals( 'Some Carrier', $shipment->get_shipping_provider_title() );
		$this->assertEquals( 'https://example.org/track/LX123456789DE', $shipment->get_tracking_url() );
		$this->assertEquals( '2026-12-01', $shipment->get_date_sent()->date( 'Y-m-d' ) );
		$this->assertTrue( $shipment->is_shipped() );

		// Importing the file again skips known tracking numbers.
		$result = CsvImport::import( $csv );
		$this->assertEquals( array( 0, 1 ), array( $result['shipped'], $result['skipped'] ) );
		$this->assertEmpty( $result['errors'] );
	}

	public function test_import_per_item_rows() {
		$product_a = WC_Helper_Product::create_simple_product();
		$product_a->set_sku( 'SKU-A-' . wp_generate_password( 4, false ) );
		$product_a->save();
		$product_b = WC_Helper_Product::create_simple_product();
		$product_b->set_sku( 'SKU-B-' . wp_generate_password( 4, false ) );
		$product_b->save();

		$order  = $this->create_order( array( array( $product_a, 2 ), array( $product_b, 1 ) ) );
		$number = $order->get_order_number();

		// Two parcels: product A (2 rows of 1 unit) and product B, one row per item.
		$csv    = "order,sku,qty,tracking\n{$number},{$product_a->get_sku()},1,PARCEL-1\n{$number},{$product_a->get_sku()},1,PARCEL-1\n{$number},{$product_b->get_sku()},1,PARCEL-2\n{$number},UNKNOWN,1,PARCEL-3\n";
		$result = CsvImport::import( $csv );

		$this->assertEquals( 2, $result['shipped'] );
		$this->assertCount( 1, $result['errors'] );
		$this->assertStringContainsString( 'Line 5', $result['errors'][0] );
		$this->assertStringContainsString( 'UNKNOWN', $result['errors'][0] );

		$tracking = array();

		foreach ( $this->get_shipments( $order ) as $shipment ) {
			foreach ( $shipment->get_items() as $item ) {
				$tracking[ $shipment->get_tracking_id() ][ $item->get_sku() ] = $item->get_quantity();
			}
		}

		$this->assertEquals(
			array(
				'PARCEL-1' => array( $product_a->get_sku() => 2 ),
				'PARCEL-2' => array( $product_b->get_sku() => 1 ),
			),
			$tracking
		);
	}

	public function test_import_options() {
		$order = $this->create_order();

		// Required columns missing.
		$result = CsvImport::import( "order,carrier\n" . $order->get_order_number() . ",UPS", array() );
		$this->assertTrue( $result['mapping_error'] );

		// Custom mapping (e.g. chosen by hand): reference column holds the order number.
		$csv    = "Ref;Code;Foo\n" . $order->get_order_number() . ';CUSTOM-1;bar';
		$result = CsvImport::import(
			$csv,
			array(
				'mapping' => array( 'order', 'tracking', '' ),
				'notify'  => false,
			)
		);
		$this->assertEquals( 1, $result['shipped'] );
		$this->assertEquals( 'CUSTOM-1', current( $this->get_shipments( $order ) )->get_tracking_id() );
		$this->assertFalse( \Vendidero\Shiptastic\Tracking\ExternalTracking::is_silent() );

		// Unknown orders, missing values.
		$result = CsvImport::import( "order,tracking\n99999999,T-1\n123,\n" );
		$this->assertEquals( 0, $result['shipped'] );
		$this->assertCount( 2, $result['errors'] );
		$this->assertStringContainsString( 'Line 2', $result['errors'][1] );
		$this->assertStringContainsString( 'Line 3', $result['errors'][0] );
	}

	public function test_update_existing_and_encoding() {
		$order = $this->create_order();
		$csv   = "order;tracking\n" . $order->get_order_number() . ";FIRST-1\n";

		$this->assertEquals( 1, CsvImport::import( $csv )['shipped'] );

		// Shipped already: an error unless updating shipped shipments is enabled.
		$csv    = "order;tracking\n" . $order->get_order_number() . ";CORRECTED-1\n";
		$result = CsvImport::import( $csv );
		$this->assertEquals( 0, $result['shipped'] + $result['updated'] );
		$this->assertCount( 1, $result['errors'] );

		$result = CsvImport::import( $csv, array( 'update_existing' => true ) );
		$this->assertEquals( array( 0, 1 ), array( $result['shipped'], $result['updated'] ) );
		$shipment = current( $this->get_shipments( $order ) );
		$this->assertEquals( 'CORRECTED-1', $shipment->get_tracking_id() );
		$this->assertTrue( $shipment->is_shipped() );

		// By shipment number too.
		$csv    = "shipment;tracking\n" . $shipment->get_shipment_number() . ";CORRECTED-2\n";
		$result = CsvImport::import( $csv, array( 'update_existing' => true ) );
		$this->assertEquals( 1, $result['updated'] );
		$this->assertEquals( 'CORRECTED-2', wc_stc_get_shipment( $shipment->get_id() )->get_tracking_id() );

		// Explicit character encoding.
		$parsed = CsvImport::parse( mb_convert_encoding( "Order;Tracking;Note\n1;T;Straße", 'ISO-8859-15', 'UTF-8' ), array( 'encoding' => 'ISO-8859-15' ) );
		$this->assertEquals( 'Straße', $parsed['rows'][0][2] );
		$this->assertContains( 'ISO-8859-15', CsvImport::get_encodings() );
	}

	/**
	 * @return array order item id => quantity per shipment (tracking number => items)
	 */
	protected function get_layout( $order ) {
		$layout = array();

		foreach ( $this->get_shipments( $order ) as $shipment ) {
			$key = $shipment->get_tracking_id() ? $shipment->get_tracking_id() : 'open-' . $shipment->get_id();

			foreach ( $shipment->get_items() as $item ) {
				$layout[ $key ][ $item->get_sku() ] = $item->get_quantity();
			}

			ksort( $layout[ $key ] );
		}

		ksort( $layout );

		return $layout;
	}

	protected function create_sku_product( $prefix ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( $prefix . '-' . wp_generate_password( 4, false ) );
		$product->save();

		return $product;
	}

	public function test_item_rows_ship_exactly_the_items_listed() {
		$a     = $this->create_sku_product( 'A' );
		$b     = $this->create_sku_product( 'B' );
		$order = $this->create_order( array( array( $a, 2 ), array( $b, 1 ) ) );
		$open  = wc_stc_create_shipment( wc_stc_get_shipment_order( $order->get_id() ) );
		$no    = $order->get_order_number();

		$this->assertEquals( 3, $open->get_item_count() );

		// 1 of 3 units: split off, the open shipment keeps the rest.
		$result = CsvImport::import( "order,sku,qty,tracking\n{$no},{$a->get_sku()},1,PARCEL-1\n" );
		$this->assertEquals( 1, $result['shipped'], wc_print_r( $result, true ) );
		$this->assertEquals(
			array(
				'open-' . $open->get_id() => array( $a->get_sku() => 1, $b->get_sku() => 1 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				'PARCEL-1'                => array( $a->get_sku() => 1 ),
			),
			$this->get_layout( $order )
		);
		$this->assertFalse( wc_stc_get_shipment( $open->get_id() )->is_shipped() );

		// More units listed than left to ship: nothing changes.
		$result = CsvImport::import( "order,sku,qty,tracking\n{$no},{$a->get_sku()},5,PARCEL-X\n" );
		$this->assertEquals( 0, $result['shipped'] );
		$this->assertStringContainsString( 'no 5 units', $result['errors'][0] );
		$this->assertCount( 2, $this->get_shipments( $order ) );

		// Exactly the items of the open shipment: the open shipment is shipped.
		$result = CsvImport::import( "order,sku,qty,tracking\n{$no},{$b->get_sku()},1,PARCEL-2\n{$no},{$a->get_sku()},1,PARCEL-2\n" );
		$this->assertEquals( 1, $result['shipped'] );
		$this->assertEquals( 'PARCEL-2', wc_stc_get_shipment( $open->get_id() )->get_tracking_id() );
		$this->assertTrue( wc_stc_get_shipment( $open->get_id() )->is_shipped() );
		$this->assertCount( 2, $this->get_shipments( $order ) );
	}

	public function test_item_rows_merge_open_shipments() {
		$a     = $this->create_sku_product( 'A' );
		$b     = $this->create_sku_product( 'B' );
		$order = $this->create_order( array( array( $a, 1 ), array( $b, 1 ) ) );
		$order_shipment = wc_stc_get_shipment_order( $order->get_id() );
		$items = array_values( $order->get_items() );

		$first  = wc_stc_create_shipment( $order_shipment, array( 'items' => array( $items[0]->get_id() => 1 ) ) );
		$second = wc_stc_create_shipment( wc_stc_get_shipment_order( $order->get_id() ), array( 'items' => array( $items[1]->get_id() => 1 ) ) );
		$no     = $order->get_order_number();

		// Both items in one parcel: the open shipments are emptied (deleted), one shipment ships both.
		$result = CsvImport::import( "order,sku,qty,tracking\n{$no},{$a->get_sku()},1,PARCEL-3\n{$no},{$b->get_sku()},1,PARCEL-3\n" );
		$this->assertEquals( 1, $result['shipped'], wc_print_r( $result, true ) );
		$ids = array_map(
			function ( $shipment ) {
				return $shipment->get_id();
			},
			$this->get_shipments( $order )
		);
		$this->assertNotContains( $first->get_id(), $ids );
		$this->assertNotContains( $second->get_id(), $ids );
		$this->assertEquals( array( 'PARCEL-3' => array( $a->get_sku() => 1, $b->get_sku() => 1 ) ), $this->get_layout( $order ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}
}
