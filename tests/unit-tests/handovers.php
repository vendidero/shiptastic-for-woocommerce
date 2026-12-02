<?php

use Vendidero\Shiptastic\Handovers\Handover;
use Vendidero\Shiptastic\Handovers\Helper;
use Vendidero\Shiptastic\Tests\Helpers\ShipmentHelper;

/**
 * Provider supporting pickups and manifests without API calls.
 */
class Handover_Test_Provider extends \Vendidero\Shiptastic\ShippingProvider\Auto {

	public static $manifest_scope = 'handover';

	public static $confirmation = '';

	public static $calls = array();

	public function get_name( $context = 'view' ) {
		return 'handover_test';
	}

	public function get_title( $context = 'view' ) {
		return 'Handover Test';
	}

	public function get_label_classname( $type ) {
		return '\Vendidero\Shiptastic\Labels\Simple';
	}

	public function supports_labels( $label_type, $shipment = false ) {
		return true;
	}

	public function supports_pickups() {
		return true;
	}

	public function supports_manifests() {
		return true;
	}

	public function get_manifest_scope() {
		return self::$manifest_scope;
	}

	/**
	 * The handover days (setting), holidays ignored within tests.
	 */
	public function is_handover_day( $date ) {
		return in_array( (int) $date->format( 'N' ), $this->get_handover_weekdays(), true );
	}

	/**
	 * No label needed within tests.
	 */
	public function supports_handover_shipment( $shipment ) {
		return 'simple' === $shipment->get_type() && $shipment->get_shipping_provider() === $this->get_name();
	}

	public function schedule_pickup( $handover ) {
		self::$calls[] = 'schedule:' . $handover->get_id();
		$handover->set_pickup_confirmation( self::$confirmation ? self::$confirmation : 'CONF-' . $handover->get_id() );

		return true;
	}

	public function update_pickup( $handover ) {
		self::$calls[] = 'update:' . $handover->get_id();

		return true;
	}

	public function cancel_pickup( $handover ) {
		self::$calls[] = 'cancel:' . $handover->get_id();

		return true;
	}

	public function get_test_handover_fields( $shipment ) {
		return $this->get_handover_label_fields( $shipment );
	}

	public function create_manifest( $handover ) {
		self::$calls[] = 'manifest:' . $handover->get_id();
		$handover->set_manifest_number( 'M-' . $handover->get_id() );

		return true;
	}
}

/**
 * Handovers: assignment per provider/location/day, pickups (incl. shared confirmations), closing with manifests,
 * housekeeping and the label form field.
 */
class HandoversTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	/**
	 * @var Handover_Test_Provider
	 */
	protected $provider;

	public function setUp(): void {
		parent::setUp();

		Handover_Test_Provider::$manifest_scope = 'handover';
		Handover_Test_Provider::$confirmation   = '';
		Handover_Test_Provider::$calls          = array();

		add_filter( 'woocommerce_shiptastic_shipping_provider_class_names', array( $this, 'register_provider' ) );
		add_filter( 'woocommerce_shiptastic_shipment_get_sender_address', array( $this, 'far_warehouse_address' ), 10, 2 );

		$provider = new Handover_Test_Provider();
		$provider->set_activated( true );
		$provider->update_setting( 'handover_close_time', '23:59' );
		$provider->update_setting( 'handover_weekdays', array( '1', '2', '3', '4', '5', '6', '7' ) );
		$provider->save();

		\Vendidero\Shiptastic\ShippingProvider\Helper::instance()->load_shipping_providers();

		$this->provider = wc_stc_get_shipping_provider( 'handover_test' );
	}

	public function tearDown(): void {
		remove_filter( 'woocommerce_shiptastic_shipping_provider_class_names', array( $this, 'register_provider' ) );
		remove_filter( 'woocommerce_shiptastic_shipment_get_sender_address', array( $this, 'far_warehouse_address' ), 10 );

		parent::tearDown();
	}

	/**
	 * The far warehouse ships from an address of its own, other warehouses from the shipper address.
	 */
	public function far_warehouse_address( $address, $shipment ) {
		if ( 'far_warehouse' === $shipment->get_location() ) {
			$address['address_1'] = 'Lagerweg 1';
			$address['postcode']  = '99999';
		}

		return $address;
	}

	public function register_provider( $class_names ) {
		$class_names['handover_test'] = 'Handover_Test_Provider';

		return $class_names;
	}

	protected function create_shipment( $location = '' ) {
		$shipment = ShipmentHelper::create_simple_shipment( array( 'shipping_provider' => 'handover_test' ) );
		$shipment->set_location( $location );
		$shipment->save();

		return wc_stc_get_shipment( $shipment->get_id() );
	}

	public function test_new_handover_tracks_changes() {
		$handover = new Handover();
		$handover->set_shipping_provider( 'handover_test' );
		$handover->save();

		$this->assertEquals( 'open', Helper::get_handover( $handover->get_id() )->get_status() );

		$handover->set_status( 'closed' );
		$handover->save();

		$this->assertEquals( 'closed', Helper::get_handover( $handover->get_id() )->get_status() );
	}

	public function test_assignment() {
		$this->assertInstanceOf( 'Handover_Test_Provider', $this->provider );
		$this->assertTrue( isset( Helper::get_providers()['handover_test'] ) );

		$first  = $this->create_shipment();
		$second = $this->create_shipment();
		$other  = $this->create_shipment( 'far_warehouse' );

		$handover = Helper::assign_shipment( $first );

		$this->assertInstanceOf( Handover::class, $handover );
		$this->assertEquals( $this->provider->get_next_handover_date()->format( 'Y-m-d' ), $handover->get_handover_day() );
		$this->assertEquals( 'regular', $handover->get_method() );
		$this->assertEquals( $handover->get_id(), Helper::assign_shipment( $second )->get_id() );
		$this->assertNotEquals( $handover->get_id(), Helper::assign_shipment( $other )->get_id() );

		$handover = Helper::get_handover( $handover->get_id() );
		$this->assertEquals( array( $first->get_id(), $second->get_id() ), $handover->get_shipment_ids() );
		$this->assertEquals( $handover->get_id(), absint( wc_stc_get_shipment( $first->get_id() )->get_meta( Helper::SHIPMENT_META_KEY ) ) );
		$this->assertEquals( $first->get_sender_address()['address_1'], $handover->get_address()['address_1'] );

		// Assigning again keeps the handover.
		$this->assertEquals( $handover->get_id(), Helper::assign_shipment( wc_stc_get_shipment( $first->get_id() ) )->get_id() );
		$this->assertCount( 2, Helper::get_handover( $handover->get_id() )->get_shipment_ids() );

		Helper::remove_shipment( $handover, wc_stc_get_shipment( $first->get_id() ) );

		$this->assertEquals( array( $second->get_id() ), Helper::get_handover( $handover->get_id() )->get_shipment_ids() );
		$this->assertEmpty( wc_stc_get_shipment( $first->get_id() )->get_meta( Helper::SHIPMENT_META_KEY ) );
	}

	/**
	 * Warehouses sharing an address share the handover (one pickup, one manifest), the handover then does not belong to
	 * a single warehouse.
	 */
	public function test_warehouses_sharing_address() {
		$north = Helper::assign_shipment( $this->create_shipment( 'north' ) );

		$this->assertEquals( 'north', Helper::get_handover( $north->get_id() )->get_location() );

		$south = Helper::assign_shipment( $this->create_shipment( 'south' ) );

		$this->assertEquals( $north->get_id(), $south->get_id() );
		$this->assertEquals( '', Helper::get_handover( $north->get_id() )->get_location() );
		$this->assertCount( 2, Helper::get_handover( $north->get_id() )->get_shipment_ids() );

		// Normalized address: case and punctuation do not matter.
		$this->assertEquals( Handover::get_address_key_for( array( 'address_1' => 'Musterstr. 12', 'postcode' => '12222' ) ), Handover::get_address_key_for( array( 'address_1' => 'musterstr 12', 'postcode' => '12222' ) ) );
	}

	public function test_handover_dates() {
		$today = ( new \WC_DateTime( 'now', wp_timezone() ) )->format( 'Y-m-d' );

		$this->provider->update_setting( 'handover_close_time', '23:59' );
		$this->assertEquals( $today, $this->provider->get_next_handover_date()->format( 'Y-m-d' ) );

		// After the close time, labels are handed over the next day.
		$this->provider->update_setting( 'handover_close_time', '00:00' );
		$this->assertGreaterThan( $today, $this->provider->get_next_handover_date()->format( 'Y-m-d' ) );
	}

	public function test_pickup_on_label_and_update() {
		$this->provider->update_setting( 'handover_method', 'booked' );
		$this->provider->save();

		$first    = $this->create_shipment();
		$second   = $this->create_shipment();
		$handover = Helper::assign_shipment( $first, array( 'handover_pickup' => 'yes' ) );

		$this->assertTrue( Helper::get_handover( $handover->get_id() )->has_pickup() );
		$this->assertEquals( 'CONF-' . $handover->get_id(), Helper::get_handover( $handover->get_id() )->get_pickup_confirmation() );

		// The label field is not offered anymore once a pickup is booked, adding shipments updates the pickup.
		$this->assertEmpty( wp_list_filter( $this->provider->get_test_handover_fields( $second ), array( 'id' => 'handover_pickup' ) ) );

		Helper::assign_shipment( $second );

		$this->assertEquals( array( 'schedule:' . $handover->get_id(), 'update:' . $handover->get_id() ), Handover_Test_Provider::$calls );

		$result = Helper::set_method( Helper::get_handover( $handover->get_id() ), 'drop_off' );
		$this->assertWPError( $result );
	}

	public function test_label_field() {
		$shipment = $this->create_shipment();

		// Regular pickups: nothing to book.
		$this->assertEmpty( wp_list_filter( $this->provider->get_test_handover_fields( $shipment ), array( 'id' => 'handover_pickup' ) ) );

		$this->provider->update_setting( 'handover_method', 'booked' );
		$this->provider->update_setting( 'handover_auto_book', 'no' );
		$this->provider->save();

		$fields = wp_list_filter( $this->provider->get_test_handover_fields( $shipment ), array( 'id' => 'handover_pickup' ) );

		$this->assertCount( 1, $fields );
		$this->assertEquals( 'no', current( $fields )['value'] );

		// Automatic labels follow the setting: no pickup booked.
		$handover = Helper::assign_shipment( $shipment );
		$this->assertFalse( Helper::get_handover( $handover->get_id() )->has_pickup() );
	}

	public function test_cancel_shared_pickup() {
		Handover_Test_Provider::$confirmation = 'SAME';

		$first  = Helper::assign_shipment( $this->create_shipment() );
		$second = Helper::assign_shipment( $this->create_shipment( 'far_warehouse' ) );

		$this->assertTrue( Helper::schedule_pickup( $first ) );
		$this->assertTrue( Helper::schedule_pickup( Helper::get_handover( $second->get_id() ) ) );

		$this->assertCount( 1, Helper::get_handovers_sharing_pickup( Helper::get_handover( $first->get_id() ) ) );
		$this->assertTrue( Helper::cancel_pickup( Helper::get_handover( $first->get_id() ) ) );

		$this->assertEquals( 'cancelled', Helper::get_handover( $first->get_id() )->get_pickup_status() );
		$this->assertEquals( 'cancelled', Helper::get_handover( $second->get_id() )->get_pickup_status() );
		$this->assertContains( 'cancel:' . $first->get_id(), Handover_Test_Provider::$calls );
		$this->assertNotContains( 'cancel:' . $second->get_id(), Handover_Test_Provider::$calls );
	}

	public function test_close_with_manifest() {
		$handover = Helper::assign_shipment( $this->create_shipment() );

		$this->assertTrue( Helper::close( Helper::get_handover( $handover->get_id() ) ) );

		$handover = Helper::get_handover( $handover->get_id() );

		$this->assertEquals( 'closed', $handover->get_status() );
		$this->assertEquals( 'M-' . $handover->get_id(), $handover->get_manifest_number() );
		$this->assertNotNull( $handover->get_date_closed() );

		// Later labels go to a new handover.
		$next = Helper::assign_shipment( $this->create_shipment() );
		$this->assertNotEquals( $handover->get_id(), $next->get_id() );

		// Closing without manifest.
		$this->assertTrue( Helper::close( Helper::get_handover( $next->get_id() ), array( 'manifest' => false ) ) );
		$this->assertFalse( Helper::get_handover( $next->get_id() )->has_manifest() );
	}

	public function test_day_scope_manifest_closes_the_day() {
		Handover_Test_Provider::$manifest_scope = 'day';

		$first  = Helper::assign_shipment( $this->create_shipment() );
		$second = Helper::assign_shipment( $this->create_shipment( 'far_warehouse' ) );

		$this->assertTrue( Helper::close( Helper::get_handover( $first->get_id() ) ) );

		$second = Helper::get_handover( $second->get_id() );

		$this->assertEquals( 'closed', $second->get_status() );
		$this->assertEquals( 'M-' . $first->get_id(), $second->get_manifest_number() );
		$this->assertEquals( array( 'manifest:' . $first->get_id() ), Handover_Test_Provider::$calls );
	}

	/**
	 * A handover of yesterday with a shipment (address of its own).
	 */
	protected function create_past_handover( $method, $address_1 ) {
		$handover = new Handover();
		$handover->set_shipping_provider( 'handover_test' );
		$handover->set_address(
			array(
				'address_1' => $address_1,
				'postcode'  => '12345',
				'city'      => 'Berlin',
				'country'   => 'DE',
			)
		);
		$handover->set_method( $method );
		$handover->set_date_handover( new \WC_DateTime( 'yesterday', wp_timezone() ) );
		$handover->save();

		Helper::add_shipments( $handover, array( $this->create_shipment() ) );

		return Helper::get_handover( $handover->get_id() );
	}

	/**
	 * Housekeeping: drop-offs and booked handovers without a pickup of past days move to the next handover day, regular
	 * and booked pickups took place and are closed (unless the manifest is still to be created).
	 */
	public function test_housekeeping() {
		$yesterday = ( new \WC_DateTime( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' );
		$today     = ( new \WC_DateTime( 'now', wp_timezone() ) )->format( 'Y-m-d' );

		$regular   = $this->create_past_handover( 'regular', 'Regularweg 1' );
		$drop_off  = $this->create_past_handover( 'drop_off', 'Abgabeweg 1' );
		$no_pickup = $this->create_past_handover( 'booked', 'Buchungsweg 1' );
		$picked_up = $this->create_past_handover( 'booked', 'Abholweg 1' );

		$picked_up->set_pickup_confirmation( 'PRN1' );
		$picked_up->set_pickup_status( 'scheduled' );
		$picked_up->save();

		Helper::run_housekeeping();

		// Possibly not handed over: moved to today incl. the shipment.
		foreach ( array( $drop_off, $no_pickup ) as $handover ) {
			$handover = Helper::get_handover( $handover->get_id() );

			$this->assertTrue( $handover->is_open() );
			$this->assertEquals( $today, $handover->get_handover_day() );
			$this->assertCount( 1, $handover->get_shipment_ids() );
		}

		// Handed over yesterday, waiting for the manifest.
		foreach ( array( $regular, $picked_up ) as $handover ) {
			$handover = Helper::get_handover( $handover->get_id() );

			$this->assertTrue( $handover->is_open() );
			$this->assertEquals( $yesterday, $handover->get_handover_day() );
		}

		$this->provider->update_setting( 'handover_manifest', 'no' );
		$this->provider->save();

		Helper::run_housekeeping();

		foreach ( array( $regular, $picked_up ) as $handover ) {
			$this->assertFalse( Helper::get_handover( $handover->get_id() )->is_open() );
			$this->assertFalse( Helper::get_handover( $handover->get_id() )->has_manifest() );
		}

		$this->assertTrue( Helper::get_handover( $drop_off->get_id() )->is_open() );
	}

	/**
	 * Close automatically (default for regular and booked pickups): the handovers of the day are closed incl. the
	 * manifest once the close time passed.
	 */
	public function test_automatic_closing() {
		$handover = Helper::assign_shipment( $this->create_shipment() );

		$this->assertTrue( $this->provider->enable_handover_automation() );

		// Before the close time (23:59).
		Helper::run_housekeeping();
		$this->assertTrue( Helper::get_handover( $handover->get_id() )->is_open() );

		$this->provider->update_setting( 'handover_close_time', '00:00' );
		$this->provider->save();

		Helper::run_housekeeping();

		$handover = Helper::get_handover( $handover->get_id() );
		$this->assertFalse( $handover->is_open() );
		$this->assertTrue( $handover->has_manifest() );

		// Drop-offs are closed by the user unless enabled explicitly (default while not configured).
		$this->provider->update_setting( 'handover_method', 'drop_off' );
		$this->provider->delete_meta_data( 'handover_automation' );
		$this->assertFalse( $this->provider->enable_handover_automation() );

		$this->provider->update_setting( 'handover_automation', 'yes' );
		$this->assertTrue( $this->provider->enable_handover_automation() );
	}
	/**
	 * A past open handover meets the handover of the day (same address): its shipments are merged into it.
	 */
	public function test_carry_over_merges() {
		$yesterday = new \WC_DateTime( 'yesterday', wp_timezone() );

		$this->provider->update_setting( 'handover_method', 'drop_off' );
		$this->provider->save();

		$past = Helper::assign_shipment( $this->create_shipment() );
		$past->set_date_handover( $yesterday );
		$past->save();

		// A new label on another day picks up the past handover instead of creating another one.
		$current = Helper::assign_shipment( $this->create_shipment() );

		$this->assertEquals( $past->get_id(), $current->get_id() );
		$this->assertCount( 2, Helper::get_handover( $current->get_id() )->get_shipment_ids() );
		$this->assertEquals( $this->provider->get_next_handover_date()->format( 'Y-m-d' ), Helper::get_handover( $current->get_id() )->get_handover_day() );

		// Both open (e.g. created before the carry-over existed): housekeeping merges them.
		$older = Helper::assign_shipment( $this->create_shipment() );
		$other = new Handover();
		$other->set_shipping_provider( 'handover_test' );
		$other->set_address( Helper::get_handover( $older->get_id() )->get_address() );
		$other->set_method( 'drop_off' );
		$other->set_date_handover( $yesterday );
		$other->save();

		$shipment = $this->create_shipment();
		Helper::add_shipments( $other, array( $shipment ) );

		Helper::run_housekeeping();

		$this->assertFalse( Helper::get_handover( $other->get_id() ) );
		$this->assertEquals( $older->get_id(), Helper::get_shipment_handover( wc_stc_get_shipment( $shipment->get_id() ) )->get_id() );
		$this->assertCount( 4, Helper::get_handover( $older->get_id() )->get_shipment_ids() );

		// Regular pickups took place on their day: no carry-over.
		$regular = $this->create_past_handover( 'regular', 'Regularweg 1' );
		$this->assertFalse( Helper::can_carry_over( $regular ) );
	}

	/**
	 * Handover days (setting): labels are bundled to the next handover day.
	 */
	public function test_handover_weekdays() {
		$in_two_days = new \WC_DateTime( '+2 days', wp_timezone() );

		$this->provider->update_setting( 'handover_weekdays', array( $in_two_days->format( 'N' ) ) );
		$this->provider->save();

		$this->assertEquals( array( (int) $in_two_days->format( 'N' ) ), $this->provider->get_handover_weekdays() );
		$this->assertEquals( $in_two_days->format( 'Y-m-d' ), $this->provider->get_next_handover_date()->format( 'Y-m-d' ) );

		$first  = Helper::assign_shipment( $this->create_shipment() );
		$second = Helper::assign_shipment( $this->create_shipment() );

		$this->assertEquals( $first->get_id(), $second->get_id() );
		$this->assertEquals( $in_two_days->format( 'Y-m-d' ), $first->get_handover_day() );

		// No setting: the provider's default.
		$this->provider->update_setting( 'handover_weekdays', array() );
		$this->assertEquals( array( 1, 2, 3, 4, 5 ), $this->provider->get_handover_weekdays() );
	}
	/**
	 * REST (fulfillment app): list, book a pickup, close incl. the manifest, permissions.
	 */
	public function test_rest() {
		$handover = Helper::assign_shipment( $this->create_shipment() );
		$base     = '/wc/v3/shiptastic/fulfillment/handovers';

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', $base ) );
		$items    = array_column( $response->get_data(), null, 'id' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertArrayHasKey( $handover->get_id(), $items );
		$this->assertTrue( $items[ $handover->get_id() ]['can']['book'] );
		$this->assertNotEmpty( $items[ $handover->get_id() ]['booking']['dates'] );
		$this->assertTrue( $items[ $handover->get_id() ]['manifest']['supported'] );

		$request = new WP_REST_Request( 'POST', $base . '/' . $handover->get_id() . '/pickup' );
		$request->set_body_params( array( 'instructions' => 'Ring twice' ) );
		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertTrue( $data['pickup']['is_booked'] );
		$this->assertEquals( 'CONF-' . $handover->get_id(), $data['pickup']['confirmation'] );
		$this->assertEquals( 'Ring twice', Helper::get_handover( $handover->get_id() )->get_pickup_instructions() );
		$this->assertTrue( $data['can']['cancel'] );

		// Staff without the capability to manage handovers: read only.
		$staff = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $staff )->add_cap( 'edit_shop_orders' );
		wp_set_current_user( $staff );

		$this->assertEquals( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', $base ) )->get_status() );
		$this->assertEquals( 403, rest_get_server()->dispatch( new WP_REST_Request( 'POST', $base . '/' . $handover->get_id() . '/close' ) )->get_status() );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', $base . '/' . $handover->get_id() . '/close' );
		$request->set_body_params( array( 'manifest' => true ) );
		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertEquals( 'closed', $data['status'] );
		$this->assertEquals( 'M-' . $handover->get_id(), $data['manifest']['number'] );
		$this->assertFalse( $data['can']['close'] );
	}
}
