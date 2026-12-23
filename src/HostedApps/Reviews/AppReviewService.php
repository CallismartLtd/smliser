<?php
/**
 * App review service class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Reviews
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Reviews;

use Callismart\DBPrism\Query\QueryIntents\SelectionIntent;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\Utils\SanitizeAwareTrait;

/**
 * Ratings and reviews of hosted apps: submitting them, listing them, and
 * keeping an app's rating figures (its meta "ratings" and "num_ratings",
 * which the REST contract reports as rating, ratings and num_ratings) in
 * step with its approved reviews.
 *
 * Who may review: every signed-in user, and guests when the site allows
 * guest reviews (Settings::ALLOW_GUEST_REVIEWS). A reviewer has at most
 * one review per app: signed-in reviewers are identified by their user
 * ID, guests by the HMAC-SHA256 of their email address, keyed with the
 * app's secret (the email itself is never stored). Submitting again
 * replaces the reviewer's review.
 *
 * New reviews are published at once, or held for moderation
 * (Settings::REVIEW_MODERATION) until an administrator approves them.
 * Only approved reviews count towards the app's figures and are shown
 * publicly; owners and administrators see every review of their apps.
 */
final class AppReviewService extends DataStore {
	use SanitizeAwareTrait;

	/**
	 * The app meta keys the approved-review figures are kept in, as the
	 * REST contract reads them (AbstractHostedApp::get_ratings(),
	 * get_num_ratings(), get_average_rating()).
	 */
	public const NUM_RATINGS_META_KEY = 'num_ratings';
	public const RATINGS_META_KEY     = 'ratings';

	/**
	 * Reviews shown per page on public listings.
	 */
	public const PER_PAGE = 10;

	/**
	 * Reviews the dashboards list for an app.
	 */
	public const DASHBOARD_LIMIT = 20;

	/**
	 * Page sizes offered on the admin reviews page.
	 */
	public const ADMIN_LIMITS = [ 10, 20, 50, 100 ];

	/**
	 * Page size on the admin reviews page when none (or an unknown one) is asked for.
	 */
	public const ADMIN_DEFAULT_LIMIT = 20;

	/**
	 * Length limits of a review's fields.
	 */
	public const NAME_MAX    = 100;
	public const TITLE_MAX   = 200;
	public const CONTENT_MAX = 5000;

	/**
	 * Submissions allowed per reviewer per app per hour, so one person or
	 * script cannot churn the table. Counted in the cache only.
	 */
	public const RATE_WINDOW = 3600;
	public const RATE_LIMIT  = 10;

	/**
	 * Date format of the table's DATETIME columns (UTC).
	 */
	private const DATE_FORMAT = 'Y-m-d H:i:s';

	/**
	 * @param Settings $settings Site settings: guest reviews and moderation.
	 */
	public function __construct( private Settings $settings ) {}

	/*
	|-----------
	| SETTINGS
	|-----------
	*/

	/**
	 * Whether guests (people without an account) may review apps.
	 */
	public function guest_reviews_allowed() : bool {
		return $this->is_on( Settings::ALLOW_GUEST_REVIEWS );
	}

	/**
	 * Whether new and changed reviews wait for an administrator.
	 */
	public function moderation_required() : bool {
		return $this->is_on( Settings::REVIEW_MODERATION );
	}

	/**
	 * Whether a setting holds a truthy value.
	 *
	 * @param string $key
	 * @return bool
	 */
	private function is_on( string $key ) : bool {
		return in_array( strtolower( (string) $this->settings->get( $key, '0' ) ), [ '1', 'true', 'yes', 'on' ], true );
	}

	/*
	|-------------
	| SUBMITTING
	|-------------
	*/

