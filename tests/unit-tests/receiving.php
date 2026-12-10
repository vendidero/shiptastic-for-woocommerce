<?php

use Vendidero\Shiptastic\Receiving;

/**
 * Receiving incoming parcels: check, split, on hold, resolve, restock and refunds per item.
 */
class ReceivingTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_manage_stock', 'yes' );
	}

	protected function create_order( $quantity = 3, $stock = 10 ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_weight( 1 );
		$product->set_regular_price( 10 );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		$product->save();

		$order = new WC_Order();
		$order->add_product( wc_get_product( $product->get_id() ), $quantity );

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
		$order->set_payment_method( 'bacs' );
		$order->calculate_totals();
		$order->save();

		wc_reduce_stock_levels( $order->get_id() );

		$order_shipment = wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) );
		$shipment       = wc_stc_create_shipment( $order_shipment );
		$shipment->update_status( 'shipped' );

		return array( wc_get_order( $order->get_id() ), $product->get_id() );
	}

	protected function create_return( $order ) {
		$return = wc_stc_create_return_shipment( wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) ) );

		$this->assertNotWPError( $return );

		$return->update_status( 'shipped' );

		return wc_stc_get_shipment( $return->get_id() );
	}

	protected function stock( $product_id ) {
		return wc_get_product( $product_id )->get_stock_quantity();
	}

	public function test_check_all_ok_restocks() {
		list( $order, $product_id ) = $this->create_order( 3 );
		$return                     = $this->create_return( $order );

		$this->assertSame( 7, $this->stock( $product_id ) );

		$result = Receiving::check( $return );

		$this->assertSame( 'checked', $result['status'] );
		$this->assertSame( 10, $this->stock( $product_id ) );

		// Retries and further checks never restock twice.
		$this->assertWPError( Receiving::check( wc_stc_get_shipment( $return->get_id() ) ) );
		$this->assertSame( array(), wc_stc_get_shipment( $return->get_id() )->restock_items( array( current( $return->get_items() )->get_id() => 3 ) )['restocked'] );
		$this->assertSame( 10, $this->stock( $product_id ) );
	}

	public function test_missing_units_stay_expected() {
		list( $order, $product_id ) = $this->create_order( 3 );
		$return                     = $this->create_return( $order );
		$item                       = current( $return->get_items() );
		$return->set_tracking_id( 'RECEIVING123' );
		$return->save();

		$result = Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'ok' => 2 ) ) ) );

		$this->assertSame( 'checked', $result['status'] );
		$this->assertGreaterThan( 0, $result['split'] );
		$this->assertSame( 9, $this->stock( $product_id ) );

		$return = wc_stc_get_shipment( $return->get_id() );
		$split  = wc_stc_get_shipment( $result['split'] );

		$this->assertSame( 2, $return->get_item_count() );
		$this->assertSame( 1, $split->get_item_count() );
		$this->assertSame( 'shipped', $split->get_status() );
		$this->assertSame( '', $split->get_tracking_id() );
		$this->assertEquals( $return->get_id(), $split->get_meta( '_split_from', true ) );

		// The open part is found by the tracking number of the first parcel.
		$found = array_map(
			function ( $shipment ) {
				return $shipment->get_id();
			},
			Receiving::find( 'RECEIVING123' )['shipments']
		);

		$this->assertContains( $split->get_id(), $found );
	}

	public function test_damaged_puts_on_hold_and_resolve() {
		list( $order, $product_id ) = $this->create_order( 3 );
		$return                     = $this->create_return( $order );
		$item                       = current( $return->get_items() );

		$result = Receiving::check(
			$return,
			array(
				'items' => array(
					$item->get_id() => array(
						'ok'      => 2,
						'damaged' => 1,
					),
				),
			)
		);

		$this->assertSame( 'on-hold', $result['status'] );
		$this->assertSame( 9, $this->stock( $product_id ) );

		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertFalse( $return->has_status( 'delivered' ) );
		$this->assertFalse( $return->needs_refund() );
		$this->assertWPError( $return->create_refund() );
		$this->assertSame( 'damaged', Receiving::get_check_data( $return )['hold_reason'] );

		// Reject the damaged unit: moved to a rejected return, the rest is checked.
		$resolved = Receiving::resolve( $return, array( $item->get_id() => array( 'reject' => 1 ) ) );

		$this->assertSame( 'checked', $resolved['status'] );

		$return   = wc_stc_get_shipment( $return->get_id() );
		$rejected = wc_stc_get_shipment( $resolved['rejected'] );

		$this->assertSame( 2, $return->get_item_count() );
		$this->assertSame( 'rejected', $rejected->get_status() );
		$this->assertTrue( $return->needs_refund() );
	}

	public function test_reject_all_keeps_one_return() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'damaged' => 1 ) ) ) );

		$result = Receiving::resolve( wc_stc_get_shipment( $return->get_id() ), array( $item->get_id() => array( 'reject' => 1 ) ) );
		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertSame( 0, $result['rejected'] );
		$this->assertSame( 'rejected', $return->get_status() );
		$this->assertSame( 1, $return->get_item_count() );
		$this->assertFalse( $return->needs_refund() );
		$this->assertCount( 1, wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) )->get_return_shipments() );
	}

	public function test_partial_refund_is_linked_to_its_return() {
		list( $order ) = $this->create_order( 3 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'ok' => 2 ) ) ) );

		$return  = wc_stc_get_shipment( $return->get_id() );
		$preview = $return->get_refund_preview();

		$this->assertEquals( 20, $preview['total'] );

		$refund = $return->create_refund(
			array(
				'request_key'    => 'abc',
				'refund_payment' => false,
			)
		);

		$this->assertNotWPError( $refund );
		$this->assertEquals( 20, $refund->get_amount() );

		// Further refund events (sync) keep the link.
		wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) )->sync_returns_with_refunds();

		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertSame( $refund->get_id(), $return->get_refund_order_id() );
		$this->assertFalse( $return->needs_refund() );

		// Retrying the same request returns the refund created before.
		$this->assertSame( $refund->get_id(), $return->create_refund( array( 'request_key' => 'abc' ) )->get_id() );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds() );
	}

	public function test_deduction_reduces_refund() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		Receiving::check( $return );

		$return  = wc_stc_get_shipment( $return->get_id() );
		$preview = $return->get_refund_preview(
			array(
				$item->get_id() => array(
					'quantity'  => 1,
					'deduction' => 4,
				),
			)
		);

		$this->assertEquals( 6, $preview['total'] );
	}

	public function test_refunds_map_links_several_returns() {
		list( $order ) = $this->create_order( 2 );
		$order_shipment = wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) );
		$order_item_id  = current( $order->get_items() )->get_id();

		$return_one = wc_stc_create_return_shipment( $order_shipment, array( 'items' => array( $order_item_id => 1 ) ) );
		$return_two = wc_stc_create_return_shipment( wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) ), array( 'items' => array( $order_item_id => 1 ) ) );

		$return_one->update_status( 'delivered' );
		$return_two->update_status( 'delivered' );

		// A refund created within WooCommerce for both units.
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 20,
				'line_items' => array(
					$order_item_id => array(
						'qty'          => 2,
						'refund_total' => 20,
					),
				),
			)
		);

		$this->assertNotWPError( $refund );

		$this->assertSame( $refund->get_id(), wc_stc_get_shipment( $return_one->get_id() )->get_refund_order_id() );
		$this->assertSame( $refund->get_id(), wc_stc_get_shipment( $return_two->get_id() )->get_refund_order_id() );
	}

	public function test_sync_keeps_on_hold_status() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'damaged' => 1 ) ) ) );

		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 10,
				'line_items' => array(
					$item->get_order_item_id() => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);

		$this->assertSame( 'on-hold', wc_stc_get_shipment( $return->get_id() )->get_status() );
	}

	public function test_create_return_for_parcel_without_return() {
		list( $order, $product_id ) = $this->create_order( 2 );

		$found = Receiving::find( (string) $order->get_id() );

		$this->assertSame( $order->get_id(), $found['order']->get_id() );

		$return = Receiving::create_return( $order );

		$this->assertNotWPError( $return );
		$this->assertSame( 'delivered', $return->get_status() );

		$this->assertSame( 'checked', Receiving::check( $return )['status'] );
		$this->assertSame( 10, $this->stock( $product_id ) );
	}

	public function test_woocommerce_refund_does_not_restock_twice() {
		list( $order, $product_id ) = $this->create_order( 3 );
		$return                     = $this->create_return( $order );
		$item                       = current( $return->get_items() );

		Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'ok' => 3 ) ) ) );

		$this->assertSame( 10, $this->stock( $product_id ) );

		// Refund within WooCommerce (dialog of the order) restocking items.
		$refund = wc_create_refund(
			array(
				'order_id'      => $order->get_id(),
				'amount'        => 30,
				'restock_items' => true,
				'line_items'    => array(
					$item->get_order_item_id() => array(
						'qty'          => 3,
						'refund_total' => 30,
					),
				),
			)
		);

		$this->assertNotWPError( $refund );
		$this->assertSame( 10, $this->stock( $product_id ) );
	}

	public function test_refund_of_return_restocks_ok_units_once() {
		list( $order, $product_id ) = $this->create_order( 3 );
		$return                     = $this->create_return( $order );

		// Checked without restocking, refunded with restocking afterwards.
		Receiving::check( $return, array( 'restock' => false ) );

		$this->assertSame( 7, $this->stock( $product_id ) );

		$refund = wc_stc_get_shipment( $return->get_id() )->create_refund( array( 'refund_payment' => false ) );

		$this->assertNotWPError( $refund );
		$this->assertSame( 10, $this->stock( $product_id ) );
	}

	public function test_refund_needs_arrived_return() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );

		$this->assertWPError( $return->create_refund( array( 'request_key' => 'xyz' ) ) );
	}

	public function test_rejected_units_finish_the_return_status() {
		list( $order ) = $this->create_order( 2 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'ok' => 1, 'damaged' => 1 ) ) ) );
		Receiving::resolve( wc_stc_get_shipment( $return->get_id() ), array( $item->get_id() => array( 'reject' => 1 ) ) );

		$order_shipment = wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) );

		$this->assertSame( 'returned', $order_shipment->get_current_return_status() );
	}

	public function test_delivered_hooks_run_once() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );
		$count         = 0;
		$callback      = function () use ( &$count ) {
			++$count;
		};

		add_action( 'woocommerce_shiptastic_return_shipment_status_delivered', $callback );

		Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'damaged' => 1 ) ) ) );
		Receiving::resolve( wc_stc_get_shipment( $return->get_id() ), array( $item->get_id() => array( 'expected' => 1 ) ) );

		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertSame( 'shipped', $return->get_status() );

		Receiving::check( $return );

		remove_action( 'woocommerce_shiptastic_return_shipment_status_delivered', $callback );

		$this->assertSame( 1, $count );
	}

	protected $mails = array();

	public function capture_mail( $result, $atts ) {
		$this->mails[] = $atts['subject'];

		return true;
	}

	protected function init_emails() {
		// Emails are instantiated once per request, hooks are restored between tests.
		foreach ( array( 'checked', 'delivered', 'rejected' ) as $email ) {
			include Vendidero\Shiptastic\Package::get_path() . "/includes/emails/class-wc-stc-email-customer-return-shipment-{$email}.php";
		}
	}

	public function test_checked_email_replaces_delivered_email() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );

		$this->init_emails();
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );

		Receiving::check( $return );

		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );

		$checked   = array_filter( $this->mails, function ( $subject ) { return false !== strpos( $subject, 'We checked your return' ); } );
		$delivered = array_filter( $this->mails, function ( $subject ) { return false !== strpos( $subject, 'has been received' ); } );

		$this->assertCount( 1, $checked );
		$this->assertCount( 0, $delivered );
	}

	public function test_auto_refund_is_scheduled_and_failures_are_noted() {
		update_option( 'woocommerce_shiptastic_receiving_auto_refund', 'yes' );
		add_filter( 'woocommerce_shiptastic_receiving_is_auto_refundable', '__return_true' );

		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );

		Receiving::check( $return );

		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertTrue( Receiving::is_auto_refund_scheduled( $return ) );

		// Bank transfers cannot be refunded automatically: the failure is noted, the return still needs a refund.
		Receiving::auto_refund( $return->get_id() );

		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertFalse( Receiving::is_auto_refund_scheduled( $return ) );
		$this->assertNotEmpty( $return->get_meta( '_auto_refund_error', true ) );
		$this->assertTrue( $return->needs_refund() );
		$this->assertCount( 0, wc_get_order( $order->get_id() )->get_refunds() );

		remove_filter( 'woocommerce_shiptastic_receiving_is_auto_refundable', '__return_true' );
		delete_option( 'woocommerce_shiptastic_receiving_auto_refund' );
	}

	public function test_auto_refund_needs_gateway_refunds() {
		update_option( 'woocommerce_shiptastic_receiving_auto_refund', 'yes' );

		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );

		Receiving::check( $return );

		$this->assertFalse( Receiving::is_auto_refund_scheduled( wc_stc_get_shipment( $return->get_id() ) ) );

		delete_option( 'woocommerce_shiptastic_receiving_auto_refund' );
	}

	public function test_photos_are_listed_and_deleted() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$path          = wc_shiptastic_upload_data( 'check-test.jpg', 'fake', true, false );

		$return->update_meta_data( '_check_photos', array( array( 'key' => 'abc123', 'path' => $path, 'name' => 'check-test.jpg', 'type' => 'image/jpeg', 'date' => time() ) ) );
		$return->save();

		$photos = Receiving::get_photos( wc_stc_get_shipment( $return->get_id() ) );

		$this->assertCount( 1, $photos );
		$this->assertStringContainsString( 'wc-stc-check-photo', $photos[0]['url'] );

		$this->assertTrue( Receiving::delete_photo( wc_stc_get_shipment( $return->get_id() ), 'abc123' ) );
		$this->assertCount( 0, Receiving::get_photos( wc_stc_get_shipment( $return->get_id() ) ) );
		$this->assertFileDoesNotExist( Vendidero\Shiptastic\Package::get_file_by_path( $path ) );
	}

	public function test_photo_files_are_deleted_with_the_shipment() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$first         = wc_shiptastic_upload_data( 'check-test-a.jpg', 'fake', true, false );
		$second        = wc_shiptastic_upload_data( 'check-test-b.jpg', 'fake', true, false );
		$files         = array( Vendidero\Shiptastic\Package::get_file_by_path( $first ), Vendidero\Shiptastic\Package::get_file_by_path( $second ) );

		$return->update_meta_data(
			'_check_photos',
			array(
				array( 'key' => 'abc123', 'path' => $first, 'name' => 'check-test-a.jpg', 'type' => 'image/jpeg', 'date' => time() ),
				array( 'key' => 'def456', 'path' => $second, 'name' => 'check-test-b.jpg', 'type' => 'image/jpeg', 'date' => time(), 'issue' => 'unitone' ),
			)
		);
		$return->save();

		$this->assertFileExists( $files[0] );
		$this->assertFileExists( $files[1] );

		wc_stc_get_shipment( $return->get_id() )->delete( true );

		$this->assertFileDoesNotExist( $files[0] );
		$this->assertFileDoesNotExist( $files[1] );
	}

	public function test_issues_per_unit_and_decisions() {
		list( $order, $product_id ) = $this->create_order( 3 );
		$return                     = $this->create_return( $order );
		$item                       = current( $return->get_items() );

		Receiving::check(
			$return,
			array(
				'items'  => array( $item->get_id() => array( 'ok' => 1, 'damaged' => 2 ) ),
				'issues' => array(
					array( 'key' => 'unitone', 'item_id' => $item->get_id(), 'note' => 'Scratched' ),
					array( 'key' => 'unittwo', 'item_id' => $item->get_id(), 'note' => 'Broken' ),
				),
			)
		);

		$return = wc_stc_get_shipment( $return->get_id() );
		$issues = Receiving::get_issues( $return );

		$this->assertSame( 'on-hold', $return->get_status() );
		$this->assertCount( 2, $issues );
		$this->assertSame( array( 'unitone', 'unittwo' ), wp_list_pluck( $issues, 'key' ) );
		$this->assertSame( 'Scratched', $issues[0]['note'] );
		$this->assertSame( 8, $this->stock( $product_id ) );

		// Accept the scratched unit with a deduction (refund anyway) and restock it, reject the broken one.
		$result = Receiving::resolve_issues(
			$return,
			array(
				'unitone' => array( 'decision' => 'accept_restock', 'deduction' => 4 ),
				'unittwo' => array( 'decision' => 'reject' ),
			)
		);

		$this->assertSame( 'checked', $result['status'] );
		$this->assertGreaterThan( 0, $result['rejected'] );
		$this->assertSame( 9, $this->stock( $product_id ) );

		$return  = wc_stc_get_shipment( $return->get_id() );
		$preview = $return->get_refund_preview();

		$this->assertSame( 2, $return->get_item_count() );
		// 2 units à 10, 4 deducted.
		$this->assertEquals( 16, $preview['total'] );
	}

	public function test_accept_all_lifts_the_hold() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		Receiving::check(
			$return,
			array(
				'items'      => array( $item->get_id() => array( 'damaged' => 1 ) ),
				'unexpected' => array( array( 'name' => 'Box', 'quantity' => 1 ) ),
			)
		);

		$result = Receiving::resolve_issues( wc_stc_get_shipment( $return->get_id() ) );
		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertSame( 'checked', $result['status'] );
		$this->assertTrue( $return->needs_refund() );
		$this->assertEquals( 10, $return->get_refund_preview()['total'] );
		$this->assertSame( array( 'accept', 'keep' ), wp_list_pluck( Receiving::get_issues( $return ), 'decision' ) );
	}

	public function test_unexpected_items_send_back_and_other_order() {
		list( $order )       = $this->create_order( 1 );
		list( $other_order ) = $this->create_order( 1 );
		$return              = $this->create_return( $order );

		Receiving::check(
			$return,
			array(
				'unexpected' => array(
					array( 'name' => 'Phone case', 'quantity' => 1 ),
					array( 'name' => 'Scarf', 'quantity' => 1 ),
				),
			)
		);

		$return = wc_stc_get_shipment( $return->get_id() );
		$issues = Receiving::get_issues( $return );

		// Another order is required (an existing one, not this order).
		$this->assertWPError(
			Receiving::resolve_issues(
				$return,
				array(
					$issues[0]['key'] => array( 'decision' => 'send_back' ),
					$issues[1]['key'] => array( 'decision' => 'other_order', 'other_order' => $order->get_id() ),
				)
			)
		);

		$result = Receiving::resolve_issues(
			$return,
			array(
				$issues[0]['key'] => array( 'decision' => 'send_back' ),
				$issues[1]['key'] => array( 'decision' => 'other_order', 'other_order' => $other_order->get_id() ),
			)
		);

		$this->assertSame( 'checked', $result['status'] );

		$return = wc_stc_get_shipment( $return->get_id() );
		$issues = Receiving::get_issues( $return );

		$this->assertSame( $other_order->get_id(), $issues[1]['other_order'] );
		$this->assertSame( array( '1 × Phone case' ), Receiving::get_unexpected_lines( $return, 'send_back' ) );

		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $other_order->get_id() ) ), 'content' );

		$this->assertNotEmpty( array_filter( $notes, function ( $note ) { return false !== strpos( $note, 'Scarf' ); } ) );
	}

	public function test_customer_decision_lists() {
		list( $order )       = $this->create_order( 1 );
		list( $other_order ) = $this->create_order( 1 );
		$return              = $this->create_return( $order );

		Receiving::check(
			$return,
			array(
				'unexpected' => array(
					array( 'name' => 'Phone case', 'quantity' => 1 ),
					array( 'name' => 'Scarf', 'quantity' => 1 ),
					array( 'name' => 'Old box', 'quantity' => 2 ),
				),
			)
		);

		$return = wc_stc_get_shipment( $return->get_id() );
		$issues = Receiving::get_issues( $return );

		Receiving::resolve_issues(
			$return,
			array(
				$issues[0]['key'] => array( 'decision' => 'send_back' ),
				$issues[1]['key'] => array( 'decision' => 'other_order', 'other_order' => $other_order->get_id() ),
				$issues[2]['key'] => array( 'decision' => 'keep' ),
			)
		);

		$lists = Receiving::get_customer_decision_lists( wc_stc_get_shipment( $return->get_id() ) );
		$lines = wp_list_pluck( $lists, 'lines', 'key' );

		$this->assertSame( array( '1 × Phone case' ), $lines['send_back'] );
		$this->assertSame( array( '1 × Scarf' ), $lines['other_order'] );
		$this->assertSame( array( '2 × Old box' ), $lines['keep'] );
		// The other order's number is not revealed to the customer.
		$this->assertStringNotContainsString( (string) $other_order->get_order_number(), implode( ' ', wp_list_pluck( $lists, 'title' ) ) );
	}

	public function test_checked_email_shows_refunded_amount() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );

		Receiving::check( $return );

		$return = wc_stc_get_shipment( $return->get_id() );
		$refund = $return->create_refund( array( 'refund_payment' => false ) );

		$this->assertNotWPError( $refund );

		$this->init_emails();
		$email           = new WC_STC_Email_Customer_Return_Shipment_Checked();
		$email->shipment = wc_stc_get_shipment( $return->get_id() );

		$text = $email->get_refund_text();

		$this->assertStringContainsString( 'We refunded', $text );
		$this->assertStringNotContainsString( '&', $text );
	}

	public function test_decisions_while_checking_skip_the_hold() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		list( $order, $product_id ) = $this->create_order( 3 );
		$return                     = $this->create_return( $order );
		$item                       = current( $return->get_items() );

		$result = Receiving::check(
			$return,
			array(
				'items'      => array( $item->get_id() => array( 'ok' => 1, 'damaged' => 2 ) ),
				'issues'     => array(
					array( 'key' => 'one', 'item_id' => $item->get_id() ),
					array( 'key' => 'two', 'item_id' => $item->get_id() ),
				),
				'unexpected' => array( array( 'key' => 'box', 'name' => 'Box', 'quantity' => 1 ) ),
				'decisions'  => array(
					'one' => array( 'decision' => 'accept', 'deduction' => 5 ),
					'two' => array( 'decision' => 'reject' ),
					'box' => array( 'decision' => 'keep' ),
				),
			)
		);

		$this->assertSame( 'checked', $result['status'] );

		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertSame( 2, $return->get_item_count() );
		// 2 units à 10, 5 deducted.
		$this->assertEquals( 15, $return->get_refund_preview()['total'] );
		$this->assertSame( 8, $this->stock( $product_id ) );
	}

	public function test_incomplete_decisions_put_on_hold() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		list( $order ) = $this->create_order( 2 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		$result = Receiving::check(
			$return,
			array(
				'items'     => array( $item->get_id() => array( 'damaged' => 2 ) ),
				'issues'    => array(
					array( 'key' => 'one', 'item_id' => $item->get_id() ),
					array( 'key' => 'two', 'item_id' => $item->get_id() ),
				),
				'decisions' => array( 'one' => array( 'decision' => 'accept' ) ),
			)
		);

		$this->assertSame( 'on-hold', $result['status'] );
	}

	public function test_not_returned_reminder_and_closing() {
		update_option( 'woocommerce_shiptastic_receiving_reminder_days', 7 );
		update_option( 'woocommerce_shiptastic_receiving_close_days', 7 );

		list( $order ) = $this->create_order( 3 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		$result = Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'ok' => 1 ) ) ) );
		$rest   = wc_stc_get_shipment( $result['split'] );

		$reminders = 0;
		$callback  = function () use ( &$reminders ) {
			++$reminders;
		};

		add_action( 'woocommerce_shiptastic_receiving_send_reminder', $callback );

		// Not overdue yet.
		Receiving::process_overdue();
		$this->assertSame( 0, $reminders );

		// 8 days later: reminded once.
		$rest->set_date_created( time() - 8 * DAY_IN_SECONDS );
		$rest->save();

		Receiving::process_overdue();
		Receiving::process_overdue();
		$this->assertSame( 1, $reminders );
		$this->assertNotNull( Receiving::get_close_date( wc_stc_get_shipment( $rest->get_id() ) ) );

		// 8 days after the reminder: not returned.
		$rest = wc_stc_get_shipment( $rest->get_id() );
		$rest->update_meta_data( '_reminder_sent', time() - 8 * DAY_IN_SECONDS );
		$rest->save();

		Receiving::process_overdue();

		$rest = wc_stc_get_shipment( $rest->get_id() );

		$this->assertSame( 'rejected', $rest->get_status() );
		$this->assertFalse( $rest->needs_refund() );
		// The units not returned are returnable again.
		$this->assertTrue( wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) )->needs_return() );

		remove_action( 'woocommerce_shiptastic_receiving_send_reminder', $callback );
		delete_option( 'woocommerce_shiptastic_receiving_reminder_days' );
		delete_option( 'woocommerce_shiptastic_receiving_close_days' );
	}

	public function test_mark_not_returned_needs_expected_shipment() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );

		$this->assertTrue( Receiving::mark_not_returned( $return ) );
		$this->assertWPError( Receiving::mark_not_returned( wc_stc_get_shipment( $return->get_id() ) ) );
	}

	public function test_deduction_reason_within_refund() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		Receiving::check(
			$return,
			array(
				'items'  => array( $item->get_id() => array( 'damaged' => 1 ) ),
				'issues' => array( array( 'key' => 'unit', 'item_id' => $item->get_id(), 'note' => 'Sole detached' ) ),
			)
		);

		// Amounts in the shop's format (decimal comma).
		update_option( 'woocommerce_price_decimal_sep', ',' );
		update_option( 'woocommerce_price_thousand_sep', '.' );

		Receiving::resolve_issues( wc_stc_get_shipment( $return->get_id() ), array( 'unit' => array( 'decision' => 'accept', 'deduction' => '2,50' ) ) );

		update_option( 'woocommerce_price_decimal_sep', '.' );
		update_option( 'woocommerce_price_thousand_sep', ',' );

		$return = wc_stc_get_shipment( $return->get_id() );

		$this->assertEquals( 10, Receiving::get_unit_total( $return, $item->get_id() ) );
		$this->assertCount( 1, Receiving::get_deduction_lines( $return ) );
		$this->assertStringContainsString( 'Sole detached', Receiving::get_deduction_lines( $return )[0] );

		$refund = $return->create_refund( array( 'refund_payment' => false ) );

		$this->assertNotWPError( $refund, is_wp_error( $refund ) ? $refund->get_error_message() : '' );
		$this->assertEquals( 7.5, $refund->get_amount() );
		$this->assertStringContainsString( 'Sole detached', $refund->get_reason() );
	}

	public function test_missing_items_decided_right_away() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		// Everything missing, nothing else: stays expected (nothing to check).
		list( $order ) = $this->create_order( 2 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		$this->assertWPError( Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'ok' => 0 ) ) ) ) );

		// Everything missing and not returned: closed.
		$result = Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'ok' => 0, 'missing_decision' => 'not_returned' ) ) ) );

		$this->assertSame( 'rejected', $result['status'] );
		$this->assertTrue( wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) )->needs_return() );

		// Partly missing and not returned: the units are removed, no split.
		list( $order2 ) = $this->create_order( 2 );
		$return2        = $this->create_return( $order2 );
		$item2          = current( $return2->get_items() );

		$result = Receiving::check( $return2, array( 'items' => array( $item2->get_id() => array( 'ok' => 1, 'missing_decision' => 'not_returned' ) ) ) );

		$this->assertSame( 'checked', $result['status'] );
		$this->assertSame( 0, $result['split'] );
		$this->assertSame( 1, wc_stc_get_shipment( $return2->get_id() )->get_item_count() );

		// Only unexpected items arrived: on hold, the units stay part of the return.
		list( $order3 ) = $this->create_order( 1 );
		$return3        = $this->create_return( $order3 );
		$item3          = current( $return3->get_items() );

		$result = Receiving::check(
			$return3,
			array(
				'items'      => array( $item3->get_id() => array( 'ok' => 0 ) ),
				'unexpected' => array( array( 'name' => 'Other shoe', 'quantity' => 1 ) ),
			)
		);

		$this->assertSame( 'on-hold', $result['status'] );
		$this->assertSame( 0, $result['split'] );
		$this->assertSame( 1, wc_stc_get_shipment( $return3->get_id() )->get_item_count() );
	}

	public function test_decisions_reach_the_customer() {
		$this->init_emails();
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );

		$checked = function () {
			return count(
				array_filter(
					$this->mails,
					function ( $subject ) {
						return false !== strpos( $subject, 'We checked your return' ) || false !== strpos( $subject, 'could not be accepted' ) || false !== strpos( $subject, 'have not arrived' );
					}
				)
			);
		};

		// Rejected as a whole: one email.
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'damaged' => 1 ) ) ) );
		$this->mails = array();
		Receiving::resolve( wc_stc_get_shipment( $return->get_id() ), array( $item->get_id() => array( 'reject' => 1 ) ) );

		$this->assertSame( 1, $checked() );

		// Partly rejected: one email for the return (the rejected part is listed within), none for the part.
		list( $order2 ) = $this->create_order( 2 );
		$return2        = $this->create_return( $order2 );
		$item2          = current( $return2->get_items() );

		Receiving::check( $return2, array( 'items' => array( $item2->get_id() => array( 'ok' => 1, 'damaged' => 1 ) ) ) );
		$this->mails = array();
		Receiving::resolve( wc_stc_get_shipment( $return2->get_id() ), array( $item2->get_id() => array( 'reject' => 1 ) ) );

		$this->assertSame( 1, $checked() );

		// Not returned (e.g. the open rest closed after the deadline): one email.
		list( $order3 ) = $this->create_order( 1 );
		$return3        = $this->create_return( $order3 );
		$this->mails    = array();

		Receiving::mark_not_returned( $return3, '', true );

		$this->assertSame( 1, $checked() );
		$this->assertStringContainsString( 'have not arrived', $this->mails[0] );

		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
	}

	protected function count_mails( $needle ) {
		return count(
			array_filter(
				$this->mails,
				function ( $subject ) use ( $needle ) {
					return false !== strpos( $subject, $needle );
				}
			)
		);
	}

	public function test_checked_without_receiving_sends_delivered_email() {
		$this->init_emails();
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );

		// E.g. the bulk action "Checked" or linking a refund: no check data, the delivered email informs.
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$this->mails   = array();

		$return->update_status( 'checked' );

		$this->assertSame( 1, $this->count_mails( 'has been received' ) );
		$this->assertSame( 0, $this->count_mails( 'We checked your return' ) );

		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
	}

	public function test_rest_rejected_later_sends_email() {
		$this->init_emails();
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );

		list( $order ) = $this->create_order( 2 );
		$return        = $this->create_return( $order );
		$item          = current( $return->get_items() );

		// One unit arrived, the other one still expected (split).
		$result = Receiving::check( $return, array( 'items' => array( $item->get_id() => array( 'ok' => 1 ) ) ) );
		$rest   = wc_stc_get_shipment( $result['split'] );

		$this->assertNotEmpty( $rest );

		$rest_item = current( $rest->get_items() );

		Receiving::check( $rest, array( 'items' => array( $rest_item->get_id() => array( 'damaged' => 1 ) ) ) );
		$this->mails = array();
		Receiving::resolve( wc_stc_get_shipment( $rest->get_id() ), array( $rest_item->get_id() => array( 'reject' => 1 ) ) );

		$this->assertSame( 'rejected', wc_stc_get_shipment( $rest->get_id() )->get_status() );
		$this->assertSame( 1, $this->count_mails( 'could not be accepted' ) );

		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
	}

	public function test_requested_return_not_returned_sends_receiving_email() {
		$this->init_emails();
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );

		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );

		$return->set_status( 'requested' );
		$return->save();
		$this->mails = array();

		Receiving::mark_not_returned( wc_stc_get_shipment( $return->get_id() ), '', true );

		$this->assertSame( 1, $this->count_mails( 'have not arrived' ) );
		$this->assertSame( 0, $this->count_mails( 'request to order' ) );

		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
	}

	public function test_request_key_belongs_to_the_return() {
		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );
		$refund        = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 1 ) );

		// A refund created for another return with the key.
		$refund->update_meta_data( '_stc_refund_request_key', 'auto-123' );
		$refund->update_meta_data( '_shiptastic_return_id', $return->get_id() + 1000 );
		$refund->save();

		$result = $return->create_refund( array( 'request_key' => 'auto-123' ) );

		$this->assertWPError( $result );
		$this->assertEmpty( wc_stc_get_shipment( $return->get_id() )->get_refund_order_id() );
	}

	protected function check_request( $shipment, $params ) {
		$request = new WP_REST_Request( 'POST', '/wc/v3/shiptastic/fulfillment/receiving/' . $shipment->get_id() . '/check' );
		$request->set_param( 'id', $shipment->get_id() );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return ( new \Vendidero\Shiptastic\Rest\ReceivingController() )->check( $request );
	}

	public function test_offline_check_is_saved_once() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		list( $order, $product_id ) = $this->create_order( 2 );
		$return                     = $this->create_return( $order );
		$item                       = current( $return->get_items() );
		$params                     = array(
			'items'       => array( $item->get_id() => array( 'ok' => 2 ) ),
			'restock'     => true,
			'request_key' => 'offlinecheck1234',
		);

		$first = $this->check_request( $return, $params );

		$this->assertNotWPError( $first );
		$this->assertSame( 'checked', $first->get_data()['status'] );
		$this->assertSame( 10, $this->stock( $product_id ) );

		// Replayed (e.g. the response got lost while syncing): not checked or restocked twice.
		$second = $this->check_request( wc_stc_get_shipment( $return->get_id() ), $params );

		$this->assertNotWPError( $second );
		$this->assertTrue( $second->get_data()['replayed'] );
		$this->assertSame( 10, $this->stock( $product_id ) );

		// Another check of the same parcel (e.g. made offline on another device): a conflict.
		$other = $this->check_request( wc_stc_get_shipment( $return->get_id() ), array_merge( $params, array( 'request_key' => 'otherdevice12345' ) ) );

		$this->assertWPError( $other );
		$this->assertSame( 409, $other->get_error_data()['status'] );
	}

	public function test_offline_check_of_changed_items_conflicts() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );

		$result = $this->check_request( $return, array( 'items' => array( 999999 => array( 'ok' => 1 ) ), 'request_key' => 'changeditems1234' ) );

		$this->assertWPError( $result );
		$this->assertSame( 409, $result->get_error_data()['status'] );
	}

	public function test_offline_details_and_photo_keys() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		list( $order ) = $this->create_order( 1 );
		$return        = $this->create_return( $order );

		$data = ( new \Vendidero\Shiptastic\Rest\ReceivingController() )->get_offline_items( new WP_REST_Request( 'GET' ) )->get_data();
		$ids  = wp_list_pluck( $data['shipments'], 'id' );

		$this->assertContains( $return->get_id(), $ids );

		$stored = $data['shipments'][ array_search( $return->get_id(), $ids, true ) ];

		// Details needed to check offline: items, tracking/order numbers for finding it, a version.
		$this->assertNotEmpty( $stored['items'] );
		$this->assertArrayHasKey( 'tracking_id', $stored );
		$this->assertArrayHasKey( 'version', $stored );

		// A photo uploaded again with its key (replayed): the stored photo is returned.
		$path = wc_shiptastic_upload_data( 'check-offline.jpg', 'fake', true, false );
		$return->update_meta_data( '_check_photos', array( array( 'key' => 'offlinephoto1234', 'path' => $path, 'name' => 'check-offline.jpg', 'type' => 'image/jpeg', 'date' => time() ) ) );
		$return->save();

		$photo = Receiving::add_photo( wc_stc_get_shipment( $return->get_id() ), array( 'tmp_name' => '/nonexistent', 'name' => 'x.jpg' ), '', 'offlinephoto1234' );

		$this->assertNotWPError( $photo );
		$this->assertSame( 'offlinephoto1234', $photo['key'] );
		$this->assertCount( 1, Receiving::get_photos( wc_stc_get_shipment( $return->get_id() ) ) );
	}
}
