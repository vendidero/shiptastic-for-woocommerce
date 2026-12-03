<?php

use Vendidero\Shiptastic\BulkFulfillments\Action;
use Vendidero\Shiptastic\BulkFulfillments\ActionRegistry;
use Vendidero\Shiptastic\BulkFulfillments\Queue;
use Vendidero\Shiptastic\BulkFulfillments\QueueSync;
use Vendidero\Shiptastic\BulkFulfillments\Run;
use Vendidero\Shiptastic\BulkFulfillments\RunExport;
use Vendidero\Shiptastic\BulkFulfillments\RunItems;
use Vendidero\Shiptastic\BulkFulfillments\Runner;
use Vendidero\Shiptastic\BulkFulfillments\ShipmentLayout;
use Vendidero\Shiptastic\BulkFulfillments\StepLog;
use Vendidero\Shiptastic\BulkFulfillments\StepResult;
use Vendidero\Shiptastic\BulkFulfillments\Workflow;

/**
 * A background action (e.g. label creation) used for testing.
 */
class Test_Fulfillment_Label_Action extends Action {
	public static $runs = 0;

	public static $users = array();

	public static function get_name() {
		return 'test_label';
	}

	public static function get_title() {
		return 'Test label';
	}

	public static function get_description() {
		return '';
	}

	public static function get_modes() {
		return array( 'background' );
	}

	public static function get_scopes() {
		return array( 'shipment' );
	}

	public function run( $context ) {
		++self::$runs;
		self::$users[] = get_current_user_id();

		// A label file, added to the export of automation runs
		return StepResult::done( array( 'shipment' => $context->get_shipment()->get_id() ) )->add_file_content( 'label.pdf', '%PDF-test' );
	}
}

/**
 * A repeatable background action (e.g. printing) which may be part of a workflow several times.
 */
class Test_Fulfillment_Print_Action extends Action {
	public static $printed = array();

	public static function get_name() {
		return 'test_print';
	}

	public static function get_title() {
		return 'Test print';
	}

	public static function get_description() {
		return '';
	}

	public static function get_modes() {
		return array( 'background' );
	}

	public static function is_repeatable() {
		return true;
	}

	public function run( $context ) {
		self::$printed[] = $context->get_setting( 'document', '' );

		return StepResult::done();
	}

	/**
	 * Applies in case something is printable (e.g. documents exist).
	 */
	public function is_applicable( $context ) {
		return 'yes' === get_option( 'stc_test_printable', 'yes' );
	}
}

/**
 * A background action failing for every order.
 */
class Test_Fulfillment_Failing_Action extends Action {
	public static function get_name() {
		return 'test_fail';
	}

	public static function get_title() {
		return 'Test fail';
	}

	public static function get_description() {
		return '';
	}

	public static function get_modes() {
		return array( 'background' );
	}

	public static function get_requires() {
		return array();
	}

	public function run( $context ) {
		return StepResult::error( 'Carrier API unavailable', 'carrier_error' );
	}
}

/**
 * Actions API, step planning and execution.
 */
class FulfillmentRunnerTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_shiptastic_enable_auto_packing', 'no' );

		add_filter( 'woocommerce_shiptastic_fulfillment_actions', array( $this, 'register_test_actions' ) );
		Test_Fulfillment_Label_Action::$runs  = 0;
		Test_Fulfillment_Label_Action::$users = array();
	}


	public function tearDown(): void {
		remove_filter( 'woocommerce_shiptastic_fulfillment_actions', array( $this, 'register_test_actions' ) );
		parent::tearDown();
	}

	public function register_test_actions( $actions ) {
		$actions['test_label'] = 'Test_Fulfillment_Label_Action';
		$actions['test_fail']  = 'Test_Fulfillment_Failing_Action';
		$actions['test_print'] = 'Test_Fulfillment_Print_Action';

		return $actions;
	}

	protected function create_workflow( $steps, $props = array() ) {
		$workflow = new Workflow();
		$workflow->set_props(
			array_merge(
				array(
					'title' => 'Test',
					'steps' => $steps,
				),
				$props
			)
		);
		$workflow->save();

		return new Workflow( $workflow->get_id() );
	}

	protected function create_order( $quantity = 2, $date_paid = null ) {
		$product = WC_Helper_Product::create_simple_product();
		$order   = wc_create_order();

		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product'  => $product,
				'quantity' => $quantity,
				'subtotal' => 10,
				'total'    => 10,
			)
		);
		$order->add_item( $item );

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_props(
			array(
				'method_id'   => 'flat_rate',
				'instance_id' => 1,
				'total'       => '5',
			)
		);
		$order->add_item( $shipping );
		$order->set_shipping_country( 'DE' );
		$order->set_shipping_first_name( 'Max' );
		$order->set_shipping_last_name( 'Mustermann' );
		$order->set_shipping_address_1( 'Musterstr. 12' );
		$order->set_shipping_postcode( '12222' );
		$order->set_shipping_city( 'Berlin' );
		$order->set_status( 'processing' );

		if ( $date_paid ) {
			$order->set_date_paid( $date_paid );
		}

		$order->save();

		QueueSync::sync_order( $order->get_id() );

		return wc_get_order( $order->get_id() );
	}

	protected function get_item_id( $order ) {
		$items = $order->get_items();

		return current( $items )->get_id();
	}

	public function test_registry_and_validation() {
		$this->assertInstanceOf( '\Vendidero\Shiptastic\BulkFulfillments\Actions\CreateShipments', ActionRegistry::get( 'create_shipments' ) );
		$this->assertNull( ActionRegistry::get( 'does_not_exist' ) );
		$this->assertTrue( ActionRegistry::exists( 'test_label' ) );

		$this->assertTrue( $this->create_workflow( array( 'pick', 'pack' ) )->validate() );

		$errors = $this->create_workflow( array( 'pick', 'unknown' ) )->validate();
		$this->assertEquals( array( 'workflow_unknown_action' ), $errors->get_error_codes() );

		// Interactive workflows only (extensions may add modes): unknown modes fall back to interactive
		$this->assertEquals( array( 'interactive' ), array_keys( Workflow::get_modes() ) );
		$this->assertEquals( 'interactive', $this->create_workflow( array( 'pick' ), array( 'mode' => 'background' ) )->get_mode() );

		// Ranges: open bounds are fine, "from" must not exceed "to"
		$this->assertTrue( $this->create_workflow( array( 'pick' ), array( 'filters' => array( 'min_items' => 2, 'max_weight' => '1.5' ) ) )->validate() );
		$this->assertTrue( $this->create_workflow( array( 'pick' ), array( 'filters' => array( 'min_items' => 2, 'max_items' => 2 ) ) )->validate() );

		$errors = $this->create_workflow( array( 'pick' ), array( 'filters' => array( 'min_items' => 5, 'max_items' => 2, 'min_weight' => '3', 'max_weight' => '1.5' ) ) )->validate();
		$this->assertEqualsCanonicalizing( array( 'workflow_invalid_item_range', 'workflow_invalid_weight_range' ), $errors->get_error_codes() );
	}

	public function test_step_order_and_error_handling() {
		// Required actions come first, the chosen order is kept otherwise
		$this->assertEquals( array( 'create_shipments', 'pick' ), $this->create_workflow( array( 'pick', 'create_shipments' ) )->get_step_actions() );
		$this->assertEquals( array( 'create_shipments', 'pack', 'pick' ), $this->create_workflow( array( 'pack', 'pick', 'create_shipments' ) )->get_step_actions() );
		$this->assertEquals( array( 'create_shipments' ), Workflow::get_required_actions( 'update_shipment_status' ) );
	}

	public function test_several_steps_of_an_action() {
		$this->assertTrue( Test_Fulfillment_Print_Action::allows_multiple() );
		$this->assertFalse( \Vendidero\Shiptastic\BulkFulfillments\Actions\Pick::allows_multiple() );

		Test_Fulfillment_Print_Action::$printed = array();

		$order    = $this->create_order();
		$workflow = $this->create_workflow(
			array(
				array(
					'action'   => 'test_print',
					'settings' => array( 'document' => 'picking_list' ),
				),
				'pick',
				// Duplicates of actions not allowing several steps are dropped.
				'pick',
				array(
					'action'   => 'test_print',
					'settings' => array( 'document' => 'label' ),
				),
			)
		);

		$steps = $workflow->get_steps();
		$this->assertEquals( array( 'test_print', 'pick', 'test_print' ), wp_list_pluck( $steps, 'action' ) );
		$this->assertArrayNotHasKey( 'instance', $steps[0] );
		$this->assertNotEmpty( $steps[2]['instance'] );

		$instance = $steps[2]['instance'];

		// The instance is kept once assigned, also in case the first step of the action is removed.
		$workflow->set_steps( array( 'pick', $steps[2] ) );
		$workflow->save();
		$workflow = new Workflow( $workflow->get_id() );
		$this->assertEquals( $instance, $workflow->get_steps()[1]['instance'] );
		$this->assertContains( 'test_print--' . $instance, $workflow->get_item_actions() );

		$workflow->set_steps( $steps );
		$workflow->save();
		$workflow = new Workflow( $workflow->get_id() );

		$item  = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token = $item->get_lock_token();

		// Both steps are planned with their own key, the first one runs before picking.
		$planned = Runner::get_steps( Queue::get( $item->get_id() ), $workflow );
		$keys    = array_map(
			function ( $step ) {
				return $step->get_key();
			},
			$planned
		);
		$this->assertContains( 'test_print', $keys );
		$this->assertContains( 'test_print--' . $instance, $keys );

		$result = Runner::execute( $item->get_id(), $workflow, $token );
		$this->assertEquals( 'pick', $result['step']->action );
		$this->assertEquals( array( 'picking_list' ), Test_Fulfillment_Print_Action::$printed );

		$result = Runner::execute(
			$item->get_id(),
			$workflow,
			$token,
			array(
				'step' => 'pick',
				'data' => array( 'picked' => array( $this->get_item_id( $order ) => 2 ) ),
			)
		);

		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEquals( array( 'picking_list', 'label' ), Test_Fulfillment_Print_Action::$printed );

		$logged = wp_list_pluck( StepLog::get_entries( $item->get_id() ), 'action' );
		$this->assertContains( 'test_print', $logged );
		$this->assertContains( 'test_print--' . $instance, $logged );
	}

	public function test_steps_not_applying() {
		update_option( 'stc_test_printable', 'no' );
		Test_Fulfillment_Print_Action::$printed = array();

		$order    = $this->create_order();
		$workflow = $this->create_workflow( array( 'pick', 'test_print' ) );
		$item     = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token    = $item->get_lock_token();

		// Not applying: planned, but hidden.
		$planned = array_column( array_map( function ( $step ) { return $step->to_array(); }, Runner::get_steps( Queue::get( $item->get_id() ), $workflow ) ), null, 'action' );
		$this->assertTrue( $planned['test_print']['hidden'] );
		$this->assertFalse( $planned['pick']['hidden'] );

		$result = Runner::execute( $item->get_id(), $workflow, $token );
		$this->assertEquals( 'pick', $result['step']->action );

		// Reached: skipped silently (not run, not reported as automated), the order completes.
		$result = Runner::execute(
			$item->get_id(),
			$workflow,
			$token,
			array(
				'step' => 'pick',
				'data' => array( 'picked' => array( $this->get_item_id( $order ) => 2 ) ),
			)
		);

		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEmpty( $result['automated'] );
		$this->assertEmpty( Test_Fulfillment_Print_Action::$printed );

		$entries = array_column( StepLog::get_entries( $item->get_id() ), null, 'action' );
		$this->assertEquals( 'skipped', $entries['test_print']['status'] );
		$this->assertTrue( $entries['test_print']['data']['not_applicable'] );

		delete_option( 'stc_test_printable' );
	}

	public function test_status_steps() {
		// Saved steps of the former mark_ready action become update_shipment_status steps (ready for shipping).
		$workflow = new Workflow();
		$workflow->set_steps(
			array(
				array(
					'action'   => 'mark_ready',
					'settings' => array( 'require_packaging' => true ),
				),
			)
		);
		$step = current( wp_list_filter( $workflow->get_steps(), array( 'action' => 'update_shipment_status' ) ) );
		$this->assertEquals( 'ready-for-shipping', $step['settings']['status'] );
		$this->assertTrue( $step['settings']['require_packaging'] );
		$this->assertEquals( 'update_shipment_status', Workflow::migrate_steps( array( 'mark_ready' ) )[0]['action'] );

		// Shipment status (automatic, interactive in free) and order status (automatic, after each order).
		$this->assertContains( 'shipped', array_keys( \Vendidero\Shiptastic\BulkFulfillments\Actions\UpdateShipmentStatus::get_statuses() ) );
		$this->assertEquals( array( 'background' ), Workflow::get_action_modes( 'update_order_status' ) );
		$this->assertEquals( 'after_item', \Vendidero\Shiptastic\BulkFulfillments\Actions\UpdateOrderStatus::get_default_phase() );

		$order    = $this->create_order( 1 );
		$workflow = $this->create_workflow(
			array(
				array(
					'action'   => 'update_shipment_status',
					'settings' => array(
						'mode'                      => 'interactive',
						'status'                    => 'processing',
						'require_shipping_provider' => false,
					),
				),
				array(
					'action'   => 'update_order_status',
					'settings' => array( 'status' => 'on-hold' ),
				),
			)
		);

		$item   = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token  = $item->get_lock_token();
		$result = Runner::execute( $item->get_id(), $workflow, $token );

		$this->assertEquals( 'update_shipment_status', $result['step']->action );
		$this->assertStringContainsString( 'Processing', $result['view_data']['description'] );

		$shipment_id = $result['step']->shipment_id;
		$result      = Runner::execute(
			$item->get_id(),
			$workflow,
			$token,
			array(
				'step' => $result['step']->get_key(),
				'data' => array(),
			)
		);

		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEquals( 'processing', wc_stc_get_shipment( $shipment_id )->get_status() );
		$this->assertEquals( 'on-hold', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_step_plan_injects_dependencies() {
		$order    = $this->create_order();
		$item     = current( Queue::get_by_order( $order->get_id() ) );
		$workflow = $this->create_workflow( array( 'pick', 'pack' ) );

		$steps = Runner::get_steps( $item, $workflow );
		$this->assertEquals( array( 'create_shipments', 'pick', 'pack' ), wp_list_pluck( array_map( function ( $s ) { return $s->to_array(); }, $steps ), 'action' ) );
		$this->assertTrue( $steps[0]->injected );
		$this->assertEquals( 'background', $steps[0]->mode );
		$this->assertEquals( 'interactive', $steps[1]->mode );

		// Shipments are edited via the overlay - create_shipments always runs in the background
		$explicit = $this->create_workflow( array( array( 'action' => 'create_shipments', 'settings' => array( 'mode' => 'interactive' ) ), 'pick' ) );
		$steps    = Runner::get_steps( $item, $explicit );
		$this->assertFalse( $steps[0]->injected );
		$this->assertEquals( 'background', $steps[0]->mode );
	}

	public function test_interactive_run() {

		$order    = $this->create_order( 2 );
		$order_id = $order->get_id();
		$workflow = $this->create_workflow( array( 'pick', 'pack' ) );
		$item     = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token    = $item->get_lock_token();

		// Shipments are created automatically, picking needs input
		$result = Runner::execute( $item->get_id(), $workflow, $token );
		$this->assertEquals( 'needs_input', $result['status'] );
		$this->assertEquals( 'pick', $result['step']->action );
		$this->assertEquals( 2, $result['view_data']['items'][0]['quantity'] );
		$this->assertCount( 1, Runner::get_package_shipments( Queue::get( $item->get_id() ) ) );

		// Short pick fails
		$order_item_id = $this->get_item_id( $order );
		$result        = Runner::execute(
			$item->get_id(),
			$workflow,
			$token,
			array(
				'step' => 'pick',
				'data' => array( 'picked' => array( $order_item_id => 1 ) ),
			)
		);
		$this->assertEquals( 'error', $result['status'] );
		$this->assertEquals( 'short_pick', $result['code'] );

		// Complete pick, pack needs input per shipment
		$result = Runner::execute(
			$item->get_id(),
			$workflow,
			$token,
			array(
				'step' => 'pick',
				'data' => array( 'picked' => array( $order_item_id => 2 ) ),
			)
		);
		$this->assertEquals( 'needs_input', $result['status'] );
		$this->assertEquals( 'pack', $result['step']->action );
		$shipment_id = $result['step']->shipment_id;
		$this->assertGreaterThan( 0, $shipment_id );

		$packaging = current( wc_stc_get_packaging_list() );

		// Short pack: all items of the shipment need to be packed
		$result = Runner::execute(
			$item->get_id(),
			$workflow,
			$token,
			array(
				'step' => 'pack:' . $shipment_id,
				'data' => array( 'packed' => array( $order_item_id => 1 ) ),
			)
		);
		$this->assertEquals( 'error', $result['status'] );
		$this->assertEquals( 'short_pack', $result['code'] );

		$result = Runner::execute(
			$item->get_id(),
			$workflow,
			$token,
			array(
				'step' => 'pack:' . $shipment_id,
				'data' => array(
					'packed'       => array( $order_item_id => 2 ),
					'packaging_id' => $packaging->get_id(),
					'weight'       => '1.5',
				),
			)
		);

		// Workflow completed, item released
		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEquals( 'pending', Queue::get( $item->get_id() )->get_status() );

		// Packing does not change the status (separate step)
		$shipment = wc_stc_get_shipment( $shipment_id );
		$this->assertEquals( 'processing', $shipment->get_status() );
		$this->assertEquals( $packaging->get_id(), $shipment->get_packaging_id() );

		// Done for this workflow (incl. the order scope roll-up for pack)
		$this->assertEqualsCanonicalizing( array( 'create_shipments', 'pick', 'pack' ), StepLog::get_done_actions( $item->get_id() ) );
		$this->assertEquals( array(), Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$this->assertEquals( $order_id, $item->get_order_id() );
	}

	public function test_shipment_layout_reopens_steps() {

		$order         = $this->create_order( 4 );
		$order_item_id = $this->get_item_id( $order );
		$workflow      = $this->create_workflow( array( 'pick', 'pack' ) );
		$item          = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token         = $item->get_lock_token();

		// create_shipments (background) creates one shipment containing all units
		$result = Runner::execute( $item->get_id(), $workflow, $token );
		$this->assertEquals( 'pick', $result['step']->action );

		$layout = ShipmentLayout::get_data( $item );
		$this->assertEquals( 4, $layout['items'][0]['total'] );
		$this->assertCount( 1, $layout['shipments'] );
		$first = $layout['shipments'][0]['id'];

		Runner::execute( $item->get_id(), $workflow, $token, array( 'step' => 'pick', 'data' => array( 'picked' => array( $order_item_id => 4 ) ) ) );
		$result = Runner::execute( $item->get_id(), $workflow, $token, array( 'step' => 'pack:' . $first, 'data' => array( 'packed' => array( $order_item_id => 4 ) ) ) );
		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEquals( 'processing', wc_stc_get_shipment( $first )->get_status() );

		// Lock the item again (a workflow with open steps), e.g. a user editing the shipments while creating labels
		$item = current( Queue::claim( $this->create_workflow( array( 'test_label' ) ), array( 'user_id' => 1 ) ) );

		// Too many units
		$this->assertWPError( ShipmentLayout::apply( $item, array( array( 'id' => $first, 'items' => array( $order_item_id => 5 ) ) ) ) );
		// No shipment left
		$this->assertWPError( ShipmentLayout::apply( $item, array() ) );

		// Split: the packed shipment is changed (back to processing) and a new one is created
		$applied = ShipmentLayout::apply(
			$item,
			array(
				array(
					'id'    => $first,
					'items' => array( $order_item_id => 3 ),
					'props' => array( 'weight' => '2.5' ),
				),
				array(
					'id'    => 'new-1',
					'items' => array(
						$order_item_id => 1,
						// Not part of the order/package: ignored
						999999         => 5,
					),
				),
			)
		);

		$this->assertEqualsCanonicalizing( array( $first, $applied['id_map']['new-1'] ), $applied['changed'] );

		$first_shipment = wc_stc_get_shipment( $first );
		$new_shipment   = wc_stc_get_shipment( $applied['id_map']['new-1'] );

		$this->assertEquals( 'processing', $first_shipment->get_status() );
		$this->assertEquals( 3, $first_shipment->get_item_count() );
		$this->assertEquals( 2.5, (float) $first_shipment->get_weight() );
		$this->assertEquals( 1, $new_shipment->get_item_count() );
		$this->assertEquals( 'flat_rate:1', $new_shipment->get_shipping_method() );

		// A replay still referencing the temporary key (e.g. a later change stored offline before the first one was
		// synced) updates the created shipment instead of creating another one.
		$replayed = ShipmentLayout::apply(
			$item,
			array(
				array(
					'id'    => $first,
					'items' => array( $order_item_id => 3 ),
				),
				array(
					'id'    => 'new-1',
					'items' => array( $order_item_id => 1 ),
				),
			)
		);

		$this->assertEquals( $new_shipment->get_id(), $replayed['id_map']['new-1'] );
		$this->assertCount( 2, Runner::get_package_shipments( Queue::get( $item->get_id() ) ) );

		// Total quantities unchanged: pick stays done, pack is reopened (per shipment + roll-up)
		$done = StepLog::get_done_actions( $item->get_id() );
		$this->assertContains( 'pick', $done );
		$this->assertNotContains( 'pack', $done );

		$steps = Runner::get_steps( $item, $workflow );
		$this->assertEquals( array( 'pack:' . $first, 'pack:' . $new_shipment->get_id() ), array_values( array_map( fn( $s ) => $s->get_key(), array_filter( $steps, fn( $s ) => ! $s->is_done ) ) ) );

		// Removing a unit changes the totals: pick is reopened as well
		ShipmentLayout::apply(
			$item,
			array(
				array(
					'id'    => $first,
					'items' => array( $order_item_id => 3 ),
				),
			)
		);

		$this->assertNotContains( 'pick', StepLog::get_done_actions( $item->get_id() ) );
		$this->assertEquals( array( $first ), array_keys( Runner::get_package_shipments( $item ) ) );

		// Shipped shipments cannot be changed
		$first_shipment = wc_stc_get_shipment( $first );
		$this->assertTrue( ShipmentLayout::can_edit( $first_shipment ) );
		$first_shipment->set_status( 'shipped' );
		$this->assertFalse( ShipmentLayout::can_edit( $first_shipment ) );
	}

	/**
	 * Short picks: units which are not available are left out of the shipment (shipment editing within the run), the
	 * remaining units are picked and shipped. The units left out stay open (no shipment) and are fulfilled later.
	 */
	public function test_short_pick_by_leaving_units_out() {

		$order         = $this->create_order( 4 );
		$order_item_id = $this->get_item_id( $order );
		$workflow      = $this->create_workflow( array( 'pick', 'pack' ) );
		$item          = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token         = $item->get_lock_token();

		$result = Runner::execute( $item->get_id(), $workflow, $token );
		$this->assertEquals( 'pick', $result['step']->action );
		$shipment_id = current( array_keys( Runner::get_package_shipments( $item ) ) );

		// Only 3 of 4 units in stock
		$result = Runner::execute( $item->get_id(), $workflow, $token, array( 'step' => 'pick', 'data' => array( 'picked' => array( $order_item_id => 3 ) ) ) );
		$this->assertEquals( 'short_pick', $result['code'] );

		// Leave the missing unit out of the shipment
		$this->assertNotWPError(
			ShipmentLayout::apply(
				$item,
				array(
					array(
						'id'    => $shipment_id,
						'items' => array( $order_item_id => 3 ),
					),
				)
			)
		);

		$result = Runner::execute( $item->get_id(), $workflow, $token );
		$this->assertEquals( 'pick', $result['step']->action );
		$this->assertEquals( 3, $result['view_data']['items'][0]['quantity'] );

		Runner::execute( $item->get_id(), $workflow, $token, array( 'step' => 'pick', 'data' => array( 'picked' => array( $order_item_id => 3 ) ) ) );
		$result = Runner::execute( $item->get_id(), $workflow, $token, array( 'step' => 'pack:' . $shipment_id, 'data' => array( 'packed' => array( $order_item_id => 3 ) ) ) );
		$this->assertEquals( 'completed', $result['status'] );

		// The shipment ships
		$shipment = wc_stc_get_shipment( $shipment_id );
		$shipment->set_status( 'shipped' );
		$shipment->save();
		QueueSync::sync_order( $order->get_id() );

		// The remaining unit is a package of its own now, to be fulfilled from scratch
		$item = Queue::get( $item->get_id() );
		$this->assertEquals( 'pending', $item->get_status() );
		$this->assertEquals( 1, $item->get_item_count() );
		$this->assertEquals( array(), StepLog::get_done_actions( $item->get_id() ) );

		$item = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$this->assertNotEmpty( $item );
		$token  = $item->get_lock_token();
		$result = Runner::execute( $item->get_id(), $workflow, $token );
		$this->assertEquals( 'pick', $result['step']->action );
		$this->assertEquals( 1, $result['view_data']['items'][0]['quantity'] );
		$this->assertNotEquals( $shipment_id, current( array_keys( Runner::get_package_shipments( $item ) ) ) );
	}

	public function test_step_mode_choice() {

		// Actions supporting user interaction run interactively (extensions may allow choosing the mode per step),
		// actions without user interaction (e.g. creating shipments) run automatically
		$workflow = $this->create_workflow( array( 'pick', 'update_shipment_status' ) );
		$this->assertEquals( array( 'interactive' ), Workflow::get_action_modes( 'update_shipment_status' ) );
		$this->assertEquals( array( 'background' ), Workflow::get_action_modes( 'create_shipments' ) );
		$this->assertEquals( 'interactive', $workflow->get_step_mode( 'update_shipment_status' ) );
		$this->assertEquals( 'interactive', $workflow->get_step_mode( 'update_shipment_status', array( 'mode' => 'background' ) ) );
		$this->assertEquals( 'interactive', $workflow->get_step_mode( 'pick' ) );
		$this->assertEquals( 'background', $workflow->get_step_mode( 'create_shipments' ) );
		$this->assertStringContainsString( 'stc-confirm-step', \Vendidero\Shiptastic\BulkFulfillments\Actions\UpdateShipmentStatus::get_template() );

		// Confirmed within the app via the generic review screen
		$this->create_order( 1 );
		$workflow = $this->create_workflow(
			array(
				array(
					'action'   => 'update_shipment_status',
					'settings' => array( 'mode' => 'interactive' ),
				),
			)
		);
		$this->assertEquals( 'interactive', $workflow->get_step_mode( 'update_shipment_status', array( 'mode' => 'interactive' ) ) );

		$item   = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token  = $item->get_lock_token();
		$result = Runner::execute( $item->get_id(), $workflow, $token );

		$this->assertEquals( 'needs_input', $result['status'] );
		$this->assertEquals( 'update_shipment_status', $result['step']->action );
		$this->assertEquals( $result['step']->shipment_id, $result['view_data']['shipmentId'] );
		$this->assertNotEmpty( $result['view_data']['description'] );

		$shipment = wc_stc_get_shipment( $result['step']->shipment_id );
		$shipment->set_shipping_provider( 'dhl' );
		$shipment->save();

		$result = Runner::execute(
			$item->get_id(),
			$workflow,
			$token,
			array(
				'step' => $result['step']->get_key(),
				'data' => array(),
			)
		);

		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEquals( 'ready-for-shipping', wc_stc_get_shipment( $shipment->get_id() )->get_status() );
	}

	public function test_address_correction_reaches_packed_shipments() {

		$order    = $this->create_order( 2 );
		$workflow = $this->create_workflow( array( 'pick' ) );
		$item     = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		Runner::execute( $item->get_id(), $workflow, $item->get_lock_token() );

		$shipment = current( Runner::get_package_shipments( $item ) );
		$shipment->set_status( 'ready-for-shipping' );
		$shipment->save();

		// Correct the shipping address (e.g. via the WooCommerce REST API from the fulfillment app)
		$order = wc_get_order( $order->get_id() );
		$order->set_shipping_city( 'Hamburg' );
		$order->set_shipping_postcode( '20095' );
		$order->save();

		$shipment = wc_stc_get_shipment( $shipment->get_id() );
		$this->assertEquals( 'Hamburg', $shipment->get_city() );
		$this->assertEquals( '20095', $shipment->get_postcode() );
		$this->assertEquals( 'ready-for-shipping', $shipment->get_status() );

		// Shipments with a label keep their address
		add_filter( 'woocommerce_shiptastic_fulfillment_can_edit_shipment', '__return_false' );
		$order->set_shipping_city( 'Bremen' );
		$order->save();
		remove_filter( 'woocommerce_shiptastic_fulfillment_can_edit_shipment', '__return_false' );

		$this->assertEquals( 'Hamburg', wc_stc_get_shipment( $shipment->get_id() )->get_city() );
	}

	/**
	 * Orders cancelled (refunded, deleted, ...) while locked: no further steps run (e.g. no label is bought), the item
	 * leaves the queue.
	 */
	public function test_cancelled_order_stops_execution() {
		$order    = $this->create_order( 1 );
		$workflow = $this->create_workflow( array( 'test_label' ) );
		$item     = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token    = $item->get_lock_token();

		$order->update_status( 'cancelled' );

		$result = Runner::execute( $item->get_id(), $workflow, $token );

		$this->assertEquals( 'error', $result['status'] );
		$this->assertEquals( 'order_not_eligible', $result['code'] );
		$this->assertStringContainsString( 'Cancelled', $result['message'] );
		$this->assertEquals( 0, Test_Fulfillment_Label_Action::$runs );
		$this->assertEquals( 'removed', Queue::get( $item->get_id() )->get_status() );

		// Statuses set by the workflow itself keep the item going.
		$order    = $this->create_order( 1 );
		$workflow = $this->create_workflow(
			array(
				array(
					'action'   => 'update_order_status',
					'settings' => array(
						'status' => 'on-hold',
						'phase'  => 'item',
					),
				),
				'test_label',
			)
		);
		$item     = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$result   = Runner::execute( $item->get_id(), $workflow, $item->get_lock_token() );

		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEquals( 'on-hold', wc_get_order( $order->get_id() )->get_status() );
		$this->assertEquals( 1, Test_Fulfillment_Label_Action::$runs );
	}

	/**
	 * Orders with several packages: the order status is only updated with the last package, otherwise the remaining
	 * packages would leave the queue.
	 */
	public function test_order_status_waits_for_other_packages() {
		global $wpdb;

		$order = $this->create_order( 1 );

		// Another package of the order (e.g. from another warehouse), still open.
		$wpdb->insert(
			$wpdb->stc_fulfillment_queue,
			array(
				'queue_order_id'          => $order->get_id(),
				'queue_package_key'       => 'other-package',
				'queue_location'          => 'other',
				'queue_status'            => 'pending',
				'queue_item_count'        => 1,
				'queue_date_queued_gmt'   => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
				'queue_date_modified_gmt' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$other_id = $wpdb->insert_id;

		$workflow = $this->create_workflow( array( 'update_order_status' ) );
		$item     = current( Queue::claim( $workflow, array( 'user_id' => 1, 'limit' => 1 ) ) );

		$this->assertNotEquals( $other_id, $item->get_id() );

		$result = Runner::execute( $item->get_id(), $workflow, $item->get_lock_token() );

		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEquals( 'processing', wc_get_order( $order->get_id() )->get_status() );

		$entry = current( wp_list_filter( StepLog::get_entries( $item->get_id() ), array( 'action' => 'update_order_status' ) ) );
		$this->assertTrue( $entry['data']['deferred'] );

		// The other package was fulfilled: the order status is updated.
		$wpdb->update( $wpdb->stc_fulfillment_queue, array( 'queue_status' => 'done' ), array( 'queue_id' => $other_id ) );
		$order = $this->create_order( 1 );
		$item  = current( Queue::get_by_order( $order->get_id() ) );
		$item  = current( Queue::claim( $workflow, array( 'user_id' => 1, 'limit' => 1 ) ) );
		Runner::execute( $item->get_id(), $workflow, $item->get_lock_token() );

		$this->assertEquals( 'completed', wc_get_order( $item->get_order_id() )->get_status() );
	}

	/**
	 * Shipments added after the workflow finished (e.g. created within the admin for units left out on a short pick)
	 * reopen the shipment scope steps, so the workflow processes them too.
	 */
	public function test_shipments_added_later_are_processed() {
		$order         = $this->create_order( 2 );
		$order_item_id = $this->get_item_id( $order );
		$workflow      = $this->create_workflow( array( 'pick', 'pack' ) );
		$item          = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token         = $item->get_lock_token();

		Runner::execute( $item->get_id(), $workflow, $token );
		$shipment_id = current( array_keys( Runner::get_package_shipments( $item ) ) );

		// Short pick: one unit is left out of the shipment.
		ShipmentLayout::apply(
			$item,
			array(
				array(
					'id'    => $shipment_id,
					'items' => array( $order_item_id => 1 ),
				),
			)
		);

		Runner::execute( $item->get_id(), $workflow, $token, array( 'step' => 'pick', 'data' => array( 'picked' => array( $order_item_id => 1 ) ) ) );
		$result = Runner::execute( $item->get_id(), $workflow, $token, array( 'step' => 'pack:' . $shipment_id, 'data' => array( 'packed' => array( $order_item_id => 1 ) ) ) );
		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEmpty( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );

		// The admin creates a shipment for the remaining unit (the first one has not shipped yet).
		$shipment = wc_stc_create_shipment( wc_stc_get_shipment_order( $order->get_id() ), array( 'items' => array( $order_item_id => 1 ) ) );
		$this->assertNotWPError( $shipment );
		QueueSync::sync_order( $order->get_id() );

		$item = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$this->assertNotEmpty( $item );

		$result = Runner::execute( $item->get_id(), $workflow, $item->get_lock_token() );
		$this->assertEquals( 'pack:' . $shipment->get_id(), $result['step']->get_key() );
	}

	/**
	 * Steps of actions not available (e.g. of an inactive extension) are skipped: done orders must not be claimed
	 * (and completed right away) over and over again.
	 */
	public function test_unavailable_action_does_not_keep_orders_claimable() {
		$this->create_order( 1 );
		$workflow = $this->create_workflow( array( 'create_shipments', 'not_available_action' ) );

		$this->assertContains( 'not_available_action', wp_list_pluck( $workflow->get_steps(), 'action' ) );
		$this->assertEquals( array( 'create_shipments' ), $workflow->get_item_actions() );

		$item   = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$result = Runner::execute( $item->get_id(), $workflow, $item->get_lock_token() );

		$this->assertEquals( 'completed', $result['status'] );
		$this->assertEquals( array(), Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
	}

	/**
	 * Orders claimed again within a run (e.g. put back before) count once for the run's total.
	 */
	public function test_run_items_count_new() {
		$this->assertEquals( 2, RunItems::count_new( 4711, array( 1, 2, 2 ) ) );

		RunItems::add_batch( 4711, array( 1, 2 ) );

		$this->assertEquals( 0, RunItems::count_new( 4711, array( 1, 2 ) ) );
		$this->assertEquals( 1, RunItems::count_new( 4711, array( 2, 3 ) ) );

		RunItems::delete_for_run( 4711 );
	}

	/**
	 * A shipment with a label is not packed again: the pack step cannot be reopened and changes of the packaging,
	 * weight or dimensions are refused (the label is based on them).
	 */
	public function test_pack_with_label() {
		$order         = $this->create_order( 1 );
		$order_item_id = $this->get_item_id( $order );
		$workflow      = $this->create_workflow( array( 'pick', 'pack' ) );
		$item          = current( Queue::claim( $workflow, array( 'user_id' => 1 ) ) );
		$token         = $item->get_lock_token();

		Runner::execute( $item->get_id(), $workflow, $token );
		$result = Runner::execute( $item->get_id(), $workflow, $token, array( 'step' => 'pick', 'data' => array( 'picked' => array( $order_item_id => 1 ) ) ) );
		$shipment_id = $result['step']->shipment_id;
		$shipment    = wc_stc_get_shipment( $shipment_id );

		$label = new \Vendidero\Shiptastic\Labels\Label();
		$label->set_shipment_id( $shipment_id );
		$label->set_number( 'TEST-4711' );
		$label->save();

		// The shipment's label (via the shipment's label filter, the test order has no label provider).
		$prefix = new ReflectionMethod( $shipment, 'get_hook_prefix' );
		$prefix->setAccessible( true );
		$hook = $prefix->invoke( $shipment ) . ( $shipment->get_shipping_provider_instance() ? $shipment->get_shipping_provider_instance()->get_name() . '_' : '' ) . 'label';

		add_filter(
			$hook,
			function ( $existing, $candidate ) use ( $shipment_id, $label ) {
				return $candidate->get_id() === $shipment_id ? $label : $existing;
			},
			10,
			2
		);

		$this->assertTrue( wc_stc_get_shipment( $shipment_id )->has_label() );

		$packaging = current( wc_stc_get_packaging_list() );
		$result    = Runner::execute(
			$item->get_id(),
			$workflow,
			$token,
			array(
				'step' => 'pack:' . $shipment_id,
				'data' => array(
					'packed'       => array( $order_item_id => 1 ),
					'packaging_id' => $packaging->get_id(),
					'weight'       => '9.5',
				),
			)
		);

		$this->assertEquals( 'error', $result['status'] );
		$this->assertEquals( 'label_exists', $result['code'] );
		$this->assertNotEquals( 9.5, (float) wc_stc_get_shipment( $shipment_id )->get_weight() );

		remove_all_filters( $hook );
	}
}
