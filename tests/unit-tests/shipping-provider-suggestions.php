<?php

use Vendidero\Shiptastic\ShippingProvider\Helper;

/**
 * Popular carriers per base country (setup wizard) and carriers limited to the countries they ship from.
 */
class ShippingProviderSuggestions extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function tearDown(): void {
		$this->reset_helper();
		parent::tearDown();
	}

	protected function set_base_country( $country ) {
		update_option( 'woocommerce_default_country', $country );
		update_option( 'woocommerce_shiptastic_shipper_address_country', $country );
		$this->reset_helper();
	}

	protected function reset_helper() {
		$helper = Helper::instance();

		foreach ( array( 'known_providers', 'integrations' ) as $prop ) {
			$property = new ReflectionProperty( $helper, $prop );
			$property->setAccessible( true );
			$property->setValue( $helper, null );
		}

		$helper->reset_providers();
	}

	public function test_suggestions_per_country() {
		$this->set_base_country( 'US:NY' );

		$suggested = Helper::instance()->get_suggested_shipping_providers();
		// USPS exists already in case the USPS integration is loaded (monorepo plugins/usps)
		$expected = wc_stc_get_shipping_provider( 'usps' ) ? array( 'fedex', 'dhl', 'lasership-ontrac' ) : array( 'usps', 'fedex', 'dhl', 'lasership-ontrac' );
		$this->assertEquals( $expected, array_keys( $suggested ) );
		$this->assertStringContainsString( '{tracking_id}', $suggested['fedex']->get_default_tracking_url_placeholder() );

		// Integrations limited to other countries (DHL Germany) are not offered
		$this->assertArrayNotHasKey( 'deutsche_post', Helper::instance()->get_available_shipping_provider_integrations() );
		$this->assertArrayHasKey( 'ups', Helper::instance()->get_available_shipping_provider_integrations() );

		// Existing carriers are not suggested again
		wc_stc_create_shipping_provider(
			array(
				'title'         => 'USPS',
				'original_name' => 'usps',
			)
		);
		$this->reset_helper();
		$this->assertArrayNotHasKey( 'usps', Helper::instance()->get_suggested_shipping_providers() );

		$this->set_base_country( 'GB' );
		$this->assertEquals( array( 'royal-mail', 'evri-hermes', 'dpd', 'parcelforce', 'yodel', 'dhl', 'fedex' ), array_keys( Helper::instance()->get_suggested_shipping_providers() ) );

		// Countries without suggestions
		$this->set_base_country( 'DE' );
		$this->assertEquals( array(), Helper::instance()->get_suggested_shipping_providers() );
		$this->assertArrayHasKey( 'deutsche_post', Helper::instance()->get_available_shipping_provider_integrations() );
	}

	public function test_known_carriers() {
		$this->set_base_country( 'GB' );

		// Tracking-only carriers of other countries stay available (e.g. dropship warehouses abroad), incl. fallbacks.
		$known = Helper::instance()->get_known_shipping_providers();
		$this->assertArrayHasKey( 'royal-mail', $known );
		$this->assertArrayHasKey( 'yodel', $known );
		$this->assertArrayHasKey( 'usps', $known );

		// Limited to the countries they ship from (list of country codes)
		$this->assertTrue( $known['royal-mail']->is_base_country_supported() );
		$this->assertFalse( $known['usps']->is_base_country_supported() );
	}
}
