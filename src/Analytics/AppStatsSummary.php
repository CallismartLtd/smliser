<?php
/**
 * App stats summary class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Analytics
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Analytics;

use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\Reviews\AppReviewService;
use SmartLicenseServer\Utils\Format;

/**
 * An app's download, client access and review figures, as the dashboards
 * show them.
 *
 * The client dashboard shows them as stat cards for the owner's apps. The
 * admin app page reads its fuller figures from Admin\AppOverview.
 */
final class AppStatsSummary {

	/**
	 * Days the averages, growth and timelines cover.
	 */
	public const DAYS = 30;

	/**
	 * Days searched for the busiest day.
	 */
	public const PEAK_DAYS = 365;

	/**
	 * @param AppsAnalytics    $analytics
	 * @param AppReviewService $reviews The app's ratings and reviews.
	 */
	public function __construct( private AppsAnalytics $analytics, private AppReviewService $reviews ) {}

	/**
	 * The figures of an app.
	 *
	 * @param AbstractHostedApp $app
	 * @return array{
	 *     downloads: array{total: int, today: int, average: float, growth: float, peak_day: array{date: string, count: int}|null,
	 *         timeline: array{days: list<string>, values: list<int>}},
	 *     client_access: array{total: int, average: float, growth: float, peak_day: array{date: string, count: int}|null, active_installs: int,
	 *         timeline: array{days: list<string>, values: list<int>}},
	 *     reviews: array{total: int, average: float, ratings: array{5: int, 4: int, 3: int, 2: int, 1: int}, pending: int, replied: int}
	 * }
	 */
	public function analytics( AbstractHostedApp $app ) : array {
		$downloads_daily = $this->analytics->get_downloads_per_day( $app, self::DAYS );
		ksort( $downloads_daily );

		$access_daily = $this->analytics->get_client_access_per_day( $app, self::DAYS );
		ksort( $access_daily );

		return [
			'downloads'     => [
				'total'    => $this->analytics->get_total_downloads( $app ),
				'today'    => $this->analytics->get_todays_downloads( $app ),
				'average'  => $this->analytics->get_average_daily_downloads( $app, self::DAYS ),
				'growth'   => $this->analytics->get_download_growth_percentage( $app, self::DAYS ),
				'peak_day' => self::peak( $this->analytics->get_downloads_per_day( $app, self::PEAK_DAYS ) ),
				'timeline' => [
					'days'   => array_keys( $downloads_daily ),
					'values' => array_values( $downloads_daily ),
				],
			],
			'client_access' => [
				'total'           => $this->analytics->get_total_client_accesses( $app ),
				'average'         => $this->analytics->get_average_daily_client_accesses( $app, self::DAYS ),
				'growth'          => $this->analytics->get_client_access_growth_percentage( $app, self::DAYS ),
				'peak_day'        => self::peak( $this->analytics->get_client_access_per_day( $app, self::PEAK_DAYS ) ),
				'active_installs' => $this->analytics->get_estimated_active_installations( $app, self::DAYS ),
				'timeline'        => [
					'days'   => array_keys( $access_daily ),
					'values' => array_values( $access_daily ),
				],
			],
			'reviews'       => $this->reviews->summary( $app->get_id() ),
		];
	}

	/**
	 * The busiest day: its date and its count, as the Peak Day cards show it.
	 *
	 * @param array<string, int> $daily Counts by Y-m-d date.
	 * @return array{date: string, count: int}|null Null when no day has a count; the earliest of ties.
	 */
	public static function peak( array $daily ) : ?array {
		$daily = array_filter( array_map( 'intval', $daily ) );

		if ( [] === $daily ) {
			return null;
		}

		ksort( $daily );
		$count = max( $daily );

		return [ 'date' => (string) array_search( $count, $daily, true ), 'count' => $count ];
	}

