<?php
/**
 * License log query class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Admin
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Admin;

use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Utils\Format;

/**
 * Filters, sorts and pages the license activity log for the admin pages.
 *
 * The log is one stored list (RepositoryAnalytics::get_license_activity_logs()),
 * kept for the log retention period, so it is read whole and queried here.
 * Entries are normalized first: stored values may be missing or `N/A`.
 */
final class LicenseLogQuery {

	/**
	 * Columns the log can be sorted by.
	 */
	public const SORTABLE = [ 'created_at', 'event_type', 'license_id', 'website', 'ip_address', 'duration' ];

	/**
	 * Page sizes offered.
	 */
	public const LIMITS = [ 10, 20, 50, 100 ];

	/**
	 * Page size when none (or an unknown one) is asked for.
	 */
	public const DEFAULT_LIMIT = 20;

	/**
	 * Values stored when the API had nothing to record.
	 */
	private const EMPTY_VALUES = [ '', 'N/A', 'unknown' ];

	/**
	 * Normalized entries.
	 *
	 * @var list<array{license_id: int, event_type: string, ip_address: string, user_agent: string, website: string, comment: string, duration: float|null, created_at: int}>
	 */
	private array $entries;

	/**
	 * Constructor.
	 *
	 * @param array<int|string, mixed> $logs     The stored log.
	 * @param DateTimeZone|null        $timezone Timezone of the date filters; UTC when null.
	 */
	public function __construct( array $logs, private ?DateTimeZone $timezone = null ) {
		$this->entries = array_values( array_map( [ self::class, 'normalize' ], array_filter( $logs, 'is_array' ) ) );
	}

	/**
	 * The license event types, event type => label.
	 *
	 * @return array<string, string>
	 */
	public static function event_labels() : array {
		return [
			'activation'     => smliser_x( 'Activated', 'license event' ),
			'verification'   => smliser_x( 'Verified', 'license event' ),
			'deactivation'   => smliser_x( 'Deactivated', 'license event' ),
			'uninstallation' => smliser_x( 'Site removed', 'license event' ),
			'status_change'  => smliser_x( 'Status changed', 'license event' ),
			'download_token' => smliser_x( 'Download token issued', 'license event' ),
		];
	}

	/**
	 * An event type as people read it.
	 */
	public static function event_label( string $event ) : string {
		return self::event_labels()[ $event ] ?? Format::label( $event );
	}

	/**
	 * The tone of an event type's pill: success, warning, danger or neutral.
	 */
	public static function event_tone( string $event ) : string {
		return match ( $event ) {
			'activation'                    => 'success',
			'deactivation', 'uninstallation' => 'warning',
			'status_change'                 => 'accent',
			default                         => 'neutral',
		};
	}

