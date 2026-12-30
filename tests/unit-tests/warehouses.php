<?php

use Vendidero\Shiptastic\Backorders;
use Vendidero\Shiptastic\ShippingMethod\MethodHelper;
use Vendidero\Shiptastic\Warehouse;
use Vendidero\Shiptastic\Warehouse\Allocation;
use Vendidero\Shiptastic\Warehouse\Stock;

/**
 * Warehouse based package splitting, shipment warehouses and backorder handling.
 */
class Warehouses extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_shiptastic_enable_auto_packing', 'no' );
		update_option( 'woocommerce_manage_stock', 'yes' );
		\Vendidero\Shiptastic\Warehouse\Helper::clear_cache();
	}

	public function tearDown(): void {
		parent::tearDown();
		\Vendidero\Shiptastic\Warehouse\Helper::clear_cache();
	}

	protected static $order = 0;

	protected function create_warehouse( $title, $props = array() ) {
		$warehouse = new Warehouse();
		$warehouse->set_title( $title );
		$warehouse->set_props( array_merge( array( 'order' => ++self::$order ), $props ) );
		$warehouse->save();

		return wc_stc_get_warehouse( $warehouse->get_id() );
	}

	/**
	 * @return Warehouse The default warehouse (created on install), sorted after the test warehouses by default.
	 */
	protected function get_default( $order = 100 ) {
		$default = wc_stc_get_default_warehouse();
		$default->set_order( $order );
		$default->save();

		return wc_stc_get_warehouse( $default->get_id() );
	}

	/**
	 * @param array $props
	 * @param array $warehouses warehouse name => stock (null: not tracked) or entry array
	 * @param string $ship_separately_via
	 *
	 * @return WC_Product
	 */
	protected function create_product( $props = array(), $warehouses = array(), $ship_separately_via = '' ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_props( $props );

		$s_product = wc_shiptastic_get_product( $product );
		$entries   = array();

		foreach ( (array) $warehouses as $name => $entry ) {
			if ( is_int( $name ) ) {
				$name  = $entry;
				$entry = null;
			}

			$entries[ $name ] = is_array( $entry ) ? $entry : array( 'stock' => $entry );
		}

		$s_product->set_warehouses( $entries );

		if ( $ship_separately_via ) {
			$s_product->set_ship_separately_via( $ship_separately_via );
		}

		$product->save();

		return wc_get_product( $product->get_id() );
	}

	protected function create_zone( $name, $countries ) {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( $name );

		foreach ( $countries as $country ) {
			$zone->add_location( $country, 'country' );
		}

		$zone->save();

		return $zone->get_id();
	}

	/**
	 * @param array $lines Array of [ product, quantity ]
	 * @param array $shipping_line_meta
	 *
	 * @return WC_Order
	 */
	protected function create_order( $lines, $shipping_line_meta = array(), $status = 'processing' ) {
		$order = wc_create_order();

		foreach ( $lines as $line ) {
			list( $product, $quantity ) = $line;

			$item = new WC_Order_Item_Product();
			$item->set_props(
				array(
					'product'  => $product,
					'quantity' => $quantity,
					'subtotal' => 10 * $quantity,
					'total'    => 10 * $quantity,
				)
			);
			$order->add_item( $item );
		}

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_props(
			array(
				'method_title' => 'Flat rate',
				'method_id'    => 'flat_rate',
				'instance_id'  => 1,
				'total'        => '5',
			)
		);

		foreach ( $shipping_line_meta as $key => $value ) {
			$shipping->add_meta_data( $key, $value, true );
		}

		$order->add_item( $shipping );
		$order->set_shipping_first_name( 'Max' );
		$order->set_shipping_last_name( 'Mustermann' );
		$order->set_shipping_address_1( 'Musterstr. 12' );
		$order->set_shipping_postcode( '12222' );
		$order->set_shipping_city( 'Berlin' );
		$order->set_shipping_country( 'DE' );
		$order->set_status( $status );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	protected function get_order_item( $order_id, $product ) {
		$order = wc_get_order( $order_id );

		foreach ( $order->get_items() as $item ) {
			if ( $item->get_product_id() === $product->get_id() ) {
				return $item;
			}
		}

		return null;
	}

	protected function get_shipment_order( $order ) {
		/**
		 * Pre-existing: Product::get_customs_description() reads an internal meta key via get_meta()
		 * which triggers a notice whenever shipment items are created (fails other suites too).
		 */

		if ( $cache = \Vendidero\Shiptastic\Caches\Helper::get_cache_object( 'shipment-orders' ) ) {
			$cache->remove( is_numeric( $order ) ? $order : $order->get_id() );
		}

		return wc_stc_get_shipment_order( is_numeric( $order ) ? $order : $order->get_id() );
	}

	protected function get_shipment_quantities( $shipment ) {
		$quantities = array();

		foreach ( $shipment->get_items() as $item ) {
			$quantities[ $item->get_product_id() ] = $item->get_quantity();
		}

		return $quantities;
	}

	public function test_warehouse_props() {
		$default = $this->get_default();
		$de      = $this->create_zone( 'Germany', array( 'DE' ) );
		$at      = $this->create_zone( 'Austria', array( 'AT' ) );
		$berlin  = $this->create_warehouse(
			'Berlin',
			array(
				'zones'            => array( $de, (string) $at, 0 ),
				'override_address' => true,
				'address'          => array(
					'company'   => 'Lager Berlin',
					'address_1' => 'Hafenstr. 5',
					'postcode'  => '10115',
					'city'      => 'Berlin',
					'country'   => 'DE',
					'unknown'   => 'ignored',
				),
			)
		);

		$this->assertEquals( 'berlin', $berlin->get_name() );
		$this->assertEquals( 'self', $berlin->get_type() );
		$this->assertFalse( $berlin->is_group() );

		// The default warehouse (created on install) ships everything without a warehouse: location ''.
		$this->assertTrue( $default->is_default() );
		$this->assertFalse( $berlin->is_default() );
		$this->assertEquals( '', $default->get_location_name() );
		$this->assertEquals( 'berlin', $berlin->get_location_name() );
		$this->assertEquals( $default->get_name(), \Vendidero\Shiptastic\Warehouse\Helper::get_location( '' )->get_name() );
		$this->assertEquals( $default->get_name(), \Vendidero\Shiptastic\Warehouse\Helper::get_location( 'does-not-exist' )->get_name() );

		// Priority: sort order
		$this->assertEquals( array( 'berlin', $default->get_name() ), array_map( function ( $w ) { return $w->get_name(); }, wc_stc_get_warehouse_list() ) ); // phpcs:ignore Generic.Functions.FunctionCallArgumentSpacing

		// Zones (none: all zones)
		$this->assertEquals( array( $de, $at, 0 ), $berlin->get_zones() );
		$this->assertTrue( $berlin->serves_zone( $at ) );
		$this->assertTrue( $berlin->serves_zone( 0 ) );
		$this->assertFalse( $berlin->serves_zone( $at + 100 ) );
		$this->assertTrue( $berlin->serves_zone( null ) );
		$this->assertTrue( $default->serves_zone( $at + 100 ) );

		// Deleted zones do not count, all deleted: all zones
		$wien = $this->create_warehouse( 'Wien', array( 'zones' => array( $at ) ) );
		( new WC_Shipping_Zone( $at ) )->delete();
		$this->assertEquals( array( $de, 0 ), wc_stc_get_warehouse( $berlin->get_id() )->get_zones() );
		$this->assertEquals( array(), wc_stc_get_warehouse( $wien->get_id() )->get_zones() );
		$this->assertTrue( wc_stc_get_warehouse( $wien->get_id() )->serves_zone( $de ) );
		$this->assertEquals( array( $at ), wc_stc_get_warehouse( $wien->get_id() )->get_zones( 'edit' ) );
		$wien->delete( true );

		// Every warehouse may use a custom sender address
		$this->assertTrue( $berlin->has_address() );
		$this->assertArrayNotHasKey( 'unknown', $berlin->get_address() );
		$sender = $berlin->get_sender_address();
		$this->assertEquals( 'Hafenstr.', $sender['street'] );
		$this->assertEquals( '5', $sender['street_number'] );

		$berlin->set_override_address( false );
		$this->assertFalse( $berlin->has_address() );
		$this->assertEquals( wc_stc_get_shipment_setting_address_fields( 'shipper' ), $berlin->get_sender_address() );

		// Another default
		\Vendidero\Shiptastic\Warehouse\Helper::set_default_warehouse( 'berlin' );
		$this->assertEquals( 'berlin', wc_stc_get_default_warehouse()->get_name() );
		$this->assertEquals( '', wc_stc_get_warehouse( $berlin->get_id() )->get_location_name() );
		\Vendidero\Shiptastic\Warehouse\Helper::set_default_warehouse( $default->get_name() );
	}

	public function test_product_warehouses_and_stock() {
		$default = $this->get_default();
		$this->create_warehouse( 'Berlin' );
		$this->create_warehouse( 'Wien' );

		$product   = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array(
				'berlin'               => array(
					'stock'    => 3,
					'location' => 'a-01',
				),
				'wien'                 => array( 'stock' => '' ),
				'unknown'              => array( 'stock' => 5 ),
				$default->get_name()   => array( 'location' => 'B-02' ),
			)
		);
		$s_product = wc_shiptastic_get_product( $product );

		// All warehouses, the default first in case it has the highest priority (here: last)
		$this->assertEquals( array( 'berlin', 'wien', $default->get_name() ), array_keys( \Vendidero\Shiptastic\Warehouse\Helper::get_product_warehouses( $product ) ) );
		$this->assertEquals( 'A-01', $s_product->get_warehouse_location( 'view', 'berlin' ) );
		$this->assertEquals( 'B-02', $s_product->get_warehouse_location() );

		// Stock: tracked per warehouse, the default holds the rest of the total, not tracked = available
		$this->assertEquals( 3, Stock::get_stock( $product, 'berlin' ) );
		$this->assertNull( Stock::get_stock( $product, 'wien' ) );
		$this->assertEquals( 7, Stock::get_stock( $product, $default ) );
		$this->assertTrue( Stock::is_available( $product, 'wien', 100 ) );
		$this->assertFalse( Stock::is_available( $product, 'berlin', 4 ) );
		$this->assertFalse( Stock::exceeds_total( $product ) );

		$product->set_stock_quantity( 2 );
		$this->assertEquals( 0, Stock::get_stock( $product, $default ) );
		$this->assertTrue( Stock::exceeds_total( $product ) );

		// Products not managing stock: available everywhere
		$this->assertNull( Stock::get_stock( $this->create_product( array(), array( 'berlin' => 1 ) ), 'berlin' ) );

		// Variations: the parent's warehouses, own stock/location (empty: the parent's location)
		$variable  = WC_Helper_Product::create_variation_product();
		$s_parent  = wc_shiptastic_get_product( $variable );
		$s_parent->set_warehouses(
			array(
				'berlin' => array( 'location' => 'A-01' ),
				'wien'   => array( 'location' => 'W-01' ),
			)
		);
		$variable->save();

		$variation = wc_get_product( current( $variable->get_children() ) );
		$variation->set_props(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 8,
			)
		);
		wc_shiptastic_get_product( $variation )->set_warehouses(
			array(
				'berlin' => array( 'stock' => 5 ),
				'wien'   => array( 'location' => 'W-09' ),
			)
		);
		$variation->save();
		$variation = wc_get_product( $variation->get_id() );

		$warehouses = wc_shiptastic_get_product( $variation )->get_warehouses();
		$this->assertEquals( array( 'stock' => 5, 'location' => 'A-01' ), $warehouses['berlin'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertEquals( array( 'stock' => null, 'location' => 'W-09' ), $warehouses['wien'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertEquals( 5, Stock::get_stock( $variation, 'berlin' ) );
		$this->assertEquals( 3, Stock::get_stock( $variation, $default ) );
	}

	public function test_allocation() {
		$de      = $this->create_zone( 'Germany', array( 'DE' ) );
		$at      = $this->create_zone( 'Austria', array( 'AT' ) );
		$default = $this->get_default();
		$berlin  = $this->create_warehouse( 'Berlin', array( 'zones' => array( $de ) ) );
		$wien    = $this->create_warehouse( 'Wien', array( 'zones' => array( $at ) ) );

		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array(
				'berlin' => 2,
				'wien'   => 3,
			)
		);

		$this->assertEquals( $de, Allocation::get_zone_id( array( 'country' => 'DE' ) ) );
		$this->assertEquals( 0, Allocation::get_zone_id( array( 'country' => 'FR' ) ) );
		$this->assertNull( Allocation::get_zone_id( array() ) );

		// The first warehouse (priority) serving the zone with enough stock
		$this->assertEquals( 'berlin', Allocation::get_warehouse_name( $product, 2, $de ) );
		// Not enough stock in Berlin: the default (serves all zones, holds 5)
		$this->assertEquals( $default->get_name(), Allocation::get_warehouse_name( $product, 4, $de ) );
		// Austria: Wien
		$this->assertEquals( 'wien', Allocation::get_warehouse_name( $product, 3, $at ) );
		// Not enough stock anywhere: the highest priority candidate (rest: backorder)
		$this->assertEquals( 'berlin', Allocation::get_warehouse_name( $product, 50, $de ) );
		// Other zones: the default only
		$this->assertEquals( $default->get_name(), Allocation::get_warehouse_name( $product, 1, 0 ) );

		// Products not in a warehouse: the default
		$this->assertEquals( $default->get_name(), Allocation::get_warehouse_name( $this->create_product(), 1, $de ) );
		$this->assertEquals( '', wc_stc_get_product_location_name( $this->create_product() ) );

		// A default with the highest priority ships as long as it has stock
		$this->get_default( 0 );
		$this->assertEquals( $default->get_name(), Allocation::get_warehouse_name( $product, 5, $de ) );
		// Nobody has 6: the highest priority candidate (the default)
		$this->assertEquals( $default->get_name(), Allocation::get_warehouse_name( $product, 6, $de ) );
	}

	public function test_product_not_in_default_warehouse() {
		$de      = $this->create_zone( 'Germany', array( 'DE' ) );
		$default = $this->get_default( 0 );
		$berlin  = $this->create_warehouse( 'Berlin', array( 'zones' => array( $de ) ) );

		$product   = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' )
		);
		$s_product = wc_shiptastic_get_product( $product );

		// Living in the default warehouse too: the default has the priority
		$this->assertTrue( $s_product->is_in_default_warehouse() );
		$this->assertEquals( $default->get_name(), Allocation::get_warehouse_name( $product, 1, $de ) );

		// Stored in Berlin only
		$s_product->set_in_default_warehouse( false );
		$product->save();
		$product = wc_get_product( $product->get_id() );

		$this->assertFalse( wc_shiptastic_get_product( $product )->is_in_default_warehouse() );
		$this->assertEquals( array( 'berlin' ), array_keys( \Vendidero\Shiptastic\Warehouse\Helper::get_product_warehouses( $product ) ) );
		$this->assertEquals( 0, Stock::get_stock( $product, $default ) );
		$this->assertEquals( 'berlin', Allocation::get_warehouse_name( $product, 1, $de ) );
		$this->assertEquals( 'berlin', wc_stc_get_product_warehouse_name( $product ) );
		// Zones Berlin does not serve: still Berlin (the product's own warehouse)
		$this->assertEquals( 'berlin', Allocation::get_warehouse_name( $product, 1, 0 ) );

		// Variations follow their parent
		$variable = WC_Helper_Product::create_variation_product();
		$s_parent = wc_shiptastic_get_product( $variable );
		$s_parent->add_warehouse( 'berlin' );
		$s_parent->set_in_default_warehouse( false );
		$variable->save();
		$variation = wc_get_product( current( $variable->get_children() ) );
		$this->assertFalse( wc_shiptastic_get_product( $variation )->is_in_default_warehouse() );
		$this->assertEquals( 'berlin', Allocation::get_warehouse_name( $variation, 1, $de ) );

		// Without another warehouse the product stays in the default warehouse
		$lonely = $this->create_product();
		wc_shiptastic_get_product( $lonely )->set_in_default_warehouse( false );
		$lonely->save();
		$lonely = wc_get_product( $lonely->get_id() );
		$this->assertFalse( wc_shiptastic_get_product( $lonely )->is_in_default_warehouse( 'edit' ) );
		$this->assertTrue( wc_shiptastic_get_product( $lonely )->is_in_default_warehouse() );
		$this->assertEquals( $default->get_name(), Allocation::get_warehouse_name( $lonely, 1, $de ) );

		// Admin: unchecking the default row
		$admin_product = WC_Helper_Product::create_simple_product();
		$_POST['_stc_warehouses'] = array(
			'berlin' => array(
				'in'       => '1',
				'location' => '',
			),
			$default->get_name() => array( 'location' => 'A-1' ),
		);
		\Vendidero\Shiptastic\Admin\Admin::save_product( $admin_product );
		$admin_product->save();
		unset( $_POST['_stc_warehouses'] );

		$admin_product = wc_shiptastic_get_product( wc_get_product( $admin_product->get_id() ) );
		$this->assertFalse( $admin_product->is_in_default_warehouse() );
		$this->assertEquals( array( 'berlin' ), array_keys( $admin_product->get_warehouses() ) );
	}

	public function test_split_cart_packages() {
		$de = $this->create_zone( 'Germany', array( 'DE' ) );
		$this->get_default();
		$this->create_warehouse( 'Berlin', array( 'zones' => array( $de ) ) );
		$this->create_warehouse( 'Wien' );

		$products = array(
			'default'  => $this->create_product(),
			'berlin'   => $this->create_product( array(), array( 'berlin' ) ),
			'both'     => $this->create_product( array(), array( 'berlin', 'wien' ) ),
			'wien'     => $this->create_product( array(), array( 'wien' ) ),
			'be_dhl'   => $this->create_product( array(), array( 'berlin' ), 'dhl' ),
			'dhl_only' => $this->create_product( array(), array(), 'dhl' ),
		);

		$contents = array();

		foreach ( $products as $key => $product ) {
			$contents[ $key ] = array(
				'data'       => $product,
				'quantity'   => 1,
				'line_total' => 10,
			);
		}

		$package = array(
			'contents'        => $contents,
			'contents_cost'   => 60,
			'applied_coupons' => array( 'free' ),
			'destination'     => array( 'country' => 'DE' ),
		);

		$packages = MethodHelper::split_cart_packages( array( $package ) );
		$by_key   = array();

		foreach ( $packages as $split ) {
			$by_key[ ( isset( $split['location'] ) ? $split['location'] : '' ) . ':' . ( isset( $split['shipping_provider'] ) ? $split['shipping_provider'] : '' ) ] = $split;
		}

		$this->assertEqualsCanonicalizing( array( ':', 'berlin:', 'wien:', 'berlin:dhl', ':dhl' ), array_keys( $by_key ) );
		$this->assertEquals( array( 'default' ), array_keys( $by_key[':']['contents'] ) );
		$this->assertEquals( array( 'free' ), $by_key[':']['applied_coupons'] );
		// Germany: Berlin has the higher priority
		$this->assertEquals( array( 'berlin', 'both' ), array_keys( $by_key['berlin:']['contents'] ) );
		$this->assertEquals( 20, $by_key['berlin:']['contents_cost'] );
		$this->assertEquals( array( 'wien' ), array_keys( $by_key['wien:']['contents'] ) );
		$this->assertEquals( array( 'be_dhl' ), array_keys( $by_key['berlin:dhl']['contents'] ) );
		$this->assertEquals( array(), $by_key['berlin:dhl']['applied_coupons'] );
		$this->assertEquals( array( 'dhl_only' ), array_keys( $by_key[':dhl']['contents'] ) );

		// France: Berlin does not serve it, the product in both ships from Wien, the Berlin-only product from the default
		$package['destination'] = array( 'country' => 'FR' );
		$packages               = MethodHelper::split_cart_packages( array( $package ) );
		$locations              = array();

		foreach ( $packages as $split ) {
			foreach ( array_keys( $split['contents'] ) as $key ) {
				$locations[ $key ] = isset( $split['location'] ) ? $split['location'] : '';
			}
		}

		$this->assertEquals( 'wien', $locations['both'] );
		$this->assertEquals( '', $locations['berlin'] );
	}

	/**
	 * Cart lines sharing a stock (the same product twice, variations managed by their parent) claim the warehouse
	 * stock one after another.
	 */
	public function test_split_cart_packages_claims_stock_per_line() {
		$this->get_default();
		$this->create_warehouse( 'Berlin', array( 'order' => 0 ) );

		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' => 3 )
		);

		$line    = array(
			'data'       => $product,
			'quantity'   => 2,
			'line_total' => 10,
		);
		$package = array(
			'contents'      => array(
				'a' => $line,
				'b' => $line,
			),
			'contents_cost' => 20,
			'destination'   => array( 'country' => 'DE' ),
		);

		$locations = array();

		foreach ( MethodHelper::split_cart_packages( array( $package ) ) as $split ) {
			foreach ( array_keys( $split['contents'] ) as $key ) {
				$locations[ $key ] = isset( $split['location'] ) ? $split['location'] : '';
			}
		}

		// Berlin holds 3: the second line ships from the default warehouse
		$this->assertEquals(
			array(
				'a' => 'berlin',
				'b' => '',
			),
			$locations
		);
	}

	public function test_rate_meta() {
		$product = $this->create_product();
		$rate    = new WC_Shipping_Rate( 'flat_rate:1', 'Flat', 10, array(), 'flat_rate', 1 );
		$rate    = MethodHelper::register_rate_meta(
			$rate,
			array(
				'package' => array(
					'contents' => array(
						'a' => array(
							'data'     => $product,
							'quantity' => 2,
						),
						'b' => array(
							'data'     => $product,
							'quantity' => 3,
						),
					),
					'location' => 'nord',
				),
			),
			'flat_rate:1'
		);

		$meta = $rate->get_meta_data();

		$this->assertEquals( 5, $meta['_packaged_items'][ $product->get_id() ]['quantity'] );
		$this->assertEquals( 'nord', $meta['_location'] );
	}

	public function test_order_shipments_split_by_location() {
		$this->get_default();
		$this->create_warehouse( 'Berlin' );
		$this->create_warehouse( 'Wien' );

		$p_default = $this->create_product();
		$p_berlin  = $this->create_product( array(), array( 'berlin' ) );
		$p_wien    = $this->create_product( array(), array( 'wien' ) );
		$order     = $this->create_order( array( array( $p_default, 2 ), array( $p_berlin, 1 ), array( $p_wien, 3 ) ) );

		// The checkout stored the warehouse of the Wien item: Berlin instead
		$item = $this->get_order_item( $order->get_id(), $p_wien );
		$item->update_meta_data( '_stc_warehouse', 'berlin' );
		$item->save();

		$shipments   = $this->get_shipment_order( $order )->create_shipments();
		$by_location = array();

		foreach ( $shipments as $shipment ) {
			$by_location[ $shipment->get_location() ] = wc_stc_get_shipment( $shipment->get_id() );
		}

		$this->assertEqualsCanonicalizing( array( '', 'berlin' ), array_keys( $by_location ) );
		$this->assertEquals( array( $p_default->get_id() => 2 ), $this->get_shipment_quantities( $by_location[''] ) );
		$this->assertEquals(
			array(
				$p_berlin->get_id() => 1,
				$p_wien->get_id()   => 3,
			),
			$this->get_shipment_quantities( $by_location['berlin'] )
		);
		$this->assertEquals( array( 'berlin' ), $by_location['berlin']->get_warehouses() );
		$this->assertCount( 1, wc_stc_get_shipments( array( 'order_id' => $order->get_id(), 'location' => 'berlin' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_order_shipments_use_shipping_line_location() {
		$this->create_warehouse( 'Berlin' );

		$product = $this->create_product();
		$order   = $this->create_order(
			array( array( $product, 2 ) ),
			array(
				'_packaged_items' => array( $product->get_id() => array( 'quantity' => 2 ) ),
				'_location'       => 'berlin',
			)
		);

		$shipments = $this->get_shipment_order( $order )->create_shipments();

		$this->assertCount( 1, $shipments );
		$this->assertEquals( 'berlin', current( $shipments )->get_location() );
	}

	public function test_manual_shipment_location_from_items() {
		$default = $this->get_default();
		$this->create_warehouse( 'Berlin' );

		$p_berlin  = $this->create_product( array(), array( 'berlin' ) );
		$p_default = $this->create_product();
		$order     = $this->create_order( array( array( $p_berlin, 1 ), array( $p_default, 1 ) ) );

		$order_shipment = $this->get_shipment_order( $order );
		$berlin_item    = $this->get_order_item( $order->get_id(), $p_berlin );

		$shipment = wc_stc_create_shipment( $order_shipment, array( 'items' => array( $berlin_item->get_id() => 1 ) ) );
		$this->assertEquals( 'berlin', $shipment->get_location() );
		$this->assertEquals( array( 'berlin' ), $shipment->get_warehouses() );

		// Items of different warehouses -> the default location, all warehouses are known
		$order    = $this->create_order( array( array( $p_berlin, 1 ), array( $p_default, 1 ) ) );
		$shipment = wc_stc_create_shipment( $this->get_shipment_order( $order->get_id() ) );
		$this->assertEquals( '', $shipment->get_location() );
		$this->assertEqualsCanonicalizing( array( 'berlin', $default->get_name() ), $shipment->get_warehouses() );
	}

	public function test_shipment_sender_address_from_warehouse() {
		$this->get_default();
		$this->create_warehouse(
			'Hamburg',
			array(
				'override_address' => true,
				'address'          => array(
					'company'   => 'Lager Nord',
					'address_1' => 'Hafenstr. 5',
					'postcode'  => '20095',
					'city'      => 'Hamburg',
					'country'   => 'DE',
				),
			)
		);

		$product   = $this->create_product( array(), array( 'hamburg' ) );
		$order     = $this->create_order( array( array( $product, 1 ) ) );
		$shipments = $this->get_shipment_order( $order )->create_shipments();
		$shipment  = current( $shipments );

		$this->assertEquals( 'hamburg', $shipment->get_location() );
		$this->assertEquals( 'Hamburg', $shipment->get_sender_city() );
		$this->assertEquals( 'Lager Nord', $shipment->get_sender_company() );
	}

	public function test_warehouse_stock_reduced_and_restored() {
		$default = $this->get_default();
		$this->create_warehouse( 'Berlin' );

		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' => 4 )
		);

		// Berlin (priority) has the quantity: its stock is reduced along with the total
		$order = $this->create_order( array( array( $product, 3 ) ) );
		wc_reduce_stock_levels( $order->get_id() );

		$product = wc_get_product( $product->get_id() );
		$item    = $this->get_order_item( $order->get_id(), $product );
		$this->assertEquals( 'berlin', $item->get_meta( '_stc_warehouse' ) );
		$this->assertEquals( 7, $product->get_stock_quantity() );
		$this->assertEquals( 1, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 6, Stock::get_stock( $product, $default ) );

		// Not enough in Berlin: the default ships, Berlin keeps its stock
		$order2 = $this->create_order( array( array( $product, 2 ) ) );
		wc_reduce_stock_levels( $order2->get_id() );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( $default->get_name(), $this->get_order_item( $order2->get_id(), $product )->get_meta( '_stc_warehouse' ) );
		$this->assertEquals( 1, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 4, Stock::get_stock( $product, $default ) );

		// Cancelled: restored
		wc_increase_stock_levels( $order->get_id() );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 8, $product->get_stock_quantity() );
		$this->assertEquals( 4, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 4, Stock::get_stock( $product, $default ) );
	}

	public function test_warehouse_stock_follows_order_edits() {
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

		$this->get_default();
		$this->create_warehouse( 'Berlin' );

		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' => 5 )
		);

		$order = $this->create_order( array( array( $product, 4 ) ) );
		wc_reduce_stock_levels( $order->get_id() );
		$this->assertEquals( 1, Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' ) );

		// Admin: quantity lowered to 1 -> 3 back to Berlin
		$item = $this->get_order_item( $order->get_id(), $product );
		$item->set_quantity( 1 );
		wc_maybe_adjust_line_item_product_stock( $item );
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 9, $product->get_stock_quantity() );
		$this->assertEquals( 4, Stock::get_stock( $product, 'berlin' ) );

		// Admin: raised to 3 -> 2 more from Berlin
		$item = $this->get_order_item( $order->get_id(), $product );
		$item->set_quantity( 3 );
		wc_maybe_adjust_line_item_product_stock( $item );
		$this->assertEquals( 2, Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' ) );

		// Refund with restock: 1 back to Berlin
		wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => 0,
				'line_items'     => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => 0,
					),
				),
				'restock_items'  => true,
			)
		);
		$this->assertEquals( 3, Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' ) );

		// Line removed (quantity 0): the rest back to Berlin
		$item = $this->get_order_item( $order->get_id(), $product );
		wc_maybe_adjust_line_item_product_stock( $item, 0 );
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 5, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 10, $product->get_stock_quantity() );
	}

	/**
	 * A warehouse lacking units (line stored on it, e.g. by the checkout) does not drop below 0: restoring gives back
	 * the units taken from it only, the rest goes back to the default warehouse.
	 */
	public function test_warehouse_stock_shortfall_is_restored_to_the_default() {
		$default = $this->get_default();
		$this->create_warehouse( 'Berlin' );

		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' => 2 )
		);

		$order = $this->create_order( array( array( $product, 5 ) ), array(), 'pending' );
		$item  = $this->get_order_item( $order->get_id(), $product );
		$item->update_meta_data( '_stc_warehouse', 'berlin' );
		$item->save();

		wc_reduce_stock_levels( $order->get_id() );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 0, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 5, Stock::get_stock( $product, $default ) );

		// Partial restock (1): the unit came from the default warehouse
		$item = $this->get_order_item( $order->get_id(), $product );
		wc_create_refund(
			array(
				'order_id'      => $order->get_id(),
				'amount'        => 0,
				'line_items'    => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => 0,
					),
				),
				'restock_items' => true,
			)
		);

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 0, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 6, Stock::get_stock( $product, $default ) );

		// Cancelled: Berlin gets its 2 units back, nothing moves between the warehouses
		wc_increase_stock_levels( $order->get_id() );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 10, $product->get_stock_quantity() );
		$this->assertEquals( 2, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 8, Stock::get_stock( $product, $default ) );
	}

	/**
	 * Warehouse stock records copied to another order item (e.g. subscription renewals) are not restored.
	 */
	public function test_copied_warehouse_stock_record_is_ignored() {
		$this->get_default();
		$this->create_warehouse( 'Berlin' );

		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' => 5 )
		);

		$order = $this->create_order( array( array( $product, 2 ) ) );
		wc_reduce_stock_levels( $order->get_id() );
		$this->assertEquals( 3, Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' ) );

		// A renewal order copies the item meta (without WooCommerce's _reduced_stock)
		$source  = $this->get_order_item( $order->get_id(), $product );
		$renewal = $this->create_order( array( array( $product, 2 ) ), array(), 'pending' );
		$item    = $this->get_order_item( $renewal->get_id(), $product );

		foreach ( array( '_stc_warehouse', '_stc_warehouse_reduced' ) as $key ) {
			$item->update_meta_data( $key, $source->get_meta( $key ) );
		}

		$item->save();

		$this->assertEquals( 3, Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' ) );
		$this->assertEquals( '', $this->get_order_item( $renewal->get_id(), $product )->get_meta( '_stc_warehouse_reduced' ) );

		// The renewal reduces its own stock
		wc_reduce_stock_levels( $renewal->get_id() );
		$this->assertEquals( 1, Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' ) );
	}

	/**
	 * Saving the product form keeps warehouse stock changed by orders meanwhile, unless the stock was edited.
	 */
	public function test_product_form_keeps_stock_changed_meanwhile() {
		$default = $this->get_default();
		$this->create_warehouse( 'Berlin' );

		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' => 5 )
		);

		// The form was loaded with Berlin = 5, an order takes 2 meanwhile
		$order = $this->create_order( array( array( $product, 2 ) ) );
		wc_reduce_stock_levels( $order->get_id() );
		$this->assertEquals( 3, Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' ) );

		$save = function ( $stock ) use ( $product, $default ) {
			$_POST['_stc_warehouses'] = array(
				$default->get_name() => array( 'in' => 1 ),
				'berlin'             => array(
					'in'             => 1,
					'stock'          => $stock,
					'original_stock' => '5',
					'location'       => '',
				),
			);

			$the_product = wc_get_product( $product->get_id() );
			\Vendidero\Shiptastic\Admin\Admin::save_product( $the_product );
			$the_product->save();
			unset( $_POST['_stc_warehouses'] );

			return Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' );
		};

		// Unchanged within the form: the current stock is kept
		$this->assertEquals( 3, $save( '5' ) );
		// Edited although changed meanwhile: not updated (like WooCommerce's stock quantity)
		$this->assertEquals( 3, $save( '8' ) );

		$_POST['_stc_warehouses'] = array(
			$default->get_name() => array( 'in' => 1 ),
			'berlin'             => array(
				'in'             => 1,
				'stock'          => '8',
				'original_stock' => '3',
			),
		);
		$the_product = wc_get_product( $product->get_id() );
		\Vendidero\Shiptastic\Admin\Admin::save_product( $the_product );
		$the_product->save();
		unset( $_POST['_stc_warehouses'] );

		// Edited, unchanged meanwhile: updated
		$this->assertEquals( 8, Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' ) );
	}

	/**
	 * Switching the default warehouse keeps the stock and warehouses of the products.
	 */
	public function test_default_warehouse_switch() {
		$main  = $this->get_default( 0 );
		$this->create_warehouse( 'Berlin' );
		$this->create_warehouse( 'Wien' );

		$both = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' => array( 'stock' => 4, 'location' => 'B-1' ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		);
		$main_only = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 7,
			)
		);
		$wien_only = $this->create_product( array(), array( 'wien' => 2 ) );
		wc_shiptastic_get_product( $wien_only )->set_in_default_warehouse( false );
		$wien_only->save();

		$this->assertEquals( 6, Stock::get_stock( wc_get_product( $both->get_id() ), $main ) );

		$this->assertTrue( \Vendidero\Shiptastic\Warehouse\DefaultSwitch::start( 'berlin' ) );
		$this->assertTrue( \Vendidero\Shiptastic\Warehouse\DefaultSwitch::is_running() );
		$this->assertWPError( \Vendidero\Shiptastic\Warehouse\DefaultSwitch::start( 'wien' ) );

		// Prepared, the previous default stays active meanwhile
		$state = \Vendidero\Shiptastic\Warehouse\DefaultSwitch::get_running();

		foreach ( array( $both, $main_only, $wien_only ) as $product ) {
			\Vendidero\Shiptastic\Warehouse\DefaultSwitch::prepare( wc_get_product( $product->get_id() ), $state );
		}

		$state['last_id'] = PHP_INT_MAX - 1;
		update_option( \Vendidero\Shiptastic\Warehouse\DefaultSwitch::OPTION, $state, false );
		$this->assertEquals( $main->get_name(), wc_stc_get_default_warehouse()->get_name() );

		// An order placed meanwhile ships from the current default (main): the prepared state follows
		$order = $this->create_order( array( array( $both, 2 ) ) );
		wc_reduce_stock_levels( $order->get_id() );
		$this->assertEquals( $main->get_name(), $this->get_order_item( $order->get_id(), $both )->get_meta( '_stc_warehouse' ) );

		\Vendidero\Shiptastic\Warehouse\DefaultSwitch::process_batch();
		Warehouse\Helper::clear_cache();

		$this->assertFalse( \Vendidero\Shiptastic\Warehouse\DefaultSwitch::is_running() );
		$this->assertEquals( 'berlin', wc_stc_get_default_warehouse()->get_name() );

		// Main keeps its share (tracked now), Berlin's share is derived
		$product = wc_get_product( $both->get_id() );
		$this->assertEquals( 8, $product->get_stock_quantity() );
		$this->assertEquals( 4, Stock::get_stock( $product, $main->get_name() ) );
		$this->assertEquals( 4, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 'B-1', wc_shiptastic_get_product( $product )->get_warehouse_location( 'view', 'berlin' ) );
		$this->assertTrue( wc_shiptastic_get_product( $product )->is_in_default_warehouse() );

		// Products of the previous default only: they stay there, they do not live in the new default
		$product = wc_get_product( $main_only->get_id() );
		$this->assertEquals( array( $main->get_name() ), array_keys( Warehouse\Helper::get_product_warehouses( $product ) ) );
		$this->assertEquals( 7, Stock::get_stock( $product, $main->get_name() ) );

		// Products of other warehouses only: unchanged
		$this->assertEquals( array( 'wien' ), array_keys( Warehouse\Helper::get_product_warehouses( wc_get_product( $wien_only->get_id() ) ) ) );

		// The order is cancelled: the units go back to main
		wc_increase_stock_levels( $order->get_id() );
		$product = wc_get_product( $both->get_id() );
		$this->assertEquals( 6, Stock::get_stock( $product, $main->get_name() ) );
		$this->assertEquals( 4, Stock::get_stock( $product, 'berlin' ) );

		$this->assertEquals( 0, (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key IN ('_stc_warehouses_next', '_stc_exclude_default_next')" ) );

		Warehouse\Helper::set_default_warehouse( $main->get_name() );
	}

	/**
	 * Warehouse stock is a row of its own, changed by orders atomically: saving a product loaded before keeps the change.
	 */
	public function test_warehouse_stock_updates_are_atomic() {
		global $wpdb;

		$default = $this->get_default();
		$this->create_warehouse( 'Berlin' );

		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' => array( 'stock' => 5, 'location' => 'A-1' ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		);

		// Stored separately: locations within _stc_warehouses, the stock as a row of its own
		$this->assertEquals( array( 'berlin' => array( 'location' => 'A-1' ) ), get_post_meta( $product->get_id(), '_stc_warehouses', true ) );
		$this->assertEquals( 5, (int) get_post_meta( $product->get_id(), '_stc_warehouse_stock_berlin', true ) );

		// Loaded before the order (e.g. another request)
		$stale = wc_get_product( $product->get_id() );

		$order = $this->create_order( array( array( $product, 2 ) ) );
		wc_reduce_stock_levels( $order->get_id() );
		$this->assertEquals( 3, (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stc_warehouse_stock_berlin'", $product->get_id() ) ) );

		$stale->set_name( 'Renamed' );
		$stale->save();
		$this->assertEquals( 3, Stock::get_stock( wc_get_product( $product->get_id() ), 'berlin' ) );

		// More than in stock: the stored stock becomes negative, read as 0 (the rest came from the default warehouse)
		Stock::update_stock( $product->get_id(), 'berlin', -5 );
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( -2, wc_shiptastic_get_product( $product )->get_warehouses( 'edit' )['berlin']['stock'] );
		$this->assertEquals( 0, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 8, Stock::get_stock( $product, $default ) );

		// Warehouses not tracking the stock are left alone
		$this->assertFalse( Stock::update_stock( $product->get_id(), $default->get_name(), -1 ) );

		// Leaving a warehouse removes its stock row, deleting a warehouse as well
		wc_shiptastic_get_product( $product )->set_warehouses( array( $default->get_name() => array() ) );
		$product->save();
		$this->assertEquals( '', get_post_meta( $product->get_id(), '_stc_warehouse_stock_berlin', true ) );

		$other = $this->create_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ), array( 'berlin' => 1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		Warehouse\Helper::get_warehouse_by_name( 'berlin' )->delete( true );
		$this->assertEquals( '', get_post_meta( $other->get_id(), '_stc_warehouse_stock_berlin', true ) );
	}

	/**
	 * Changing the default warehouse without keeping the products/stock of the previous default.
	 */
	public function test_default_warehouse_set_without_update() {
		$main = $this->get_default( 0 );
		$this->create_warehouse( 'Berlin' );

		$both      = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			),
			array( 'berlin' => 4 )
		);
		$main_only = $this->create_product();

		$this->assertTrue( \Vendidero\Shiptastic\Warehouse\DefaultSwitch::set_default( 'berlin' ) );
		Warehouse\Helper::clear_cache();

		$this->assertEquals( 'berlin', wc_stc_get_default_warehouse()->get_name() );
		$this->assertEquals( '', get_post_meta( $both->get_id(), '_stc_warehouse_stock_berlin', true ) );
		$this->assertEquals( 10, Stock::get_stock( wc_get_product( $both->get_id() ), 'berlin' ) );
		$this->assertEquals( array( 'berlin' ), array_keys( Warehouse\Helper::get_product_warehouses( wc_get_product( $main_only->get_id() ) ) ) );

		Warehouse\Helper::set_default_warehouse( $main->get_name() );
	}

	public function test_allocation_on_stock_reduction_counts_the_line() {
		$default = $this->get_default( 0 );
		$this->create_warehouse( 'Berlin' );

		// The default (priority) holds exactly the quantity: it ships (although WooCommerce reduced the total already)
		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 7,
			),
			array( 'berlin' => 2 )
		);

		$order = $this->create_order( array( array( $product, 5 ) ) );
		wc_reduce_stock_levels( $order->get_id() );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( $default->get_name(), $this->get_order_item( $order->get_id(), $product )->get_meta( '_stc_warehouse' ) );
		$this->assertEquals( 2, Stock::get_stock( $product, 'berlin' ) );
		$this->assertEquals( 0, Stock::get_stock( $product, $default ) );
	}

	public function test_pick_lines_name_their_warehouse() {
		$default = $this->get_default();
		$this->create_warehouse( 'Berlin' );

		$p_berlin  = $this->create_product( array(), array( 'berlin' => array( 'location' => 'A-1' ) ) );
		$p_default = $this->create_product();

		// One warehouse: no titles
		$order = $this->create_order( array( array( $p_berlin, 1 ) ) );
		$lines = \Vendidero\Shiptastic\BulkFulfillments\Actions\Pick::get_line_locations( $order, array_keys( $order->get_items() ) );
		$this->assertEquals( '', current( $lines )['warehouse_title'] );
		$this->assertEquals( 'A-1', current( $lines )['location'] );

		// Lines from two warehouses: each names its warehouse
		$order = $this->create_order( array( array( $p_berlin, 1 ), array( $p_default, 1 ) ) );
		$lines = \Vendidero\Shiptastic\BulkFulfillments\Actions\Pick::get_line_locations( $order, array_keys( $order->get_items() ) );
		$this->assertEqualsCanonicalizing( array( 'Berlin', $default->get_title() ), wp_list_pluck( $lines, 'warehouse_title' ) );
	}

	public function test_external_fulfillment_and_dropship() {
		$mails = array();
		$catch = function ( $args ) use ( &$mails ) {
			// Hand-off e-mails only (not e.g. WooCommerce's new order e-mail).
			if ( false !== strpos( $args['subject'], 'Please ship order' ) ) {
				$mails[] = $args;
			}

			return $args;
		};
		add_filter( 'wp_mail', $catch );

		$this->get_default();
		$third_party = $this->create_warehouse(
			'Fulfillment Partner',
			array(
				'type'               => 'external',
				'handoff_recipients' => 'ops@3pl.example, invalid',
			)
		);
		$supplier    = $this->create_warehouse(
			'Supplier',
			array(
				'type'               => 'dropship',
				'handoff_recipients' => 'orders@supplier.example',
			)
		);

		$this->assertFalse( $third_party->is_internal() );
		$this->assertFalse( $supplier->is_internal() );
		$this->assertTrue( $supplier->is_dropship() );
		$this->assertTrue( wc_stc_get_default_warehouse()->is_internal() );
		$this->assertEquals( 'ops@3pl.example', $third_party->get_handoff_recipients() );

		$p_own      = $this->create_product();
		$p_external = $this->create_product( array(), array( 'fulfillmentpartner' ) );
		$p_dropship = $this->create_product( array(), array( 'supplier' ) );

		$order = $this->create_order( array( array( $p_own, 1 ), array( $p_external, 2 ), array( $p_dropship, 1 ) ) );
		$order->set_status( 'on-hold' );
		$order->save();

		// Needs fulfillment: the external/dropship shipments are created and handed off
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'processing' );
		$order->save();

		$shipments = array();

		foreach ( $this->get_shipment_order( $order )->get_simple_shipments() as $shipment ) {
			$shipments[ $shipment->get_location() ] = $shipment;
		}

		$this->assertEqualsCanonicalizing( array( 'fulfillmentpartner', 'supplier' ), array_keys( $shipments ) );

		foreach ( $shipments as $shipment ) {
			$this->assertNotFalse( as_next_scheduled_action( \Vendidero\Shiptastic\Warehouse\Handoff::HOOK, array( 'shipment_id' => $shipment->get_id() ), \Vendidero\Shiptastic\Warehouse\Handoff::GROUP ) );
			$this->assertTrue( \Vendidero\Shiptastic\Warehouse\Handoff::hand_off( $shipment->get_id() ) );
		}

		$this->assertCount( 2, $mails );
		$by_to = array_column( $mails, null, 'to' );
		$this->assertStringContainsString( 'Please ship order #' . $order->get_order_number(), $by_to['ops@3pl.example']['subject'] );
		$this->assertStringContainsString( 'pick, pack and ship', $by_to['ops@3pl.example']['message'] );
		$this->assertStringContainsString( 'Musterstr. 12', $by_to['ops@3pl.example']['message'] );
		$this->assertStringContainsString( 'directly to our customer', $by_to['orders@supplier.example']['message'] );

		// Waiting for the partner: ready for shipping, handed off once
		$external = wc_stc_get_shipment( $shipments['fulfillmentpartner']->get_id() );
		$this->assertEquals( 'ready-for-shipping', $external->get_status() );
		$this->assertNotEmpty( $external->get_meta( '_handoff_date' ) );
		$this->assertEquals( array( $p_external->get_id() => 2 ), $this->get_shipment_quantities( $external ) );
		$this->assertFalse( \Vendidero\Shiptastic\Warehouse\Handoff::hand_off( $external->get_id() ) );
		$this->assertCount( 2, $mails );

		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertNotEmpty( preg_grep( '/handed off to Fulfillment Partner/', $notes ) );

		// The internal package is not touched (no shipment, queued)
		$this->assertCount( 2, $this->get_shipment_order( $order )->get_simple_shipments() );

		// The queue holds the internal package only
		\Vendidero\Shiptastic\BulkFulfillments\QueueSync::sync_order( $order->get_id() );
		$this->assertEquals( array( '' ), array_values( array_map( function ( $item ) { return $item->get_location(); }, \Vendidero\Shiptastic\BulkFulfillments\Queue::get_by_order( $order->get_id() ) ) ) ); // phpcs:ignore Generic.Functions.FunctionCallArgumentSpacing

		// Switching a warehouse to internal fulfillment: queued after the re-sync (the queue is active with workflows)
		$workflow = new \Vendidero\Shiptastic\BulkFulfillments\Workflow();
		$workflow->set_props(
			array(
				'title' => 'Pick',
				'steps' => array( 'pick' ),
			)
		);
		$workflow->save();

		$supplier->set_type( 'self' );
		$supplier->save();
		$this->assertNotFalse( as_next_scheduled_action( \Vendidero\Shiptastic\BulkFulfillments\QueueSync::RECONCILE_HOOK ) );

		remove_filter( 'wp_mail', $catch );
	}

	public function test_tracking_report_import_and_api() {
		$this->get_default();
		$partner = $this->create_warehouse(
			'Partner',
			array(
				'type'               => 'external',
				'handoff_recipients' => 'ops@3pl.example',
			)
		);

		$product = $this->create_product( array(), array( 'partner' ) );
		$orders  = array();

		foreach ( array( 1, 2, 3 ) as $i ) {
			$orders[ $i ] = $this->create_order( array( array( $product, 1 ) ) );
		}

		$shipments = array();

		foreach ( $orders as $i => $order ) {
			$shipments[ $i ] = current( $this->get_shipment_order( $order )->get_simple_shipments() );
			$this->assertNotEmpty( $shipments[ $i ], 'Shipment created for the external warehouse' );
			\Vendidero\Shiptastic\Warehouse\Handoff::hand_off( $shipments[ $i ]->get_id() );
		}

		// Report link: secret per shipment
		$shipment = wc_stc_get_shipment( $shipments[1]->get_id() );
		$url      = \Vendidero\Shiptastic\Warehouse\Handoff::get_report_url( $shipment );
		$this->assertStringContainsString( 'stc-shipment-report=' . $shipment->get_id(), $url );
		$this->assertEquals( 32, strlen( $shipment->get_meta( '_handoff_token' ) ) );

		$method = new ReflectionMethod( '\Vendidero\Shiptastic\Warehouse\ShipmentReport', 'get_requested_shipment' );
		$method->setAccessible( true );
		$_GET['stc-shipment-report'] = $shipment->get_id();
		$_REQUEST['token']           = 'wrong';
		$this->assertNull( $method->invoke( null ) );
		$_REQUEST['token'] = $shipment->get_meta( '_handoff_token' );
		$this->assertEquals( $shipment->get_id(), $method->invoke( null )->get_id() );
		unset( $_GET['stc-shipment-report'], $_REQUEST['token'] );

		// Reporting it shipped
		$this->assertWPError( \Vendidero\Shiptastic\Warehouse\Handoff::report_shipped( $shipment, '' ) );
		$this->assertTrue( \Vendidero\Shiptastic\Warehouse\Handoff::report_shipped( $shipment, 'TRACK-1', '', 'report link' ) );
		$shipment = wc_stc_get_shipment( $shipment->get_id() );
		$this->assertEquals( 'shipped', $shipment->get_status() );
		$this->assertEquals( 'TRACK-1', $shipment->get_tracking_id() );
		$this->assertWPError( \Vendidero\Shiptastic\Warehouse\Handoff::report_shipped( $shipment, 'TRACK-X' ) );

		// CSV import: header row, shipment and order numbers, errors per line
		$csv    = "Sendung;Tracking number;Order\n" . $shipments[2]->get_shipment_number() . ";TRACK-2;\n;TRACK-3;" . $orders[3]->get_order_number() . "\n99999999;TRACK-4;\n" . $shipments[1]->get_shipment_number() . ";TRACK-5;\n";
		$result = \Vendidero\Shiptastic\Admin\TrackingImport::import( $csv );
		$this->assertEquals( 2, $result['shipped'] );
		$this->assertCount( 2, $result['errors'] );
		$this->assertStringContainsString( 'Line 4', $result['errors'][0] );
		$this->assertStringContainsString( 'shipped already', $result['errors'][1] );
		$this->assertEquals( 'TRACK-2', wc_stc_get_shipment( $shipments[2]->get_id() )->get_tracking_id() );
		$this->assertEquals( 'TRACK-3', wc_stc_get_shipment( $shipments[3]->get_id() )->get_tracking_id() );

		// Without header row (comma separated)
		$order    = $this->create_order( array( array( $product, 1 ) ) );
		$shipment = current( $this->get_shipment_order( $order )->get_simple_shipments() );
		$this->assertEquals( 1, \Vendidero\Shiptastic\Admin\TrackingImport::import( $shipment->get_shipment_number() . ',TRACK-6' )['shipped'] );

		// Shipments of your own warehouses may be imported too (e.g. an export of a label tool)
		$own_product = $this->create_product();
		$own_order   = $this->create_order( array( array( $own_product, 1 ) ) );
		$own         = wc_stc_get_shipment_order( $own_order )->get_simple_shipments();
		$own         = $own ? current( $own ) : wc_stc_create_shipment( wc_stc_get_shipment_order( $own_order ) );
		$result      = \Vendidero\Shiptastic\Admin\TrackingImport::import( $own->get_id() . ',TRACK-7' );
		$this->assertEquals( 1, $result['shipped'] );
		$this->assertTrue( wc_stc_get_shipment( $own->get_id() )->is_shipped() );

		// Formatted shipment numbers are matched exactly (not by their digits)
		$order    = $this->create_order( array( array( $product, 1 ) ) );
		$shipment = current( $this->get_shipment_order( $order )->get_simple_shipments() );
		$format   = function ( $number, $the_shipment ) {
			return 'S-' . $the_shipment->get_id() . '-9';
		};
		add_filter( 'woocommerce_shiptastic_shipment_get_shipment_number', $format, 10, 2 );
		$this->assertEquals( 0, \Vendidero\Shiptastic\Admin\TrackingImport::import( $shipment->get_id() . '9,TRACK-8' )['shipped'] );
		$this->assertEquals( 1, \Vendidero\Shiptastic\Admin\TrackingImport::import( 'S-' . $shipment->get_id() . '-9,TRACK-8' )['shipped'] );
		remove_filter( 'woocommerce_shiptastic_shipment_get_shipment_number', $format, 10 );

		// REST: shipments of a warehouse incl. the warehouse
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/wc/v3/shipments' );
		$request->set_query_params( array( 'warehouse' => 'partner', 'per_page' => 50 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$data = array_map(
			function ( $item ) {
				return is_a( $item, 'WP_REST_Response' ) ? $item->get_data() : $item;
			},
			rest_do_request( $request )->get_data()
		);
		$this->assertCount( 5, $data );
		$this->assertEquals( array( 'partner' ), array_values( array_unique( wp_list_pluck( $data, 'warehouse' ) ) ) );
	}

	public function test_returns_to_warehouse() {
		$this->get_default();
		$address = array(
			'company'   => 'Partner GmbH',
			'address_1' => 'Lagerweg 3',
			'postcode'  => '04109',
			'city'      => 'Leipzig',
			'country'   => 'DE',
		);
		$partner = $this->create_warehouse(
			'Partner',
			array(
				'type'             => 'external',
				'override_address' => true,
				'address'          => $address,
			)
		);
		$supplier = $this->create_warehouse(
			'Supplier',
			array(
				'type'             => 'dropship',
				'override_address' => true,
				'address'          => array_merge( $address, array( 'city' => 'Hamburg' ) ),
			)
		);

		$p_partner  = $this->create_product( array(), array( 'partner' ) );
		$p_supplier = $this->create_product( array(), array( 'supplier' ) );
		$ship       = function ( $product ) {
			$order    = $this->create_order( array( array( $product, 1 ) ) );
			$shipment = current( $this->get_shipment_order( $order )->get_simple_shipments() );
			$shipment->set_status( 'shipped' );
			$shipment->save();

			return wc_stc_create_return_shipment( $this->get_shipment_order( $order ) );
		};

		$shop_city = wc_stc_get_shipment_return_address()['city'];

		// Default: your return address (also for dropship)
		$this->assertEquals( $shop_city, $ship( $p_supplier )->get_city() );
		$this->assertEquals( $shop_city, $ship( $p_partner )->get_city() );

		// The partner receives its returns
		$partner->set_returns_to_warehouse( true );
		$partner->save();
		$return = $ship( $p_partner );
		$this->assertEquals( 'Leipzig', $return->get_city() );
		$this->assertEquals( 'Partner GmbH', $return->get_company() );

		// Labels: the return address printed on labels (provider setting) follows the shipment being labelled
		$provider = new \Vendidero\Shiptastic\ShippingProvider\Simple();
		$outbound = wc_stc_get_shipment( $return->get_order_shipment()->get_simple_shipments()[0]->get_id() );
		$returns  = \Vendidero\Shiptastic\Warehouse\Returns::class;

		$this->assertEquals( $shop_city, $provider->get_return_city() );
		$this->assertEquals( 'Leipzig', $returns::with_label_shipment( $outbound, array( $provider, 'get_return_city' ) ) );
		$this->assertEquals( 'Partner GmbH', $returns::with_label_shipment( $return, array( $provider, 'get_return_company' ) ) );
		$this->assertEquals( $shop_city, $provider->get_return_city() );

		// Shipments of other warehouses (dropship: returns to you) keep your return address
		$dropship = $ship( $p_supplier )->get_order_shipment()->get_simple_shipments()[0];
		$this->assertEquals( $shop_city, $returns::with_label_shipment( $dropship, array( $provider, 'get_return_city' ) ) );
	}

	public function test_migration() {
		global $wpdb;

		$default = $this->get_default();
		$group   = new Warehouse();
		$group->set_props(
			array(
				'title'            => 'Nord',
				'type'             => 'group',
				'override_address' => true,
				'address'          => array(
					'address_1' => 'Hafenstr. 5',
					'city'      => 'Hamburg',
					'country'   => 'DE',
				),
			)
		);
		$group->save();

		$hamburg = $this->create_warehouse( 'Hamburg' );
		update_metadata( 'stc_warehouse', $hamburg->get_id(), '_group', 'nord' );

		$product = WC_Helper_Product::create_simple_product();
		update_post_meta( $product->get_id(), '_warehouse_name', 'nord' );
		update_post_meta( $product->get_id(), '_warehouse_location', 'a-01' );
		$plain = WC_Helper_Product::create_simple_product();
		update_post_meta( $plain->get_id(), '_warehouse_location', 'b-02' );

		$wpdb->update( $wpdb->stc_shipments, array( 'shipment_location' => 'nord' ), array( 'shipment_id' => 0 ) );

		\Vendidero\Shiptastic\Warehouse\Migration::migrate();
		\Vendidero\Shiptastic\Warehouse\Helper::clear_cache();

		// The group is gone, its warehouse took over the address
		$this->assertNull( \Vendidero\Shiptastic\Warehouse\Helper::get_warehouse_by_name( 'nord' ) );
		$hamburg = wc_stc_get_warehouse( $hamburg->get_id() );
		$this->assertTrue( $hamburg->has_address() );
		$this->assertEquals( 'Hamburg', $hamburg->get_address_prop( 'city' ) );

		// Products: warehouse entries (a group: its first warehouse), the default warehouse otherwise
		$this->assertEquals( array( 'hamburg' => array( 'stock' => null, 'location' => 'A-01' ) ), get_post_meta( $product->get_id(), '_stc_warehouses', true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertEquals( array( $default->get_name() => array( 'stock' => null, 'location' => 'B-02' ) ), get_post_meta( $plain->get_id(), '_stc_warehouses', true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertEquals( '', get_post_meta( $product->get_id(), '_warehouse_name', true ) );
	}

	public function test_calculate_backordered_quantity() {
		$this->assertEquals( 0, Backorders::calculate_backordered_quantity( 10, 3 ) );
		$this->assertEquals( 0, Backorders::calculate_backordered_quantity( 3, 3 ) );
		$this->assertEquals( 3, Backorders::calculate_backordered_quantity( 2, 5 ) );
		$this->assertEquals( 5, Backorders::calculate_backordered_quantity( 0, 5 ) );
		$this->assertEquals( 5, Backorders::calculate_backordered_quantity( -4, 5 ) );
	}

	public function test_backordered_units_excluded_from_shipments() {
		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 2,
				'backorders'     => 'yes',
			)
		);
		$other   = $this->create_product();

		$order = $this->create_order( array( array( $product, 4 ), array( $other, 1 ) ) );
		wc_reduce_stock_levels( $order->get_id() );

		$item = $this->get_order_item( $order->get_id(), $product );
		$this->assertEquals( 2, Backorders::get_item_backordered_quantity( $item ) );
		$this->assertEquals( -2, wc_get_product( $product->get_id() )->get_stock_quantity() );

		$order_shipment = $this->get_shipment_order( $order );
		$this->assertTrue( $order_shipment->has_backorders() );

		// Available units are shipped, backordered units are left out
		$shipments = $order_shipment->create_shipments();
		$this->assertCount( 1, $shipments );
		$this->assertEquals(
			array(
				$product->get_id() => 2,
				$other->get_id()   => 1,
			),
			$this->get_shipment_quantities( current( $shipments ) )
		);

		// Restocking does not release backorders (stock allocation is up to Woo core)
		wc_update_product_stock( wc_get_product( $product->get_id() ), 10, 'set' );

		$order_shipment = $this->get_shipment_order( $order );
		$this->assertEquals( 2, Backorders::get_item_backordered_quantity( $this->get_order_item( $order->get_id(), $product ) ) );
		$this->assertEquals( array(), $order_shipment->create_shipments() );

		// Still warned about until added manually
		$left = $order_shipment->get_backordered_items_left_for_shipping();
		$this->assertEquals( 2, $left[ $item->get_id() ]['quantity'] );
	}

	public function test_backordered_units_not_synced_automatically() {
		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 1,
				'backorders'     => 'yes',
			)
		);

		$order = $this->create_order( array( array( $product, 3 ) ) );
		wc_reduce_stock_levels( $order->get_id() );

		$order_shipment = $this->get_shipment_order( $order );
		$item           = $this->get_order_item( $order->get_id(), $product );

		// Syncing all items (no explicit items) leaves out backordered units
		$shipment = wc_stc_create_shipment( $order_shipment );
		$this->assertEquals( array( $product->get_id() => 1 ), $this->get_shipment_quantities( $shipment ) );

		$left = $this->get_shipment_order( $order )->get_backordered_items_left_for_shipping();
		$this->assertEquals( 2, $left[ $item->get_id() ]['quantity'] );

		// Manually adding backordered units is possible, a later sync keeps them
		$shipment = wc_stc_get_shipment( $shipment->get_id() );
		$shipment->get_item_by_order_item_id( $item->get_id() )->set_quantity( 3 );
		$shipment->save();

		$shipment = wc_stc_get_shipment( $shipment->get_id() );
		$order_shipment = $this->get_shipment_order( $order );
		$shipment->set_order_shipment( $order_shipment );
		$shipment->sync_items();
		$shipment->save();

		$this->assertEquals( array( $product->get_id() => 3 ), $this->get_shipment_quantities( wc_stc_get_shipment( $shipment->get_id() ) ) );
		$this->assertFalse( $this->get_shipment_order( $order )->has_backorders() );
	}

	public function test_cancelled_order_clears_backorders() {
		$product = $this->create_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 0,
				'backorders'     => 'yes',
			)
		);

		$order = $this->create_order( array( array( $product, 4 ) ) );
		wc_reduce_stock_levels( $order->get_id() );

		$this->assertEquals( 4, Backorders::get_item_backordered_quantity( $this->get_order_item( $order->get_id(), $product ) ) );

		wc_increase_stock_levels( $order->get_id() );

		$this->assertEquals( 0, Backorders::get_item_backordered_quantity( $this->get_order_item( $order->get_id(), $product ) ) );
		$this->assertEquals( 0, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	public function test_warehouse_item_meta_is_hidden() {
		$hidden = \Vendidero\Shiptastic\Admin\Admin::set_order_meta_hidden( array( '_qty' ) );

		$this->assertContains( '_qty', $hidden );
		$this->assertContains( '_stc_warehouse', $hidden );
		$this->assertContains( '_stc_warehouse_reduced', $hidden );
	}
}
