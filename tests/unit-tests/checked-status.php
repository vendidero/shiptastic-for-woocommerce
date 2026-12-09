<?php

use Vendidero\Shiptastic\Tracking\ShipmentStatus;

/**
 * Status "checked": incoming shipments (returns, inbound shipments) checked by the shop after receiving them.
 */
class CheckedStatusTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	protected $hooks = array();

	public function tearDown(): void {
		$this->hooks = array();

		parent::tearDown();
	}

	public function record_hook() {
		$this->hooks[] = current_filter();
	}

	protected function create_return() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_weight( 1 );
		$product->save();

		$order = new WC_Order();
		$order->add_product( $product, 2 );

		$address = array(
			'first_name' => 'Max',
			'last_name'  => 'Mustermann',
			'address_1'  => 'Musterstr. 12',
			'postcode'   => '12222',
			'city'       => 'Berlin',
			'country'    => 'DE',
			'email'      => 'max@example.org',
		);

		$order->set_address( $address, 'billing' );
		$order->set_address( $address, 'shipping' );
		$order->calculate_totals();
		$order->save();

		$order_shipment = wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) );
		$shipment       = wc_stc_create_shipment( $order_shipment );

		$this->assertNotWPError( $shipment );

		$shipment->update_status( 'shipped' );

		$return = wc_stc_create_return_shipment( wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) ) );

		$this->assertNotWPError( $return );

		return wc_stc_get_shipment( $return->get_id() );
	}

	public function test_checked_counts_as_delivered() {
		$return = $this->create_return();
		$return->update_status( 'checked' );
		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertSame( 'checked', $return->get_status() );
		$this->assertTrue( $return->is_checked() );
		$this->assertFalse( $return->needs_check() );
		$this->assertTrue( $return->has_status( 'delivered' ) );
		$this->assertTrue( $return->has_status( array( 'shipped', 'delivered' ) ) );
		$this->assertTrue( $return->has_status( 'checked' ) );
		$this->assertFalse( $return->has_status( 'shipped' ) );
		$this->assertTrue( $return->is_shipped() );
		$this->assertTrue( $return->needs_refund() );
		$this->assertSame( 'returned', wc_stc_get_shipment_order( $return->get_order_id() )->get_current_return_status() );
	}

	public function test_delivered_needs_check() {
		$return = $this->create_return();
		$return->update_status( 'delivered' );

		$this->assertTrue( $return->needs_check() );
		$this->assertFalse( $return->is_checked() );
		$this->assertFalse( $return->has_status( 'checked' ) );
	}

	public function test_checked_passes_delivered_hooks() {
		$return = $this->create_return();
		$return->update_status( 'shipped' );

		foreach ( array( 'woocommerce_shiptastic_return_shipment_status_delivered', 'woocommerce_shiptastic_return_shipment_status_shipped_to_delivered', 'woocommerce_shiptastic_return_shipment_status_checked', 'woocommerce_shiptastic_return_shipment_status_delivered_to_checked' ) as $hook ) {
			add_action( $hook, array( $this, 'record_hook' ) );
		}

		$return->update_status( 'checked' );

		$this->assertSame(
			array(
				'woocommerce_shiptastic_return_shipment_status_delivered',
				'woocommerce_shiptastic_return_shipment_status_shipped_to_delivered',
				'woocommerce_shiptastic_return_shipment_status_checked',
				'woocommerce_shiptastic_return_shipment_status_delivered_to_checked',
			),
			$this->hooks
		);

		// Delivered before: only the checked hooks.
		$return2 = $this->create_return();
		$return2->update_status( 'delivered' );

		$this->hooks = array();
		$return2->update_status( 'checked' );

		$this->assertSame(
			array(
				'woocommerce_shiptastic_return_shipment_status_checked',
				'woocommerce_shiptastic_return_shipment_status_delivered_to_checked',
			),
			$this->hooks
		);
	}

	public function test_carrier_does_not_overwrite_checked() {
		$return = $this->create_return();
		$return->update_status( 'checked' );

		$return->update_remote_status(
			new ShipmentStatus(
				$return,
				array(
					'status'        => 'in-transit',
					'is_in_transit' => true,
					'last_updated'  => new WC_DateTime(),
				)
			)
		);
		$return->save();

		$this->assertSame( 'checked', wc_stc_get_shipment( $return->get_id() )->get_status() );

		$return2 = $this->create_return();
		$return2->update_status( 'shipped' );
		$return2->update_remote_status(
			new ShipmentStatus(
				$return2,
				array(
					'status'       => 'delivered',
					'is_delivered' => true,
					'last_updated' => new WC_DateTime(),
				)
			)
		);
		$return2->save();

		$this->assertSame( 'delivered', wc_stc_get_shipment( $return2->get_id() )->get_status() );
	}

	public function test_outgoing_shipments_are_not_checked() {
		$return   = $this->create_return();
		$shipment = current( wc_stc_get_shipment_order( $return->get_order_id() )->get_simple_shipments() );

		$this->assertArrayNotHasKey( 'checked', wc_stc_get_shipment_selectable_statuses( $shipment ) );
		$this->assertArrayHasKey( 'checked', wc_stc_get_shipment_selectable_statuses( $return ) );

		$shipment->update_status( 'checked' );

		$this->assertSame( 'delivered', wc_stc_get_shipment( $shipment->get_id() )->get_status() );
	}

	public function test_refund_checks_return() {
		$return = $this->create_return();
		$return->update_status( 'delivered' );

		$this->assertTrue( $return->needs_refund() );

		$refund = $return->create_refund();

		$this->assertNotWPError( $refund );

		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertSame( 'checked', $return->get_status() );
		$this->assertFalse( $return->needs_refund() );
	}
}
