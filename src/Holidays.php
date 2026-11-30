<?php

namespace Vendidero\Shiptastic;

defined( 'ABSPATH' ) || exit;

/**
 * Public holidays calculated by rule (instead of the dated list within i18n/holidays.php, which lacks these countries):
 * US federal holidays, UK bank holidays (England & Wales, Scotland, Northern Ireland), Canada Post holidays and
 * Australian national public holidays. Holidays falling on a weekend are observed on a weekday as usual within the
 * country (US: Friday/Monday, UK/AU/CA: the next weekday(s)).
 */
class Holidays {

	/**
	 * @return string[] Countries with holidays calculated by rule.
	 */
	public static function get_countries() {
		return array( 'US', 'GB', 'CA', 'AU' );
	}

	/**
	 * @param string $country
	 * @param int $year
	 * @param string $region GB: england (incl. Wales), scotland, northern_ireland
	 *
	 * @return string[] Dates (Y-m-d), sorted.
	 */
	public static function get( $country, $year, $region = '' ) {
		$year     = absint( $year );
		$holidays = array();

		switch ( strtoupper( $country ) ) {
			case 'US':
				$holidays = self::get_us( $year );
				break;
			case 'GB':
				$holidays = self::get_gb( $year, $region );
				break;
			case 'CA':
				$holidays = self::get_ca( $year );
				break;
			case 'AU':
				$holidays = self::get_au( $year );
				break;
		}

		sort( $holidays );

		return array_values( array_unique( $holidays ) );
	}

	/**
	 * The UK region of a postcode (bank holidays differ): Northern Ireland (BT), Scotland, England & Wales otherwise.
	 *
	 * @param string $postcode
	 *
	 * @return string
	 */
	public static function get_gb_region( $postcode ) {
		$area = strtoupper( preg_replace( '/[^A-Za-z].*$/', '', ltrim( (string) $postcode ) ) );

		if ( 'BT' === $area ) {
			return 'northern_ireland';
		}

		// Postcode areas in Scotland (TD partially lies in England).
		if ( in_array( $area, array( 'AB', 'DD', 'DG', 'EH', 'FK', 'G', 'HS', 'IV', 'KA', 'KW', 'KY', 'ML', 'PA', 'PH', 'TD', 'ZE' ), true ) ) {
			return 'scotland';
		}

		return 'england';
	}

	/**
	 * US federal holidays: observed on Friday (Saturday) or Monday (Sunday).
	 *
	 * @param int $year
	 *
	 * @return string[]
	 */
	protected static function get_us( $year ) {
		$observe = function ( $date ) {
			$weekday = (int) $date->format( 'N' );

			if ( 6 === $weekday ) {
				$date = $date->modify( '-1 day' );
			} elseif ( 7 === $weekday ) {
				$date = $date->modify( '+1 day' );
			}

			return $date->format( 'Y-m-d' );
		};

		return array(
			$observe( self::date( $year, 1, 1 ) ),
			self::nth_weekday( $year, 1, 1, 3 ), // Martin Luther King Jr. Day: 3rd Monday in January.
			self::nth_weekday( $year, 2, 1, 3 ), // Washington's Birthday: 3rd Monday in February.
			self::last_weekday( $year, 5, 1 ), // Memorial Day: last Monday in May.
			$observe( self::date( $year, 6, 19 ) ), // Juneteenth.
			$observe( self::date( $year, 7, 4 ) ), // Independence Day.
			self::nth_weekday( $year, 9, 1, 1 ), // Labor Day: 1st Monday in September.
			self::nth_weekday( $year, 10, 1, 2 ), // Columbus Day: 2nd Monday in October.
			$observe( self::date( $year, 11, 11 ) ), // Veterans Day.
			self::nth_weekday( $year, 11, 4, 4 ), // Thanksgiving: 4th Thursday in November.
			$observe( self::date( $year, 12, 25 ) ), // Christmas Day.
		);
	}

	/**
	 * UK bank holidays (gov.uk). One-off holidays (e.g. coronations) are not included.
	 *
	 * @param int $year
	 * @param string $region
	 *
	 * @return string[]
	 */
	protected static function get_gb( $year, $region = '' ) {
		$easter   = self::easter( $year );
		$holidays = array(
			$easter->modify( '-2 days' )->format( 'Y-m-d' ), // Good Friday.
			self::nth_weekday( $year, 5, 1, 1 ), // Early May bank holiday.
			self::last_weekday( $year, 5, 1 ), // Spring bank holiday.
		);
		$fixed    = array( self::date( $year, 1, 1 ) ); // New Year's Day.

		if ( 'scotland' === $region ) {
			$fixed[]    = self::date( $year, 1, 2 );
			$holidays[] = self::nth_weekday( $year, 8, 1, 1 ); // Summer bank holiday: 1st Monday in August.
			$fixed[]    = self::date( $year, 11, 30 ); // St Andrew's Day.
		} else {
			$holidays[] = $easter->modify( '+1 day' )->format( 'Y-m-d' ); // Easter Monday.
			$holidays[] = self::last_weekday( $year, 8, 1 ); // Summer bank holiday: last Monday in August.
		}

		if ( 'northern_ireland' === $region ) {
			$fixed[] = self::date( $year, 3, 17 ); // St Patrick's Day.
			$fixed[] = self::date( $year, 7, 12 ); // Battle of the Boyne.
		}

		$fixed[] = self::date( $year, 12, 25 );
		$fixed[] = self::date( $year, 12, 26 );

		return array_merge( $holidays, self::substitute( $fixed, $holidays ) );
	}

