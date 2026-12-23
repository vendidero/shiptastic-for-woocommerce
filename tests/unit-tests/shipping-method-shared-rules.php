<?php

use Vendidero\Shiptastic\ShippingMethod\ShippingMethod;

/**
 * Shipping methods may use the rules (incl. packaging and cost calculation) of another shipping method.
 */
class ShippingMethodSharedRulesTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	protected $zones = array();

	public function tearDown(): void {
		foreach ( $this->zones as $zone ) {
			$zone->delete();
		}

		$this->zones = array();

		parent::tearDown();
	}

	protected function get_method_id() {
		foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
			if ( is_a( $method, ShippingMethod::class ) ) {
				return $id;
			}
		}

		return false;
	}

	/**
	 * @return ShippingMethod
	 */
	protected function create_method( $settings = array() ) {
		$method_id = $this->get_method_id();
		$this->assertNotFalse( $method_id );

		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Test zone' );
		$zone->add_location( 'DE', 'country' );
		$zone->save();

		$this->zones[] = $zone;
		$instance_id   = $zone->add_shipping_method( $method_id );

		update_option( "woocommerce_{$method_id}_{$instance_id}_settings", $settings );

		return WC_Shipping_Zones::get_shipping_method( $instance_id );
	}

	protected function get_rules( $costs ) {
		return array(
			'all' => array(
				'rule_1' => array(
					'rule_id'    => 1,
					'packaging'  => 'all',
					'costs'      => $costs,
					'conditions' => array(
						array(
							'rule_id'      => 1,
							'condition_id' => 0,
							'type'         => 'always',
							'operator'     => '',
						),
					),
				),
			),
		);
	}

	public function test_own_rules_by_default() {
		$method = $this->create_method( array( 'shipping_rules' => $this->get_rules( 5 ) ) );

		$this->assertFalse( $method->get_shipping_rules_source_method() );
		$this->assertEquals( $this->get_rules( 5 ), $method->get_shipping_rules() );
	}

	public function test_shared_rules() {
		$source = $this->create_method(
			array(
				'shipping_rules'                       => $this->get_rules( 5 ),
				'multiple_rules_cost_calculation_mode' => 'sum',
				'title'                                => 'Source',
			)
		);
		$method = $this->create_method(
			array(
				'shipping_rules'        => $this->get_rules( 10 ),
				'shipping_rules_source' => (string) $source->get_instance_id(),
				'title'                 => 'Linked',
			)
		);

		$this->assertEquals( $source->get_instance_id(), $method->get_shipping_rules_source_method()->get_instance_id() );
		$this->assertEquals( $this->get_rules( 5 ), $method->get_shipping_rules() );
		$this->assertEquals( 'sum', $method->get_multiple_rules_cost_calculation_mode() );
		$this->assertEquals( $source->get_cache( 'global_rules' ), $method->get_cache( 'global_rules' ) );
		// Method specific settings are not shared.
		$this->assertEquals( 'Linked', $method->get_option( 'title' ) );

		// Chains are followed.
		$chained = $this->create_method( array( 'shipping_rules_source' => (string) $method->get_instance_id() ) );
		$this->assertEquals( $source->get_instance_id(), $chained->get_shipping_rules_source_method()->get_instance_id() );
		$this->assertEquals( $this->get_rules( 5 ), $chained->get_shipping_rules() );
	}

	public function test_missing_or_circular_source_uses_own_rules() {
		$method = $this->create_method(
			array(
				'shipping_rules'        => $this->get_rules( 10 ),
				'shipping_rules_source' => '999999',
			)
		);

		$this->assertFalse( $method->get_shipping_rules_source_method() );
		$this->assertEquals( $this->get_rules( 10 ), $method->get_shipping_rules() );

		$a = $this->create_method( array( 'shipping_rules' => $this->get_rules( 1 ) ) );
		$b = $this->create_method(
			array(
				'shipping_rules'        => $this->get_rules( 2 ),
				'shipping_rules_source' => (string) $a->get_instance_id(),
			)
		);
		$a->update_option( 'shipping_rules_source', (string) $b->get_instance_id() );

		$a = WC_Shipping_Zones::get_shipping_method( $a->get_instance_id() );
		$b = WC_Shipping_Zones::get_shipping_method( $b->get_instance_id() );

		$this->assertFalse( $a->get_shipping_rules_source_method() );
		$this->assertFalse( $b->get_shipping_rules_source_method() );
		$this->assertEquals( $this->get_rules( 1 ), $a->get_shipping_rules() );
		$this->assertEquals( $this->get_rules( 2 ), $b->get_shipping_rules() );
	}

	public function test_validate_prevents_circular_references() {
		$a = $this->create_method();
		$b = $this->create_method( array( 'shipping_rules_source' => (string) $a->get_instance_id() ) );

		// B uses the rules of A: A must not use the rules of B.
		$this->assertEquals( '', $a->validate_stc_shipping_rules_source_field( 'shipping_rules_source', $b->get_instance_id() ) );
		$this->assertEquals( '', $a->validate_stc_shipping_rules_source_field( 'shipping_rules_source', $a->get_instance_id() ) );
		$this->assertEquals( '', $a->validate_stc_shipping_rules_source_field( 'shipping_rules_source', 999999 ) );

		$c = $this->create_method();
		$this->assertEquals( (string) $a->get_instance_id(), $c->validate_stc_shipping_rules_source_field( 'shipping_rules_source', $a->get_instance_id() ) );
		$this->assertEquals( (string) $b->get_instance_id(), $c->validate_stc_shipping_rules_source_field( 'shipping_rules_source', $b->get_instance_id() ) );

		$options = $c->get_shipping_rules_source_options();
		$this->assertArrayHasKey( $a->get_instance_id(), $options );
		$this->assertArrayNotHasKey( $c->get_instance_id(), $options );

		// Same zone name and title: labels include the instance id.
		$this->assertStringContainsString( '(#' . $a->get_instance_id() . ')', $options[ $a->get_instance_id() ] );
	}
}