	/**
	 * Read the filters from query parameters.
	 *
	 * `filterBy` is the license ID parameter older links use.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return array{license_id: int, event: string, search: string, from: string, to: string, orderby: string, order: string, limit: int, page: int}
	 */
	public static function filters( array $params ) : array {
		$string = static fn ( string $key ) : string => is_scalar( $params[ $key ] ?? null ) ? trim( (string) $params[ $key ] ) : '';
		$date   = static function ( string $key ) use ( $string ) : string {
			$value  = $string( $key );
			$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

			// The round trip rejects dates PHP would roll over, such as 2026-02-30.
			return false !== $parsed && $parsed->format( 'Y-m-d' ) === $value ? $value : '';
		};

		$license = '' !== $string( 'license_id' ) ? $string( 'license_id' ) : $string( 'filterBy' );
		$orderby = $string( 'orderby' );
		$limit   = (int) $string( 'limit' );

		return [
			'license_id' => ctype_digit( $license ) ? (int) $license : 0,
			'event'      => 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $string( 'event' ) ) ? $string( 'event' ) : '',
			'search'     => mb_substr( $string( 'search' ), 0, 200 ),
			'from'       => $date( 'from' ),
			'to'         => $date( 'to' ),
			'orderby'    => in_array( $orderby, self::SORTABLE, true ) ? $orderby : 'created_at',
			'order'      => 'asc' === strtolower( $string( 'order' ) ) ? 'asc' : 'desc',
			'limit'      => in_array( $limit, self::LIMITS, true ) ? $limit : self::DEFAULT_LIMIT,
			'page'       => max( 1, (int) $string( 'paged' ) ),
		];
	}

	/**
	 * Run a query.
	 *
	 * @param array{license_id: int, event: string, search: string, from: string, to: string, orderby: string, order: string, limit: int, page: int} $filters See filters().
	 * @return array{
	 *  items: list<array{license_id: int, event_type: string, ip_address: string, user_agent: string, website: string, comment: string, duration: float|null, created_at: int}>,
	 *  pagination: array{page: int, limit: int, total: int, total_pages: int},
	 *  events: array<string, int>
	 * } `events` counts the matching entries by event type, ignoring the event filter, so the event menu can show them.
	 */
	public function query( array $filters ) : array {
		$matching = array_values( array_filter( $this->entries, fn ( array $entry ) : bool => $this->matches( $entry, $filters, false ) ) );
		$events   = [];

		foreach ( $matching as $entry ) {
			$events[ $entry['event_type'] ] = ( $events[ $entry['event_type'] ] ?? 0 ) + 1;
		}

		arsort( $events );

		if ( '' !== $filters['event'] ) {
			$matching = array_values( array_filter( $matching, static fn ( array $entry ) : bool => $entry['event_type'] === $filters['event'] ) );
		}

		$this->sort( $matching, $filters['orderby'], $filters['order'] );

		$total = count( $matching );
		$pages = max( 1, (int) ceil( $total / $filters['limit'] ) );
		$page  = min( $filters['page'], $pages );

		return [
			'items'      => array_slice( $matching, ( $page - 1 ) * $filters['limit'], $filters['limit'] ),
			'pagination' => [
				'page'        => $page,
				'limit'       => $filters['limit'],
				'total'       => $total,
				'total_pages' => $pages,
			],
			'events'     => $events,
		];
	}

	/**
	 * What one license's log says, for its admin page.
	 *
	 * @param int      $license_id The license.
	 * @param int      $recent     How many of the newest entries to return.
	 * @param int      $days       Length of the period, in days.
	 * @param int|null $now        The current time; time() when null.
	 * @return array{
	 *  total: int,
	 *  period: int,
	 *  previous: int,
	 *  events: array<string, int>,
	 *  last: array{license_id: int, event_type: string, ip_address: string, user_agent: string, website: string, comment: string, duration: float|null, created_at: int}|null,
	 *  last_verified: int,
	 *  recent: list<array{license_id: int, event_type: string, ip_address: string, user_agent: string, website: string, comment: string, duration: float|null, created_at: int}>,
	 *  clients: int
	 * } `period` and `events` cover the last $days days, `previous` the $days before; `clients` counts distinct IP addresses in the period.
	 */
	public function summary( int $license_id, int $recent = 10, int $days = 30, ?int $now = null ) : array {
		$now     = $now ?? time();
		$start   = $now - $days * 86400;
		$before  = $start - $days * 86400;
		$entries = array_values( array_filter( $this->entries, static fn ( array $entry ) : bool => $license_id > 0 && $entry['license_id'] === $license_id ) );

		$this->sort( $entries, 'created_at', 'desc' );

		$period   = 0;
		$previous = 0;
		$events   = [];
		$clients  = [];
		$verified = 0;

		foreach ( $entries as $entry ) {
			if ( 'verification' === $entry['event_type'] && 0 === $verified ) {
				$verified = $entry['created_at'];
			}

			if ( $entry['created_at'] > $start ) {
				++$period;
				$events[ $entry['event_type'] ] = ( $events[ $entry['event_type'] ] ?? 0 ) + 1;

				if ( '' !== $entry['ip_address'] ) {
					$clients[ $entry['ip_address'] ] = true;
				}
			} elseif ( $entry['created_at'] > $before ) {
				++$previous;
			}
		}

		arsort( $events );

		return [
			'total'         => count( $entries ),
			'period'        => $period,
			'previous'      => $previous,
			'events'        => $events,
			'last'          => $entries[0] ?? null,
			'last_verified' => $verified,
			'recent'        => array_slice( $entries, 0, max( 0, $recent ) ),
			'clients'       => count( $clients ),
		];
	}

	/**
	 * Whether an entry passes the filters.
	 *
	 * @param array<string, mixed> $entry
	 * @param array<string, mixed> $filters
	 * @param bool                 $with_event Whether to apply the event filter.
	 */
	private function matches( array $entry, array $filters, bool $with_event = true ) : bool {
		if ( $filters['license_id'] > 0 && $entry['license_id'] !== $filters['license_id'] ) {
			return false;
		}

		if ( $with_event && '' !== $filters['event'] && $entry['event_type'] !== $filters['event'] ) {
			return false;
		}

		if ( '' !== $filters['from'] && $entry['created_at'] < $this->day_start( $filters['from'] ) ) {
			return false;
		}

		if ( '' !== $filters['to'] && $entry['created_at'] >= $this->day_start( $filters['to'] ) + 86400 ) {
			return false;
		}

		if ( '' !== $filters['search'] ) {
			$haystack = implode( "\n", [ $entry['website'], $entry['ip_address'], $entry['user_agent'], $entry['comment'], self::event_label( $entry['event_type'] ) ] );

			if ( false === mb_stripos( $haystack, $filters['search'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Sort entries in place; ties keep the newest first.
	 *
	 * @param array<int, array<string, mixed>> $entries
	 */
	private function sort( array &$entries, string $orderby, string $order ) : void {
		$direction = 'asc' === $order ? 1 : -1;

		usort(
			$entries,
			static function ( array $a, array $b ) use ( $orderby, $direction ) : int {
				$x = $a[ $orderby ];
				$y = $b[ $orderby ];

				// Entries without a value go last, whatever the direction.
				if ( ( null === $x || '' === $x ) !== ( null === $y || '' === $y ) ) {
					return ( null === $x || '' === $x ) ? 1 : -1;
				}

				$result = is_string( $x ) && is_string( $y ) ? strnatcasecmp( $x, $y ) : $x <=> $y;

				return 0 !== $result ? $result * $direction : $b['created_at'] <=> $a['created_at'];
			}
		);
	}

	/**
	 * The start of a day (Y-m-d) in the filter timezone, as a timestamp.
	 */
	private function day_start( string $day ) : int {
		return ( new DateTimeImmutable( $day . ' 00:00:00', $this->timezone ?? new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	/**
	 * A stored entry with every field typed; empty markers become ''.
	 *
	 * @param array<string, mixed> $log
	 * @return array{license_id: int, event_type: string, ip_address: string, user_agent: string, website: string, comment: string, duration: float|null, created_at: int}
	 */
	private static function normalize( array $log ) : array {
		$text = static function ( mixed $value ) : string {
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';

			return in_array( $value, self::EMPTY_VALUES, true ) ? '' : $value;
		};

		return [
			'license_id' => is_numeric( $log['license_id'] ?? null ) ? (int) $log['license_id'] : 0,
			'event_type' => '' !== $text( $log['event_type'] ?? '' ) ? $text( $log['event_type'] ) : 'activation',
			'ip_address' => $text( $log['ip_address'] ?? '' ),
			'user_agent' => $text( $log['user_agent'] ?? '' ),
			'website'    => $text( $log['website'] ?? '' ),
			'comment'    => $text( $log['comment'] ?? '' ),
			'duration'   => is_numeric( $log['duration'] ?? null ) ? (float) $log['duration'] : null,
			'created_at' => is_numeric( $log['created_at'] ?? null ) ? (int) $log['created_at'] : 0,
		];
	}
}
