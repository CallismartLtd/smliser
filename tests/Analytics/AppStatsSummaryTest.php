<?php
/**
 * App stats summary tests.
 *
 * @package SmartLicenseServer\Tests
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Analytics {

	// The site's date format comes from the database: stand in for it here,
	// in the namespace AppStatsSummary calls it from.
	if ( ! function_exists( __NAMESPACE__ . '\\smliser_format_date' ) ) {
		function smliser_format_date( mixed $moment ) : string {
			return 'formatted ' . $moment;
		}
	}
}

namespace SmartLicenseServer\Tests\Analytics {

	use PHPUnit\Framework\TestCase;
	use SmartLicenseServer\Analytics\AppStatsSummary;

	final class AppStatsSummaryTest extends TestCase {

		public function test_the_peak_is_the_busiest_day_with_its_count() : void {
			$this->assertSame(
				[ 'date' => '2026-11-03', 'count' => 9 ],
				AppStatsSummary::peak( [ '2026-11-05' => 9, '2026-11-01' => 2, '2026-11-03' => 9 ] ),
				'Ties go to the earliest day.'
			);
		}

		public function test_no_peak_without_counts() : void {
			$this->assertNull( AppStatsSummary::peak( [] ) );
			$this->assertNull( AppStatsSummary::peak( [ '2026-11-01' => 0 ] ) );
		}

		public function test_peak_day_cards_are_shown() : void {
			$stats = AppStatsSummary::stats( [
				'downloads'     => [ 'peak_day' => [ 'date' => '2026-11-03', 'count' => 9 ] ],
				'client_access' => [ 'peak_day' => [ 'date' => '2026-11-04', 'count' => 4 ] ],
			] );

			$this->assertCount( 2, $stats );
			$this->assertSame( '9', $stats[0]['value'] );
			$this->assertSame( 'formatted 2026-11-03', $stats[0]['subtitle'] );
			$this->assertSame( '4', $stats[1]['value'] );
		}

		public function test_no_peak_day_card_without_a_peak() : void {
			$this->assertSame( [], AppStatsSummary::stats( [ 'downloads' => [ 'peak_day' => null ] ] ) );
		}
	}
}
