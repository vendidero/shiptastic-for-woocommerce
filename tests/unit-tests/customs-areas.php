<?php

use Vendidero\Shiptastic\Package;

/**
 * Domestic, inner EU and international (customs) shipping, incl. territories and special customs areas.
 */
class CustomsAreas extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	/**
	 * @param string $from e.g. DE or GB:BT1 1AA (country:postcode) or US/AE (country/state)
	 * @param string $to
	 *
	 * @return array zone, international
	 */
	protected function route( $from, $to ) {
		$parse = function ( $location ) {
			$state    = '';
			$postcode = '';

			if ( strpos( $location, '/' ) ) {
				list( $location, $state ) = explode( '/', $location );
			}

			if ( strpos( $location, ':' ) ) {
				list( $location, $postcode ) = explode( ':', $location );
			}

			return array( $location, $postcode, $state );
		};

		list( $sender_country, $sender_postcode, $sender_state ) = $parse( $from );
		list( $country, $postcode, $state )                      = $parse( $to );

		$args = array(
			'sender_country'  => $sender_country,
			'sender_postcode' => $sender_postcode,
			'sender_state'    => $sender_state,
			'postcode'        => $postcode,
			'state'           => $state,
		);

		return array(
			Package::get_shipping_zone( $country, $args ),
			Package::is_shipping_international( $country, $args ),
		);
	}

	public function test_eu() {
		$this->assertEquals( array( 'dom', false ), $this->route( 'DE', 'DE:10115' ) );
		$this->assertEquals( array( 'eu', false ), $this->route( 'DE', 'FR' ) );
		$this->assertEquals( array( 'int', true ), $this->route( 'DE', 'CH' ) );
		$this->assertEquals( array( 'int', true ), $this->route( 'DE', 'US' ) );

		// Helgoland (DE postcode outside the EU customs area), Canary Islands
		$this->assertEquals( array( 'int', true ), $this->route( 'DE', 'DE:27498' ) );
		$this->assertEquals( array( 'int', true ), $this->route( 'DE', 'ES:35001' ) );

		// Monaco: EU customs territory, domestic from France
		$this->assertEquals( array( 'eu', false ), $this->route( 'DE', 'MC' ) );
		$this->assertEquals( array( 'dom', false ), $this->route( 'FR', 'MC' ) );
	}

	public function test_united_kingdom() {
		$this->assertEquals( array( 'dom', false ), $this->route( 'GB:SW1A 1AA', 'GB:M1 1AE' ) );
		$this->assertEquals( array( 'int', true ), $this->route( 'GB:SW1A 1AA', 'DE' ) );

		// Northern Ireland: domestic within the UK, EU customs rules for goods from/to the EU
		$this->assertEquals( array( 'dom', false ), $this->route( 'GB:SW1A 1AA', 'GB:BT1 1AA' ) );
		$this->assertEquals( array( 'dom', false ), $this->route( 'GB:BT1 1AA', 'GB:SW1A 1AA' ) );
		$this->assertEquals( array( 'eu', false ), $this->route( 'DE', 'GB:BT1 1AA' ) );
		$this->assertEquals( array( 'eu', false ), $this->route( 'GB:BT1 1AA', 'IE' ) );
		$this->assertEquals( array( 'int', true ), $this->route( 'DE', 'GB:SW1A 1AA' ) );

		// Isle of Man: UK customs territory, Channel Islands: customs
		$this->assertEquals( array( 'dom', false ), $this->route( 'GB:SW1A 1AA', 'IM' ) );
		$this->assertEquals( array( 'int', true ), $this->route( 'GB:SW1A 1AA', 'JE' ) );
		$this->assertEquals( array( 'int', true ), $this->route( 'GB:SW1A 1AA', 'GG' ) );
	}

	public function test_united_states() {
		$this->assertEquals( array( 'dom', false ), $this->route( 'US/NY', 'US/CA' ) );
		$this->assertEquals( array( 'int', true ), $this->route( 'US/NY', 'CA' ) );

		// Territories: domestic, customs for territories outside the US customs territory
		$this->assertEquals( array( 'dom', false ), $this->route( 'US/NY', 'PR' ) );
		$this->assertEquals( array( 'dom', true ), $this->route( 'US/NY', 'VI' ) );
		$this->assertEquals( array( 'dom', true ), $this->route( 'US/NY', 'GU' ) );
		$this->assertEquals( array( 'dom', true ), $this->route( 'GU', 'US/NY' ) );
		$this->assertEquals( array( 'dom', false ), $this->route( 'PR', 'US/NY' ) );

		// Military mail (APO/FPO/DPO)
		$this->assertEquals( array( 'dom', true ), $this->route( 'US/NY', 'US/AE' ) );
		$this->assertEquals( array( 'dom', true ), $this->route( 'US/AP', 'US/CA' ) );

		// From abroad: international
		$this->assertEquals( array( 'int', true ), $this->route( 'DE', 'PR' ) );
	}

	public function test_shipment() {
		// The sender: the shipper address.
		update_option( 'woocommerce_shiptastic_shipper_address_country', 'US:NY' );
		update_option( 'woocommerce_shiptastic_shipper_address_postcode', '10001' );

		$shipment = new \Vendidero\Shiptastic\SimpleShipment();
		$this->assertEquals( array( 'US', 'NY' ), array( $shipment->get_sender_country(), $shipment->get_sender_state() ) );
		$shipment->set_address(
			array(
				'country'  => 'US',
				'state'    => 'AE',
				'postcode' => '09001',
			)
		);

		$this->assertEquals( 'dom', $shipment->get_shipping_zone() );
		$this->assertTrue( $shipment->is_shipping_international() );

		$shipment->set_address(
			array(
				'country'  => 'US',
				'state'    => 'CA',
				'postcode' => '90001',
			)
		);
		$this->assertFalse( $shipment->is_shipping_international() );
	}

	public function test_missing_customs_data() {
		update_option( 'woocommerce_shiptastic_shipper_address_country', 'DE' );

		$shipment = \Vendidero\Shiptastic\Tests\Helpers\ShipmentHelper::create_simple_shipment();
		$items    = $shipment->get_items();
		$this->assertNotEmpty( $items );

		foreach ( $items as $item ) {
			$item->set_hs_code( '' );
			$item->set_manufacture_country( '' );
		}

		// Inner EU: no customs data needed
		$this->assertEquals( array(), $shipment->get_missing_customs_data() );
		$this->assertEquals( '', $shipment->get_missing_customs_data_notice() );

		$shipment->set_address(
			array(
				'country'  => 'US',
				'state'    => 'NY',
				'postcode' => '10001',
			)
		);

		$missing = $shipment->get_missing_customs_data();
		$this->assertCount( count( $items ), $missing );
		$this->assertEquals( array( 'hs_code', 'manufacture_country' ), array_keys( current( $missing )['missing'] ) );
		$this->assertStringContainsString( 'HS code', $shipment->get_missing_customs_data_notice() );

		foreach ( $items as $item ) {
			$item->set_hs_code( '0901210000' );
			$item->set_manufacture_country( 'DE' );
		}

		$this->assertEquals( array(), $shipment->get_missing_customs_data() );
	}

	public function test_address_labels_per_country() {
		WC()->countries->locale = null;

		update_option( 'woocommerce_shiptastic_shipper_address_country', 'US:NY' );
		$this->assertEquals( 'ZIP Code', wc_stc_get_shipment_setting_default_address_fields()['postcode'] );

		update_option( 'woocommerce_shiptastic_shipper_address_country', 'GB' );
		$this->assertEquals( 'Postcode', wc_stc_get_shipment_setting_default_address_fields()['postcode'] );
	}

	public function test_eu_vat_id_for_european_shops_only() {
		$skip = new ReflectionMethod( \Vendidero\Shiptastic\Admin\Tabs\General::class, 'get_address_fields_to_skip' );
		$skip->setAccessible( true );

		foreach ( array( 'DE' => false, 'GB' => false, 'US:NY' => true, 'CA:ON' => true ) as $country => $hidden ) {
			update_option( 'woocommerce_shiptastic_shipper_address_country', $country );
			$this->assertEquals( $hidden, in_array( 'vat_id', $skip->invoke( null ), true ), $country );
			$this->assertNotContains( 'customs_uk_vat_id', $skip->invoke( null ) );
		}
	}
}