	/**
	 * A reviewer's new review, or the replacement of their review of an app.
	 *
	 * $data carries: rating (1-5, required), title and content (optional),
	 * and for guests author_name and author_email (both required). A
	 * signed-in reviewer is recorded under their user ID and their
	 * display name; a guest under the hash of their email, with the name
	 * they typed.
	 *
	 * @param AbstractHostedApp    $app     The app being reviewed.
	 * @param array<string, mixed> $data    The submitted review.
	 * @param int|null             $user_id The signed-in reviewer's ID; null for a guest.
	 * @param string               $user_name The signed-in reviewer's display name.
	 * @return AppReview The stored review, pending when moderation is on.
	 * @throws RequestException 400 on invalid input, 403 when guests may not review, 429 when rate limited.
	 */
	public function submit( AbstractHostedApp $app, array $data, ?int $user_id, string $user_name = '' ) : AppReview {
		$rating = self::sanitize_int( $data['rating'] ?? 0 );

		if ( $rating < AppReview::MIN_RATING || $rating > AppReview::MAX_RATING ) {
			throw new RequestException( 'invalid_input', smliser__( 'Choose a rating between 1 and 5 stars.' ), [ 'status' => 400 ] );
		}

		$title   = mb_substr( self::sanitize_text( $data['title'] ?? '' ), 0, self::TITLE_MAX );
		// The review body allows minimal HTML (bold, italic, ...); it is sanitized
		// on submission and the stored value is printed as-is on display.
		$content = mb_substr( \sanitize_editor( $data['content'] ?? '' ), 0, self::CONTENT_MAX );
		$now     = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$by_user = null !== $user_id && $user_id > 0;

		if ( $by_user ) {
			$name  = '' !== $user_name ? mb_substr( self::sanitize_text( $user_name ), 0, self::NAME_MAX ) : smliser__( 'A user' );
			$email = '';
		} else {
			if ( ! $this->guest_reviews_allowed() ) {
				throw new RequestException( 'unauthorized_scope', smliser__( 'Only signed-in users can review this app.' ), [ 'status' => 403 ] );
			}

			$name = mb_substr( self::sanitize_text( $data['author_name'] ?? '' ), 0, self::NAME_MAX );

			if ( '' === $name ) {
				throw new RequestException( 'invalid_input', smliser__( 'Please enter your name.' ), [ 'status' => 400 ] );
			}

			$email = trim( (string) self::sanitize_email( (string) ( $data['author_email'] ?? '' ) ) );

			if ( ! is_email( $email ) ) {
				throw new RequestException( 'invalid_input', smliser__( 'Please enter a valid email address.' ), [ 'status' => 400 ] );
			}
		}

		$this->assert_under_rate_limit( $app->get_id(), $by_user ? 'user:' . $user_id : $this->email_hash( $email ) );

		$status = $this->moderation_required() ? AppReview::STATUS_PENDING : AppReview::STATUS_APPROVED;
		$hash   = '' !== $email ? $this->email_hash( $email ) : '';

		$existing = $by_user
			? $this->find_by_user( $app->get_id(), (int) $user_id )
			: ( '' !== $hash ? $this->find_by_email_hash( $app->get_id(), $hash ) : null );

		if ( null !== $existing ) {
			return $this->update_review( $existing, $name, $rating, $title, $content, $status, $now );
		}

		return $this->insert_review( $app, $name, $hash, $by_user ? (int) $user_id : null, $rating, $title, $content, $status, $now );
	}

	/**
	 * Insert a new review and refresh the app's figures.
	 *
	 * @param AbstractHostedApp $app
	 * @param string            $name
	 * @param string            $email_hash "" for a signed-in reviewer.
	 * @param int|null          $user_id
	 * @param int               $rating
	 * @param string            $title
	 * @param string            $content
	 * @param string            $status
	 * @param DateTimeImmutable $now
	 * @return AppReview
	 * @throws RequestException 500 when the row could not be stored.
	 */
	private function insert_review( AbstractHostedApp $app, string $name, string $email_hash, ?int $user_id, int $rating, string $title, string $content, string $status, DateTimeImmutable $now ) : AppReview {
		$row = [
			'app_type'          => $app->get_type(),
			'app_id'            => $app->get_id(),
			'user_id'           => $user_id,
			'author_name'       => $name,
			'author_email_hash' => '' !== $email_hash ? $email_hash : null,
			'rating'            => $rating,
			'title'             => $title,
			'content'           => $content,
			'status'            => $status,
			'created_at'        => $now->format( self::DATE_FORMAT ),
		];

		$id = static::$DB->insert( TableName::APP_REVIEWS->table(), $row );

		if ( false === $id || (int) $id < 1 ) {
			throw new RequestException( 'internal_server_error', smliser__( 'Your review could not be saved. Please try again.' ), [ 'status' => 500 ] );
		}

		$this->recalculate( $app );

		return AppReview::from_row( $row + [ 'id' => (int) $id ] );
	}

