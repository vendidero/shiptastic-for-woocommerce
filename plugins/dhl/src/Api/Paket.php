<?php
/**
 * Initializes blocks in WordPress.
 *
 * @package WooCommerce/Blocks
 */
namespace Vendidero\Shiptastic\DHL\Api;

use Vendidero\Shiptastic\API\Helper;
use Vendidero\Shiptastic\DHL\Package;
use DateInterval;
use DateTime;
use DateTimeZone;
use Exception;
use Vendidero\Shiptastic\DHL\ParcelServices;

defined( 'ABSPATH' ) || exit;

class Paket {

	protected $is_debug_mode = false;

	public function __construct( $is_debug_mode = false ) {
		$this->is_debug_mode = $is_debug_mode;
	}

	protected function is_debug_mode() {
		return $this->is_debug_mode;
	}

	/**
	 * @return LabelRest|\Vendidero\Shiptastic\Interfaces\Api
	 * @throws Exception
	 */
	public function get_label_api() {
		return $this->get_label_rest_api();
	}

	public function get_label_rest_api() {
		return Helper::get_api( 'dhl_paket_label_rest', $this->is_debug_mode() );
	}

	/**
	 * @return LocationFinder|false
	 */
	public function get_finder_api() {
		return Helper::get_api( 'dhl_location_finder', $this->is_debug_mode() );
	}

	/**
	 * @return ParcelTracking|false
	 */
	public function get_parcel_tracking_api() {
		return Helper::get_api( 'dhl_de_parcel_tracking', $this->is_debug_mode() );
	}

	/**
	 * @return ReturnRest|\Vendidero\Shiptastic\Interfaces\Api
	 */
	public function get_return_api() {
		return Helper::get_api( 'dhl_paket_return_rest', $this->is_debug_mode() );
	}

	public function get_parcel_api() {
		return $this->get_parcel_services_api();
	}

	/**
	 * @return \Vendidero\Shiptastic\DHL\Api\ParcelServices|\Vendidero\Shiptastic\Interfaces\Api
	 */
	public function get_parcel_services_api() {
		return Helper::get_api( 'dhl_paket_parcel_services', $this->is_debug_mode() );
	}

	/**
	 * @return \Vendidero\Shiptastic\DHL\Api\MyAccount
	 */
	public function get_myaccount_api() {
		return Helper::get_api( 'dhl_paket_myaccount', $this->is_debug_mode() );
	}

	/**
	 * @return bool|\WP_Error
	 */
	public function test_connection() {
		try {
			return $this->get_label_api()->test_connection();
		} catch ( \Exception $e ) {
			$error = new \WP_Error();
			$error->add( $e->getCode(), $e->getMessage() );

			return $error;
		}
	}

	public function get_return_label( &$label ) {
		return $this->get_return_api()->get_return_label( $label );
	}

	public function get_label( &$label ) {
		return $this->get_label_api()->get_label( $label );
	}

	public function delete_label( &$label ) {
		if ( $api = $this->get_label_api() ) {
			return $api->delete_label( $label );
		}

		return false;
	}

	protected function is_holiday( $datetime ) {
		return ( in_array( $datetime->format( 'Y-m-d' ), Package::get_holidays(), true ) ) ? true : false;
	}

	protected function is_working_day( $datetime ) {
		$is_working_day = ! $this->is_holiday( $datetime );

		if ( $is_working_day ) {
			/**
			 * Filter to decide whether DHL should consider saturday as a working day
			 * for preferred day calculation or not.
			 *
			 * @param boolean $is_working_day True if saturday should be considered a working day.
			 *
			 * @since 3.0.0
			 * @package Vendidero/Shiptastic/DHL
			 */
			if ( apply_filters( 'woocommerce_shiptastic_dhl_consider_saturday_as_working_day', true ) ) {
				$is_working_day = $datetime->format( 'N' ) > 6 ? false : true;
			} else {
				$is_working_day = $datetime->format( 'N' ) > 5 ? false : true;
			}
		}

		return $is_working_day;
	}

