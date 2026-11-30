<?php

namespace Rest;

use Vendidero\Shiptastic\Warehouse;
use Vendidero\Shiptastic\Warehouse\Helper;
use Vendidero\Shiptastic\Warehouse\ProductCsv;
use WP_REST_Request;

/**
 * Per-warehouse product data: REST API (products, variations, warehouses) and the product CSV export/import.
 */
class ProductWarehousesTest extends \Vendidero\Shiptastic\Tests\Framework\UnitRestTestCase {

	protected $admin;

	protected static $order = 0;

	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_manage_stock', 'yes' );
		Helper::clear_cache();

		// The default warehouse (created on install), the first warehouse otherwise.
		Helper::set_default_warehouse( wc_stc_get_default_warehouse()->get_name() );

		$this->admin = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tearDown(): void {
		parent::tearDown();
		Helper::clear_cache();
	}

	protected function create_warehouse( $title, $props = array() ) {
		$warehouse = new Warehouse();
		$warehouse->set_title( $title );
		$warehouse->set_props( array_merge( array( 'order' => ++self::$order ), $props ) );
		$warehouse->save();

		$default = wc_stc_get_default_warehouse();
		$default->set_order( 100 );
		$default->save();

		Helper::clear_cache();

		return wc_stc_get_warehouse( $warehouse->get_id() );
	}

	protected function get_berlin_schema() {
		return array(
			'separator' => '-',
			'levels'    => array(
				array(
					'name' => 'Aisle',
					'type' => 'alpha',
				),
				array(
					'name' => 'Shelf',
					'type' => 'numeric',
				),
			),
		);
	}

	protected function request( $method, $path, $params = array() ) {
		$request = new WP_REST_Request( $method, '/wc/v3' . $path );

		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
		}