	/**
	 * Replace a reviewer's existing review, refreshing the app's figures
	 * when its approved state or its rating changed. The owner's reply
	 * survives the replacement.
	 *
	 * @param AppReview         $existing
	 * @param string            $name
	 * @param int               $rating
	 * @param string            $title
	 * @param string            $content
	 * @param string            $status
	 * @param DateTimeImmutable $now
	 * @return AppReview
	 * @throws RequestException 500 when the row could not be stored.
	 */
	private function update_review( AppReview $existing, string $name, int $rating, string $title, string $content, string $status, DateTimeImmutable $now ) : AppReview {
		$was_approved = $existing->is_approved();
		$now_approved = AppReview::STATUS_APPROVED === $status;

		$updated = static::$DB->update(
			TableName::APP_REVIEWS->table(),
			[
				'author_name' => $name,
				'rating'      => $rating,
				'title'       => $title,
				'content'     => $content,
				'status'      => $status,
				'updated_at'  => $now->format( self::DATE_FORMAT ),
			],
			[ 'id' => $existing->id ]
		);

		if ( false === $updated ) {
			throw new RequestException( 'internal_server_error', smliser__( 'Your review could not be saved. Please try again.' ), [ 'status' => 500 ] );
		}

		if ( $existing->rating !== $rating || $was_approved !== $now_approved ) {
			$this->recalculate_for( $existing->app_type, $existing->app_id );
		}

		return AppReview::from_row(
			[
				'id'                => $existing->id,
				'app_type'          => $existing->app_type,
				'app_id'            => $existing->app_id,
				'user_id'           => $existing->user_id,
				'author_name'       => $name,
				'author_email_hash' => $existing->author_email_hash,
				'rating'            => $rating,
				'title'             => $title,
				'content'           => $content,
				'status'            => $status,
				'owner_reply'       => $existing->owner_reply,
				'owner_reply_at'    => $existing->owner_reply_at?->format( self::DATE_FORMAT ),
				'created_at'        => $existing->created_at?->format( self::DATE_FORMAT ),
				'updated_at'        => $now->format( self::DATE_FORMAT ),
			]
		);
	}

	/**
	 * The review a signed-in user wrote for an app; null when none.
	 */
	public function find_by_user( int $app_id, int $user_id ) : ?AppReview {
		if ( $app_id <= 0 || $user_id <= 0 ) {
			return null;
		}

		return $this->first( static::query()->select()->from( TableName::APP_REVIEWS->table() )->where( 'app_id', '=', $app_id )->where( 'user_id', '=', $user_id ) );
	}

	/**
	 * The review a guest wrote for an app under an email hash; null when none.
	 */
	public function find_by_email_hash( int $app_id, string $email_hash ) : ?AppReview {
		if ( $app_id <= 0 || '' === $email_hash ) {
			return null;
		}

		return $this->first( static::query()->select()->from( TableName::APP_REVIEWS->table() )->where( 'app_id', '=', $app_id )->where( 'author_email_hash', '=', $email_hash ) );
	}

	/**
	 * Find a review by its ID; null when it does not exist.
	 */
	public function find( int $id ) : ?AppReview {
		return $id > 0 ? $this->first( static::query()->select()->from( TableName::APP_REVIEWS->table() )->where( 'id', '=', $id ) ) : null;
	}

	/*
	|----------
	| LISTING
	|----------
	*/

	/**
	 * One page of an app's approved reviews, newest first.
	 *
	 * @param int $app_id
	 * @param int $page
	 * @param int $limit
	 * @return array{items: list<AppReview>, total: int, page: int, total_pages: int}
	 */
	public function approved_for_app( int $app_id, int $page = 1, int $limit = self::PER_PAGE ) : array {
		return $this->paginate( $app_id, AppReview::STATUS_APPROVED, $page, $limit );
	}