	/**
	 * This method calculates the starting date for the preferred day time option
	 * and calls the DHL API to retrieve days and times to be chosen by the user in the frontend.
	 *
	 * Starting date calculation works as follows:
	 * 1. If preparation days are set -> add x working days to the current date
	 * 2. If current time is greater than cutoff time -> add one working day
	 * 3. If excluded working days have been chosen -> add x working days
	 * 4. Statically add 2 days for DHL
	 *
	 * @param $postcode
	 * @param string $cutoff_time
	 *
	 * @return array
	 * @throws Exception
	 */
	public function get_preferred_available_days( $postcode, $cutoff_time = '' ) {
		$exclude_working_days = wc_stc_dhl_get_excluded_working_days();

		// Always exclude Sunday
		$exclude_working_days = array_merge( $exclude_working_days, array( 'sun' ) );

		// Check if every day is excluded -> prevent infinite loops
		if ( count( $exclude_working_days ) >= 7 ) {
			return array();
		}

		$preparation_days = ParcelServices::get_preferred_day_preparation_days();
		$cutoff_time      = empty( $cutoff_time ) ? ParcelServices::get_preferred_day_cutoff_time() : $cutoff_time;
		$tz_obj           = new DateTimeZone( 'Europe/Berlin' );
		$starting_date    = new DateTime( 'now', $tz_obj );
		$days_added       = 0;

		// Add preparation days
		if ( ! empty( $preparation_days ) ) {
			while ( ! $this->is_working_day( $starting_date ) || $days_added < $preparation_days ) {
				$starting_date->add( new DateInterval( 'P1D' ) );
				++$days_added;
			}
		}

		// In case no preparation days have been added and current time is greater than cutoff time -> add one working day
		if ( $days_added <= 0 && $starting_date->format( 'Hi' ) > str_replace( ':', '', $cutoff_time ) ) {
			$starting_date->add( new \DateInterval( 'P1D' ) );
		}

		// Add days as long as starting date is excluded or is not a working day
		while ( in_array( strtolower( $starting_date->format( 'D' ) ), $exclude_working_days, true ) || ! $this->is_working_day( $starting_date ) ) {
			$starting_date->add( new DateInterval( 'P1D' ) );
		}

		// Add 2 working days (for DHL)
		$days_added = 0;

		while ( ! $this->is_working_day( $starting_date ) ) {
			$starting_date->add( new DateInterval( 'P1D' ) );
			++$days_added;
		}

		$args['postcode']   = $postcode;
		$args['start_date'] = $starting_date->format( 'Y-m-d' );

		/**
		 * The available days are requested while rendering, e.g. the cart data (mini cart) - cache the dates
		 * (not the translated labels) per postcode and start date.
		 */
		$cache_key = self::get_preferred_days_cache_key( $args['postcode'], $args['start_date'] );
		$dates     = get_transient( $cache_key );

		if ( ! is_array( $dates ) ) {
			try {
				$preferred_services = $this->get_parcel_services_api()->get_services( $args );
			} catch ( Exception $e ) {
				/**
				 * Briefly cache failed requests (e.g. API timeouts, unknown postcodes) to prevent each subsequent (page) request
				 * from waiting for the API again.
				 *
				 * @param integer $duration The cache duration in seconds, 0 to disable caching of failed requests.
				 */
				$failed_cache_duration = absint( apply_filters( 'woocommerce_shiptastic_dhl_preferred_days_failed_request_cache_duration', 10 * MINUTE_IN_SECONDS ) );

				if ( $failed_cache_duration > 0 ) {
					set_transient( $cache_key, array(), $failed_cache_duration );
				}

				throw $e;
			}

			$dates = $this->get_preferred_dates( $preferred_services );

			/**
			 * Adjust the duration (in seconds) the available preferred days are cached per postcode and start date.
			 *
			 * @param integer $duration The cache duration in seconds, 0 to disable caching.
			 */
			$cache_duration = absint( apply_filters( 'woocommerce_shiptastic_dhl_preferred_days_cache_duration', HOUR_IN_SECONDS ) );

			if ( $cache_duration > 0 ) {
				set_transient( $cache_key, $dates, $cache_duration );
			}
		}

		return $this->get_preferred_days_by_dates( $dates );
	}

	public static function get_preferred_days_cache_key( $postcode, $start_date ) {
		return 'woocommerce_stc_dhl_preferred_days_' . md5( wp_json_encode( array( (string) $postcode, (string) $start_date ) ) );
	}

	/**
	 * @param object $preferred_services The available services API response.
	 *
	 * @return string[] Available dates (Y-m-d).
	 */
	protected function get_preferred_dates( $preferred_services ) {
		$dates  = array();
		$tz_obj = new DateTimeZone( 'Europe/Berlin' );

		if ( isset( $preferred_services->preferredDay->available ) && $preferred_services->preferredDay->available && isset( $preferred_services->preferredDay->validDays ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			foreach ( $preferred_services->preferredDay->validDays as $days_value ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$starting_date = new DateTime( $days_value->start, $tz_obj );
				$dates[]       = $starting_date->format( 'Y-m-d' );
			}
		}

		return $dates;
	}

	protected function get_preferred_days( $preferred_services ) {
		return $this->get_preferred_days_by_dates( $this->get_preferred_dates( $preferred_services ) );
	}

	/**
	 * @param string[] $dates Available dates (Y-m-d).
	 *
	 * @return array Week day labels by date incl. the none option, empty in case no day is available.
	 */
	protected function get_preferred_days_by_dates( $dates ) {
		$day_of_week_arr = array(
			'1' => _x( 'Mon', 'dhl', 'shiptastic-integration-for-dhl' ),
			'2' => _x( 'Tue', 'dhl', 'shiptastic-integration-for-dhl' ),
			'3' => _x( 'Wed', 'dhl', 'shiptastic-integration-for-dhl' ),
			'4' => _x( 'Thu', 'dhl', 'shiptastic-integration-for-dhl' ),
			'5' => _x( 'Fri', 'dhl', 'shiptastic-integration-for-dhl' ),
			'6' => _x( 'Sat', 'dhl', 'shiptastic-integration-for-dhl' ),
			'7' => _x( 'Sun', 'dhl', 'shiptastic-integration-for-dhl' ),
		);

		$preferred_days = array();
		$tz_obj         = new DateTimeZone( 'Europe/Berlin' );

		if ( ! empty( $dates ) ) {
			foreach ( (array) $dates as $week_date ) {
				$date        = new DateTime( $week_date, $tz_obj );
				$day_of_week = $date->format( 'N' );

				$preferred_days[ $date->format( 'Y-m-d' ) ] = $day_of_week_arr[ $day_of_week ];
			}

			// Add none option
			array_unshift( $preferred_days, _x( 'None', 'dhl day context', 'shiptastic-integration-for-dhl' ) );
		}

		return $preferred_days;
	}
}
