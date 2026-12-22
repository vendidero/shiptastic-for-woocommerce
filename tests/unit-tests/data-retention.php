<?php

use Vendidero\Shiptastic\DataRetention;

/**
 * Data retention: shipments created before the retention period are deleted or anonymized.
 */
class DataRetentionTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function tearDown(): void {
		delete_option( 'woocommerce_shiptastic_shipment_retention' );
		delete_option( 'woocommerce_shiptastic_shipment_retention_mode' );
		delete_option( 'woocommerce_shiptastic_shipment_retention_enable' );

		parent::tearDown();
	}

	/**
	 * Creates a shipped shipment incl. a return, a label row (of an unknown provider) and tracking data.
	 *
	 * @param string $date_created
	 *
	 * @return array
	 */
	protected function create_shipments( $date_created = '-3 years' ) {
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

		$shipment = wc_stc_create_shipment( wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) ) );
		$this->assertNotWPError( $shipment );

		$shipment->set_tracking_id( 'TRACK123' );
		$shipment->set_date_created( strtotime( $date_created ) );
		$shipment->update_status( 'shipped' );

		$return = wc_stc_create_return_shipment( wc_stc_get_shipment_order( wc_get_order( $order->get_id() ) ) );
		$this->assertNotWPError( $return );

		$return->set_date_created( strtotime( $date_created ) );
		$return->save();

		global $wpdb;

		$wpdb->insert(
			$wpdb->stc_shipment_labels,
			array(
				'label_date_created'      => current_time( 'mysql' ),
				'label_date_created_gmt'  => current_time( 'mysql', true ),
				'label_shipment_id'       => $shipment->get_id(),
				'label_number'            => 'LABEL123',
				'label_product_id'        => 'unknown',
				'label_shipping_provider' => 'unknown_provider',
				'label_type'              => 'simple',
			)
		);
		$label_id = $wpdb->insert_id;
		$wpdb->insert(
			$wpdb->stc_shipment_labelmeta,
			array(
				'stc_shipment_label_id' => $label_id,
				'meta_key'              => '_path', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'            => 'unknown.pdf', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		return array(
			'order'    => wc_get_order( $order->get_id() ),
			'shipment' => wc_stc_get_shipment( $shipment->get_id() ),
			'return'   => wc_stc_get_shipment( $return->get_id() ),
			'label_id' => $label_id,
		);
	}

	protected function count_labels( $label_id ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->stc_shipment_labels} WHERE label_id = %d", $label_id ) ) + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->stc_shipment_labelmeta} WHERE stc_shipment_label_id = %d", $label_id ) );
	}

	function test_disabled_by_default() {
		$this->create_shipments();

		$this->assertFalse( DataRetention::is_enabled() );
		$this->assertEquals( array(), DataRetention::get_shipment_ids_to_purge() );

		// A period without the toggle enabled does not purge anything.
		update_option(
			'woocommerce_shiptastic_shipment_retention',
			array(
				'number' => 1,
				'unit'   => 'days',
			)
		);

		$this->assertFalse( DataRetention::is_enabled() );
		$this->assertEquals( array(), DataRetention::get_shipment_ids_to_purge() );
	}

	function test_delete_old_shipments_incl_linked_data() {
		$old = $this->create_shipments( '-3 years' );
		$new = $this->create_shipments( '-1 month' );

		update_option( 'woocommerce_shiptastic_shipment_retention_enable', 'yes' );
		update_option(
			'woocommerce_shiptastic_shipment_retention',
			array(
				'number' => 2,
				'unit'   => 'years',
			)
		);

		$ids = DataRetention::get_shipment_ids_to_purge( 100 );

		$this->assertContains( $old['shipment']->get_id(), $ids );
		$this->assertContains( $old['return']->get_id(), $ids );
		$this->assertNotContains( $new['shipment']->get_id(), $ids );
		$this->assertNotContains( $new['return']->get_id(), $ids );

		DataRetention::process_batch();

		$this->assertFalse( wc_stc_get_shipment( $old['shipment']->get_id() ) );
		$this->assertFalse( wc_stc_get_shipment( $old['return']->get_id() ) );
		$this->assertEquals( 0, $this->count_labels( $old['label_id'] ) );

		$this->assertNotFalse( wc_stc_get_shipment( $new['shipment']->get_id() ) );
		$this->assertNotFalse( wc_stc_get_shipment( $new['return']->get_id() ) );
		$this->assertEquals( 2, $this->count_labels( $new['label_id'] ) );

		$this->assertEquals( array(), DataRetention::get_shipment_ids_to_purge( 100 ) );
	}

	function test_anonymize_old_shipments() {
		$old = $this->create_shipments( '-3 years' );

		update_option( 'woocommerce_shiptastic_shipment_retention_enable', 'yes' );
		update_option(
			'woocommerce_shiptastic_shipment_retention',
			array(
				'number' => 2,
				'unit'   => 'years',
			)
		);
		update_option( 'woocommerce_shiptastic_shipment_retention_mode', 'anonymize' );

		DataRetention::process_batch();

		$shipment = wc_stc_get_shipment( $old['shipment']->get_id() );
		$return   = wc_stc_get_shipment( $old['return']->get_id() );

		$this->assertNotFalse( $shipment );
		$this->assertNotFalse( $return );
		$this->assertEquals( 'yes', $shipment->get_meta( '_anonymized' ) );
		$this->assertEquals( 'yes', $return->get_meta( '_anonymized' ) );
		$this->assertEquals( 'DE', $shipment->get_country() );
		$this->assertNotEquals( 'Max', $shipment->get_first_name() );
		$this->assertNotEquals( 'Musterstr. 12', $shipment->get_address_1() );
		$this->assertNotEquals( 'max@example.org', $shipment->get_email() );
		$this->assertEquals( '', $shipment->get_tracking_id() );
		$this->assertNotEquals( 'Max', $return->get_sender_first_name() );
		$this->assertCount( 1, $shipment->get_items() );
		$this->assertEquals( 0, $this->count_labels( $old['label_id'] ) );

		// Anonymized shipments are not processed again.
		$this->assertEquals( array(), DataRetention::get_shipment_ids_to_purge( 100 ) );
	}

	function test_anonymize_with_order_erasure() {
		$data = $this->create_shipments( '-1 day' );

		do_action( 'woocommerce_privacy_remove_order_personal_data', $data['order'] );

		$shipment = wc_stc_get_shipment( $data['shipment']->get_id() );

		$this->assertEquals( 'yes', $shipment->get_meta( '_anonymized' ) );
		$this->assertNotEquals( 'Max', $shipment->get_first_name() );
		$this->assertEquals( 'DE', $shipment->get_country() );
	}

	function test_delete_with_order() {
		$data = $this->create_shipments( '-1 day' );

		$data['order']->delete( true );

		$this->assertFalse( wc_stc_get_shipment( $data['shipment']->get_id() ) );
		$this->assertFalse( wc_stc_get_shipment( $data['return']->get_id() ) );
		$this->assertEquals( 0, $this->count_labels( $data['label_id'] ) );
	}

	function test_export_order_personal_data() {
		$data = $this->create_shipments( '-1 day' );
		$export = DataRetention::export_order_personal_data( array(), $data['order'] );

		$this->assertNotEmpty( $export );
		$this->assertStringContainsString( 'TRACK123', implode( ' ', wp_list_pluck( $export, 'value' ) ) );
	}

	function test_setting_changes_are_logged() {
		$messages = array();
		$capture  = function ( $message, $level, $context ) use ( &$messages ) {
			if ( isset( $context['source'] ) && 'wc-shiptastic-data-retention' === $context['source'] ) {
				$messages[] = $message;
			}

			return $message;
		};

		add_filter( 'woocommerce_logger_log_message', $capture, 10, 3 );

		$user_id = self::factory()->user->create( array( 'role' => 'administrator', 'user_login' => 'retention_admin' ) );
		wp_set_current_user( $user_id );

		update_option( 'woocommerce_shiptastic_shipment_retention_enable', 'yes' );
		update_option(
			'woocommerce_shiptastic_shipment_retention',
			array(
				'number' => 2,
				'unit'   => 'years',
			)
		);
		update_option( 'woocommerce_shiptastic_shipment_retention_mode', 'anonymize' );
		// Unchanged values are not logged.
		update_option( 'woocommerce_shiptastic_shipment_retention_mode', 'anonymize' );

		remove_filter( 'woocommerce_logger_log_message', $capture, 10 );
		wp_set_current_user( 0 );

		// The filter is applied once per log handler.
		$log = implode( "\n", array_unique( $messages ) );

		$this->assertMatchesRegularExpression( '/woocommerce_shiptastic_shipment_retention_enable changed from "[^"]*" to "yes" by user #' . $user_id . ' \\(retention_admin\\)/', $log );
		$this->assertMatchesRegularExpression( '/woocommerce_shiptastic_shipment_retention changed from "[^"]*" to "2 years"/', $log );
		$this->assertMatchesRegularExpression( '/woocommerce_shiptastic_shipment_retention_mode changed from "[^"]*" to "anonymize"/', $log );
		$this->assertStringContainsString( 'will be anonymized', $log );
		$this->assertEquals( 1, substr_count( $log, 'retention_mode changed' ), $log );
	}
}