	/**
	 * One page of an app's reviews of any status, newest first, for its
	 * owner and for administrators.
	 *
	 * @param int         $app_id
	 * @param string|null $status One of AppReview::STATUSES, or null for every status.
	 * @param int         $page
	 * @param int         $limit
	 * @return array{items: list<AppReview>, total: int, page: int, total_pages: int}
	 */
	public function reviews_for_app( int $app_id, ?string $status = null, int $page = 1, int $limit = self::DASHBOARD_LIMIT ) : array {
		return $this->paginate( $app_id, $status, $page, $limit );
	}

	/**
	 * The newest reviews of an app, of any status.
	 *
	 * @param int $app_id
	 * @param int $limit
	 * @return list<AppReview>
	 */
	public function recent_for_app( int $app_id, int $limit = self::DASHBOARD_LIMIT ) : array {
		$query = static::query()->select()
			->from( TableName::APP_REVIEWS->table() )
			->where( 'app_id', '=', $app_id )
			->order_by( 'created_at', 'DESC' )
			->order_by( 'id', 'DESC' )
			->limit( max( 1, $limit ) );

		$rows = static::$DB->get_results( $query->build(), $query->get_bindings() );

		return array_map( [ AppReview::class, 'from_row' ], $rows ?: [] );
	}

	/**
	 * Read the admin reviews page filters from query parameters.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return array{status: string, app_type: string, search: string, limit: int, page: int}
	 */
	public static function admin_filters( array $params ) : array {
		$string = static fn ( string $key ) : string => is_scalar( $params[ $key ] ?? null ) ? trim( (string) $params[ $key ] ) : '';
		$status = $string( 'status' );
		$type   = strtolower( $string( 'app_type' ) );
		$limit  = (int) $string( 'limit' );

		return [
			'status'   => in_array( $status, AppReview::STATUSES, true ) ? $status : '',
			'app_type' => 1 === preg_match( '/^[a-z0-9_-]{1,50}$/', $type ) ? $type : '',
			'search'   => mb_substr( $string( 'search' ), 0, 200 ),
			'limit'    => in_array( $limit, self::ADMIN_LIMITS, true ) ? $limit : self::ADMIN_DEFAULT_LIMIT,
			'page'     => max( 1, (int) $string( 'paged' ) ),
		];
	}

	/**
	 * One page of every app's reviews, for the admin reviews page.
	 *
	 * Each item carries the review and what its app is called now; a review
	 * whose app is gone still appears, marked as missing.
	 *
	 * @param array<string, mixed> $filters See admin_filters().
	 * @return array{
	 *     items: list<array{review: AppReview, app_name: string, app_type_label: string, app_missing: bool}>,
	 *     pagination: array{page: int, limit: int, total: int, total_pages: int},
	 *     statuses: array{all: int, approved: int, pending: int, rejected: int},
	 *     app_types: list<string>
	 * }
	 */
	public function admin_query( array $filters ) : array {
		$filters = self::admin_filters( $filters );
		$table   = TableName::APP_REVIEWS->table();

		$counts = $this->apply_admin_filters( static::query()->select( 'status', 'COUNT(*) as total' )->from( $table ), $filters, false )
			->group_by( 'status' );
		$rows   = static::$DB->get_results( $counts->build(), $counts->get_bindings() );

		$statuses = [ 'all' => 0, AppReview::STATUS_APPROVED => 0, AppReview::STATUS_PENDING => 0, AppReview::STATUS_REJECTED => 0 ];

		foreach ( $rows ?: [] as $row ) {
			$status = (string) ( $row['status'] ?? '' );
			$total  = (int) ( $row['total'] ?? 0 );

			if ( array_key_exists( $status, $statuses ) ) {
				$statuses[ $status ] = $total;
			}

			$statuses['all'] += $total;
		}

		$count = $this->apply_admin_filters( static::query()->select( 'COUNT(*)' )->from( $table ), $filters );
		$total = (int) static::$DB->get_var( $count->build(), $count->get_bindings() );
		$pages = max( 1, (int) ceil( $total / $filters['limit'] ) );
		$page  = min( $filters['page'], $pages );
		$items = [];

		if ( $total > 0 ) {
			$data = $this->apply_admin_filters( static::query()->select()->from( $table ), $filters )
				->order_by( 'created_at', 'DESC' )
				->order_by( 'id', 'DESC' )
				->limit( $filters['limit'] )
				->offset( static::$DB->calculate_query_offset( $page, $filters['limit'] ) );

			$reviews = array_map( [ AppReview::class, 'from_row' ], static::$DB->get_results( $data->build(), $data->get_bindings() ) ?: [] );
			$items   = $this->admin_items( $reviews );
		}

		$types     = static::query()->select( 'app_type' )->from( $table )->distinct()->order_by( 'app_type', 'ASC' );
		$type_rows = static::$DB->get_results( $types->build(), $types->get_bindings() );

		return [
			'items'      => $items,
			'pagination' => [
				'page'        => $page,
				'limit'       => $filters['limit'],
				'total'       => $total,
				'total_pages' => $pages,
			],
			'statuses'   => $statuses,
			'app_types'  => array_values( array_filter( array_map( static fn ( array $row ) : string => (string) ( $row['app_type'] ?? '' ), $type_rows ?: [] ) ) ),
		];
	}