	/**
	 * The stat cards of an app's figures.
	 *
	 * @param array $analytics The figures, from analytics().
	 * @return list<array{icon: string, label: string, value: string, color: string, subtitle?: string, highlight?: bool}>
	 */
	public static function stats( array $analytics ) : array {
		$stats = [];

		if ( ! empty( $analytics['downloads'] ) ) {
			$downloads = $analytics['downloads'];

			if ( isset( $downloads['total'] ) ) {
				$stats[] = [
					'icon'  => 'ti ti-download',
					'label' => smliser__( 'Total Downloads' ),
					'value' => Format::number( $downloads['total'] ),
					'color' => '#3b82f6',
				];
			}

			if ( isset( $downloads['today'] ) ) {
				$stats[] = [
					'icon'  => 'ti ti-chart-arrows',
					'label' => smliser__( 'Today\'s Downloads' ),
					'value' => Format::number( $downloads['today'] ),
					'color' => '#3b82f6',
				];
			}

			if ( isset( $downloads['average'] ) ) {
				$stats[] = [
					'icon'  => 'ti ti-chart-infographic',
					'label' => smliser__( 'Avg Downloads/Day' ),
					'value' => Format::number( $downloads['average'], 1 ),
					'color' => '#3b82f6',
				];
			}

			if ( isset( $downloads['growth'] ) ) {
				$growth  = (float) $downloads['growth'];
				$stats[] = [
					'icon'      => $growth >= 0 ? 'ti ti-chart-dots-2' : 'ti ti-chart-line',
					'label'     => smliser__( 'Download Growth' ),
					'value'     => ( $growth >= 0 ? '+' : '' ) . Format::number( $growth, 1 ) . '%',
					'color'     => $growth >= 0 ? '#10b981' : '#ef4444',
					'highlight' => true,
				];
			}

			if ( ! empty( $downloads['peak_day'] ) && isset( $downloads['peak_day']['count'] ) ) {
				$stats[] = [
					'icon'     => 'ti ti-trophy',
					'label'    => smliser__( 'Peak Day' ),
					'value'    => Format::number( $downloads['peak_day']['count'] ),
					'subtitle' => smliser_format_date( $downloads['peak_day']['date'] ),
					'color'    => '#8b5cf6',
				];
			}
		}

		if ( ! empty( $analytics['client_access'] ) ) {
			$access = $analytics['client_access'];

			if ( isset( $access['total'] ) ) {
				$stats[] = [
					'icon'  => 'ti ti-world-www',
					'label' => smliser__( 'Total Client Access' ),
					'value' => Format::number( $access['total'] ),
					'color' => '#10b981',
				];
			}

			if ( isset( $access['average'] ) ) {
				$stats[] = [
					'icon'  => 'ti ti-percentage-33',
					'label' => smliser__( 'Avg Access/Day' ),
					'value' => Format::number( $access['average'], 1 ),
					'color' => '#10b981',
				];
			}

			if ( isset( $access['growth'] ) ) {
				$growth  = (float) $access['growth'];
				$stats[] = [
					'icon'      => $growth >= 0 ? 'ti ti-chart-dots-2' : 'ti ti-chart-line',
					'label'     => smliser__( 'Access Growth' ),
					'value'     => ( $growth >= 0 ? '+' : '' ) . Format::number( $growth, 1 ) . '%',
					'color'     => $growth >= 0 ? '#10b981' : '#ef4444',
					'highlight' => true,
				];
			}

			if ( isset( $access['active_installs'] ) ) {
				$stats[] = [
					'icon'      => 'ti ti-bolt',
					'label'     => smliser__( 'Active Installs' ),
					'value'     => '~' . Format::number( $access['active_installs'] ),
					'color'     => '#f59e0b',
					'highlight' => true,
				];
			}

			if ( ! empty( $access['peak_day'] ) && isset( $access['peak_day']['count'] ) ) {
				$stats[] = [
					'icon'     => 'ti ti-trophy',
					'label'    => smliser__( 'Peak Access Day' ),
					'value'    => Format::number( $access['peak_day']['count'] ),
					'subtitle' => smliser_format_date( $access['peak_day']['date'] ),
					'color'    => '#8b5cf6',
				];
			}
		}

		if ( ! empty( $analytics['reviews'] ) ) {
			$review_figures = $analytics['reviews'];

			if ( isset( $review_figures['total'] ) ) {
				$stats[] = [
					'icon'   => 'ti ti-star',
					'label'  => smliser__( 'Average Rating' ),
					'value'  => $review_figures['total'] > 0
						? Format::number( (float) $review_figures['average'], 1 ) . ' / 5'
						: '—',
					'color'  => '#f59e0b',
					'highlight' => (int) $review_figures['total'] > 0,
				];
			}

			if ( isset( $review_figures['total'] ) ) {
				$review_card = [
					'icon'  => 'ti ti-messages',
					'label' => smliser__( 'Reviews' ),
					'value' => Format::number( $review_figures['total'] ),
					'color' => '#f59e0b',
				];

				if ( $review_figures['pending'] > 0 ) {
					/* translators: %s: number of reviews waiting for approval. */
					$review_card['subtitle'] = sprintf( smliser_n( '%s pending approval', '%s pending approval', (int) $review_figures['pending'] ), Format::number( (int) $review_figures['pending'] ) );
				}

				$stats[] = $review_card;
			}
		}

		return $stats;
	}
}
