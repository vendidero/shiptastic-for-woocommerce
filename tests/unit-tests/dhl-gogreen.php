<?php

/**
 * DHL: GoGreen (discontinued) migrated to GoGreen Plus where available.
 */
class DHLGoGreenTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\Vendidero\Shiptastic\DHL\Install' ) ) {
			$this->markTestSkipped( 'The DHL integration is not loaded.' );
		}
	}

	protected function set( $type, $zone, $gogreen, $provider = 'dhl' ) {
		return array(
			'product'                => 'V01PAK',
			'services'               => array(
				'GoGreen'             => array(
					'id'    => 'GoGreen',
					'name'  => 'GoGreen',
					'value' => $gogreen,
				),
				'NoNeighbourDelivery' => array(
					'id'    => 'NoNeighbourDelivery',
					'name'  => 'NoNeighbourDelivery',
					'value' => 'yes',
				),
			),
			'additional'             => array(),
			'shipment_type'          => $type,
			'shipping_provider_name' => $provider,
			'zone'                   => $zone,
			'setting_type'           => 'shipping_provider',
		);
	}

	public function test_gogreen_becomes_gogreen_plus_where_available() {
		$result = \Vendidero\Shiptastic\DHL\Install::migrate_gogreen_configuration_sets(
			array(
				'-p-dhl-s-simple-z-dom'    => $this->set( 'simple', 'dom', 'yes' ),
				'-p-dhl-s-simple-z-int'    => $this->set( 'simple', 'int', 'yes' ),
				'-p-dhl-s-simple-z-eu'     => $this->set( 'simple', 'eu', 'no' ),
				'-p-ups-s-simple-z-dom'    => $this->set( 'simple', 'dom', 'yes', 'ups' ),
			)
		);
		$sets   = $result['sets'];

		// Domestic: candidate for GoGreen Plus (checked with DHL before enabling it), other services kept.
		$this->assertSame( array( '-p-dhl-s-simple-z-dom' => 'V01PAK' ), $result['candidates'] );
		$this->assertArrayNotHasKey( 'GoGreen', $sets['-p-dhl-s-simple-z-dom']['services'] );
		$this->assertArrayNotHasKey( 'GoGreenPlus', $sets['-p-dhl-s-simple-z-dom']['services'] );
		$this->assertSame( 'yes', $sets['-p-dhl-s-simple-z-dom']['services']['NoNeighbourDelivery']['value'] );

		// International (no GoGreen Plus) and disabled: removed only.
		$this->assertArrayNotHasKey( 'GoGreen', $sets['-p-dhl-s-simple-z-int']['services'] );
		$this->assertArrayNotHasKey( 'GoGreenPlus', $sets['-p-dhl-s-simple-z-int']['services'] );
		$this->assertArrayNotHasKey( 'GoGreenPlus', $sets['-p-dhl-s-simple-z-eu']['services'] );

		// Other providers are left untouched.
		$this->assertArrayHasKey( 'GoGreen', $sets['-p-ups-s-simple-z-dom']['services'] );
	}

	public function test_sets_without_provider_data_use_their_id() {
		$set = $this->set( 'simple', 'dom', 'yes' );

		unset( $set['shipping_provider_name'], $set['shipment_type'], $set['zone'] );

		$result = \Vendidero\Shiptastic\DHL\Install::migrate_gogreen_configuration_sets( array( '-p-dhl-s-simple-z-dom' => $set ) );

		$this->assertSame( array( '-p-dhl-s-simple-z-dom' => 'V01PAK' ), $result['candidates'] );
	}

	public function test_nothing_to_migrate() {
		$set = $this->set( 'simple', 'dom', 'yes' );

		unset( $set['services']['GoGreen'] );

		$this->assertFalse( \Vendidero\Shiptastic\DHL\Install::migrate_gogreen_configuration_sets( array( '-p-dhl-s-simple-z-dom' => $set ) ) );
		$this->assertFalse( \Vendidero\Shiptastic\DHL\Install::migrate_gogreen_configuration_sets( array() ) );
	}

	protected function migrate_method( $accepted ) {
		update_option(
			'woocommerce_flat_rate_99_settings',
			array(
				'title'              => 'Flat rate',
				'configuration_sets' => array(
					'-p-dhl-s-simple-z-dom' => $this->set( 'simple', 'dom', 'yes' ),
				),
			)
		);

		$filter = function () use ( $accepted ) {
			return $accepted;
		};

		add_filter( 'woocommerce_shiptastic_dhl_pre_validate_gogreen_plus', $filter );

		\Vendidero\Shiptastic\DHL\Install::migrate_gogreen();

		$data = \Vendidero\Shiptastic\DHL\GoGreenPlus::get_data();

		// GoGreen removed right away, GoGreen Plus only after DHL was asked.
		$this->assertSame( 'pending', $data['status'] );
		$this->assertArrayNotHasKey( 'GoGreen', get_option( 'woocommerce_flat_rate_99_settings' )['configuration_sets']['-p-dhl-s-simple-z-dom']['services'] );
		$this->assertArrayNotHasKey( 'GoGreenPlus', get_option( 'woocommerce_flat_rate_99_settings' )['configuration_sets']['-p-dhl-s-simple-z-dom']['services'] );

		\Vendidero\Shiptastic\DHL\GoGreenPlus::check();

		remove_filter( 'woocommerce_shiptastic_dhl_pre_validate_gogreen_plus', $filter );

		$value = get_option( 'woocommerce_flat_rate_99_settings' );

		delete_option( 'woocommerce_flat_rate_99_settings' );

		return array( $value, \Vendidero\Shiptastic\DHL\GoGreenPlus::get_data() );
	}

	public function test_gogreen_plus_enabled_in_case_dhl_accepts_it() {
		list( $value, $data ) = $this->migrate_method( true );

		$this->assertSame( 'Flat rate', $value['title'] );
		$this->assertSame( 'yes', $value['configuration_sets']['-p-dhl-s-simple-z-dom']['services']['GoGreenPlus']['value'] );
		$this->assertSame( 'done', $data['status'] );
		$this->assertCount( 1, $data['enabled'] );
		$this->assertCount( 0, $data['disabled'] );
	}

	public function test_gogreen_plus_not_enabled_in_case_dhl_rejects_it() {
		list( $value, $data ) = $this->migrate_method( false );

		$this->assertArrayNotHasKey( 'GoGreenPlus', $value['configuration_sets']['-p-dhl-s-simple-z-dom']['services'] );
		$this->assertSame( 'done', $data['status'] );
		$this->assertCount( 0, $data['enabled'] );
		$this->assertCount( 1, $data['disabled'] );
	}

	public function test_check_retried_in_case_dhl_cannot_be_asked() {
		update_option(
			'woocommerce_flat_rate_99_settings',
			array(
				'configuration_sets' => array(
					'-p-dhl-s-simple-z-dom' => $this->set( 'simple', 'dom', 'yes' ),
				),
			)
		);

		$filter = function () {
			return new WP_Error( 'offline', 'No connection' );
		};

		add_filter( 'woocommerce_shiptastic_dhl_pre_validate_gogreen_plus', $filter );

		\Vendidero\Shiptastic\DHL\Install::migrate_gogreen();

		for ( $attempt = 1; $attempt <= \Vendidero\Shiptastic\DHL\GoGreenPlus::MAX_ATTEMPTS; $attempt++ ) {
			\Vendidero\Shiptastic\DHL\GoGreenPlus::check();

			$this->assertSame( 'pending', \Vendidero\Shiptastic\DHL\GoGreenPlus::get_data()['status'] );
			$this->assertSame( $attempt, \Vendidero\Shiptastic\DHL\GoGreenPlus::get_data()['attempts'] );
		}

		// Fallback after the last attempt: GoGreen Plus stays disabled, admins are informed.
		\Vendidero\Shiptastic\DHL\GoGreenPlus::check();

		remove_filter( 'woocommerce_shiptastic_dhl_pre_validate_gogreen_plus', $filter );

		$data = \Vendidero\Shiptastic\DHL\GoGreenPlus::get_data();

		$this->assertSame( 'done', $data['status'] );
		$this->assertCount( 1, $data['disabled'] );
		$this->assertArrayNotHasKey( 'GoGreenPlus', get_option( 'woocommerce_flat_rate_99_settings' )['configuration_sets']['-p-dhl-s-simple-z-dom']['services'] );

		delete_option( 'woocommerce_flat_rate_99_settings' );
	}

	public function test_dhl_responses() {
		$parse = array( '\Vendidero\Shiptastic\DHL\GoGreenPlus', 'parse_response' );

		$this->assertTrue( call_user_func( $parse, 200, array() ) );
		// GoGreen Plus booked by default for the billing number: a warning only.
		$this->assertTrue( call_user_func( $parse, 400, array( 'items' => array( array( 'validationMessages' => array( array( 'validationState' => 'Warning', 'validationMessage' => 'Für diese Abrechnungsnummer wird automatisch GoGreen Plus hinzugebucht.' ) ) ) ) ) ) );
		// Not activated for the billing number.
		$this->assertFalse( call_user_func( $parse, 400, array( 'items' => array( array( 'validationMessages' => array( array( 'validationState' => 'Error', 'validationMessage' => 'Die Kombination der Services ist nicht verfügbar.' ) ) ) ) ) ) );
		$this->assertFalse( call_user_func( $parse, 400, array() ) );
		// Asked again later.
		$this->assertWPError( call_user_func( $parse, 401, array() ) );
		$this->assertWPError( call_user_func( $parse, 503, array() ) );
		$this->assertWPError( call_user_func( $parse, 0, array() ) );
	}

	public function test_products_without_gogreen_plus_are_never_asked() {
		$this->assertFalse( \Vendidero\Shiptastic\DHL\GoGreenPlus::validate( 'V53WPAK' ) );
		$this->assertFalse( \Vendidero\Shiptastic\DHL\GoGreenPlus::validate( 'V01PRIO' ) );
	}

	public function test_gogreen_service_is_gone() {
		$dhl = wc_stc_get_shipping_provider( 'dhl' );

		if ( ! $dhl ) {
			$this->markTestSkipped( 'The DHL shipping provider is not available.' );
		}

		$this->assertFalse( $dhl->get_service( 'GoGreen' ) );
		$this->assertNotFalse( $dhl->get_service( 'GoGreenPlus' ) );
	}

	public function test_sandbox_participation_numbers_of_gogreen_plus() {
		$number = function ( $product, $services = array() ) {
			return \Vendidero\Shiptastic\DHL\Package::get_participation_number(
				$product,
				array(
					'services'   => $services,
					'is_sandbox' => true,
				)
			);
		};

		// See DHL's matrix of products and billing numbers (sandbox): GoGreen Plus as standard commission.
		$this->assertSame( '02', $number( 'V01PAK' ) );
		$this->assertSame( '04', $number( 'V01PAK', array( 'GoGreenPlus' ) ) );
		$this->assertSame( '01', $number( 'V62KP' ) );
		$this->assertSame( '03', $number( 'V62KP', array( 'GoGreenPlus' ) ) );
		$this->assertSame( '01', $number( 'return' ) );
		$this->assertSame( '03', $number( 'return', array( 'GoGreenPlus' ) ) );
		// Products without GoGreen Plus.
		$this->assertSame( '01', $number( 'V53WPAK', array( 'GoGreenPlus' ) ) );
	}

	public function test_former_gogreen_participation_numbers_are_checked() {
		$filter = function ( $result, $product ) {
			return 'V01PAK' === $product ? 'gogreen_plus_default' : 'invalid';
		};

		add_filter( 'woocommerce_shiptastic_dhl_pre_check_gogreen_participation', $filter, 10, 2 );

		\Vendidero\Shiptastic\DHL\GoGreenPlus::schedule(
			array(),
			array(
				'V01PAK' => '03',
				'V62KP'  => '05',
			)
		);
		\Vendidero\Shiptastic\DHL\GoGreenPlus::check();

		remove_filter( 'woocommerce_shiptastic_dhl_pre_check_gogreen_participation', $filter, 10 );

		$data = \Vendidero\Shiptastic\DHL\GoGreenPlus::get_data();

		$this->assertSame( 'done', $data['status'] );
		$this->assertSame( 'gogreen_plus_default', $data['participation_results']['V01PAK']['result'] );
		$this->assertSame( '03', $data['participation_results']['V01PAK']['number'] );
		$this->assertSame( 'invalid', $data['participation_results']['V62KP']['result'] );
		$this->assertFalse( $data['participation_results']['V62KP']['used'] );
	}

	public function test_participation_check_retried_before_checking_sets() {
		$asked  = array();
		$filter = function () {
			return new WP_Error( 'offline', 'No connection' );
		};
		$sets   = function ( $result, $product ) use ( &$asked ) {
			$asked[] = $product;

			return true;
		};

		add_filter( 'woocommerce_shiptastic_dhl_pre_check_gogreen_participation', $filter );
		add_filter( 'woocommerce_shiptastic_dhl_pre_validate_gogreen_plus', $sets, 10, 2 );

		\Vendidero\Shiptastic\DHL\GoGreenPlus::schedule(
			array(
				array(
					'where'   => 'option',
					'ref'     => 'woocommerce_flat_rate_98_settings',
					'set_id'  => '-p-dhl-s-simple-z-dom',
					'product' => 'V01PAK',
				),
			),
			array( 'V01PAK' => '03' )
		);
		\Vendidero\Shiptastic\DHL\GoGreenPlus::check();

		remove_filter( 'woocommerce_shiptastic_dhl_pre_check_gogreen_participation', $filter );
		remove_filter( 'woocommerce_shiptastic_dhl_pre_validate_gogreen_plus', $sets, 10 );

		// The sets are checked once the participation number was (its result decides the billing number).
		$this->assertSame( array(), $asked );
		$this->assertSame( 'pending', \Vendidero\Shiptastic\DHL\GoGreenPlus::get_data()['status'] );
	}

	public function test_dhl_messages() {
		$messages = \Vendidero\Shiptastic\DHL\GoGreenPlus::parse_messages( 400, array( 'items' => array( array( 'validationMessages' => array( array( 'validationState' => 'Warning', 'validationMessage' => 'Für diese Abrechnungsnummer wird automatisch GoGreen Plus hinzugebucht.' ) ) ) ) ) );

		$this->assertSame( array(), $messages['errors'] );
		$this->assertStringContainsString( 'GoGreen Plus', $messages['warnings'][0] );
		$this->assertWPError( \Vendidero\Shiptastic\DHL\GoGreenPlus::parse_messages( 500, array() ) );
	}

	public function test_gogreen_plus_enabled_manually_before_is_kept() {
		$both = $this->set( 'simple', 'dom', 'yes' );
		$plus = $this->set( 'simple', 'dom', 'no' );

		$both['services']['GoGreenPlus'] = array(
			'id'    => 'GoGreenPlus',
			'name'  => 'GoGreenPlus',
			'value' => 'yes',
		);
		$plus['services']['GoGreenPlus'] = $both['services']['GoGreenPlus'];

		$result = \Vendidero\Shiptastic\DHL\Install::migrate_gogreen_configuration_sets(
			array(
				'-p-dhl-s-simple-z-dom' => $both,
				'-p-dhl-s-simple-z-eu'  => $plus,
			)
		);

		// GoGreen removed, GoGreen Plus kept, nothing to check with DHL (no notice).
		$this->assertSame( array(), $result['candidates'] );
		$this->assertArrayNotHasKey( 'GoGreen', $result['sets']['-p-dhl-s-simple-z-dom']['services'] );
		$this->assertSame( 'yes', $result['sets']['-p-dhl-s-simple-z-dom']['services']['GoGreenPlus']['value'] );
		$this->assertSame( 'yes', $result['sets']['-p-dhl-s-simple-z-eu']['services']['GoGreenPlus']['value'] );
	}

	public function test_nothing_scheduled_in_case_migrated_manually() {
		delete_option( \Vendidero\Shiptastic\DHL\GoGreenPlus::OPTION );

		\Vendidero\Shiptastic\DHL\GoGreenPlus::schedule( array(), array() );

		$this->assertSame( array(), \Vendidero\Shiptastic\DHL\GoGreenPlus::get_data() );
	}
}