	/**
	 * Apply the admin filters shared by the listing and its counts.
	 *
	 * @param SelectionIntent      $query        The selection being built.
	 * @param array<string, mixed> $filters      Normalized filters.
	 * @param bool                 $with_status  Whether the status filter applies.
	 * @return SelectionIntent
	 */
	private function apply_admin_filters( SelectionIntent $query, array $filters, bool $with_status = true ) : SelectionIntent {
		if ( '' !== $filters['app_type'] ) {
			$query->where( 'app_type', '=', $filters['app_type'] );
		}

		if ( '' !== $filters['search'] ) {
			$search = $filters['search'];

			$query->where_group(
				static function ( SelectionIntent $group ) use ( $search ) : void {
					$group->where_contains( 'author_name', $search )
						->or_where_contains( 'title', $search )
						->or_where_contains( 'content', $search );
				}
			);
		}

		if ( $with_status && '' !== $filters['status'] ) {
			$query->where( 'status', '=', $filters['status'] );
		}

		return $query;
	}

	/**
	 * Pair reviews with the name and type label of their app.
	 *
	 * @param list<AppReview> $reviews
	 * @return list<array{review: AppReview, app_name: string, app_type_label: string, app_missing: bool}>
	 */
	private function admin_items( array $reviews ) : array {
		$ids      = [];
		$registry = HostedAppsRegistry::instance();

		foreach ( $reviews as $review ) {
			$ids[ $review->app_id ] = true;
		}

		$names = [];

		if ( [] !== $ids ) {
			$apps = static::query()->select( 'id', 'app_type', 'name' )
				->from( TableName::APPS->table() )
				->where_in( 'id', array_keys( $ids ) );

			foreach ( static::$DB->get_results( $apps->build(), $apps->get_bindings() ) ?: [] as $row ) {
				$names[ (string) $row['app_type'] . ':' . (string) $row['id'] ] = (string) ( $row['name'] ?? '' );
			}
		}

		$items = [];

		foreach ( $reviews as $review ) {
			$key     = $review->app_type . ':' . $review->app_id;
			$missing = ! array_key_exists( $key, $names );
			$type    = $registry->get_app_type_label( $review->app_type );

			$items[] = [
				'review'         => $review,
				'app_name'       => $missing ? '' : $names[ $key ],
				'app_type_label' => '' !== $type ? $type : $review->app_type,
				'app_missing'    => $missing,
			];
		}

		return $items;
	}

