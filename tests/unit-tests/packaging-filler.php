<?php

use Vendidero\Shiptastic\Admin\PackagingSettings;

/**
 * Filler weight (e.g. packing material) per volume of empty space within the packaging.
 */
class PackagingFiller extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	protected function get_packaging( $filler_weight_per_litre ) {
		$packaging = new \Vendidero\Shiptastic\Packaging();
		$packaging->set_props(
			array(
				'description' => 'filler packaging',
				'length'      => 25,
				'width'       => 17.5,
				'height'      => 10,
				'weight'      => 0.14,
				'type'        => 'cardboard',
			)
		);
		$packaging->set_filler_weight( $filler_weight_per_litre );
		$packaging->save();

		return $packaging;
	}

	function test_volume_conversion() {
		$this->assertEqualsWithDelta( 28.316846592, wc_stc_get_volume( 1, 'l', 'ft3' ), 0.000001 );
		$this->assertEqualsWithDelta( 1, wc_stc_get_volume( 1000, 'l', 'cm3' ), 0.000001 );
		$this->assertEqualsWithDelta( 4.375, wc_stc_get_volume_in_litres( 25 * 17.5 * 10, 'cm' ), 0.000001 );
		$this->assertEqualsWithDelta( 1.6387064, wc_stc_get_volume_in_litres( 100, 'in' ), 0.000001 );
	}

	function test_volume_unit_by_dimension_unit() {
		update_option( 'woocommerce_dimension_unit', 'cm' );
		$this->assertEquals( 'l', wc_stc_get_packaging_volume_unit() );

		update_option( 'woocommerce_dimension_unit', 'in' );
		$this->assertEquals( 'ft3', wc_stc_get_packaging_volume_unit() );

		update_option( 'woocommerce_dimension_unit', 'cm' );
	}

	function test_filler_weight_by_content_volume() {
		update_option( 'woocommerce_dimension_unit', 'cm' );
		update_option( 'woocommerce_weight_unit', 'kg' );

		$packaging = $this->get_packaging( 0.02 );
		$packaging = wc_stc_get_packaging( $packaging->get_id() );

		$this->assertEquals( 0.02, (float) $packaging->get_filler_weight() );
		// 4.375 l inner volume
		$this->assertEqualsWithDelta( 0.0875, $packaging->get_filler_weight_by_content_volume( 0 ), 0.00001 );
		$this->assertEqualsWithDelta( 0.0475, $packaging->get_filler_weight_by_content_volume( 2 ), 0.00001 );
		$this->assertEquals( 0.0, $packaging->get_filler_weight_by_content_volume( 10 ) );

		$no_filler = $this->get_packaging( '' );
		$this->assertEquals( 0.0, $no_filler->get_filler_weight_by_content_volume( 0 ) );
	}

	function test_filler_weight_per_volume_unit_admin_conversion() {
		update_option( 'woocommerce_dimension_unit', 'in' );

		// 1 lbs per ft³ entered equals 1 / 28.3168 lbs per litre.
		$this->assertEqualsWithDelta( 1 / 28.316846592, PackagingSettings::to_filler_weight_per_litre( 1 ), 0.000001 );
		$this->assertEqualsWithDelta( 1, PackagingSettings::to_filler_weight_per_volume_unit( PackagingSettings::to_filler_weight_per_litre( 1 ) ), 0.000001 );

		update_option( 'woocommerce_dimension_unit', 'cm' );
		$this->assertEqualsWithDelta( 0.02, PackagingSettings::to_filler_weight_per_litre( 0.02 ), 0.000001 );
	}

	function test_shipment_stores_filler_weight_separately() {
		update_option( 'woocommerce_dimension_unit', 'cm' );
		update_option( 'woocommerce_weight_unit', 'kg' );

		$packaging = $this->get_packaging( 0.02 );
		$shipment  = new \Vendidero\Shiptastic\SimpleShipment();
		$item      = new \Vendidero\Shiptastic\ShipmentItem();
		$item->set_props(
			array(
				'quantity' => 2,
				'length'   => 10,
				'width'    => 10,
				'height'   => 10,
				'weight'   => 0.5,
			)
		);
		$shipment->add_item( $item );
		$shipment->set_packaging_id( $packaging->get_id() );
		$shipment->update_packaging();

		// 0.14 kg box + (4.375 l - 2 l) * 0.02 kg filler
		$this->assertEqualsWithDelta( 0.1875, (float) $shipment->get_packaging_weight( 'edit' ), 0.00001 );
		$this->assertEqualsWithDelta( 0.0475, (float) $shipment->get_packaging_filler_weight( 'edit' ), 0.00001 );

		$shipment->set_packaging_id( 0 );
		$shipment->update_packaging();

		$this->assertEquals( '', $shipment->get_packaging_filler_weight( 'edit' ) );
	}
}
