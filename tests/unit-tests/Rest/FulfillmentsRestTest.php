<?php

namespace Rest;

use Vendidero\Shiptastic\Tests\Helpers\ShipmentHelper;
use WP_REST_Request;

/**
 * WooCommerce fulfillments API (shipments as fulfillments) and the shipments endpoint's warehouse filter.
 */
class FulfillmentsRestTest extends \Vendidero\Shiptastic\Tests\Framework\UnitRestTestCase {

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
	}

	protected function get_controller() {
		if ( ! class_exists( '\Automattic\WooCommerce\Admin\Features\Fulfillments\OrderFulfillmentsRestController' ) ) {
			$this->markTestSkipped( 'WooCommerce fulfillments are not available.' );
		}

		/*
		 * The feature is disabled within the test environment: enable it and register the compatibility hooks (hooks
		 * added within a test are removed afterwards).
		 */
		update_option( 'woocommerce_feature_fulfillments_enabled', 'yes' );

		if ( ! has_filter( 'woocommerce_data_stores', array( \Vendidero\Shiptastic\Fulfillments\Helper::class, 'register_data_store' ) ) ) {
			\Vendidero\Shiptastic\Fulfillments\Helper::init();
		}

		return new \Vendidero\Shiptastic\Fulfillments\FulfillmentsRestController();
	}

	public function tearDown(): void {
		delete_option( 'woocommerce_feature_fulfillments_enabled' );
		parent::tearDown();
	}

	public function test_shipment_of_another_order_is_not_moved() {
		$controller = $this->get_controller();
		$shipment   = ShipmentHelper::create_simple_shipment();
		$other      = \WC_Helper_Order::create_order();

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $other->get_id() . '/fulfillments' );
		$request->set_param( 'order_id', $other->get_id() );
		$request->set_param( 'id', $shipment->get_id() );
		$request->set_body( wp_json_encode( array( 'meta_data' => array() ) ) );
		$request->set_header( 'content-type', 'application/json' );

		$response = $controller->create_fulfillment( $request );

		$this->assertEquals( 404, $response->get_status() );
		$this->assertEquals( $shipment->get_order_id(), wc_stc_get_shipment( $shipment->get_id() )->get_order_id() );
	}

	public function test_all_fulfillments_of_an_order() {
		$controller = $this->get_controller();
		$shipment   = ShipmentHelper::create_simple_shipment();

		for ( $i = 0; $i < 11; $i++ ) {
			$copy = new \Vendidero\Shiptastic\SimpleShipment();
			$copy->set_order_id( $shipment->get_order_id() );
			$copy->save();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $shipment->get_order_id() . '/fulfillments' );
		$request->set_param( 'order_id', $shipment->get_order_id() );

		$this->assertCount( 12, $controller->get_fulfillments( $request )->get_data() );
	}

	public function test_unknown_warehouse_filter() {
		ShipmentHelper::create_simple_shipment();

		$request = new WP_REST_Request( 'GET', '/wc/v3/shipments' );
		$request->set_param( 'warehouse', 'does-not-exist' );

		$this->assertEquals( 400, $this->server->dispatch( $request )->get_status() );
	}

	public function test_fulfillment_meta_of_shipments() {
		$controller = $this->get_controller();
		$shipment   = ShipmentHelper::create_simple_shipment();
		$shipment->set_tracking_id( 'TRACK-4711' );
		$shipment->save();

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $shipment->get_order_id() . '/fulfillments/' . $shipment->get_id() . '/metadata' );
		$request->set_param( 'order_id', $shipment->get_order_id() );
		$request->set_param( 'fulfillment_id', $shipment->get_id() );

		$response = $controller->get_fulfillment_meta( $request );
		$meta     = wp_list_pluck( $response->get_data(), 'value', 'key' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 'TRACK-4711', $meta['_tracking_number'] );

		// Another order's shipment.
		$request->set_param( 'order_id', \WC_Helper_Order::create_order()->get_id() );
		$this->assertEquals( 400, $controller->get_fulfillment_meta( $request )->get_status() );
	}

	public function test_providers_keep_tracking_number_detection() {
		$this->get_controller();

		// The providers bundled with WooCommerce (registered on init in case the feature is enabled).
		$bundled = WC()->plugin_path() . '/src/Admin/Features/Fulfillments/ShippingProviders.php';

		if ( file_exists( $bundled ) ) {
			add_filter(
				'woocommerce_fulfillment_shipping_providers',
				function ( $providers ) use ( $bundled ) {
					return array_merge( (array) $providers, include $bundled );
				},
				10
			);
		}

		$providers = \Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentUtils::get_shipping_providers();

		foreach ( wc_stc_get_available_shipping_providers() as $provider ) {
			$key = \Vendidero\Shiptastic\Fulfillments\ShippingProvider::get_fulfillment_key( $provider );

			$this->assertArrayHasKey( $key, $providers );
			$this->assertEquals( $key, $providers[ $key ]->get_key() );
		}

		if ( file_exists( $bundled ) && isset( $providers['ups'] ) && is_a( $providers['ups'], \Vendidero\Shiptastic\Fulfillments\ShippingProvider::class ) ) {
			$this->assertIsArray( $providers['ups']->try_parse_tracking_number( '1Z999AA10123456784', 'US', 'US' ) );
		}
	}

	public function test_bulk_fulfill_ships_shipments() {
		$this->get_controller();

		$this->assertEquals( \Vendidero\Shiptastic\Fulfillments\FulfillmentsDataStore::class, \WC_Data_Store::load( 'order-fulfillment' )->get_current_class_name() );

		$shipment = ShipmentHelper::create_simple_shipment();
		$order    = wc_get_order( $shipment->get_order_id() );

		$this->assertFalse( $shipment->is_shipped() );

		$fulfillments = \WC_Data_Store::load( 'order-fulfillment' )->read_fulfillments( \WC_Order::class, (string) $order->get_id() );
		$this->assertCount( 1, $fulfillments );
		$this->assertEquals( $shipment->get_id(), $fulfillments[0]->get_id() );

		$fulfillments[0]->set_status( 'fulfilled' );
		$fulfillments[0]->save();

		$this->assertTrue( wc_stc_get_shipment( $shipment->get_id() )->is_shipped() );
	}

	protected function count_core_rows( $order_id ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_fulfillments WHERE entity_id = %s", (string) $order_id ) );
	}

	/**
	 * Fulfillments created via WooCommerce's class (e.g. bulk actions, other extensions) are stored as shipments.
	 */
	public function test_core_fulfillments_are_shipments() {
		$this->get_controller();

		$order = \WC_Helper_Order::create_order();
		$item  = current( $order->get_items() );

		$fulfillment = new \Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment();
		$fulfillment->set_entity_type( \WC_Order::class );
		$fulfillment->set_entity_id( (string) $order->get_id() );
		$fulfillment->set_status( 'fulfilled' );
		$fulfillment->set_items( array( array( 'item_id' => $item->get_id(), 'qty' => 1 ) ) );
		$fulfillment->set_tracking_number( 'TRACK-1' );
		$fulfillment->update_meta_data( '_custom_key', 'custom' );
		$fulfillment->save();

		$shipment = wc_stc_get_shipment( $fulfillment->get_id() );

		$this->assertNotEmpty( $shipment );
		$this->assertEquals( $order->get_id(), $shipment->get_order_id() );
		$this->assertTrue( $shipment->is_shipped() );
		$this->assertEquals( 'TRACK-1', $shipment->get_tracking_id() );
		$this->assertEquals( 'custom', $shipment->get_meta( '_custom_key' ) );
		$this->assertEquals( 1, $shipment->get_item_count() );
		$this->assertEquals( 0, $this->count_core_rows( $order->get_id() ) );
		$this->assertCount( 1, wc_stc_get_shipments( array( 'order_id' => $order->get_id(), 'limit' => -1 ) ) );

		// Read via WooCommerce's class.
		$read = new \Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment( $shipment->get_id() );

		$this->assertEquals( (string) $order->get_id(), $read->get_entity_id() );
		$this->assertTrue( $read->get_is_fulfilled() );
		$this->assertEquals( 'TRACK-1', $read->get_tracking_number() );
		$this->assertEquals( array( array( 'qty' => 1, 'item_id' => $item->get_id() ) ), $read->get_items() );

		// Update.
		$read->set_tracking_number( 'TRACK-2' );
		$read->save();

		$this->assertEquals( 'TRACK-2', wc_stc_get_shipment( $shipment->get_id() )->get_tracking_id() );
		$this->assertCount( 1, wc_stc_get_shipments( array( 'order_id' => $order->get_id(), 'limit' => -1 ) ) );

		// Delete.
		$read->delete();

		$this->assertFalse( wc_stc_get_shipment( $shipment->get_id() ) );
	}

	/**
	 * Nothing left to ship: no shipment is created (and no error, e.g. within WooCommerce's bulk action).
	 */
	public function test_core_fulfillment_without_items_left() {
		$this->get_controller();

		$shipment = ShipmentHelper::create_simple_shipment();
		$order    = wc_get_order( $shipment->get_order_id() );
		$items    = array();

		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'item_id' => $item->get_id(),
				'qty'     => $item->get_quantity(),
			);
		}

		$fulfillment = new \Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment();
		$fulfillment->set_entity_type( \WC_Order::class );
		$fulfillment->set_entity_id( (string) $order->get_id() );
		$fulfillment->set_status( 'fulfilled' );
		$fulfillment->set_items( $items );
		$fulfillment->save();

		$this->assertEquals( 0, $fulfillment->get_id() );
		$this->assertCount( 1, wc_stc_get_shipments( array( 'order_id' => $order->get_id(), 'limit' => -1 ) ) );
	}

	/**
	 * Disabled by filter: WooCommerce stores its fulfillments, they are synced to shipments afterwards. The import of
	 * fulfillments stored by WooCommerce reads WooCommerce's storage in any case.
	 */
	public function test_core_storage_by_filter() {
		global $wpdb;

		$this->get_controller();

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'wc_order_fulfillments' ) ) !== $wpdb->prefix . 'wc_order_fulfillments' ) {
			$this->markTestSkipped( 'The fulfillments table of WooCommerce does not exist (feature disabled while installing).' );
		}
		add_filter( 'woocommerce_shiptastic_fulfillments_use_shipments_data_store', '__return_false' );

		$order = \WC_Helper_Order::create_order();
		$item  = current( $order->get_items() );

		$fulfillment = new \Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment();
		$fulfillment->set_entity_type( \WC_Order::class );
		$fulfillment->set_entity_id( (string) $order->get_id() );
		$fulfillment->set_status( 'fulfilled' );
		$fulfillment->set_items( array( array( 'item_id' => $item->get_id(), 'qty' => 1 ) ) );
		$fulfillment->save();

		$this->assertEquals( 1, $this->count_core_rows( $order->get_id() ) );

		$shipments = wc_stc_get_shipments( array( 'order_id' => $order->get_id(), 'limit' => -1 ) );

		$this->assertCount( 1, $shipments );
		$this->assertEquals( $fulfillment->get_id(), (int) $shipments[0]->get_meta( '_fulfillment_id' ) );

		remove_filter( 'woocommerce_shiptastic_fulfillments_use_shipments_data_store', '__return_false' );

		// Shipments data store: the stored fulfillment is still read from WooCommerce's storage.
		$core = \Vendidero\Shiptastic\Fulfillments\FulfillmentsDataStore::with_core_storage(
			function () use ( $fulfillment ) {
				return new \Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment( $fulfillment->get_id() );
			}
		);

		$this->assertEquals( (string) $order->get_id(), $core->get_entity_id() );
	}

	/**
	 * read_fulfillments() returns WooCommerce's own objects: saving one runs through WooCommerce's hooks.
	 */
	public function test_read_fulfillments_returns_core_objects() {
		$this->get_controller();

		$shipment     = ShipmentHelper::create_simple_shipment();
		$fulfillments = \WC_Data_Store::load( 'order-fulfillment' )->read_fulfillments( \WC_Order::class, (string) $shipment->get_order_id() );

		$this->assertCount( 1, $fulfillments );
		$this->assertSame( \Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment::class, get_class( $fulfillments[0] ) );
		$this->assertEquals( $shipment->get_id(), $fulfillments[0]->get_id() );
		$this->assertEquals( (string) $shipment->get_order_id(), $fulfillments[0]->get_data()['entity_id'] );

		$updated   = 0;
		$fulfilled = 0;

		add_action(
			'woocommerce_fulfillment_after_update',
			function () use ( &$updated ) {
				++$updated;
			}
		);
		add_action(
			'woocommerce_fulfillment_after_fulfill',
			function () use ( &$fulfilled ) {
				++$fulfilled;
			}
		);

		$fulfillments[0]->set_status( 'fulfilled' );
		$fulfillments[0]->save();

		$this->assertEquals( 1, $updated );
		$this->assertEquals( 1, $fulfilled );
		$this->assertTrue( wc_stc_get_shipment( $shipment->get_id() )->is_shipped() );
	}
}
