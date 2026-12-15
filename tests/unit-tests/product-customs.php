<?php

/**
 * HS codes and countries of origin of variations with Woo core customs fields (Woo 11.3+): variations without a value
 * of their own inherit the parent's value.
 */
class ProductCustoms extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		if ( ! method_exists( 'WC_Product_Variation', 'get_customs_commodity_code' ) ) {
			$this->markTestSkipped( 'Woo core customs fields are not available.' );
		}
	}

	/**
	 * @param array $parent_meta
	 * @param array $variation_meta
	 *
	 * @return WC_Product_Variation
	 */
	protected function get_variation( $parent_meta = array(), $variation_meta = array() ) {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Customs test' );
		$parent->save();

		foreach ( $parent_meta as $key => $value ) {
			update_post_meta( $parent->get_id(), $key, $value );
		}

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( 10 );
		$variation->save();

		foreach ( $variation_meta as $key => $value ) {
			update_post_meta( $variation->get_id(), $key, $value );
		}

		return wc_get_product( $variation->get_id() );
	}

	public function test_variation_inherits_parent_woo_code() {
		$variation = $this->get_variation(
			array(
				'_customs_commodity_code'    => '61091000',
				'_customs_country_of_origin' => 'CN',
			)
		);

		$this->assertSame( '61091000', $variation->get_customs_commodity_code() );
		$this->assertSame( '61091000', wc_shiptastic_get_product( $variation )->get_hs_code( 'view', 'CH' ) );
		$this->assertSame( 'CN', $variation->get_customs_country_of_origin() );
		$this->assertSame( 'CN', wc_shiptastic_get_product( $variation )->get_manufacture_country() );
	}

	public function test_parent_woo_code_wins_over_outdated_meta() {
		$variation = $this->get_variation(
			array(
				'_customs_commodity_code' => '61091000',
				'_hs_code'                => '12345678',
			)
		);

		$this->assertSame( '61091000', wc_shiptastic_get_product( $variation )->get_hs_code( 'view', 'CH' ) );
	}

	public function test_variation_code_wins() {
		$variation = $this->get_variation( array( '_customs_commodity_code' => '61091000' ), array( '_customs_commodity_code' => '62034235' ) );

		$this->assertSame( '62034235', wc_shiptastic_get_product( $variation )->get_hs_code( 'view', 'CH' ) );
	}

	public function test_shiptastic_meta_is_used_as_fallback() {
		$variation = $this->get_variation(
			array(
				'_hs_code'             => '61091000',
				'_manufacture_country' => 'CN',
			)
		);

		$this->assertSame( '61091000', $variation->get_customs_commodity_code() );
		$this->assertSame( 'CN', wc_shiptastic_get_product( $variation )->get_manufacture_country() );
	}

	public function test_without_codes_woo_returns_null() {
		$variation = $this->get_variation();

		$this->assertNull( $variation->get_customs_commodity_code() );
		$this->assertSame( '', (string) wc_shiptastic_get_product( $variation )->get_hs_code( 'view', 'CH' ) );
	}
}
