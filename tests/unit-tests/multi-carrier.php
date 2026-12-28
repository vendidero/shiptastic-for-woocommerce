<?php

use Vendidero\Shiptastic\Tests\Helpers\ShipmentHelper;

/**
 * Multi-carrier shipping platform without API calls.
 */
class Multi_Carrier_Test_Provider extends \Vendidero\Shiptastic\ShippingProvider\MultiCarrier {

	public static $remote = array();

	public static $fetches = 0;

	public static $calls = array();

	public static $error = false;

	public function get_name( $context = 'view' ) {
		return 'multi_carrier_test';
	}

	public function get_title( $context = 'view' ) {
		return 'Multi Carrier Test';
	}

	public function has_api_credentials() {
		return true;
	}

	protected function fetch_remote_products() {
		++self::$fetches;

		return self::$error ? new \WP_Error( 'api', 'Service unavailable' ) : self::$remote;
	}

	public function fetch_label( $label ) {
		self::$calls[] = 'create:' . $label->get_product_id() . ':' . $label->get_carrier();

		$label->set_remote_id( 'R-1' );
		$label->set_number( 'TRACK1' );
		$label->set_tracking_url( 'https://tracking.example.com/TRACK1' );
		$label->upload_label_file( '%PDF-1.4 test label' );

		return true;
	}

	public function cancel_label( $label ) {
		self::$calls[] = 'cancel:' . $label->get_remote_id();

		return true;
	}
}

/**
 * Multi-carrier shipping platforms: products (carrier services) retrieved via API and cached, labels storing the
 * carrier, the tracking URL returned and cancellation via the platform.
 */
class MultiCarrierTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	/**
	 * @var Multi_Carrier_Test_Provider
	 */
	protected $provider;

	public function setUp(): void {
		parent::setUp();

		Multi_Carrier_Test_Provider::$fetches  = 0;
		Multi_Carrier_Test_Provider::$calls    = array();
		Multi_Carrier_Test_Provider::$error    = false;
		Multi_Carrier_Test_Provider::$remote = array(
			array(
				'id'            => 'dhl:paket',
				'label'         => 'DHL Paket',
				'carrier'       => 'dhl',
				'carrier_title' => 'DHL',
				'weight'        => array(
					'min' => 0,
					'max' => 31.5,
				),
				'weight_unit'   => 'kg',
			),
			array(
				'id'      => 'dpd:classic',
				'label'   => 'DPD Classic',
				'carrier' => 'dpd',
			),
		);

		delete_option( 'woocommerce_shiptastic_multi_carrier_test_remote_products' );

		add_filter( 'woocommerce_shiptastic_shipping_provider_class_names', array( $this, 'register_provider' ) );

		$provider = new Multi_Carrier_Test_Provider();
		$provider->set_activated( true );
		$provider->save();

		\Vendidero\Shiptastic\ShippingProvider\Helper::instance()->load_shipping_providers();

		$this->provider = wc_stc_get_shipping_provider( 'multi_carrier_test' );
	}

	public function tearDown(): void {
		remove_filter( 'woocommerce_shiptastic_shipping_provider_class_names', array( $this, 'register_provider' ) );
		delete_option( 'woocommerce_shiptastic_multi_carrier_test_remote_products' );
		delete_transient( 'woocommerce_shiptastic_shipping_provider_multi_carrier_test_remote_products_lock' );

		parent::tearDown();
	}

	public function register_provider( $class_names ) {
		$class_names['multi_carrier_test'] = 'Multi_Carrier_Test_Provider';

		return $class_names;
	}

	public function test_products_by_carrier() {
		$products = $this->provider->get_products();

		$this->assertEquals( 2, $products->count() );
		$this->assertEquals( 'dhl', $products->get( 'dhl:paket' )->get_carrier() );
		$this->assertEquals( 'DHL', $products->get( 'dhl:paket' )->get_carrier_title() );
		// The carrier title falls back to the carrier code.
		$this->assertEquals( 'DPD', $products->get( 'dpd:classic' )->get_carrier_title() );
		$this->assertEquals( array( 'dhl:paket' ), array_keys( $this->provider->get_products( array( 'carrier' => 'dhl' ) )->as_options() ) );
		$this->assertEquals( 2, $this->provider->get_products( array( 'carrier' => array( 'dhl', 'dpd' ) ) )->count() );
		$this->assertEquals(
			array(
				'dhl' => 'DHL',
				'dpd' => 'DPD',
			),
			$this->provider->get_carriers()
		);

		// Products of carriers (i.e. regular providers) without carrier are not affected by the carrier filter.
		$this->assertEquals( '', ( new \Vendidero\Shiptastic\ShippingProvider\Product( 'dhl', array( 'id' => 'test' ) ) )->get_carrier() );
	}

	public function test_products_are_cached() {
		$this->provider->get_remote_products();
		$this->assertEquals( 1, Multi_Carrier_Test_Provider::$fetches );

		// Another instance (request) uses the cache.
		$provider = new Multi_Carrier_Test_Provider();
		$this->assertEquals( 2, $provider->get_products()->count() );
		$this->assertEquals( 1, Multi_Carrier_Test_Provider::$fetches );

		// Expired cache: a failed update keeps the cached products and is not retried right away.
		$cache            = get_option( 'woocommerce_shiptastic_multi_carrier_test_remote_products' );
		$cache['updated'] = time() - DAY_IN_SECONDS - 10;
		update_option( 'woocommerce_shiptastic_multi_carrier_test_remote_products', $cache );

		Multi_Carrier_Test_Provider::$error = true;

		$provider = new Multi_Carrier_Test_Provider();
		$this->assertEquals( 2, $provider->get_products()->count() );
		$this->assertEquals( 2, Multi_Carrier_Test_Provider::$fetches );

		$provider = new Multi_Carrier_Test_Provider();
		$provider->get_products();
		$this->assertEquals( 2, Multi_Carrier_Test_Provider::$fetches );

		// A successful update replaces the products.
		Multi_Carrier_Test_Provider::$error    = false;
		Multi_Carrier_Test_Provider::$remote = array_slice( Multi_Carrier_Test_Provider::$remote, 0, 1 );

		$provider = new Multi_Carrier_Test_Provider();
		$this->assertTrue( $provider->refresh_remote_products() );
		$this->assertEquals( array( 'dhl:paket' ), array_keys( $provider->get_products()->as_options() ) );
		$this->assertTrue( $provider->test_connection() );
	}

	public function test_handover_shipments_by_carrier() {
		$carriers = array();

		foreach ( array( 'dhl:paket', 'dpd:classic', 'dhl:paket' ) as $product_id ) {
			$shipment = ShipmentHelper::create_simple_shipment( array( 'shipping_provider' => 'multi_carrier_test' ) );
			$shipment->save();
			$shipment->create_label( array( 'product_id' => $product_id ) );

			$carriers[] = wc_stc_get_shipment( $shipment->get_id() );
		}

		$handover = new \Vendidero\Shiptastic\Handovers\Handover();
		$handover->set_shipping_provider( 'multi_carrier_test' );
		$handover->set_shipment_ids( wp_list_pluck( array_map( function ( $shipment ) {
			return array( 'id' => $shipment->get_id() );
		}, $carriers ), 'id' ) );

		$grouped = $this->provider->get_handover_shipments_by_carrier( $handover );

		$this->assertEquals( array( 'dhl', 'dpd' ), array_keys( $grouped ) );
		$this->assertCount( 2, $grouped['dhl'] );
		$this->assertCount( 1, $grouped['dpd'] );
	}

	public function test_label_stores_carrier() {
		$shipment = ShipmentHelper::create_simple_shipment( array( 'shipping_provider' => 'multi_carrier_test' ) );
		$shipment->save();

		$this->assertEquals( 'Multi Carrier Test', $shipment->get_shipping_provider_title() );

		$result = $shipment->create_label( array( 'product_id' => 'dhl:paket' ) );

		$this->assertNotWPError( $result );

		$shipment = wc_stc_get_shipment( $shipment->get_id() );
		$label    = $shipment->get_label();

		$this->assertInstanceOf( '\Vendidero\Shiptastic\Labels\MultiCarrier\Simple', $label );
		$this->assertEquals( array( 'create:dhl:paket:dhl' ), Multi_Carrier_Test_Provider::$calls );
		$this->assertEquals( 'dhl', $label->get_carrier() );
		$this->assertEquals( 'DHL', $label->get_carrier_title() );
		$this->assertEquals( 'R-1', $label->get_remote_id() );
		$this->assertEquals( 'TRACK1', $shipment->get_tracking_id() );
		$this->assertEquals( 'https://tracking.example.com/TRACK1', $shipment->get_tracking_url() );
		// Customers see the carrier instead of the platform.
		$this->assertEquals( 'DHL', $shipment->get_shipping_provider_title() );

		$shipment->delete_label( true );

		$this->assertEquals( array( 'create:dhl:paket:dhl', 'cancel:R-1' ), Multi_Carrier_Test_Provider::$calls );
	}
}
