<?php

use Vendidero\Shiptastic\PickupDelivery;

/**
 * Pickup location searches: address args and caching.
 */
class PickupLocationsTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	protected function get_provider() {
		return new class() extends \Vendidero\Shiptastic\ShippingProvider\Auto {
			public $requests = array();

			public function get_name( $context = 'view' ) {
				return 'stc_pickup_test';
			}

			public function get_title( $context = 'view' ) {
				return 'Pickup test';
			}

			public function get_label_classname( $type ) {
				return '';
			}

			public function get_supported_label_reference_types( $shipment_type = 'simple' ) {
				return array();
			}

			protected function fetch_pickup_locations( $address, $query_args = array() ) {
				$this->requests[] = $address;

				return array();
			}
		};
	}

	protected function get_search_address_args( $postcode, $address_1, $customer ) {
		return PickupDelivery::get_search_pickup_location_address_args( $postcode, $address_1, $customer );
	}

	protected function get_customer() {
		$customer = new WC_Customer();
		$customer->set_shipping_country( 'DE' );
		$customer->set_shipping_postcode( '73569' );
		$customer->set_shipping_city( 'Eschach' );
		$customer->set_shipping_address_1( 'Hauptstr. 1' );

		return $customer;
	}

	function test_search_by_other_postcode_does_not_use_customer_city() {
		$args = $this->get_search_address_args( '51503', '', $this->get_customer() );

		$this->assertEquals( '51503', $args['postcode'] );
		$this->assertEquals( '', $args['address_1'] );
		$this->assertArrayHasKey( 'city', $args );
		$this->assertEquals( '', $args['city'] );
		$this->assertEquals( '', $args['state'] );

		// The prefilled customer address (block checkout) is removed too, other addresses are kept.
		$args = $this->get_search_address_args( '51503', 'hauptstr. 1 ', $this->get_customer() );
		$this->assertEquals( '', $args['address_1'] );

		$args = $this->get_search_address_args( '51503', 'Bergische Landstr. 13', $this->get_customer() );
		$this->assertEquals( 'Bergische Landstr. 13', $args['address_1'] );
	}

	function test_search_by_customer_postcode_keeps_customer_address() {
		$args = $this->get_search_address_args( '73569', 'Hauptstr. 1', $this->get_customer() );

		$this->assertEquals( 'Hauptstr. 1', $args['address_1'] );
		$this->assertArrayNotHasKey( 'city', $args );
	}

	function test_search_by_customer_postcode_uses_customer_city() {
		$customer = $this->get_customer();

		foreach ( array( '', '73569', ' 73569 ' ) as $postcode ) {
			$args = $this->get_search_address_args( $postcode, '', $customer );

			$this->assertEquals( '73569', trim( $args['postcode'] ) );
			// The city is filled with the customer's city.
			$this->assertArrayNotHasKey( 'city', $args );
		}
	}

	function test_cache_key_includes_city() {
		$provider = $this->get_provider();
		$address  = array(
			'country'  => 'DE',
			'postcode' => '73568',
			'city'     => 'Rösrath',
		);

		$provider->get_pickup_locations( $address );
		$provider->get_pickup_locations( $address );

		$this->assertCount( 1, $provider->requests );

		$address['city'] = 'Durlangen';
		$provider->get_pickup_locations( $address );

		$this->assertCount( 2, $provider->requests );

		$address['city'] = '';
		$provider->get_pickup_locations( $address );

		$this->assertCount( 3, $provider->requests );
		$this->assertEquals( '', $provider->requests[2]['city'] );
	}

	function test_long_cache_key_is_hashed() {
		$provider = $this->get_provider();
		$address  = array(
			'country'   => 'DE',
			'postcode'  => '73568',
			'city'      => str_repeat( 'Durlangen', 10 ),
			'address_1' => str_repeat( 'Hauptstrasse ', 10 ),
		);

		$provider->get_pickup_locations( $address );
		$provider->get_pickup_locations( $address );

		$this->assertCount( 1, $provider->requests );
	}
}
