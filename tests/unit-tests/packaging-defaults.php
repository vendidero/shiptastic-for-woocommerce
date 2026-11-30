<?php

/**
 * Packaging created on install depending on the base country.
 */
class PackagingDefaults extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	/**
	 * The packaging created here is rolled back: drop the cached packaging list as well.
	 */
	public function tearDown(): void {
		parent::tearDown();
		$this->clear_packaging_caches();
	}

	protected function clear_packaging_caches() {
		wp_cache_flush();
		\Vendidero\Shiptastic\Packaging\Helper::clear_cache();

		if ( $cache = \Vendidero\Shiptastic\Caches\Helper::get_cache_object( 'packagings' ) ) {
			$cache->flush();
		}
	}

	/**
	 * @return string[] Descriptions of the packaging created on install.
	 */
	protected function install_for( $country, $dimension_unit = 'cm' ) {
		foreach ( wc_stc_get_packaging_list() as $packaging ) {
			$packaging->delete( true );
		}

		update_option( 'woocommerce_default_country', $country );
		update_option( 'woocommerce_shiptastic_shipper_address_country', $country );
		update_option( 'woocommerce_dimension_unit', $dimension_unit );
		delete_option( 'woocommerce_shiptastic_db_version' );
		$this->clear_packaging_caches();

		$method = new ReflectionMethod( \Vendidero\Shiptastic\Install::class, 'maybe_create_packaging' );
		$method->setAccessible( true );
		$method->invoke( null );

		return array_map(
			function ( $packaging ) {
				return $packaging->get_description() . ' (' . $packaging->get_dimension_unit() . ')';
			},
			wc_stc_get_packaging_list()
		);
	}

	public function test_packaging_per_country() {
		$this->assertEquals( array( 'Large Letter (cm)', 'Small Parcel (cm)', 'Medium Parcel (cm)' ), $this->install_for( 'GB' ) );
		$this->assertContains( 'Envelope (in)', $this->install_for( 'US:NY' ) );
		$this->assertContains( 'Envelope (in)', $this->install_for( 'DE', 'in' ) );
		$this->assertContains( 'Letter C4 (cm)', $this->install_for( 'DE' ) );
	}

	public function test_fixed_buffer_in_store_unit() {
		$display = new ReflectionMethod( \Vendidero\Shiptastic\Admin\Tabs\Packaging::class, 'get_fixed_buffer_display_value' );
		$display->setAccessible( true );

		// Metric: mm
		update_option( 'woocommerce_dimension_unit', 'cm' );
		$this->assertEquals( '5', \Vendidero\Shiptastic\Admin\Tabs\Packaging::sanitize_fixed_buffer( '5' ) );

		// Inches: entered in inches, stored in mm
		update_option( 'woocommerce_dimension_unit', 'in' );
		$this->assertEquals( '6.35', \Vendidero\Shiptastic\Admin\Tabs\Packaging::sanitize_fixed_buffer( '0.25' ) );
		$this->assertEquals( '0', \Vendidero\Shiptastic\Admin\Tabs\Packaging::sanitize_fixed_buffer( '-1' ) );

		update_option( 'woocommerce_shiptastic_packing_inner_fixed_buffer', '6.35' );
		$this->assertEquals( '0.25', $display->invoke( null ) );
	}
}
