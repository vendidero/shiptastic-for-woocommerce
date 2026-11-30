<?php

use Vendidero\Shiptastic\Holidays;
use Vendidero\Shiptastic\Package;

/**
 * Public holidays calculated by rule (US, GB, CA, AU), compared with the official calendars.
 */
class HolidaysTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function test_easter() {
		$this->assertEquals( '2025-04-20', Holidays::easter( 2025 )->format( 'Y-m-d' ) );
		$this->assertEquals( '2026-04-05', Holidays::easter( 2026 )->format( 'Y-m-d' ) );
		$this->assertEquals( '2027-03-28', Holidays::easter( 2027 )->format( 'Y-m-d' ) );
		$this->assertEquals( '2038-04-25', Holidays::easter( 2038 )->format( 'Y-m-d' ) );
	}

	public function test_us() {
		// US federal holidays (OPM): Independence Day 2026 (Saturday) observed on Friday.
		$this->assertEquals(
			array( '2026-01-01', '2026-01-19', '2026-02-16', '2026-05-25', '2026-06-19', '2026-07-03', '2026-09-07', '2026-10-12', '2026-11-11', '2026-11-26', '2026-12-25' ),
			Holidays::get( 'US', 2026 )
		);

		// 2027: Juneteenth (Saturday) on Friday, Independence Day (Sunday) on Monday, Christmas (Saturday) on Friday.
		$this->assertEquals(
			array( '2027-01-01', '2027-01-18', '2027-02-15', '2027-05-31', '2027-06-18', '2027-07-05', '2027-09-06', '2027-10-11', '2027-11-11', '2027-11-25', '2027-12-24' ),
			Holidays::get( 'US', 2027 )
		);
	}

	public function test_gb() {
		// England and Wales (gov.uk).
		$this->assertEquals(
			array( '2026-01-01', '2026-04-03', '2026-04-06', '2026-05-04', '2026-05-25', '2026-08-31', '2026-12-25', '2026-12-28' ),
			Holidays::get( 'GB', 2026, 'england' )
		);

		// Christmas and Boxing Day on a weekend: both substituted.
		$this->assertEquals(
			array( '2027-01-01', '2027-03-26', '2027-03-29', '2027-05-03', '2027-05-31', '2027-08-30', '2027-12-27', '2027-12-28' ),
			Holidays::get( 'GB', 2027, 'england' )
		);

		$this->assertEquals(
			array( '2026-01-01', '2026-01-02', '2026-04-03', '2026-05-04', '2026-05-25', '2026-08-03', '2026-11-30', '2026-12-25', '2026-12-28' ),
			Holidays::get( 'GB', 2026, 'scotland' )
		);

		// Northern Ireland: St Patrick's Day, Battle of the Boyne (Sunday, substituted).
		$this->assertEquals(
			array( '2026-01-01', '2026-03-17', '2026-04-03', '2026-04-06', '2026-05-04', '2026-05-25', '2026-07-13', '2026-08-31', '2026-12-25', '2026-12-28' ),
			Holidays::get( 'GB', 2026, 'northern_ireland' )
		);

		$this->assertEquals( 'scotland', Holidays::get_gb_region( 'EH1 1YZ' ) );
		$this->assertEquals( 'scotland', Holidays::get_gb_region( 'G1 1AA' ) );
		$this->assertEquals( 'northern_ireland', Holidays::get_gb_region( 'BT1 1AA' ) );
		$this->assertEquals( 'england', Holidays::get_gb_region( 'GL1 1AA' ) );
		$this->assertEquals( 'england', Holidays::get_gb_region( 'SW1A 1AA' ) );
	}

	public function test_ca_and_au() {
		// Canada Post holidays.
		$this->assertEquals(
			array( '2026-01-01', '2026-04-03', '2026-05-18', '2026-07-01', '2026-08-03', '2026-09-07', '2026-10-12', '2026-11-11', '2026-12-25', '2026-12-28' ),
			Holidays::get( 'CA', 2026 )
		);

		// Australian national holidays (Anzac Day on a Saturday is not substituted nationally).
		$this->assertEquals(
			array( '2026-01-01', '2026-01-26', '2026-04-03', '2026-04-06', '2026-04-25', '2026-06-08', '2026-12-25', '2026-12-28' ),
			Holidays::get( 'AU', 2026 )
		);
	}

	public function test_working_days() {
		$year = (int) gmdate( 'Y' );

		$this->assertContains( Holidays::get( 'US', $year )[0], Package::get_holidays( 'US' ) );
		$this->assertContains( Holidays::get( 'US', $year + 1 )[0], Package::get_holidays( 'US' ) );

		// The dated list stays in use for other countries.
		$this->assertEquals( Package::get_holidays( '' )['DE'], Package::get_holidays( 'DE' ) );

		$thanksgiving = new WC_DateTime( Holidays::get( 'US', $year )[9] . ' 12:00:00' );
		$this->assertTrue( Package::is_holiday( $thanksgiving, 'US' ) );
		$this->assertFalse( Package::is_holiday( $thanksgiving, 'DE' ) );
	}
}