	/**
	 * Run a paginated listing of an app's reviews.
	 *
	 * @param int         $app_id
	 * @param string|null $status One of AppReview::STATUSES, or null for every status.
	 * @param int         $page
	 * @param int         $limit
	 * @return array{items: list<AppReview>, total: int, page: int, total_pages: int}
	 */
	private function paginate( int $app_id, ?string $status, int $page, int $limit ) : array {
		$page  = max( 1, $page );
		$limit = min( 100, max( 1, $limit ) );

		$status = in_array( $status, AppReview::STATUSES, true ) ? $status : null;

		$apply = static function ( SelectionIntent $query ) use ( $app_id, $status ) : SelectionIntent {
			$query->where( 'app_id', '=', $app_id );

			if ( null !== $status ) {
				$query->where( 'status', '=', $status );
			}

			return $query;
		};

		$count = $apply( static::query()->select( 'COUNT(*)' )->from( TableName::APP_REVIEWS->table() ) );
		$total = (int) static::$DB->get_var( $count->build(), $count->get_bindings() );

		if ( 0 === $total ) {
			return [ 'items' => [], 'total' => 0, 'page' => $page, 'total_pages' => 0 ];
		}

		$data = $apply( static::query()->select()->from( TableName::APP_REVIEWS->table() ) )
			->order_by( 'created_at', 'DESC' )
			->order_by( 'id', 'DESC' )
			->limit( $limit )
			->offset( static::$DB->calculate_query_offset( $page, $limit ) );

		$rows = static::$DB->get_results( $data->build(), $data->get_bindings() );

		return [
			'items'       => array_map( [ AppReview::class, 'from_row' ], $rows ?: [] ),
			'total'       => $total,
			'page'        => $page,
			'total_pages' => (int) ceil( $total / $limit ),
		];
	}

	/*
	|--------------
	| MODERATION
	|--------------
	*/

	/**
	 * Approve or reject a review (an administrator's decision), and
	 * refresh the app's figures when its approved state changed.
	 *
	 * @param AppReview $review
	 * @param string    $status AppReview::STATUS_APPROVED or AppReview::STATUS_REJECTED.
	 * @return AppReview|null The review as stored; null for an unknown status.
	 */
	public function set_status( AppReview $review, string $status ) : ?AppReview {
		if ( ! in_array( $status, [ AppReview::STATUS_APPROVED, AppReview::STATUS_REJECTED ], true ) ) {
			return null;
		}

		$changed = $review->is_approved() !== ( AppReview::STATUS_APPROVED === $status );

		$updated = static::$DB->update(
			TableName::APP_REVIEWS->table(),
			[
				'status'     => $status,
				'updated_at' => ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( self::DATE_FORMAT ),
			],
			[ 'id' => $review->id ]
		);

		if ( false === $updated ) {
			return null;
		}

		if ( $changed ) {
			$this->recalculate_for( $review->app_type, $review->app_id );
		}

		return AppReview::from_row(
			[
				'id'                => $review->id,
				'app_type'          => $review->app_type,
				'app_id'            => $review->app_id,
				'user_id'           => $review->user_id,
				'author_name'       => $review->author_name,
				'author_email_hash' => $review->author_email_hash,
				'rating'            => $review->rating,
				'title'             => $review->title,
				'content'           => $review->content,
				'status'            => $status,
				'owner_reply'       => $review->owner_reply,
				'owner_reply_at'    => $review->owner_reply_at?->format( self::DATE_FORMAT ),
				'created_at'        => $review->created_at?->format( self::DATE_FORMAT ),
				'updated_at'        => $review->updated_at?->format( self::DATE_FORMAT ),
			]
		);
	}