	/**
	 * Canada Post holidays (national).
	 *
	 * @param int $year
	 *
	 * @return string[]
	 */
	protected static function get_ca( $year ) {
		$easter = self::easter( $year );

		// Victoria Day: the last Monday before May 25.
		$victoria = self::date( $year, 5, 24 );

		while ( 1 !== (int) $victoria->format( 'N' ) ) {
			$victoria = $victoria->modify( '-1 day' );
		}

		$holidays = array(
			$easter->modify( '-2 days' )->format( 'Y-m-d' ), // Good Friday.
			$victoria->format( 'Y-m-d' ),
			self::nth_weekday( $year, 8, 1, 1 ), // Civic Holiday: 1st Monday in August.
			self::nth_weekday( $year, 9, 1, 1 ), // Labour Day.
			self::nth_weekday( $year, 10, 1, 2 ), // Thanksgiving: 2nd Monday in October.
		);

		return array_merge( $holidays, self::substitute( array( self::date( $year, 1, 1 ), self::date( $year, 7, 1 ), self::date( $year, 11, 11 ), self::date( $year, 12, 25 ), self::date( $year, 12, 26 ) ), $holidays ) );
	}

	/**
	 * Australian national public holidays (state holidays, e.g. Labour Day, differ and are not included).
	 *
	 * @param int $year
	 *
	 * @return string[]
	 */
	protected static function get_au( $year ) {
		$easter   = self::easter( $year );
		$holidays = array(
			$easter->modify( '-2 days' )->format( 'Y-m-d' ), // Good Friday.
			$easter->modify( '+1 day' )->format( 'Y-m-d' ), // Easter Monday.
			self::date( $year, 4, 25 )->format( 'Y-m-d' ), // Anzac Day (mostly not substituted).
			self::nth_weekday( $year, 6, 1, 2 ), // King's Birthday: 2nd Monday in June (most states).
		);

		return array_merge( $holidays, self::substitute( array( self::date( $year, 1, 1 ), self::date( $year, 1, 26 ), self::date( $year, 12, 25 ), self::date( $year, 12, 26 ) ), $holidays ) );
	}

	/**
	 * Fixed date holidays falling on a weekend (or another holiday) are observed on the next free weekday.
	 *
	 * @param \DateTimeImmutable[] $dates In order.
	 * @param string[] $taken Holidays (Y-m-d) already observed.
	 *
	 * @return string[]
	 */
	protected static function substitute( $dates, $taken = array() ) {
		$observed = array();

		foreach ( $dates as $date ) {
			while ( (int) $date->format( 'N' ) >= 6 || in_array( $date->format( 'Y-m-d' ), array_merge( $taken, $observed ), true ) ) {
				$date = $date->modify( '+1 day' );
			}

			$observed[] = $date->format( 'Y-m-d' );
		}

		return $observed;
	}

	/**
	 * @return \DateTimeImmutable
	 */
	protected static function date( $year, $month, $day ) {
		return new \DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $day ), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * @param int $year
	 * @param int $month
	 * @param int $weekday ISO weekday (1: Monday)
	 * @param int $nth
	 *
	 * @return string The nth weekday within the month (Y-m-d).
	 */
	protected static function nth_weekday( $year, $month, $weekday, $nth ) {
		$date = self::date( $year, $month, 1 );

		while ( (int) $date->format( 'N' ) !== $weekday ) {
			$date = $date->modify( '+1 day' );
		}

		return $date->modify( '+' . ( 7 * ( $nth - 1 ) ) . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * @return string The last weekday within the month (Y-m-d).
	 */
	protected static function last_weekday( $year, $month, $weekday ) {
		$date = self::date( $year, $month, 1 )->modify( 'last day of this month' );

		while ( (int) $date->format( 'N' ) !== $weekday ) {
			$date = $date->modify( '-1 day' );
		}

		return $date->format( 'Y-m-d' );
	}

	/**
	 * Easter Sunday (Gregorian calendar, anonymous Gregorian algorithm) - without the calendar extension.
	 *
	 * @param int $year
	 *
	 * @return \DateTimeImmutable
	 */
	public static function easter( $year ) {
		$a     = $year % 19;
		$b     = intdiv( $year, 100 );
		$c     = $year % 100;
		$d     = intdiv( $b, 4 );
		$e     = $b % 4;
		$f     = intdiv( $b + 8, 25 );
		$g     = intdiv( $b - $f + 1, 3 );
		$h     = ( 19 * $a + $b - $d - $g + 15 ) % 30;
		$i     = intdiv( $c, 4 );
		$k     = $c % 4;
		$l     = ( 32 + 2 * $e + 2 * $i - $h - $k ) % 7;
		$m     = intdiv( $a + 11 * $h + 22 * $l, 451 );
		$month = intdiv( $h + $l - 7 * $m + 114, 31 );
		$day   = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;

		return self::date( $year, $month, $day );
	}
}
