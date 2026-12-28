<?php

use Vendidero\Shiptastic\DHL\Package;
use Vendidero\Shiptastic\DHL\Api\Paket;

/**
 * DHL: the available preferred days are cached per postcode and start date.
 */
class DHLPreferredDaysTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	protected $requests = 0;

	protected $fail = false;

	protected $api = null;

	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\Vendidero\Shiptastic\DHL\Api\Paket' ) ) {
			$this->markTestSkipped( 'The DHL integration is not loaded.' );
		}

		$this->requests = 0;
		$this->fail     = false;

		if ( ! function_exists( 'wc_stc_dhl_get_excluded_working_days' ) ) {
			include_once Package::get_path( 'includes/wc-stc-dhl-core-functions.php' );
		}

		$test = $this;

		$this->api = new class( $test ) extends Paket {
			protected $test;

			public function __construct( $test ) {
				parent::__construct();
				$this->test = $test;
			}

			public function get_parcel_services_api() {
				return $this->test;
			}
		};
	}

	public function get_services( $args ) {
		++$this->requests;

		if ( $this->fail ) {
			throw new \Exception( 'Service unavailable' );
		}

		$start = new DateTime( $args['start_date'], new DateTimeZone( 'Europe/Berlin' ) );
		$start->modify( '+1 day' );
		$second = clone $start;
		$second->modify( '+1 day' );

		return json_decode(
			wp_json_encode(
				array(
					'preferredDay' => array(
						'available' => true,
						'validDays' => array(
							array( 'start' => $start->format( 'Y-m-d' ) . 'T00:00:00.000+01:00' ),
							array( 'start' => $second->format( 'Y-m-d' ) . 'T00:00:00.000+01:00' ),
						),
					),
				)
			)
		);
	}

	protected function get_days( $postcode ) {
		try {
			return $this->api->get_preferred_available_days( $postcode );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	public function test_preferred_days_are_cached_per_postcode() {
		$days = $this->get_days( '12207' );

		$this->assertSame( 1, $this->requests );
		$this->assertCount( 3, $days ); // Incl. the none option.
		$this->assertSame( 0, array_keys( $days )[0] );

		$this->assertSame( $days, $this->get_days( '12207' ) );
		$this->assertSame( 1, $this->requests );

		$this->get_days( '53113' );
		$this->assertSame( 2, $this->requests );
	}

	public function test_failed_requests_are_cached_briefly() {
		$this->fail = true;

		$this->assertNull( $this->get_days( '12207' ) );
		$this->assertSame( 1, $this->requests );

		// Subsequent requests do not wait for the API again.
		$this->assertSame( array(), $this->get_days( '12207' ) );
		$this->assertSame( 1, $this->requests );
	}

	public function test_caching_can_be_disabled() {
		add_filter( 'woocommerce_shiptastic_dhl_preferred_days_cache_duration', '__return_zero' );

		$this->get_days( '12207' );
		$this->get_days( '12207' );

		remove_filter( 'woocommerce_shiptastic_dhl_preferred_days_cache_duration', '__return_zero' );

		$this->assertSame( 2, $this->requests );
	}

	public function test_cache_is_clearable() {
		$this->assertContains( 'woocommerce_stc_dhl_preferred_days_', Package::register_clearable_transient_prefixes( array() ) );
		$this->assertStringStartsWith( 'woocommerce_stc_dhl_preferred_days_', Paket::get_preferred_days_cache_key( '12207', '2026-12-30' ) );
	}
}
