<?php

use Vendidero\Shiptastic\ShippingMethod\ProviderMethod;

/**
 * Shipping methods of other plugins without Woo's instance form fields (e.g. settings rendered by the plugin).
 */
class ProviderMethodSettings extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	protected function get_method( $form_fields = array(), $settings = array() ) {
		$method                       = new class() extends \WC_Shipping_Method {
			public function __construct( $instance_id = 0 ) {
				$this->id          = 'stc_test_custom_settings';
				$this->instance_id = 7;
				$this->supports    = array( 'shipping-zones', 'instance-settings' );
			}
		};
		$method->instance_form_fields = $form_fields;
		$method->instance_settings    = $settings;

		return $method;
	}

	public function test_method_without_form_fields_uses_defaults() {
		$errors = array();

		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			function ( $errno, $errstr ) use ( &$errors ) {
				$errors[] = $errstr;
				return true;
			}
		);

		$provider_method = new ProviderMethod( $this->get_method() );

		$provider = $provider_method->get_shipping_provider();
		$costs    = $provider_method->get_return_costs();
		$sets     = $provider_method->get_configuration_sets();

		restore_error_handler();

		$this->assertSame( array(), $errors );
		$this->assertSame( wc_stc_get_default_shipping_provider(), $provider );
		$this->assertSame( '', $costs );
		$this->assertSame( array(), $sets );
	}

	public function test_method_with_stored_settings_uses_them() {
		$provider_method = new ProviderMethod( $this->get_method( array(), array( 'shipping_provider' => 'dhl', 'return_costs' => '' ) ) );

		$this->assertSame( 'dhl', $provider_method->get_shipping_provider() );
	}

	public function test_method_with_form_fields_uses_their_defaults() {
		$provider_method = new ProviderMethod(
			$this->get_method(
				array(
					'title'             => array(
						'type'    => 'text',
						'default' => 'Test',
					),
					'shipping_provider' => array(
						'type'    => 'select',
						'default' => 'dhl',
					),
				)
			)
		);

		$this->assertSame( 'dhl', $provider_method->get_shipping_provider() );
	}
}
