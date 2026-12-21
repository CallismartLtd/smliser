<?php
/**
 * Admin app overview class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Admin
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Admin;

use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Analytics\AppStatsSummary;
use SmartLicenseServer\Analytics\AppsAnalytics;
use SmartLicenseServer\FileSystem\Repository;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\Reviews\AppReview;
use SmartLicenseServer\HostedApps\Reviews\AppReviewService;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\LicenseActivation;
use SmartLicenseServer\Monetization\Monetization;
use SmartLicenseServer\Utils\Format;

/**
 * What an administrator reads about one hosted app: its traffic, licenses,
 * monetization, stored files and dates.
 *
 * The admin app page (RepositoryPage::view_page()) shows it. How the app
 * looks to the public (screenshots, changelog, installation) is the
 * repository page's, not this one's.
 */
final class AppOverview {

	/**
	 * Days the timeline, totals for the period and growth cover.
	 */
	public const DAYS = 30;

	/**
	 * Artifacts listed; the rest are counted.
	 */
	public const RECENT_ARTIFACTS = 5;

	/**
	 * @param AppsAnalytics    $analytics
	 * @param AppReviewService $reviews The app's ratings and reviews.
	 */
	public function __construct( private AppsAnalytics $analytics, private AppReviewService $reviews ) {}

	/**
	 * Everything the page shows about an app.
	 *
	 * @param AbstractHostedApp $app
	 * @param Repository|null   $directory Storage of the app's type, for its files; null when the type has none.
	 * @return array{
	 *     traffic: array,
	 *     licenses: array{total: int, statuses: array<string, int>, sites: int},
	 *     monetization: array{exists: bool, enabled: bool, tiers: int},
	 *     artifacts: array{count: int, total_size: int, package: array|null, recent: list<array>},
	 *     reviews: array{summary: array, items: list<array>},
	 *     dates: array{created: DateTimeImmutable, updated: DateTimeImmutable, released: int}
	 * }
	 */
	public function for_app( AbstractHostedApp $app, ?Repository $directory ) : array {
		$artifacts = $this->artifacts( $app, $directory );

		return [
			'traffic'      => $this->traffic( $app ),
			'licenses'     => $this->licenses( $app ),
			'monetization' => $this->monetization( $app ),
			'artifacts'    => $artifacts,
			'reviews'      => $this->reviews_summary( $app ),
			'dates'        => [
				'created'  => $app->get_created_at(),
				'updated'  => $app->get_updated_at(),
				// When the stored package was last replaced; 0 without one.
				'released' => (int) ( $artifacts['package']['mtime'] ?? 0 ),
			],
		];
	}

	/**
	 * The app's rating figures and its newest reviews of every status,
	 * for the admin app page's Reviews panel.
	 *
	 * @param AbstractHostedApp $app
	 * @return array{
	 *     summary: array{total: int, average: float, ratings: array{5: int, 4: int, 3: int, 2: int, 1: int},
	 *         pending: int, replied: int},
	 *     items: list<array{id: int, author: string, rating: int, title: string, content: string,
	 *         status: string, status_label: string, created: DateTimeImmutable|null,
	 *         reply: string, reply_date: DateTimeImmutable|null}>
	 * }
	 */
	public function reviews_summary( AbstractHostedApp $app ) : array {
		$labels = AppReview::status_labels();
		$items  = [];

		foreach ( $this->reviews->recent_for_app( $app->get_id() ) as $review ) {
			$items[] = [
				'id'           => $review->id,
				'author'       => $review->author_name,
				'rating'       => $review->rating,
				'title'        => $review->title,
				'content'      => $review->content,
				'status'       => $review->status,
				'status_label' => $labels[ $review->status ] ?? $review->status,
				'created'      => $review->created_at,
				'reply'        => $review->owner_reply,
				'reply_date'   => $review->owner_reply_at,
			];
		}

		return [
			'summary' => $this->reviews->summary( $app->get_id() ),
			'items'   => $items,
		];
	}

	/**
	 * Downloads and client access: totals, the period, growth, the busiest
	 * day, active installs, a day by day timeline and the access by event.
	 *
	 * @param AbstractHostedApp $app
	 * @return array{
	 *     downloads: array{total: int, period: int, today: int, average: float, growth: float, peak: array{date: string, count: int}|null},
	 *     access: array{total: int, period: int, today: int, average: float, growth: float, peak: array{date: string, count: int}|null, active_installs: int},
	 *     events: array<string, int>,
	 *     timeline: array{days: list<string>, downloads: list<int>, access: list<int>}
	 * }
	 */
	public function traffic( AbstractHostedApp $app ) : array {
		$downloads_daily = $this->analytics->get_downloads_per_day( $app, AppStatsSummary::PEAK_DAYS );
		$access_daily    = $this->analytics->get_client_access_per_day( $app, AppStatsSummary::PEAK_DAYS );
		$days            = self::days( self::DAYS );
		$today           = (string) end( $days );

		$downloads = self::series( $downloads_daily, $days );
		$access    = self::series( $access_daily, $days );

		return [
			'downloads' => [
				'total'   => $this->analytics->get_total_downloads( $app ),
				'period'  => array_sum( $downloads ),
				'today'   => (int) ( $downloads_daily[ $today ] ?? 0 ),
				'average' => array_sum( $downloads ) / self::DAYS,
				'growth'  => $this->analytics->get_download_growth_percentage( $app, self::DAYS ),
				'peak'    => AppStatsSummary::peak( $downloads_daily ),
			],
			'access'    => [
				'total'           => $this->analytics->get_total_client_accesses( $app ),
				'period'          => array_sum( $access ),
				'today'           => (int) ( $access_daily[ $today ] ?? 0 ),
				'average'         => array_sum( $access ) / self::DAYS,
				'growth'          => $this->analytics->get_client_access_growth_percentage( $app, self::DAYS ),
				'peak'            => AppStatsSummary::peak( $access_daily ),
				'active_installs' => $this->analytics->get_estimated_active_installations( $app, self::DAYS ),
			],
			'events'    => self::events( $this->analytics->get_client_access_event_breakdown( $app, self::DAYS ) ),
			'timeline'  => [
				'days'      => $days,
				'downloads' => $downloads,
				'access'    => $access,
			],
		];
	}

