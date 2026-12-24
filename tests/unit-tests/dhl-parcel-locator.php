<?php

use Vendidero\Shiptastic\DHL\ParcelLocator;

/**
 * DHL: pickup locations are offered for countries supporting direct addressing only.
 */
class DHLParcelLocatorTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\Vendidero\Shiptastic\DHL\ParcelLocator' ) ) {
			$this->markTestSkipped( 'The DHL integration is not loaded.' );
		}
	}

	public function test_supported_countries() {
		// International lockers and post offices (e.g. Austria) cannot be addressed directly.
		$this->assertEquals( array( 'DE' ), ParcelLocator::get_supported_countries() );

		$add_austria = function ( $countries ) {
			$countries[] = 'AT';

			return $countries;
		};

		add_filter( 'woocommerce_shiptastic_dhl_parcel_locator_countries', $add_austria );
		$this->assertEquals( array( 'DE', 'AT' ), ParcelLocator::get_supported_countries() );

		// Non-DE pickup locations need the address_2 field.
		update_option( 'woocommerce_checkout_address_2_field', 'hidden' );
		$this->assertEquals( array( 'DE' ), ParcelLocator::get_supported_countries() );

		delete_option( 'woocommerce_checkout_address_2_field' );
		remove_filter( 'woocommerce_shiptastic_dhl_parcel_locator_countries', $add_austria );
	}
}