	/**
	 * Write or clear the app owner's official reply to a review. An empty
	 * reply clears the existing one.
	 *
	 * @param AppReview $review
	 * @param string    $reply
	 * @return AppReview|null The review as stored; null when it could not be stored.
	 */
	public function reply( AppReview $review, string $reply ) : ?AppReview {
		$reply    = mb_substr( self::sanitize_textarea( $reply ), 0, self::CONTENT_MAX );
		$has_reply = '' !== $reply;

		$updated = static::$DB->update(
			TableName::APP_REVIEWS->table(),
			[
				'owner_reply'    => $has_reply ? $reply : null,
				'owner_reply_at' => $has_reply ? ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( self::DATE_FORMAT ) : null,
				'updated_at'     => ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( self::DATE_FORMAT ),
			],
			[ 'id' => $review->id ]
		);

		if ( false === $updated ) {
			return null;
		}

		return AppReview::from_row(
			[
				'id'                => $review->id,
				'app_type'          => $review->app_type,
				'app_id'            => $review->app_id,
				'user_id'           => $review->user_id,
				'author_name'       => $review->author_name,
				'author_email_hash' => $review->author_email_hash,
				'rating'            => $review->rating,
				'title'             => $review->title,
				'content'           => $review->content,
				'status'            => $review->status,
				'owner_reply'       => $reply,
				'owner_reply_at'    => $has_reply ? gmdate( self::DATE_FORMAT ) : null,
				'created_at'        => $review->created_at?->format( self::DATE_FORMAT ),
				'updated_at'        => gmdate( self::DATE_FORMAT ),
			]
		);
	}

	/**
	 * Delete a review for good and refresh the app's figures.
	 *
	 * @param AppReview $review
	 * @return bool
	 */
	public function delete( AppReview $review ) : bool {
		$deleted = static::$DB->delete( TableName::APP_REVIEWS->table(), [ 'id' => $review->id ] );

		if ( false === $deleted ) {
			return false;
		}

		$this->recalculate_for( $review->app_type, $review->app_id );

		return true;
	}

	/*
	|------------------
	| FIGURES
	|------------------
	*/

	/**
	 * Refresh an app's rating figures by its type and ID.
	 *
	 * Resolves the app from the apps table without loading its files, so a
	 * review can always be moderated even when its app's storage is missing
	 * or its type is no longer registered (nothing is refreshed then).
	 *
	 * @param string $app_type
	 * @param int    $app_id
	 * @return void
	 */
	public function recalculate_for( string $app_type, int $app_id ) : void {
		if ( $app_id <= 0 || '' === $app_type ) {
			return;
		}

		$registry = HostedAppsRegistry::instance();
		$type     = $registry->normalize_app_type( $app_type );
		$class    = $registry->get_app_type_class( $type );

		if ( ! $class || ! class_exists( $class ) || ! is_subclass_of( $class, AbstractHostedApp::class ) ) {
			return;
		}

		$query = static::query()->select()->from( TableName::APPS->table() )
			->where( 'id', '=', $app_id )
			->where( 'app_type', '=', $type )
			->limit( 1 );
		$row   = static::$DB->get_row( $query->build(), $query->get_bindings() );

		if ( ! $row ) {
			return;
		}

		/** @var AbstractHostedApp $app */
		$app = $class::from_array_minimal( (array) $row );

		$this->recalculate( $app );
	}