		return $this->server->dispatch( $request );
	}

	protected function get_names( $entries ) {
		return array_column( $entries, 'name' );
	}

	public function test_product_warehouses_rest() {
		$berlin  = $this->create_warehouse( 'Berlin', array( 'location_schema' => $this->get_berlin_schema() ) );
		$partner = $this->create_warehouse( 'Partner', array( 'type' => 'external' ) );
		$default = wc_stc_get_default_warehouse();
		$product = \WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 20 );
		$product->save();

		// New products live in the default warehouse only
		$data = $this->request( 'GET', '/products/' . $product->get_id() )->get_data();
		$this->assertEquals( array( $default->get_name() ), $this->get_names( $data['warehouses'] ) );
		$this->assertTrue( $data['warehouses'][0]['default'] );
		$this->assertEquals( 20, $data['warehouses'][0]['stock'] );

		$response = $this->request(
			'PUT',
			'/products/' . $product->get_id(),
			array(
				'warehouses' => array(
					array(
						'name'     => 'berlin',
						'stock'    => 5,
						'location' => 'b-02',
					),
					array(
						'name'  => 'partner',
						'stock' => null,
					),
					array(
						'name'  => $default->get_name(),
						'stock' => 99,
					),
				),
			)
		);

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();

		// By priority, the default warehouse's stock is the share left (its stock is ignored), locations normalized
		$this->assertEquals( array( 'berlin', 'partner', $default->get_name() ), $this->get_names( $data['warehouses'] ) );
		$this->assertEquals( array( 5, null, 15 ), array_column( $data['warehouses'], 'stock' ) );
		$this->assertEquals( 'B-02', $data['warehouses'][0]['location'] );
		$this->assertEquals( 'Berlin', $data['warehouses'][0]['title'] );

		// Same shape within the edit context
		$data = $this->request( 'GET', '/products/' . $product->get_id(), array( 'context' => 'edit' ) )->get_data();
		$this->assertEquals( array( 5, null, 15 ), array_column( $data['warehouses'], 'stock' ) );

		// The default warehouse's stock is not stored
		$this->assertNull( wc_shiptastic_get_product( $product->get_id() )->get_warehouses( 'edit' )[ $default->get_name() ]['stock'] );

		// Leaving the default warehouse: list the other warehouses only
		$data = $this->request( 'PUT', '/products/' . $product->get_id(), array( 'warehouses' => array( array( 'name' => 'berlin' ) ) ) )->get_data();
		$this->assertEquals( array( 'berlin' ), $this->get_names( $data['warehouses'] ) );
		$this->assertFalse( wc_shiptastic_get_product( $product->get_id() )->is_in_default_warehouse() );

		// No warehouses at all: back to the default warehouse
		$data = $this->request( 'PUT', '/products/' . $product->get_id(), array( 'warehouses' => array() ) )->get_data();
		$this->assertEquals( array( $default->get_name() ), $this->get_names( $data['warehouses'] ) );
		$this->assertTrue( wc_shiptastic_get_product( $product->get_id() )->is_in_default_warehouse() );

		// Invalid entries are rejected, nothing is saved
		foreach ( array(
			array( 'name' => 'unknown' ),
			array(
				'name'     => 'berlin',
				'location' => '1-A',
			),
			array(
				'name'     => 'partner',
				'location' => 'A-1',
			),
			array(
				'name'  => 'berlin',
				'stock' => 'many',
			),
		) as $invalid ) {
			$response = $this->request( 'PUT', '/products/' . $product->get_id(), array( 'warehouses' => array( $invalid ) ) );
			$this->assertEquals( 400, $response->get_status(), wp_json_encode( $invalid ) );
		}

		$this->assertEquals( array(), wc_shiptastic_get_product( $product->get_id() )->get_warehouses( 'edit' ) );
		$this->assertNotEmpty( $berlin );
		$this->assertNotEmpty( $partner );
	}

	public function test_variation_warehouses_rest() {
		$this->create_warehouse( 'Berlin' );
		$default = wc_stc_get_default_warehouse();
		$product = \WC_Helper_Product::create_variation_product();
		$s_prod  = wc_shiptastic_get_product( $product );

		$s_prod->set_warehouses(
			array(
				$default->get_name() => array( 'location' => '1-1' ),
				'berlin'             => array( 'location' => 'BER' ),
			)
		);
		$product->save();

		$variation_id = $product->get_children()[0];
		$path         = '/products/' . $product->get_id() . '/variations/' . $variation_id;

		$response = $this->request(
			'PUT',
			$path,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
				'warehouses'     => array(
					array(
						'name'  => 'berlin',
						'stock' => 4,
					),
					array(
						'name'     => $default->get_name(),
						'location' => '2-1',
					),
				),
			)
		);

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();

		// Membership follows the parent, the location is inherited unless overridden
		$this->assertEquals( array( 'berlin', $default->get_name() ), $this->get_names( $data['warehouses'] ) );
		$this->assertEquals( array( 4, 6 ), array_column( $data['warehouses'], 'stock' ) );
		$this->assertEquals( array( 'BER', '2-1' ), array_column( $data['warehouses'], 'location' ) );

		// Writing the entries back keeps the inherited location
		$this->assertEquals( 200, $this->request( 'PUT', $path, array( 'warehouses' => $data['warehouses'] ) )->get_status() );

		// Variations live in the warehouses of their parent
		$this->create_warehouse( 'Wien' );
		$this->assertEquals( 400, $this->request( 'PUT', $path, array( 'warehouses' => array( array( 'name' => 'wien' ) ) ) )->get_status() );

		$variation = wc_get_product( $variation_id );
		wc_shiptastic_get_product( $variation )->add_warehouse( 'wien', array( 'stock' => 5 ) );
		$variation->save();
		$this->assertEquals( array( 'berlin', $default->get_name() ), $this->get_names( \Vendidero\Shiptastic\Warehouse\ProductData::get_entries( wc_get_product( $variation_id ) ) ) );
		$variation = wc_get_product( $variation_id );
		$variation->delete_meta_data( '_stc_warehouses' );
		wc_shiptastic_get_product( $variation )->set_warehouses(
			array(
				'berlin'             => array( 'stock' => 4 ),
				$default->get_name() => array( 'location' => '2-1' ),
			)
		);
		$variation->save();

		// The variation's own overrides only
		$this->assertEquals(
			array(
				'berlin'             => array(
					'stock'    => 4,
					'location' => '',
				),
				$default->get_name() => array(
					'stock'    => null,
					'location' => '2-1',
				),
			),
			wc_shiptastic_get_product( $variation_id )->get_warehouses( 'edit' )
		);
	}

	public function test_warehouses_endpoint() {
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'Germany' );
		$zone->add_location( 'DE', 'country' );
		$zone->save();

		$this->create_warehouse(
			'Partner',
			array(
				'type'  => 'external',
				'zones' => array( $zone->get_id() ),
			)
		);

		$response = $this->request( 'GET', '/shiptastic/warehouses' );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEquals( array( 'partner', wc_stc_get_default_warehouse()->get_name() ), array_column( $data, 'name' ) );
		$this->assertEquals( 'external', $data[0]['type'] );
		$this->assertEquals( array( $zone->get_id() ), $data[0]['zones'] );
		$this->assertTrue( $data[1]['default'] );

		$data = $this->request( 'GET', '/shiptastic/warehouses', array( 'type' => 'external' ) )->get_data();
		$this->assertEquals( array( 'partner' ), array_column( $data, 'name' ) );

		$this->assertEquals( 'Partner', $this->request( 'GET', '/shiptastic/warehouses/partner' )->get_data()['title'] );
		$this->assertEquals( 404, $this->request( 'GET', '/shiptastic/warehouses/unknown' )->get_status() );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertEquals( 403, $this->request( 'GET', '/shiptastic/warehouses' )->get_status() );
	}

	public function test_csv_export_and_import() {
		$this->create_warehouse( 'Berlin', array( 'location_schema' => $this->get_berlin_schema() ) );
		$this->create_warehouse( 'Partner', array( 'type' => 'dropship' ) );
		$default = wc_stc_get_default_warehouse();
		$product = \WC_Helper_Product::create_simple_product();

		wc_shiptastic_get_product( $product )->set_warehouses(
			array(
				$default->get_name() => array( 'location' => '1-1' ),
				'berlin'             => array(
					'stock'    => 3,
					'location' => 'A-1',
				),
				'partner'            => array(),
			)
		);
		$product->save();

		$columns = ProductCsv::get_columns();

		// No storage locations for the dropship warehouse
		$this->assertEquals(
			array(
				'stc_warehouse__berlin',
				'stc_warehouse_location__berlin',
				'stc_warehouse__partner',
				'stc_warehouse__' . $default->get_name(),
				'stc_warehouse_location__' . $default->get_name(),
			),
			array_keys( $columns )
		);
		$this->assertEquals( 'Warehouse: Berlin', $columns['stc_warehouse__berlin'] );

		// The exporter adds an empty value for each column part of the export
		$row = ProductCsv::export_row( array_fill_keys( array_keys( $columns ), '' ), $product );
		$this->assertEquals(
			array(
				'stc_warehouse__berlin'                             => 3,
				'stc_warehouse_location__berlin'                    => 'A-1',
				'stc_warehouse__partner'                            => 'yes',
				'stc_warehouse__' . $default->get_name()            => 'yes',
				'stc_warehouse_location__' . $default->get_name()   => '1-1',
			),
			$row
		);

		// Columns not exported stay missing
		$this->assertEquals( array( 'id' => 1 ), ProductCsv::export_row( array( 'id' => 1 ), $product ) );

		// Import: stock changes, leaving the partner and the default warehouse, other columns untouched
		$product = ProductCsv::import(
			wc_get_product( $product->get_id() ),
			array(
				'stc_warehouse__berlin'                  => '7',
				'stc_warehouse__partner'                 => '',
				'stc_warehouse__' . $default->get_name() => 'no',
			)
		);
		$product->save();

		$s_product = wc_shiptastic_get_product( $product->get_id() );
		$this->assertEquals(
			array(
				'berlin' => array(
					'stock'    => 7,
					'location' => 'A-1',
				),
			),
			$s_product->get_warehouses( 'edit' )
		);
		$this->assertFalse( $s_product->is_in_default_warehouse() );

		// Back to the default warehouse, untracked stock in Berlin, a location
		$product = ProductCsv::import(
			wc_get_product( $product->get_id() ),
			array(
				'stc_warehouse__berlin'                           => 'yes',
				'stc_warehouse__' . $default->get_name()          => 'yes',
				'stc_warehouse_location__' . $default->get_name() => '1-2',
			)
		);
		$product->save();

		$s_product = wc_shiptastic_get_product( $product->get_id() );
		$this->assertTrue( $s_product->is_in_default_warehouse() );
		$this->assertEquals( array( null, '1-2' ), array( $s_product->get_warehouses( 'edit' )['berlin']['stock'], $s_product->get_warehouse_location() ) );

		// Invalid locations fail the row
		$this->expectException( \Exception::class );
		ProductCsv::import( wc_get_product( $product->get_id() ), array( 'stc_warehouse_location__berlin' => '1-A' ) );
	}

	public function test_csv_import_mapping() {
		$this->create_warehouse( 'Berlin' );

		$default = wc_stc_get_default_warehouse();
		$mapping = ProductCsv::import_default_columns( array() );

		$this->assertEquals( 'stc_warehouse__berlin', $mapping['Warehouse: Berlin'] );
		$this->assertEquals( 'stc_warehouse__' . $default->get_name(), $mapping[ 'Warehouse: ' . $default->get_title() ] );

		$options = ProductCsv::import_mapping_options( array() );
		$this->assertArrayHasKey( 'stc_warehouse_location__berlin', $options['stc_warehouses']['options'] );
	}
}
