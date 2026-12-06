<?php
declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Admin;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Admin\LicenseLogQuery;

final class LicenseLogQueryTest extends TestCase {

	private const NOW = 1_780_000_000;

	/**
	 * A small log: two licenses, several events, and stored oddities.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function logs() : array {
		$day = 86400;

		return [
			[ 'license_id' => 7, 'event_type' => 'activation', 'ip_address' => '10.0.0.1', 'user_agent' => 'WordPress/6.8', 'website' => 'https://alpha.example', 'comment' => 'License activated', 'duration' => 0.31, 'created_at' => self::NOW - 40 * $day ],
			[ 'license_id' => 7, 'event_type' => 'verification', 'ip_address' => '10.0.0.1', 'user_agent' => 'WordPress/6.8', 'website' => 'https://alpha.example', 'comment' => 'Message: ok', 'duration' => 0.12, 'created_at' => self::NOW - 5 * $day ],
			[ 'license_id' => '7', 'event_type' => 'verification', 'ip_address' => '10.0.0.2', 'user_agent' => 'curl/8', 'website' => 'https://beta.example', 'comment' => 'Message: ok', 'duration' => 'N/A', 'created_at' => self::NOW - 2 * $day ],
			[ 'license_id' => 7, 'event_type' => 'uninstallation', 'ip_address' => 'unknown', 'user_agent' => 'unknown', 'website' => 'N/A', 'comment' => '', 'duration' => 1.5, 'created_at' => self::NOW - $day ],
			[ 'license_id' => 9, 'event_type' => 'activation', 'ip_address' => '10.0.0.9', 'user_agent' => 'WordPress/6.7', 'website' => 'https://gamma.example', 'comment' => 'License activated', 'duration' => 0.2, 'created_at' => self::NOW - 3 * $day ],
			[ 'license_id' => 'N/A', 'event_type' => 'activation', 'created_at' => self::NOW - 10 * $day ],
			'not an entry',
		];
	}

	private function filters( array $params = [] ) : array {
		return LicenseLogQuery::filters( $params );
	}

	public function test_filters_are_validated() : void {
		$this->assertSame(
			[ 'license_id' => 0, 'event' => '', 'search' => '', 'from' => '', 'to' => '', 'orderby' => 'created_at', 'order' => 'desc', 'limit' => 20, 'page' => 1 ],
			$this->filters()
		);

		$f = $this->filters( [ 'license_id' => '12', 'event' => 'verification', 'search' => '  beta ', 'from' => '2026-01-02', 'to' => '2026-02-30', 'orderby' => 'website', 'order' => 'ASC', 'limit' => '50', 'paged' => '3' ] );
		$this->assertSame( [ 12, 'verification', 'beta', '2026-01-02', '', 'website', 'asc', 50, 3 ], array_values( $f ), 'an impossible date is dropped' );

		$f = $this->filters( [ 'filterBy' => '7', 'event' => 'bad event!', 'orderby' => 'comment; drop', 'limit' => '7', 'paged' => '-2', 'search' => [ 'x' ] ] );
		$this->assertSame( 7, $f['license_id'], 'filterBy from older links' );
		$this->assertSame( '', $f['event'] );
		$this->assertSame( 'created_at', $f['orderby'] );
		$this->assertSame( 20, $f['limit'], 'only offered page sizes' );
		$this->assertSame( 1, $f['page'] );
		$this->assertSame( '', $f['search'] );
	}

	public function test_default_query_is_newest_first_and_normalized() : void {
		$result = ( new LicenseLogQuery( $this->logs() ) )->query( $this->filters() );

		$this->assertSame( 6, $result['pagination']['total'], 'non-array entries are skipped' );
		$this->assertSame( [ 7, 7, 9, 7, 0, 7 ], array_column( $result['items'], 'license_id' ) );
		$this->assertSame( '', $result['items'][0]['website'], 'N/A becomes empty' );
		$this->assertSame( '', $result['items'][0]['ip_address'] );
		$this->assertNull( $result['items'][1]['duration'] );
		$this->assertSame( [ 'activation' => 3, 'verification' => 2, 'uninstallation' => 1 ], $result['events'] );
	}

	public function test_filters_narrow_the_log() : void {
		$q = new LicenseLogQuery( $this->logs() );

		$license = $q->query( $this->filters( [ 'license_id' => '7' ] ) );
		$this->assertSame( 4, $license['pagination']['total'] );

		$event = $q->query( $this->filters( [ 'license_id' => '7', 'event' => 'verification' ] ) );
		$this->assertSame( 2, $event['pagination']['total'] );
		$this->assertSame( [ 'verification' => 2, 'activation' => 1, 'uninstallation' => 1 ], $event['events'], 'event counts ignore the event filter' );

		$this->assertSame( [ 'https://beta.example' ], array_column( $q->query( $this->filters( [ 'search' => 'CURL' ] ) )['items'], 'website' ), 'search is case-insensitive over the user agent' );
		$this->assertSame( 2, $q->query( $this->filters( [ 'search' => 'verified' ] ) )['pagination']['total'], 'search matches the event label' );
		$this->assertSame( 1, $q->query( $this->filters( [ 'search' => '10.0.0.9' ] ) )['pagination']['total'] );
	}

	public function test_date_range_uses_whole_days_in_the_timezone() : void {
		$day   = gmdate( 'Y-m-d', self::NOW - 2 * 86400 );
		$utc   = new LicenseLogQuery( $this->logs() );
		$found = $utc->query( $this->filters( [ 'from' => $day, 'to' => $day ] ) );

		$this->assertSame( [ self::NOW - 2 * 86400 ], array_column( $found['items'], 'created_at' ) );

		$this->assertSame( 4, $utc->query( $this->filters( [ 'from' => gmdate( 'Y-m-d', self::NOW - 5 * 86400 ) ] ) )['pagination']['total'] );
		$this->assertSame( 2, $utc->query( $this->filters( [ 'to' => gmdate( 'Y-m-d', self::NOW - 6 * 86400 ) ] ) )['pagination']['total'] );

		// 14 hours ahead of UTC: the same calendar day starts 14 hours earlier.
		$zone  = new DateTimeZone( 'Pacific/Kiritimati' );
		$local = ( new \DateTimeImmutable( '@' . ( self::NOW - 2 * 86400 ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$ahead = ( new LicenseLogQuery( $this->logs(), $zone ) )->query( $this->filters( [ 'from' => $local, 'to' => $local ] ) );
		$this->assertContains( self::NOW - 2 * 86400, array_column( $ahead['items'], 'created_at' ), 'the entry\'s local day finds it' );
		$this->assertNotContains( self::NOW - 86400, array_column( $ahead['items'], 'created_at' ) );
	}

	public function test_sorting() : void {
		$q = new LicenseLogQuery( $this->logs() );

		$oldest = $q->query( $this->filters( [ 'order' => 'asc' ] ) );
		$this->assertSame( self::NOW - 40 * 86400, $oldest['items'][0]['created_at'] );

		$sites = $q->query( $this->filters( [ 'orderby' => 'website', 'order' => 'asc' ] ) );
		$this->assertSame( [ 'https://alpha.example', 'https://alpha.example', 'https://beta.example', 'https://gamma.example', '', '' ], array_column( $sites['items'], 'website' ), 'empty values last' );
		$this->assertSame( self::NOW - 5 * 86400, $sites['items'][0]['created_at'], 'ties keep the newest first' );

		$slowest = $q->query( $this->filters( [ 'orderby' => 'duration' ] ) );
		$this->assertSame( [ 1.5, 0.31, 0.2, 0.12, null, null ], array_column( $slowest['items'], 'duration' ) );

		$ips = $q->query( $this->filters( [ 'orderby' => 'ip_address', 'order' => 'asc' ] ) );
		$this->assertSame( [ '10.0.0.1', '10.0.0.1', '10.0.0.2', '10.0.0.9' ], array_slice( array_column( $ips['items'], 'ip_address' ), 0, 4 ) );
	}

	public function test_pagination_clamps_the_page() : void {
		$q    = new LicenseLogQuery( $this->logs() );
		$page = $q->query( $this->filters( [ 'limit' => '10', 'paged' => '9' ] ) );

		$this->assertSame( [ 'page' => 1, 'limit' => 10, 'total' => 6, 'total_pages' => 1 ], $page['pagination'] );
		$this->assertCount( 6, $page['items'] );

		$empty = $q->query( $this->filters( [ 'license_id' => '404' ] ) );
		$this->assertSame( [ 'page' => 1, 'limit' => 20, 'total' => 0, 'total_pages' => 1 ], $empty['pagination'] );
	}

	public function test_summary_of_one_license() : void {
		$summary = ( new LicenseLogQuery( $this->logs() ) )->summary( 7, 2, 30, self::NOW );

		$this->assertSame( 4, $summary['total'] );
		$this->assertSame( 3, $summary['period'] );
		$this->assertSame( 1, $summary['previous'], 'the activation 40 days ago' );
		$this->assertSame( [ 'verification' => 2, 'uninstallation' => 1 ], $summary['events'] );
		$this->assertSame( 'uninstallation', $summary['last']['event_type'] );
		$this->assertSame( self::NOW - 2 * 86400, $summary['last_verified'] );
		$this->assertCount( 2, $summary['recent'] );
		$this->assertSame( 2, $summary['clients'], 'distinct known IP addresses' );

		$none = ( new LicenseLogQuery( $this->logs() ) )->summary( 0, 5, 30, self::NOW );
		$this->assertSame( 0, $none['total'] );
		$this->assertNull( $none['last'] );
	}

	public function test_event_labels_and_tones() : void {
		$this->assertSame( 'Verified', LicenseLogQuery::event_label( 'verification' ) );
		$this->assertSame( 'Custom Event', LicenseLogQuery::event_label( 'custom_event' ) );
		$this->assertSame( 'success', LicenseLogQuery::event_tone( 'activation' ) );
		$this->assertSame( 'neutral', LicenseLogQuery::event_tone( 'custom_event' ) );
	}
}
