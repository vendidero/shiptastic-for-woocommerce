<?php

use Vendidero\Shiptastic\Inbound;

/**
 * Provider with regular and return products, optionally supporting regular labels for inbound shipments.
 */
class Inbound_Test_Provider extends \Vendidero\Shiptastic\ShippingProvider\Auto {

	public static $supports_simple_inbound = false;

	public static $supports_inbound = true;

	protected function supports_inbound_return_labels() {
		return self::$supports_inbound;
	}

	public function get_name( $context = 'view' ) {
		return 'inbound_test';
	}

	public function get_title( $context = 'view' ) {
		return 'Inbound Test';
	}

	public function supports_labels( $label_type, $shipment = false ) {
		return true;
	}

	public function get_supported_inbound_label_types() {
		$types = parent::get_supported_inbound_label_types();

		if ( self::$supports_simple_inbound ) {
			$types[] = 'simple';
		}

		return $types;
	}

	protected function register_products() {
		$this->register_product( 'PARCEL', array( 'label' => 'Parcel', 'shipment_types' => array( 'simple' ) ) );
		$this->register_product( 'RETURN', array( 'label' => 'Return', 'shipment_types' => array( 'return' ) ) );
		$this->register_product( 'RETURN_PICKUP', array( 'label' => 'Return with pickup', 'shipment_types' => array( 'return' ) ) );
	}
}

/**
 * Inbound shipments: items customers send in, e.g. for repair (sent back afterwards) or buy-back (kept).
 */
