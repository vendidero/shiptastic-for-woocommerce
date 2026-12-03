<?php

use Vendidero\Shiptastic\Compatibility\ShipmentTracking;
use Vendidero\Shiptastic\Compatibility\TrackingPlugins;
use Vendidero\Shiptastic\Tracking\ExternalTracking;
use Vendidero\Shiptastic\Tracking\Migration;

/**
 * Tracking numbers reported by label tools and other tracking plugins.
 */
class ExternalTrackingTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	/**
	 * @var array Whether the shipment email was enabled, per notification.
	 */
	protected $emails = array();

	public function setUp() : void {
		parent::setUp();

		// Registers the email triggers (hooks are reset after each test), records whether shipment emails are enabled.
		$instance = new ReflectionProperty( 'WC_Emails', 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
		WC()->mailer();
		$this->emails = array();

		add_filter( 'woocommerce_email_enabled_customer_shipment', array( $this, 'record_email' ), PHP_INT_MAX );
		add_filter( 'woocommerce_email_enabled_customer_partial_shipment', array( $this, 'record_email' ), PHP_INT_MAX );
	}

	public function tearDown() : void {
		remove_filter( 'woocommerce_email_enabled_customer_shipment', array( $this, 'record_email' ), PHP_INT_MAX );
		remove_filter( 'woocommerce_email_enabled_customer_partial_shipment', array( $this, 'record_email' ), PHP_INT_MAX );

		parent::tearDown();
	}

	public function record_email( $enabled ) {
		$this->emails[] = ( ExternalTracking::is_silent() ? 'silent' : 'notify' ) . ( $enabled ? '' : ':off' );

		return $enabled;
	}

	protected function create_order() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( 'processing' );
		$order->save();

		return $order;
	}

	public function test_existing_shipment() {
		$shipment = \Vendidero\Shiptastic\Tests\Helpers\ShipmentHelper::create_simple_shipment();
		$order    = $shipment->get_order();

		$result = ExternalTracking::add( $order, 'TRACK-100', array( 'provider' => 'Some Carrier' ) );

		$this->assertEquals( $shipment->get_id(), $result->get_id() );
		$shipment = wc_stc_get_shipment( $shipment->get_id() );
		$this->assertEquals( 'TRACK-100', $shipment->get_tracking_id() );
		$this->assertTrue( $shipment->is_shipped() );
		$this->assertEquals( 'Some Carrier', $shipment->get_shipping_provider_title() );

		// Repeated notifications do not create shipments.
		$this->assertEquals( $shipment->get_id(), ExternalTracking::add( $order, 'track-100' )->get_id() );
		$this->assertCount( 1, wc_stc_get_shipment_order( $order->get_id() )->get_simple_shipments() );

		// Nothing left to ship.
		$this->assertWPError( ExternalTracking::add( $order, 'TRACK-101' ) );
	}

	public function test_creates_shipment() {
		$order = $this->create_order();
		$this->assertCount( 0, wc_stc_get_shipment_order( $order )->get_simple_shipments() );

		$item_id = current( $order->get_items() )->get_id();
		$total   = current( $order->get_items() )->get_quantity();
		$this->assertGreaterThan( 1, $total );

		// Partial shipment: the items shipped only (customers are notified as usual).
		$first = ExternalTracking::add(
			$order,
			'TRACK-200',
			array(
				'items'        => array( $item_id => 1 ),
				'date_shipped' => strtotime( '2026-01-15 10:00:00' ),
			)
		);
		$this->assertNotWPError( $first );
		$this->assertEquals( array( 'notify' ), $this->emails );
		$this->assertTrue( $first->is_shipped() );
		$this->assertEquals( 1, $first->get_item_count() );
		$this->assertEquals( '2026-01-15', $first->get_date_sent()->date( 'Y-m-d' ) );

		$second = ExternalTracking::add( $order->get_id(), 'TRACK-201' );
		$this->assertNotWPError( $second );
		$this->assertEquals( $total - 1, $second->get_item_count() );
		$this->assertFalse( wc_stc_get_shipment_order( $order->get_id() )->needs_shipping() );
	}

	public function test_provider_resolution() {
		$this->assertEquals( '', ExternalTracking::resolve_provider( 'Unknown Carrier' )['name'] );
		$this->assertEquals( 'Unknown Carrier', ExternalTracking::resolve_provider( 'unknown', 'Unknown Carrier' )['title'] );

		$provider = wc_stc_get_shipping_provider( 'dhl' );

		if ( $provider && $provider->is_activated() ) {
			$this->assertEquals( 'dhl', ExternalTracking::resolve_provider( 'deutsche-post-dhl' )['name'] );
		}
	}

	public function test_shipstation() {
		$order   = $this->create_order();
		$item_id = current( $order->get_items() )->get_id();
		$xml     = '<?xml version="1.0" encoding="utf-8"?><ShipNotice><OrderID>' . $order->get_id() . '</OrderID><Items><Item><LineItemID>' . $item_id . '</LineItemID><Quantity>1</Quantity></Item></Items></ShipNotice>';

		$this->assertEquals( array( $item_id => 1 ), TrackingPlugins::get_shipstation_items( $xml ) );
		$this->assertEquals( array(), TrackingPlugins::get_shipstation_items( '<!DOCTYPE x [<!ENTITY a "b">]><x/>' ) );
		$this->assertEquals( array(), TrackingPlugins::get_shipstation_items( 'not xml' ) );

		do_action(
			'woocommerce_shipstation_shipnotify',
			$order,
			array(
				'tracking_number' => '9400100000000000000000',
				'carrier'         => 'USPS',
				'ship_date'       => time(),
				'xml'             => $xml,
			)
		);

		$shipments = wc_stc_get_shipment_order( $order->get_id() )->get_simple_shipments();
		$this->assertCount( 1, $shipments );
		$this->assertEquals( '9400100000000000000000', current( $shipments )->get_tracking_id() );
		$this->assertEquals( 1, current( $shipments )->get_item_count() );
	}

	public function test_shipment_tracking_item() {
		$order = $this->create_order();

		ShipmentTracking::transfer_tracking_to_shipment(
			array(
				'tracking_provider'    => 'royal-mail',
				'tracking_number'      => 'RM123456785GB',
				'custom_tracking_link' => '',
			),
			$order->get_id()
		);

		$shipment = current( wc_stc_get_shipment_order( $order->get_id() )->get_simple_shipments() );
		$this->assertEquals( 'RM123456785GB', $shipment->get_tracking_id() );
		$this->assertTrue( $shipment->is_shipped() );
	}

	public function test_migration() {
		$with_shipment = \Vendidero\Shiptastic\Tests\Helpers\ShipmentHelper::create_simple_shipment()->get_order();
		$without       = $this->create_order();
		$virtual       = $this->create_order();

		foreach ( $virtual->get_items() as $item ) {
			$virtual->remove_item( $item->get_id() );
		}

		$virtual->save();

		$items = array(
			array(
				'tracking_provider'        => 'ups',
				'custom_tracking_provider' => '',
				'tracking_number'          => '1Z999AA10123456784',
				'date_shipped'             => strtotime( '2025-11-03' ),
				'tracking_id'              => md5( 'a' ),
			),
		);

		foreach ( array( $with_shipment, $without, $virtual ) as $order ) {
			$order->update_meta_data( '_wc_shipment_tracking_items', $items );
			$order->save();
		}

		$this->assertGreaterThanOrEqual( 3, Migration::get_pending_count( true ) );

		Migration::start();

		$this->emails = array();
		Migration::run_batch();
		Migration::run_batch();

		$state = Migration::get_state();
		$this->assertEquals( 'done', $state['status'] );
		$this->assertEquals( 0, Migration::get_pending_count( true ) );

		foreach ( array( $with_shipment, $without ) as $order ) {
			$shipments = wc_stc_get_shipment_order( $order->get_id() )->get_simple_shipments();
			$this->assertCount( 1, $shipments );
			$this->assertEquals( '1Z999AA10123456784', current( $shipments )->get_tracking_id() );
			$this->assertTrue( current( $shipments )->is_shipped() );
			$this->assertEquals( '2025-11-03', current( $shipments )->get_date_sent()->date( 'Y-m-d' ) );
		}

		$this->assertCount( 0, wc_stc_get_shipment_order( $virtual->get_id() )->get_simple_shipments() );
		$this->assertEquals( 'yes', wc_get_order( $virtual->get_id() )->get_meta( '_stc_tracking_migrated' ) );

		// Customers are not notified.
		$this->assertNotEmpty( $this->emails );
		$this->assertEquals( array( 'silent:off' ), array_values( array_unique( $this->emails ) ) );
		$this->assertFalse( ExternalTracking::is_silent() );
		$this->assertFalse( has_filter( 'woocommerce_email_enabled_customer_shipment', '__return_false' ) );
	}

	/**
	 * Tracking numbers synced from another plugin: the order counts as imported (no longer offered for import).
	 */
	public function test_sync_marks_order_imported() {
		$order = $this->create_order();
		$older = array(
			'tracking_provider'        => 'ups',
			'custom_tracking_provider' => '',
			'tracking_number'          => '1Z999AA10123456784',
			'date_shipped'             => strtotime( '2025-11-03' ),
			'tracking_id'              => md5( 'older' ),
		);

		$order->update_meta_data( '_wc_shipment_tracking_items', array( $older ) );
		$order->save();

		$pending = Migration::get_pending_count( true );

		$this->assertContains( $order->get_id(), array_map( 'absint', Migration::get_pending_order_ids( 1000 ) ) );

		TrackingPlugins::on_wcshipping_tracking_added(
			array( $older ),
			array(
				'tracking_provider' => 'ups',
				'tracking_number'   => '1Z999AA10123456793',
				'tracking_id'       => md5( 'new' ),
			),
			$order->get_id()
		);

		$this->assertEquals( 'yes', wc_get_order( $order->get_id() )->get_meta( '_stc_tracking_migrated' ) );
		$this->assertNotContains( $order->get_id(), array_map( 'absint', Migration::get_pending_order_ids( 1000 ) ) );
		$this->assertEquals( $pending - 1, Migration::get_pending_count() );

		$tracking_ids = array_map(
			function ( $shipment ) {
				return $shipment->get_tracking_id();
			},
			wc_stc_get_shipment_order( $order->get_id() )->get_simple_shipments()
		);

		// The synced tracking number shipped all items: the one stored before has nothing left to ship (like the import).
		$this->assertEquals( array( '1Z999AA10123456793' ), $tracking_ids );
	}

	public function test_review_notice_count() {
		delete_option( \Vendidero\Shiptastic\Admin\ReviewNotice::COUNT_OPTION );
		$before = \Vendidero\Shiptastic\Admin\ReviewNotice::get_shipped_count();

		$shipment = \Vendidero\Shiptastic\Tests\Helpers\ShipmentHelper::create_simple_shipment();
		$shipment->update_status( 'shipped' );
		$this->assertEquals( $before + 1, \Vendidero\Shiptastic\Admin\ReviewNotice::get_shipped_count() );

		// Imports do not count.
		ExternalTracking::run_silently(
			function () {
				\Vendidero\Shiptastic\Tests\Helpers\ShipmentHelper::create_simple_shipment()->update_status( 'shipped' );
			}
		);
		$this->assertEquals( $before + 1, \Vendidero\Shiptastic\Admin\ReviewNotice::get_shipped_count() );
	}
}
