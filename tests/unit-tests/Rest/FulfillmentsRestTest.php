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

		return new \Vendidero\Shiptastic\Fulfillments\FulfillmentsRestController();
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
}