	/**
	 * The rating figures of an app's approved reviews, kept in the app's
	 * meta so the REST contract and the listings report them without
	 * counting reviews on every request.
	 *
	 * @param AbstractHostedApp $app
	 * @return void
	 */
	public function recalculate( AbstractHostedApp $app ) : void {
		if ( $app->get_id() <= 0 ) {
			return;
		}

		$query = static::query()->select( 'rating', 'COUNT(*) as total' )
			->from( TableName::APP_REVIEWS->table() )
			->where( 'app_id', '=', $app->get_id() )
			->where( 'status', '=', AppReview::STATUS_APPROVED )
			->group_by( 'rating' );

		$rows    = static::$DB->get_results( $query->build(), $query->get_bindings() );
		$ratings = [ '5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0 ];
		$total   = 0;

		foreach ( $rows ?: [] as $row ) {
			$rating = (int) $row['rating'];

			if ( $rating >= AppReview::MIN_RATING && $rating <= AppReview::MAX_RATING ) {
				$ratings[ (string) $rating ] += (int) $row['total'];
				$total += (int) $row['total'];
			}
		}

		$app->update_meta( self::RATINGS_META_KEY, $ratings );
		$app->update_meta( self::NUM_RATINGS_META_KEY, $total );

		// The cached app (and every listing holding it) still carries the
		// old figures: drop the data group so the next read counts again.
		static::cache_invalidate();
	}

	/**
	 * An app's review figures for its dashboards and analytics: the
	 * approved reviews' total, average and per-star breakdown, plus how
	 * many wait for moderation and how many carry an owner reply.
	 *
	 * @param int $app_id
	 * @return array{
	 *     total: int, average: float, ratings: array{5: int, 4: int, 3: int, 2: int, 1: int},
	 *     pending: int, replied: int
	 * }
	 */
	public function summary( int $app_id ) : array {
		$ratings = [ 5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0 ];
		$total   = 0;
		$sum     = 0;

		$query = static::query()->select( 'rating', 'COUNT(*) as total' )
			->from( TableName::APP_REVIEWS->table() )
			->where( 'app_id', '=', $app_id )
			->where( 'status', '=', AppReview::STATUS_APPROVED )
			->group_by( 'rating' );

		$rows = static::$DB->get_results( $query->build(), $query->get_bindings() );

		foreach ( $rows ?: [] as $row ) {
			$rating = (int) $row['rating'];
			$count  = (int) $row['total'];

			if ( $rating >= AppReview::MIN_RATING && $rating <= AppReview::MAX_RATING ) {
				$ratings[ $rating ] += $count;
				$total += $count;
				$sum += $rating * $count;
			}
		}

		$pending = static::query()->select( 'COUNT(*)' )
			->from( TableName::APP_REVIEWS->table() )
			->where( 'app_id', '=', $app_id )
			->where( 'status', '=', AppReview::STATUS_PENDING );

		$replied = static::query()->select( 'COUNT(*)' )
			->from( TableName::APP_REVIEWS->table() )
			->where( 'app_id', '=', $app_id )
			->where( 'owner_reply', '!=', '' );

		return [
			'total'   => $total,
			'average' => $total > 0 ? round( $sum / $total, 2 ) : 0.0,
			'ratings' => $ratings,
			'pending' => (int) static::$DB->get_var( $pending->build(), $pending->get_bindings() ),
			'replied' => (int) static::$DB->get_var( $replied->build(), $replied->get_bindings() ),
		];
	}

	/*
	|----------------------
	| GUESTS AND RATE LIMIT
	|----------------------
	*/

	/**
	 * The keyed hash a guest's email is identified by: HMAC-SHA256 with
	 * the app's secret, so the address itself is never stored and cannot
	 * be recovered from the table.
	 */
	public function email_hash( string $email ) : string {
		return hash_hmac( 'sha256', strtolower( trim( $email ) ), SMLISER_SECRET );
	}

	/**
	 * Refuse a submission when the reviewer already made too many within
	 * the rate window. Counted in the cache only; nothing is stored when
	 * the cache does not persist between requests.
	 *
	 * @param int    $app_id
	 * @param string $subject The reviewer's identity: "user:<id>" or an email hash.
	 * @return void
	 * @throws RequestException 429 when the reviewer is over the limit.
	 */
	private function assert_under_rate_limit( int $app_id, string $subject ) : void {
		try {
			static::ensure_cache();
		} catch ( RuntimeException ) {
			// No cache: nothing is counted and nothing is refused.
			return;
		}

		$group = static::$cache->group( 'review_rate' );
		$key   = sprintf( '%d:%s', $app_id, hash( 'sha256', $subject ) );

		$count = $group->get( $key );
		$count = is_numeric( $count ) ? (int) $count : 0;

		if ( $count >= self::RATE_LIMIT ) {
			throw new RequestException( 'too_many_requests', smliser__( 'You have submitted too many reviews. Please try again later.' ), [ 'status' => 429 ] );
		}

		$group->set( $key, $count + 1, self::RATE_WINDOW );
	}

	/*
	|-------------
	| INTERNAL
	|-------------
	*/

	/**
	 * The first row of a selection as a review; null when there is none.
	 *
	 * @param SelectionIntent $query
	 * @return AppReview|null
	 */
	private function first( SelectionIntent $query ) : ?AppReview {
		$row = static::$DB->get_row( $query->limit( 1 )->build(), $query->get_bindings() );

		return null === $row ? null : AppReview::from_row( $row );
	}
}