	/**
	 * The app's licenses by status, and the sites activated on them.
	 *
	 * @param AbstractHostedApp $app
	 * @return array{total: int, statuses: array<string, int>, sites: int}
	 */
	public function licenses( AbstractHostedApp $app ) : array {
		$props  = [ $app->get_type() . '/' . $app->get_slug() ];
		$counts = License::count_for_apps( $props );

		return [
			'total'    => $counts['total'],
			'statuses' => $counts['statuses'],
			'sites'    => 0 === $counts['total'] ? 0 : LicenseActivation::count_for_apps( $props ),
		];
	}

	/**
	 * Whether the app is sold, and in how many tiers.
	 *
	 * @param AbstractHostedApp $app
	 * @return array{exists: bool, enabled: bool, tiers: int}
	 */
	public function monetization( AbstractHostedApp $app ) : array {
		$monetization = Monetization::get_by_app( $app->get_type(), $app->get_id() );

		return [
			'exists'  => null !== $monetization,
			'enabled' => null !== $monetization && $monetization->is_enabled(),
			'tiers'   => null === $monetization ? 0 : count( $monetization->get_tiers() ),
		];
	}

	/**
	 * The app's stored package and artifacts.
	 *
	 * @param AbstractHostedApp $app
	 * @param Repository|null   $directory
	 * @return array{
	 *     count: int,
	 *     total_size: int,
	 *     package: array{filename: string, size: int, mtime: int, mime_type: string}|null,
	 *     recent: list<array{filename: string, size: int, mtime: int, mime_type: string}>
	 * } count and recent leave out the package; total_size counts it.
	 */
	public function artifacts( AbstractHostedApp $app, ?Repository $directory ) : array {
		$files   = null === $directory ? [] : $directory->get_artifacts( $app->get_slug() );
		$package = null;
		$others  = [];
		$size    = 0;

		foreach ( $files as $file ) {
			$entry = [
				'filename'  => (string) $file['filename'],
				'size'      => (int) $file['size'],
				'mtime'     => (int) $file['mtime'],
				'mime_type' => (string) $file['mime_type'],
			];

			$size += $entry['size'];

			if ( 'main' === $file['slug'] && null === $package ) {
				$package = $entry;
				continue;
			}

			$others[] = $entry;
		}

		return [
			'count'      => count( $others ),
			'total_size' => $size,
			'package'    => $package,
			'recent'     => array_slice( $others, 0, self::RECENT_ARTIFACTS ),
		];
	}

	/**
	 * The last $count days, oldest first, ending today (UTC, as the
	 * analytics log is written).
	 *
	 * @param int                    $count
	 * @param DateTimeImmutable|null $today
	 * @return list<string> Y-m-d dates.
	 */
	public static function days( int $count, ?DateTimeImmutable $today = null ) : array {
		$today = ( $today ?? new DateTimeImmutable( 'now' ) )->setTimezone( new DateTimeZone( 'UTC' ) )->setTime( 0, 0 );
		$days  = [];

		for ( $i = $count - 1; $i >= 0; $i-- ) {
			$days[] = $today->modify( "-{$i} days" )->format( 'Y-m-d' );
		}

		return $days;
	}

	/**
	 * A count for each day, 0 for the days without one.
	 *
	 * @param array<string, int> $daily Counts by Y-m-d date, possibly sparse.
	 * @param list<string>       $days
	 * @return list<int>
	 */
	public static function series( array $daily, array $days ) : array {
		return array_map( static fn ( string $day ) : int => (int) ( $daily[ $day ] ?? 0 ), $days );
	}

	/**
	 * An analytics event type as people read it.
	 *
	 * The REST API logs "download", "<type>_info" (the app's details,
	 * which update checkers read) and "<type>_release" (a release lookup).
	 *
	 * @param string $event
	 * @return string
	 */
	public static function event_label( string $event ) : string {
		return match ( true ) {
			'download' === $event            => smliser__( 'Package downloads' ),
			str_ends_with( $event, '_info' )    => smliser__( 'App info requests' ),
			str_ends_with( $event, '_release' ) => smliser__( 'Release lookups' ),
			default                          => Format::label( $event ),
		};
	}

	/**
	 * Totals by event type, largest first.
	 *
	 * @param array<string, array<string, int>> $breakdown By date, then event type.
	 * @return array<string, int>
	 */
	public static function events( array $breakdown ) : array {
		$totals = [];

		foreach ( $breakdown as $events ) {
			foreach ( $events as $event => $count ) {
				$totals[ $event ] = ( $totals[ $event ] ?? 0 ) + (int) $count;
			}
		}

		arsort( $totals );

		return $totals;
	}
}
