<?php

namespace Rest;

use Vendidero\Shiptastic\Admin\MetaBox;
use Vendidero\Shiptastic\Admin\OrderShipments\Editor;
use WP_REST_Request;

/**
 * Order shipments app (edit order screen): REST endpoints and saving the order.
 */
class OrderShipmentsControllerTest extends \Vendidero\Shiptastic\Tests\Framework\UnitRestTestCase {

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tearDown(): void {
		unset( $_POST['stc_order_shipments'] );
		parent::tearDown();
	}

	protected function create_order() {
		$order = \WC_Helper_Order::create_order();
		$order->set_shipping_country( 'DE' );
		$order->set_shipping_postcode( '12222' );
		$order->set_shipping_city( 'Berlin' );
		$order->set_shipping_address_1( 'Musterstr. 12' );
		$order->set_status( 'processing' );
		$order->save();

		return $order;
	}

	protected function dispatch( $method, $path, $body = array() ) {
		$request = new WP_REST_Request( $method, '/wc/v3/shiptastic/orders/' . $path );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( (object) $body ) );

		return $this->server->dispatch( $request );
	}

	protected function get_order_shipment( $order_id ) {
		return wc_stc_get_shipment_order( wc_get_order( $order_id ) );
	}

	protected function get_shipments( $order_id ) {
		return wc_stc_get_shipments(
			array(
				'order_id' => $order_id,
				'type'     => 'simple',
			)
		);
	}

	public function test_create_shipments_and_state() {
		$order = $this->create_order();

		$response = $this->dispatch( 'GET', $order->get_id() . '/shipments' );
		$state    = $response->get_data()['state'];

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEmpty( $state['shipments'] );
		$this->assertTrue( $state['needsShipping'] );
		$this->assertEquals( 4, $state['itemsLeft'][0]['left'] );

		$response = $this->dispatch( 'POST', $order->get_id() . '/shipments' );
		$state    = $response->get_data()['state'];

		$this->assertEquals( 200, $response->get_status() );
		$this->assertCount( 1, $state['shipments'] );
		$this->assertFalse( $state['needsShipping'] );
		$this->assertEmpty( $state['itemsLeft'] );
		$this->assertEquals( '4', $state['shipments'][0]['items'][0]['quantity'] );

		// Nothing left to ship.
		$this->assertEquals( 400, $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_status() );
	}

	public function test_save_changes() {
		$order = $this->create_order();
		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_data()['state'];

		$shipment_id = $state['shipments'][0]['id'];
		$item_id     = $state['shipments'][0]['items'][0]['id'];

		$response = $this->dispatch(
			'PUT',
			$order->get_id() . '/shipments',
			array(
				'version' => $state['version'],
				'changes' => array(
					$shipment_id => array(
						'status'      => 'shipped',
						'tracking_id' => '12345',
						'weight'      => '2.5',
						'items'       => array(
							$item_id => array( 'quantity' => 2 ),
						),
					),
				),
			)
		);

		$this->assertEquals( 200, $response->get_status() );

		$shipment = wc_stc_get_shipment( $shipment_id );

		$this->assertEquals( 'shipped', $shipment->get_status() );
		$this->assertEquals( '12345', $shipment->get_tracking_id() );
		$this->assertEquals( 2.5, (float) $shipment->get_weight( 'edit' ) );
		$this->assertEquals( 2, $shipment->get_item( $item_id )->get_quantity() );
		$this->assertTrue( $response->get_data()['state']['needsShipping'] );
		$this->assertNotEquals( $state['version'], $response->get_data()['state']['version'] );
	}

	public function test_quantity_is_limited() {
		$order = $this->create_order();
		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_data()['state'];

		$shipment_id = $state['shipments'][0]['id'];
		$item_id     = $state['shipments'][0]['items'][0]['id'];

		$this->dispatch(
			'PUT',
			$order->get_id() . '/shipments',
			array(
				'version' => $state['version'],
				'changes' => array( $shipment_id => array( 'items' => array( $item_id => array( 'quantity' => 10 ) ) ) ),
			)
		);

		$this->assertEquals( 4, wc_stc_get_shipment( $shipment_id )->get_item( $item_id )->get_quantity() );
	}

	public function test_outdated_changes_are_rejected() {
		$order = $this->create_order();
		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_data()['state'];

		$shipment_id = $state['shipments'][0]['id'];

		// Changed meanwhile (e.g. within another tab).
		$shipment = wc_stc_get_shipment( $shipment_id );
		$shipment->set_tracking_id( 'other' );
		$shipment->save();

		$response = $this->dispatch(
			'PUT',
			$order->get_id() . '/shipments',
			array(
				'version' => $state['version'],
				'changes' => array( $shipment_id => array( 'tracking_id' => 'mine' ) ),
			)
		);

		$this->assertEquals( 409, $response->get_status() );
		$this->assertEquals( 'other', wc_stc_get_shipment( $shipment_id )->get_tracking_id() );
		$this->assertEquals( 'other', $response->get_data()['data']['state']['shipments'][0]['trackingId'] );
	}

	public function test_items_and_shipment_actions() {
		$order = $this->create_order();
		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_data()['state'];

		$shipment_id   = $state['shipments'][0]['id'];
		$item_id       = $state['shipments'][0]['items'][0]['id'];
		$order_item_id = wc_stc_get_shipment( $shipment_id )->get_item( $item_id )->get_order_item_id();

		// Remove the item, add it again (2 units).
		$state = $this->dispatch( 'DELETE', $order->get_id() . '/shipments/' . $shipment_id . '/items/' . $item_id )->get_data()['state'];
		$this->assertEmpty( $state['shipments'][0]['items'] );
		$this->assertEquals( (string) $order_item_id, $state['shipments'][0]['addableItems'][0]['id'] );

		$state = $this->dispatch(
			'POST',
			$order->get_id() . '/shipments/' . $shipment_id . '/items',
			array(
				'order_item_id' => $order_item_id,
				'quantity'      => 2,
			)
		)->get_data()['state'];
		$this->assertEquals( '2', $state['shipments'][0]['items'][0]['quantity'] );

		// Shipped shipments may not be deleted.
		$shipment = wc_stc_get_shipment( $shipment_id );
		$shipment->set_status( 'shipped' );
		$shipment->save();

		$this->assertEquals( 400, $this->dispatch( 'DELETE', $order->get_id() . '/shipments/' . $shipment_id )->get_status() );

		$shipment->set_status( 'processing' );
		$shipment->save();

		$state = $this->dispatch( 'DELETE', $order->get_id() . '/shipments/' . $shipment_id )->get_data()['state'];
		$this->assertEmpty( $state['shipments'] );
		$this->assertFalse( wc_stc_get_shipment( $shipment_id ) );
	}

	public function test_new_order_items_are_added() {
		$order = $this->create_order();
		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_data()['state'];
		$known = wp_list_pluck( $state['items'], 'quantity', 'id' );

		// Order items changed without new items: nothing is added (e.g. items left on purpose).
		$shipment_id = $state['shipments'][0]['id'];
		$this->dispatch( 'DELETE', $order->get_id() . '/shipments/' . $shipment_id . '/items/' . $state['shipments'][0]['items'][0]['id'] );
		$this->dispatch(
			'POST',
			$order->get_id() . '/shipments/' . $shipment_id . '/items',
			array(
				'order_item_id' => (int) array_keys( $known )[0],
				'quantity'      => 1,
			)
		);

		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments/validate', array( 'known_items' => $known ) )->get_data()['state'];
		$this->assertCount( 1, $state['shipments'][0]['items'] );
		$this->assertEquals( '1', $state['shipments'][0]['items'][0]['quantity'] );

		// A new order item is added to the only editable shipment.
		$order = wc_get_order( $order->get_id() );
		$item  = new \WC_Order_Item_Product();
		$item->set_product( \WC_Helper_Product::create_simple_product() );
		$item->set_quantity( 2 );
		$order->add_item( $item );
		$order->save();

		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments/validate', array( 'known_items' => $known ) )->get_data()['state'];
		$this->assertCount( 2, $state['shipments'][0]['items'] );
		$this->assertEquals( '2', $state['shipments'][0]['items'][1]['quantity'] );
		$this->assertCount( 1, $state['itemsLeft'] );

		// An increased quantity of an order item (known before): the added units are added to the shipment.
		$known = wp_list_pluck( $state['items'], 'quantity', 'id' );
		$order = wc_get_order( $order->get_id() );

		foreach ( $order->get_items() as $order_item ) {
			if ( (string) $order_item->get_id() === (string) array_keys( $known )[1] ) {
				$order_item->set_quantity( $order_item->get_quantity() + 3 );
				$order_item->save();
			}
		}

		$order->save();

		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments/validate', array( 'known_items' => $known ) )->get_data()['state'];
		$this->assertEquals( '5', $state['shipments'][0]['items'][1]['quantity'] );
	}

	public function test_move_items() {
		$order         = $this->create_order();
		$state         = $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_data()['state'];
		$shipment_id   = $state['shipments'][0]['id'];
		$item          = $state['shipments'][0]['items'][0];
		$order_item_id = $item['orderItemId'];

		$this->assertTrue( $item['isMovable'] );
		$this->assertEquals( (string) $shipment_id, $state['shipments'][0]['dropKey'] );

		$move = function ( $data ) use ( $order ) {
			return $this->dispatch( 'POST', $order->get_id() . '/items/move', $data );
		};

		// One unit back to the pool (stepper, swipe).
		$state = $move(
			array(
				'from'     => (string) $shipment_id,
				'to'       => 'pool',
				'item_id'  => (int) $item['id'],
				'quantity' => 1,
			)
		)->get_data()['state'];
		$this->assertEquals( '3', $state['shipments'][0]['items'][0]['quantity'] );
		$this->assertEquals( 1, $state['itemsLeft'][0]['left'] );

		// The pool unit into a new shipment (drag & drop).
		$state = $move(
			array(
				'from'          => 'pool',
				'to'            => 'new',
				'order_item_id' => $order_item_id,
			)
		)->get_data()['state'];
		$this->assertCount( 2, $state['shipments'] );
		$this->assertEmpty( $state['itemsLeft'] );
		$this->assertEquals( '1', $state['shipments'][1]['items'][0]['quantity'] );

		// All units of the first shipment into the second one.
		$state = $move(
			array(
				'from'    => (string) $shipment_id,
				'to'      => (string) $state['shipments'][1]['id'],
				'item_id' => (int) $state['shipments'][0]['items'][0]['id'],
			)
		)->get_data()['state'];
		$this->assertEmpty( $state['shipments'][0]['items'] );
		$this->assertEquals( '4', $state['shipments'][1]['items'][0]['quantity'] );

		// Non-editable targets are rejected.
		$target = wc_stc_get_shipment( $shipment_id );
		$target->set_status( 'shipped' );
		$target->save();

		$response = $move(
			array(
				'from'          => 'pool',
				'to'            => (string) $shipment_id,
				'order_item_id' => $order_item_id,
			)
		);
		$this->assertEquals( 400, $response->get_status() );
	}

	public function test_move_items_at_once() {
		$order         = $this->create_order();
		$state         = $this->dispatch( 'GET', $order->get_id() . '/shipments' )->get_data()['state'];
		$order_item_id = (int) $state['itemsLeft'][0]['id'];

		// A new shipment put together: moves to "new" fill a single shipment.
		$state = $this->dispatch(
			'POST',
			$order->get_id() . '/items/move',
			array(
				'moves' => array(
					array(
						'from'          => 'pool',
						'to'            => 'new',
						'order_item_id' => $order_item_id,
						'quantity'      => 2,
					),
					array(
						'from'          => 'pool',
						'to'            => 'new',
						'order_item_id' => $order_item_id,
						'quantity'      => 1,
					),
				),
			)
		)->get_data()['state'];
		$this->assertCount( 1, $state['shipments'] );
		$this->assertEquals( '3', $state['shipments'][0]['items'][0]['quantity'] );
		$this->assertEquals( 1, $state['itemsLeft'][0]['left'] );

		// Several new shipments at once (one per reference): the unit left and one taken from the first shipment.
		$order_2         = $this->create_order();
		$order_item_id_2 = (int) $this->dispatch( 'GET', $order_2->get_id() . '/shipments' )->get_data()['state']['itemsLeft'][0]['id'];
		$state_2         = $this->dispatch(
			'POST',
			$order_2->get_id() . '/items/move',
			array(
				'moves' => array(
					array(
						'from'          => 'pool',
						'to'            => 'new:1',
						'order_item_id' => $order_item_id_2,
						'quantity'      => 1,
					),
					array(
						'from'          => 'pool',
						'to'            => 'new:2',
						'order_item_id' => $order_item_id_2,
						'quantity'      => 2,
					),
					array(
						'from'          => 'pool',
						'to'            => 'new:1',
						'order_item_id' => $order_item_id_2,
						'quantity'      => 1,
					),
				),
			)
		)->get_data()['state'];
		$this->assertCount( 2, $state_2['shipments'] );
		$this->assertEquals( '2', $state_2['shipments'][0]['items'][0]['quantity'] );
		$this->assertEquals( '2', $state_2['shipments'][1]['items'][0]['quantity'] );
		$this->assertEmpty( $state_2['itemsLeft'] );

		$shipment_id = (string) $state['shipments'][0]['id'];

		// Moves sent along with another request (saving), items identified by the order item.
		$state = $this->dispatch(
			'PUT',
			$order->get_id() . '/shipments',
			array(
				'moves' => array(
					array(
						'from'          => $shipment_id,
						'to'            => 'pool',
						'order_item_id' => $order_item_id,
						'quantity'      => 1,
					),
					array(
						'from'          => 'pool',
						'to'            => $shipment_id,
						'order_item_id' => $order_item_id,
						'quantity'      => 2,
					),
				),
			)
		)->get_data()['state'];
		$this->assertEquals( '4', $state['shipments'][0]['items'][0]['quantity'] );
		$this->assertEmpty( $state['itemsLeft'] );

		// Moves before a failing one are kept, the state is returned.
		$response = $this->dispatch(
			'POST',
			$order->get_id() . '/items/move',
			array(
				'moves' => array(
					array(
						'from'          => $shipment_id,
						'to'            => 'pool',
						'order_item_id' => $order_item_id,
						'quantity'      => 1,
					),
					array(
						'from'          => 'pool',
						'to'            => $shipment_id,
						'order_item_id' => $order_item_id,
						'quantity'      => 5,
					),
					array(
						'from'          => 'pool',
						'to'            => '999999',
						'order_item_id' => $order_item_id,
					),
				),
			)
		);
		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( '4', $response->get_data()['data']['state']['shipments'][0]['items'][0]['quantity'] );

		// Saving the order: moves not sent yet (e.g. a new shipment put together).
		$this->dispatch(
			'POST',
			$order->get_id() . '/items/move',
			array(
				'from'     => $shipment_id,
				'to'       => 'pool',
				'item_id'  => (int) $state['shipments'][0]['items'][0]['id'],
				'quantity' => 2,
			)
		);

		$_POST['stc_order_shipments'] = wp_slash(
			wp_json_encode(
				array(
					'version' => '',
					'changes' => array(),
					'moves'   => array(
						array(
							'from'          => 'pool',
							'to'            => 'new',
							'order_item_id' => $order_item_id,
							'quantity'      => 2,
						),
					),
				)
			)
		);

		MetaBox::save( $order->get_id() );

		$shipments = $this->get_shipments( $order->get_id() );
		$this->assertCount( 2, $shipments );
		$this->assertEquals( 2, $shipments[1]->get_item_count() );
	}

	public function test_dimensions_entered_while_removing_packaging() {
		$order          = $this->create_order();
		$order_shipment = $this->get_order_shipment( $order->get_id() );
		$order_shipment->create_shipments();

		$shipment  = $this->get_shipments( $order->get_id() )[0];
		$packaging = new \Vendidero\Shiptastic\Packaging();
		$packaging->set_props(
			array(
				'description' => 'Box',
				'length'      => 25,
				'width'       => 17.5,
				'height'      => 10,
			)
		);
		$packaging->save();

		$shipment->set_packaging_id( $packaging->get_id() );
		$shipment->save();

		$this->assertEquals( 10, (float) wc_stc_get_shipment( $shipment->get_id() )->get_height( 'edit' ) );

		// The height equals the one of the packaging removed: entered explicitly, kept.
		$state = $this->dispatch(
			'PUT',
			$order->get_id() . '/shipments',
			array(
				'version' => Editor::get_version( $this->get_order_shipment( $order->get_id() ) ),
				'changes' => array(
					$shipment->get_id() => array(
						'packaging_id' => '',
						'length'       => '30',
						'width'        => '20',
						'height'       => '10',
					),
				),
			)
		);

		$this->assertEquals( 200, $state->get_status() );

		$shipment = wc_stc_get_shipment( $shipment->get_id() );
		$this->assertEquals( 0, $shipment->get_packaging_id() );
		$this->assertEquals( array( 30, 20, 10 ), array( (float) $shipment->get_length( 'edit' ), (float) $shipment->get_width( 'edit' ), (float) $shipment->get_height( 'edit' ) ) );
	}

	public function test_create_return() {
		$order = $this->create_order();
		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_data()['state'];

		$shipment = wc_stc_get_shipment( $state['shipments'][0]['id'] );
		$shipment->set_status( 'shipped' );
		$shipment->save();

		$state = $this->dispatch( 'GET', $order->get_id() . '/shipments' )->get_data()['state'];

		$this->assertTrue( $state['needsReturn'] );
		$this->assertEquals( 4, $state['returnableItems'][0]['max'] );

		$response = $this->dispatch(
			'POST',
			$order->get_id() . '/returns',
			array( 'items' => array( $state['returnableItems'][0]['id'] => 1 ) )
		);

		$this->assertEquals( 200, $response->get_status() );

		$state = $response->get_data()['state'];

		$this->assertCount( 1, $state['returns'] );
		$this->assertEquals( '1', $state['returns'][0]['items'][0]['quantity'] );
		$this->assertTrue( $state['returns'][0]['isReturn'] );
	}

	public function test_delete_return_creates_no_shipment() {
		$order = $this->create_order();
		$state = $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_data()['state'];

		$shipment = wc_stc_get_shipment( $state['shipments'][0]['id'] );
		$shipment->update_status( 'shipped' );

		$items = array();

		foreach ( $order->get_items() as $item ) {
			$items[ $item->get_id() ] = 1;
			break;
		}

		$state     = $this->dispatch( 'POST', $order->get_id() . '/returns', array( 'items' => $items ) )->get_data()['state'];
		$return_id = $state['returns'][0]['id'];
		$created   = did_action( 'woocommerce_shiptastic_new_return_shipment' );
		$deleted   = did_action( 'woocommerce_shiptastic_return_shipment_deleted' );

		$state = $this->dispatch( 'DELETE', $order->get_id() . '/shipments/' . $return_id )->get_data()['state'];

		$this->assertEmpty( $state['returns'] );
		$this->assertFalse( wc_stc_get_shipment( $return_id ) );
		// Deleted once, no (temporary) shipment created.
		$this->assertEquals( $created, did_action( 'woocommerce_shiptastic_new_return_shipment' ) );
		$this->assertEquals( $deleted + 1, did_action( 'woocommerce_shiptastic_return_shipment_deleted' ) );
	}

	public function test_order_save_applies_changes() {
		$order          = $this->create_order();
		$order_shipment = $this->get_order_shipment( $order->get_id() );
		$order_shipment->create_shipments();

		$shipment = $this->get_shipments( $order->get_id() )[0];

		$_POST['stc_order_shipments'] = wp_slash(
			wp_json_encode(
				array(
					'version' => Editor::get_version( $this->get_order_shipment( $order->get_id() ) ),
					'changes' => array( $shipment->get_id() => array( 'tracking_id' => 'from-order-save' ) ),
				)
			)
		);

		MetaBox::save( $order->get_id() );

		$this->assertEquals( 'from-order-save', wc_stc_get_shipment( $shipment->get_id() )->get_tracking_id() );
	}

	public function test_order_save_version_checked_before_order_is_saved() {
		$order          = $this->create_order();
		$order_shipment = $this->get_order_shipment( $order->get_id() );
		$order_shipment->create_shipments();

		$shipment = $this->get_shipments( $order->get_id() )[0];

		$_POST['stc_order_shipments'] = wp_slash(
			wp_json_encode(
				array(
					'version' => Editor::get_version( $this->get_order_shipment( $order->get_id() ) ),
					'changes' => array( $shipment->get_id() => array( 'tracking_id' => 'after-order-sync' ) ),
				)
			)
		);

		MetaBox::check_version( $order->get_id() );

		// Saving the order (items) syncs the shipments before the app's changes are applied.
		$synced = wc_stc_get_shipment( $shipment->get_id() );
		$synced->set_weight( 9 );
		$synced->save();

		MetaBox::save( $order->get_id() );

		$this->assertEquals( 'after-order-sync', wc_stc_get_shipment( $shipment->get_id() )->get_tracking_id() );
	}

	public function test_order_save_keeps_shipments() {
		$order          = $this->create_order();
		$order_shipment = $this->get_order_shipment( $order->get_id() );
		$order_shipment->create_shipments();

		$shipment = $this->get_shipments( $order->get_id() )[0];
		$shipment->set_status( 'ready-for-shipping' );
		$shipment->save();

		// No changes within the app: statuses are kept.
		MetaBox::save( $order->get_id() );

		$this->assertEquals( 'ready-for-shipping', wc_stc_get_shipment( $shipment->get_id() )->get_status() );

		// Outdated changes are discarded.
		$_POST['stc_order_shipments'] = wp_slash(
			wp_json_encode(
				array(
					'version' => 'outdated',
					'changes' => array( $shipment->get_id() => array( 'tracking_id' => 'outdated' ) ),
				)
			)
		);

		MetaBox::save( $order->get_id() );

		$this->assertEquals( '', wc_stc_get_shipment( $shipment->get_id() )->get_tracking_id() );
	}

	public function test_documents() {
		$order       = $this->create_order();
		$state       = $this->dispatch( 'POST', $order->get_id() . '/shipments' )->get_data()['state'];
		$shipment_id = $state['shipments'][0]['id'];
		$documents   = wp_list_pluck( $state['shipments'][0]['attachments'], 'type' );

		$this->assertContains( 'packing_slip', $documents );
		$this->assertTrue( $state['shipments'][0]['hasDocuments'] );
		$this->assertTrue( $state['shipments'][0]['attachments'][0]['canUpload'] );
		$this->assertFalse( $state['shipments'][0]['attachments'][0]['exists'] );

		// No label to delete, unsupported attachment types.
		$this->assertEquals( 400, $this->dispatch( 'DELETE', $order->get_id() . '/shipments/' . $shipment_id . '/label' )->get_status() );
		$this->assertEquals( 400, $this->dispatch( 'DELETE', $order->get_id() . '/shipments/' . $shipment_id . '/attachments/unknown' )->get_status() );
		$this->assertEquals( 400, $this->dispatch( 'POST', $order->get_id() . '/shipments/' . $shipment_id . '/attachments/packing_slip' )->get_status() );

		$shipment   = wc_stc_get_shipment( $shipment_id );
		$attachment = wc_stc_create_shipment_attachment( 'packing_slip' );
		$attachment->set_relative_path( 'packing-slip.pdf' );
		$shipment->add_attachment( $attachment );
		$shipment->save();

		$state      = $this->dispatch( 'GET', $order->get_id() . '/shipments' )->get_data()['state'];
		$attachment = wp_list_filter( $state['shipments'][0]['attachments'], array( 'type' => 'packing_slip' ) );
		$attachment = array_values( $attachment )[0];

		$this->assertTrue( $attachment['exists'] );
		$this->assertTrue( $attachment['canDelete'] );
		$this->assertNotEmpty( $attachment['downloadUrl'] );

		$response = $this->dispatch( 'DELETE', $order->get_id() . '/shipments/' . $shipment_id . '/attachments/packing_slip' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertFalse( wc_stc_get_shipment( $shipment_id )->get_attachment( 'packing_slip' ) );
	}

	public function test_permissions() {
		$order = $this->create_order();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );

		$this->assertEquals( 403, $this->dispatch( 'GET', $order->get_id() . '/shipments' )->get_status() );
	}
}