class InboundShipments extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	/**
	 * @var array[] Mails sent (captured, see pre_wp_mail).
	 */
	protected $mails = array();

	public function setUp(): void {
		parent::setUp();

		$this->mails = array();

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	public function tearDown(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );

		delete_option( 'woocommerce_shiptastic_inbound_send_back' );
		delete_option( 'woocommerce_shiptastic_inbound_send_back_statuses' );
		delete_option( 'woocommerce_shiptastic_inbound_ship_other_items' );
		delete_option( 'woocommerce_shiptastic_inbound_instructions' );

		remove_filter( 'woocommerce_shiptastic_shipping_provider_class_names', array( $this, 'register_provider' ) );
		Inbound_Test_Provider::$supports_simple_inbound = false;
		Inbound_Test_Provider::$supports_inbound        = true;

		parent::tearDown();
	}

	public function register_provider( $class_names ) {
		$class_names['inbound_test'] = 'Inbound_Test_Provider';

		return $class_names;
	}

	/**
	 * @return Inbound_Test_Provider
	 */
	protected function setup_provider() {
		add_filter( 'woocommerce_shiptastic_shipping_provider_class_names', array( $this, 'register_provider' ) );

		$provider = new Inbound_Test_Provider();
		$provider->set_activated( true );
		$provider->save();

		\Vendidero\Shiptastic\ShippingProvider\Helper::instance()->load_shipping_providers();

		return wc_stc_get_shipping_provider( 'inbound_test' );
	}

	protected function get_config_set_product( $provider, $type, $zone = 'dom' ) {
		$set = $provider->get_configuration_set(
			array(
				'shipping_provider_name' => 'inbound_test',
				'shipment_type'          => $type,
				'zone'                   => $zone,
			)
		);

		return $set ? $set->get_product() : false;
	}

	public function capture_mail( $result, $atts ) {
		$this->mails[] = $atts;

		return true;
	}

	protected function get_mails( $subject ) {
		return array_values(
			array_filter(
				$this->mails,
				function ( $mail ) use ( $subject ) {
					return false !== strpos( $mail['subject'], $subject );
				}
			)
		);
	}

	protected function create_product( $mode = '', $virtual = false ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_virtual( $virtual );
		$product->set_weight( $virtual ? '' : 1 );

		wc_shiptastic_get_product( $product )->set_inbound_mode( $mode );

		$product->save();

		return wc_get_product( $product->get_id() );
	}

	/**
	 * @param array $items product, quantity
	 *
	 * @return WC_Order
	 */
	protected function create_order( $items ) {
		$order = new WC_Order();

		foreach ( $items as $item ) {
			$order->add_product( $item[0], $item[1] );
		}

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

		return wc_get_order( $order->get_id() );
	}

	protected function get_order_shipment( $order ) {
		return wc_stc_get_shipment_order( wc_get_order( is_object( $order ) ? $order->get_id() : $order ) );
	}

	protected function get_item_id( $order, $product ) {
		foreach ( wc_get_order( $order->get_id() )->get_items() as $item_id => $item ) {
			if ( $item->get_product_id() === $product->get_id() ) {
				return $item_id;
			}
		}

		return 0;
	}

	protected function get_outbound_units( $order_shipment ) {
		$units = 0;

		foreach ( $order_shipment->get_simple_shipments() as $shipment ) {
			$units += $shipment->get_item_count();
		}

		return $units;
	}

	public function test_product_inbound_mode() {
		$repair  = $this->create_product( 'send_back', true );
		$buyback = $this->create_product( 'keep' );
		$normal  = $this->create_product();

		$this->assertSame( 'send_back', wc_shiptastic_get_product( $repair )->get_inbound_mode() );
		$this->assertSame( 'keep', wc_shiptastic_get_product( $buyback )->get_inbound_mode() );
		$this->assertSame( '', wc_shiptastic_get_product( $normal )->get_inbound_mode() );

		// Repair services (virtual) are shipped back, buy-back items are never shipped to the customer.
		$this->assertTrue( $repair->needs_shipping() );
		$this->assertFalse( $buyback->needs_shipping() );
		$this->assertTrue( $normal->needs_shipping() );

		wc_shiptastic_get_product( $repair )->set_inbound_mode( 'invalid' );
		$this->assertSame( '', wc_shiptastic_get_product( $repair )->get_inbound_mode( 'edit' ) );
	}

	public function test_repair_round_trip() {
		$repair = $this->create_product( 'send_back', true );
		$order  = $this->create_order( array( array( $repair, 2 ) ) );
		$os     = $this->get_order_shipment( $order );
		$item   = $this->get_item_id( $order, $repair );

		$this->assertTrue( $os->needs_inbound() );
		$this->assertSame( 2, $os->get_inbound_item_count() );
		$this->assertSame( 'not-received', $os->get_current_inbound_status() );
		$this->assertSame( 2, $os->get_shippable_item_quantity( wc_get_order( $order->get_id() )->get_item( $item ) ) );

		// Nothing to ship back before the items are received, the order still needs shipping overall.
		$this->assertSame( 0, $os->get_item_quantity_left_for_shipping( $item ) );
		$this->assertTrue( $os->needs_shipping( array( 'sent_only' => true ) ) );
		$this->assertSame( 'not-shipped', $os->get_current_shipping_status() );

		$inbound = $os->create_inbound_shipment( array( $item => 1 ) );

		$this->assertNotWPError( $inbound );
		$this->assertSame( 'inbound', wc_stc_get_shipment( $inbound->get_id() )->get_type() );
		$this->assertSame( 1, $inbound->get_item_count() );
		$this->assertTrue( $inbound->is_incoming() );
		$this->assertSame( 'Berlin', $inbound->get_sender_city() );
		$this->assertSame( 'return', wc_stc_get_label_type_by_shipment( $inbound ) );

		$os = $this->get_order_shipment( $order );
		$this->assertSame( 1, $os->get_item_quantity_left_for_inbound( $item ) );

		$inbound = wc_stc_get_shipment( $inbound->get_id() );
		$inbound->update_status( 'shipped' );
		$this->assertSame( 'partially-shipped', $this->get_order_shipment( $order )->get_current_inbound_status() );

		$inbound->update_status( 'checked' );

		$os = $this->get_order_shipment( $order );
		$this->assertSame( 1, $os->get_item_quantity_received( $item ) );
		$this->assertSame( 'partially-received', $os->get_current_inbound_status() );
		$this->assertSame( 'partially-received', wc_get_order( $order->get_id() )->get_meta( '_inbound_status' ) );

		// Dropped off in person: self-arranged, received right away.
		$inbound2 = $os->create_inbound_shipment( array(), array( 'is_self_arranged' => true ) );
		$this->assertFalse( $inbound2->needs_label() );
		$inbound2->update_status( 'checked' );

		$os = $this->get_order_shipment( $order );
		$this->assertFalse( $os->needs_inbound() );
		$this->assertWPError( $os->create_inbound_shipment() );
		$this->assertSame( 'received', $os->get_current_inbound_status() );

		// Sent back automatically once received (send back setting: received).
		$this->assertSame( 2, $this->get_outbound_units( $os ) );
		$this->assertFalse( $os->needs_shipping() );
	}

	public function test_inbound_is_not_a_return() {
		$repair = $this->create_product( 'send_back', true );
		$order  = $this->create_order( array( array( $repair, 1 ) ) );
		$os     = $this->get_order_shipment( $order );

		$inbound = $os->create_inbound_shipment();
		$inbound->update_status( 'checked' );

		$os = $this->get_order_shipment( $order );

		$this->assertEmpty( $os->get_return_shipments() );
		$this->assertCount( 1, $os->get_inbound_shipments() );
		$this->assertFalse( $os->needs_return() );
		$this->assertFalse( $inbound->needs_refund() );
		$this->assertWPError( $inbound->create_refund() );
		$this->assertSame( 'Checked', wc_stc_get_shipment_status_name( 'checked', 'inbound' ) );

		// Shipped back: returnable as usual.
		foreach ( $os->get_simple_shipments() as $shipment ) {
			$shipment->update_status( 'shipped' );
		}

		$this->assertTrue( $this->get_order_shipment( $order )->needs_return() );
	}

	public function test_other_items_held_until_received() {
		$repair = $this->create_product( 'send_back', true );
		$normal = $this->create_product();
		$order  = $this->create_order( array( array( $repair, 1 ), array( $normal, 1 ) ) );
		$os     = $this->get_order_shipment( $order );
		$item   = $this->get_item_id( $order, $normal );

		$this->assertTrue( $os->ships_items_with_inbound() );
		$this->assertSame( 0, $os->get_item_quantity_left_for_shipping( $item ) );
		$this->assertSame( 1, $os->get_item_quantity_left_for_shipping( $item, array( 'ignore_inbound' => true ) ) );
		$this->assertFalse( $os->needs_shipping() );

		// Ship right away (setting).
		update_option( 'woocommerce_shiptastic_inbound_ship_other_items', 'immediately' );
		$this->assertSame( 1, $this->get_order_shipment( $order )->get_item_quantity_left_for_shipping( $item ) );
		delete_option( 'woocommerce_shiptastic_inbound_ship_other_items' );

		// Ship now (per order).
		$os = $this->get_order_shipment( $order );
		$os->set_ships_items_now( true );
		$os->get_order()->save();

		$os = $this->get_order_shipment( $order );
		$this->assertTrue( $os->ships_items_now() );
		$this->assertSame( 1, $os->get_item_quantity_left_for_shipping( $item ) );
		$this->assertSame( 0, $os->get_item_quantity_left_for_shipping( $this->get_item_id( $order, $repair ) ) );
	}

	public function test_received_sends_back_together() {
		$repair = $this->create_product( 'send_back', true );
		$normal = $this->create_product();
		$order  = $this->create_order( array( array( $repair, 1 ), array( $normal, 1 ) ) );
		$os     = $this->get_order_shipment( $order );

		$inbound = $os->create_inbound_shipment();
		$inbound->update_status( 'checked' );

		$os = $this->get_order_shipment( $order );

		$this->assertCount( 1, $os->get_simple_shipments() );
		$this->assertSame( 2, $this->get_outbound_units( $os ) );
	}

	public function test_shipments_kept_while_held() {
		$repair = $this->create_product( 'send_back', true );
		$normal = $this->create_product();
		$order  = $this->create_order( array( array( $repair, 1 ), array( $normal, 1 ) ) );
		$os     = $this->get_order_shipment( $order );

		add_filter( 'woocommerce_shiptastic_shipment_order_ship_items_with_inbound', '__return_false' );
		$shipment = wc_stc_create_shipment( $os, array( 'items' => array( $this->get_item_id( $order, $normal ) => 1 ) ) );
		remove_filter( 'woocommerce_shiptastic_shipment_order_ship_items_with_inbound', '__return_false' );

		$this->assertNotWPError( $shipment );

		$os = $this->get_order_shipment( $order );
		$os->validate_shipments();

		$this->assertSame( 1, $this->get_outbound_units( $this->get_order_shipment( $order ) ) );
	}

	public function test_send_back_on_status() {
		update_option( 'woocommerce_shiptastic_inbound_send_back', 'status' );
		update_option( 'woocommerce_shiptastic_inbound_send_back_statuses', array( 'wc-completed' ) );

		$repair = $this->create_product( 'send_back', true );
		$normal = $this->create_product();
		$order  = $this->create_order( array( array( $repair, 1 ), array( $normal, 1 ) ) );
		$os     = $this->get_order_shipment( $order );

		$inbound = $os->create_inbound_shipment( array(), array( 'is_self_arranged' => true ) );
		$inbound->update_status( 'checked' );

		$os = $this->get_order_shipment( $order );
		$this->assertSame( 'received', $os->get_current_inbound_status() );
		$this->assertFalse( $os->is_send_back_released() );
		$this->assertFalse( $os->needs_shipping() );
		$this->assertEmpty( \Vendidero\Shiptastic\BulkFulfillments\QueueSync::get_order_packages( $os ) );

		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'completed' );
		$order->save();

		$os       = $this->get_order_shipment( $order );
		$packages = \Vendidero\Shiptastic\BulkFulfillments\QueueSync::get_order_packages( $os );

		$this->assertTrue( $os->is_send_back_released() );
		$this->assertCount( 1, $packages );
		$this->assertSame( 2, reset( $packages )['item_count'] );
		$this->assertContains( 'completed', Inbound::add_send_back_statuses( array( 'processing' ) ) );
	}

	public function test_buy_back() {
		$buyback = $this->create_product( 'keep' );
		$normal  = $this->create_product();
		$order   = $this->create_order( array( array( $buyback, 1 ), array( $normal, 1 ) ) );
		$os      = $this->get_order_shipment( $order );

		$this->assertTrue( $os->needs_inbound() );
		$this->assertSame( 0, $os->get_shippable_item_quantity( wc_get_order( $order->get_id() )->get_item( $this->get_item_id( $order, $buyback ) ) ) );
		// Nothing is sent back: other items are not held.
		$this->assertSame( 1, $os->get_item_quantity_left_for_shipping( $this->get_item_id( $order, $normal ) ) );
	}

	public function test_validation_removes_inbound_items() {
		$buyback = $this->create_product( 'keep' );
		$order   = $this->create_order( array( array( $buyback, 1 ) ) );
		$os      = $this->get_order_shipment( $order );

		$this->assertNotWPError( $os->create_inbound_shipment() );

		$order = wc_get_order( $order->get_id() );

		foreach ( $order->get_items() as $item ) {
			$order->remove_item( $item->get_id() );
		}

		$order->save();

		$os = $this->get_order_shipment( $order );
		$os->validate_shipments();

		$this->assertEmpty( $this->get_order_shipment( $order )->get_inbound_shipments() );
	}

	public function test_regular_orders_unaffected() {
		$normal = $this->create_product();
		$order  = $this->create_order( array( array( $normal, 1 ) ) );
		$os     = $this->get_order_shipment( $order );

		$this->assertFalse( $os->has_inbound_items() );
		$this->assertFalse( $os->needs_inbound() );
		$this->assertSame( 'no-inbound-needed', $os->get_current_inbound_status() );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_inbound_status' ) );
		$this->assertSame( 1, $os->get_item_quantity_left_for_shipping( $this->get_item_id( $order, $normal ) ) );
	}

	public function test_emails() {
		/*
		 * Hooks are restored after each test: register the email triggers again in case the mailer was loaded within
		 * an earlier test.
		 */
		foreach ( array( 'WC_STC_Email_Customer_Inbound_Shipment', 'WC_STC_Email_Customer_Inbound_Shipment_Received' ) as $email_class ) {
			WC()->mailer()->emails[ $email_class ] = new $email_class();
		}

		update_option( 'woocommerce_shiptastic_inbound_instructions', 'Pack your device carefully.' );

		$repair = $this->create_product( 'send_back', true );
		$order  = $this->create_order( array( array( $repair, 1 ) ) );
		$os     = $this->get_order_shipment( $order );

		// No label (self-arranged): asked to send in once processing.
		$inbound = $os->create_inbound_shipment(
			array(),
			array(
				'is_self_arranged' => true,
				'status'           => 'processing',
			)
		);

		$mails = $this->get_mails( 'send in your items' );

		$this->assertCount( 1, $mails );
		$this->assertStringContainsString( 'Pack your device carefully.', $mails[0]['message'] );
		$this->assertStringContainsString( 'Please send your items to', $mails[0]['message'] );

		// Delivered by the carrier: not yet received (checked by the shop).
		$this->mails = array();
		wc_stc_get_shipment( $inbound->get_id() )->update_status( 'delivered' );
		$this->assertEmpty( $this->get_mails( 'received your items' ) );

		wc_stc_get_shipment( $inbound->get_id() )->update_status( 'checked' );
		$this->assertCount( 1, $this->get_mails( 'received your items' ) );

		// Dropped off in person and checked: confirmed once.
		$order2      = $this->create_order( array( array( $repair, 1 ) ) );
		$this->mails = array();
		$inbound2    = $this->get_order_shipment( $order2 )->create_inbound_shipment( array(), array( 'is_self_arranged' => true ) );
		$inbound2->update_status( 'checked' );

		$this->assertCount( 1, $this->get_mails( 'received your items' ) );
		$this->assertEmpty( $this->get_mails( 'send in your items' ) );
	}

	public function test_receiving_split_adds_inbound_shipment_once() {
		$repair = $this->create_product( 'send_back', true );
		$order  = $this->create_order( array( array( $repair, 2 ) ) );
		$os     = $this->get_order_shipment( $order );

		$inbound = $os->create_inbound_shipment();
		$item    = current( $inbound->get_items() );
		$result  = \Vendidero\Shiptastic\Receiving::check( $inbound, array( 'items' => array( $item->get_id() => array( 'ok' => 1 ) ) ) );

		$this->assertGreaterThan( 0, $result['split'] );

		$ids = array_map(
			function ( $shipment ) {
				return $shipment->get_id();
			},
			$os->get_inbound_shipments()
		);

		$this->assertSame( array_values( array_unique( $ids ) ), array_values( $ids ) );
		$this->assertCount( 2, $ids );
		$this->assertSame( 'partially-received', $os->get_current_inbound_status() );
	}

	public function test_order_shipping_provider_ignores_inbound() {
		$repair = $this->create_product( 'send_back', true );
		$order  = $this->create_order( array( array( $repair, 1 ) ) );
		$os     = $this->get_order_shipment( $order );

		$inbound = $os->create_inbound_shipment();
		$inbound->set_shipping_provider( 'inbound-test-provider' );
		$inbound->save();

		$provider = wc_stc_get_order_shipping_provider( wc_get_order( $order->get_id() ) );

		$this->assertTrue( ! $provider || 'inbound-test-provider' !== $provider->get_name() );
	}

	public function test_inbound_label_configuration() {
		$provider = $this->setup_provider();

		$this->assertSame( array( 'return' ), $provider->get_supported_inbound_label_types() );
		$this->assertSame( 'return', $provider->get_inbound_label_type() );

		$repair  = $this->create_product( 'send_back', true );
		$order   = $this->create_order( array( array( $repair, 1 ) ) );
		$inbound = $this->get_order_shipment( $order )->create_inbound_shipment( array(), array( 'shipping_provider' => 'inbound_test' ) );
		$zone    = $inbound->get_shipping_zone();

		// Return label settings: pickup product.
		$return_set = $provider->get_or_create_configuration_set(
			array(
				'shipping_provider_name' => 'inbound_test',
				'shipment_type'          => 'return',
				'zone'                   => $zone,
			)
		);
		$return_set->update_setting( $return_set->get_setting_id( 'product' ), 'RETURN_PICKUP' );
		$provider->update_configuration_set( $return_set );
		$provider->save();

		$this->assertSame( 'inbound_test', $inbound->get_shipping_provider() );
		$this->assertSame( 'return', wc_stc_get_label_type_by_shipment( $inbound ) );
		$this->assertSame( 'inbound', wc_stc_get_label_configuration_type_by_shipment( $inbound ) );

		// No inbound settings yet: the return label settings are used.
		$this->assertSame( 'RETURN_PICKUP', $inbound->get_label_configuration_set()->get_product() );

		// Products of inbound settings are the products of the inbound label type.
		$products = $provider->get_products( array( 'shipment_type' => 'inbound' ) );
		$this->assertTrue( $products->get( 'RETURN' ) ? true : false );
		$this->assertFalse( $products->get( 'PARCEL' ) ? true : false );

		// Opening the inbound settings copies the return settings.
		$provider = wc_stc_get_shipping_provider( 'inbound_test' );
		$provider->get_settings( 'config_set_inbound_label' );
		$this->assertSame( 'RETURN_PICKUP', $this->get_config_set_product( $provider, 'inbound', $zone ) );

		$inbound_set = $provider->get_configuration_set(
			array(
				'shipping_provider_name' => 'inbound_test',
				'shipment_type'          => 'inbound',
				'zone'                   => $zone,
			)
		);
		$this->assertSame( 'return', $inbound_set->get_label_type() );

		// Inbound settings of their own (e.g. pickups for repairs, printed labels for returns).
		$inbound_set->update_setting( $inbound_set->get_setting_id( 'product' ), 'RETURN' );
		$provider->update_configuration_set( $inbound_set );
		$provider->save();

		$inbound = wc_stc_get_shipment( $inbound->get_id() );
		$this->assertSame( 'RETURN', $inbound->get_label_configuration_set()->get_product() );
		$this->assertSame( 'RETURN_PICKUP', $this->get_config_set_product( wc_stc_get_shipping_provider( 'inbound_test' ), 'return', $zone ) );

		// Separate automation settings.
		$provider = wc_stc_get_shipping_provider( 'inbound_test' );
		$provider->set_label_return_auto_enable( true );
		$provider->set_label_inbound_auto_enable( false );
		$this->assertFalse( $provider->automatically_generate_label( $inbound ) );
		$provider->set_label_inbound_auto_enable( true );
		$provider->set_label_inbound_auto_shipment_status( 'ready-for-shipping' );
		$this->assertTrue( $provider->automatically_generate_label( $inbound ) );
		$this->assertSame( 'ready-for-shipping', $provider->get_label_automation_shipment_status( $inbound ) );
	}

	public function test_inbound_regular_labels() {
		Inbound_Test_Provider::$supports_simple_inbound = true;

		$provider = $this->setup_provider();

		$this->assertSame( array( 'return', 'simple' ), $provider->get_supported_inbound_label_types() );
		$this->assertSame( 'return', $provider->get_inbound_label_type() );

		$repair  = $this->create_product( 'send_back', true );
		$order   = $this->create_order( array( array( $repair, 1 ) ) );
		$inbound = $this->get_order_shipment( $order )->create_inbound_shipment( array(), array( 'shipping_provider' => 'inbound_test' ) );

		// Per shipment: a regular label with the customer as sender, using the regular label settings.
		$inbound->set_inbound_label_type( 'simple' );
		$inbound->save();

		$inbound = wc_stc_get_shipment( $inbound->get_id() );
		$this->assertSame( 'simple', $inbound->get_inbound_label_type() );
		$this->assertSame( 'simple', wc_stc_get_label_type_by_shipment( $inbound ) );
		$this->assertSame( 'simple', wc_stc_get_label_configuration_type_by_shipment( $inbound ) );
		$this->assertSame( 'Berlin', $inbound->get_sender_city() );

		// Unsupported label types fall back to the provider's default.
		Inbound_Test_Provider::$supports_simple_inbound = false;
		$this->assertSame( 'return', wc_stc_get_shipment( $inbound->get_id() )->get_inbound_label_type() );
		Inbound_Test_Provider::$supports_simple_inbound = true;

		// Provider default: regular labels, inbound settings contain regular products. Changing the type resets them.
		$provider = wc_stc_get_shipping_provider( 'inbound_test' );
		$provider->get_settings( 'config_set_inbound_label' );
		$provider->save();
		$this->assertNotFalse( $this->get_config_set_product( wc_stc_get_shipping_provider( 'inbound_test' ), 'inbound' ) );

		$provider = wc_stc_get_shipping_provider( 'inbound_test' );
		$provider->update_settings( 'config_set_inbound_label', array( 'label_inbound_type' => 'simple' ) );

		$provider = wc_stc_get_shipping_provider( 'inbound_test' );
		$this->assertSame( 'simple', $provider->get_inbound_label_type() );
		$this->assertFalse( $this->get_config_set_product( $provider, 'inbound' ) );

		$products = $provider->get_products( array( 'shipment_type' => 'inbound' ) );
		$this->assertTrue( $products->get( 'PARCEL' ) ? true : false );
		$this->assertFalse( $products->get( 'RETURN' ) ? true : false );
	}

	public function test_inbound_labels_opt_in() {
		Inbound_Test_Provider::$supports_inbound = false;

		$provider = $this->setup_provider();

		// Providers not (yet) deciding upon return labels by the label type offer no inbound labels.
		$this->assertSame( array(), $provider->get_supported_inbound_label_types() );
		$this->assertFalse( $provider->supports_inbound_labels() );
		$this->assertTrue( $provider->supports_labels( 'return' ) );

		$repair  = $this->create_product( 'send_back', true );
		$order   = $this->create_order( array( array( $repair, 1 ) ) );
		$inbound = $this->get_order_shipment( $order )->create_inbound_shipment( array(), array( 'shipping_provider' => 'inbound_test' ) );

		$this->assertFalse( $inbound->supports_label() );
		$this->assertSame( array(), $provider->get_settings( 'config_set_inbound_label' ) );
	}
}
