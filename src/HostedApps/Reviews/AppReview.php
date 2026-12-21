<?php
/**
 * App review class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Reviews
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Reviews;

use DateTimeImmutable;
use DateTimeZone;

/**
 * One reviewer's rating and review of a hosted app, with the owner's
 * optional official reply (app_reviews table, AppReviewsSchema).
 *
 * Immutable: AppReviewService records every change. A reviewer has at
 * most one review per app; signed-in reviewers are identified by user_id
 * and guests by the hash of their email (author_email_hash), so the email
 * itself is never stored.
 */
final class AppReview {

	public const STATUS_APPROVED = 'approved';
	public const STATUS_PENDING  = 'pending';
	public const STATUS_REJECTED = 'rejected';

	/**
	 * Every status.
	 *
	 * @var list<string>
	 */
	public const STATUSES = [ self::STATUS_APPROVED, self::STATUS_PENDING, self::STATUS_REJECTED ];

	/**
	 * The lowest and highest rating a review can carry.
	 */
	public const MIN_RATING = 1;
	public const MAX_RATING = 5;

	/**
	 * @param int                    $id                0 until stored.
	 * @param string                 $app_type
	 * @param int                    $app_id
	 * @param int|null               $user_id           The signed-in reviewer; null for a guest.
	 * @param string                 $author_name       The name shown with the review.
	 * @param string                 $author_email_hash HMAC-SHA256 of a guest's email; "" for signed-in reviewers.
	 * @param int                    $rating            1 to 5 stars.
	 * @param string                 $title             Optional title.
	 * @param string                 $content           Optional review body.
	 * @param string                 $status            One of STATUSES.
	 * @param string                 $owner_reply       The owner's official reply; "" without one.
	 * @param DateTimeImmutable|null $owner_reply_at    When the reply was last written.
	 * @param DateTimeImmutable      $created_at
	 * @param DateTimeImmutable|null $updated_at        When the review was last changed.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $app_type,
		public readonly int $app_id,
		public readonly ?int $user_id,
		public readonly string $author_name,
		public readonly string $author_email_hash,
		public readonly int $rating,
		public readonly string $title,
		public readonly string $content,
		public readonly string $status,
		public readonly string $owner_reply = '',
		public readonly ?DateTimeImmutable $owner_reply_at = null,
		public readonly ?DateTimeImmutable $created_at = null,
		public readonly ?DateTimeImmutable $updated_at = null
	) {}

	/**
	 * Every status as people read it, for the dashboards.
	 *
	 * @return array<string, string>
	 */
	public static function status_labels() : array {
		return [
			self::STATUS_APPROVED => smliser__( 'Published' ),
			self::STATUS_PENDING  => smliser__( 'Pending approval' ),
			self::STATUS_REJECTED => smliser__( 'Rejected' ),
		];
	}

	/**
	 * Whether the review was written by a signed-in user.
	 */
	public function is_by_user() : bool {
		return null !== $this->user_id;
	}

	/**
	 * Whether the review was written by a guest (identified by email hash).
	 */
	public function is_by_guest() : bool {
		return null === $this->user_id;
	}

	/**
	 * Whether the review counts towards the app's rating figures.
	 */
	public function is_approved() : bool {
		return self::STATUS_APPROVED === $this->status;
	}

	/**
	 * Whether the review waits for moderation.
	 */
	public function is_pending() : bool {
		return self::STATUS_PENDING === $this->status;
	}

	/**
	 * Whether the owner has replied to it.
	 */
	public function has_reply() : bool {
		return '' !== $this->owner_reply;
	}

	/**
	 * The same review with its stored ID.
	 *
	 * @param int $id
	 * @return self
	 */
	public function with_id( int $id ) : self {
		return new self(
			$id, $this->app_type, $this->app_id, $this->user_id, $this->author_name, $this->author_email_hash,
			$this->rating, $this->title, $this->content, $this->status, $this->owner_reply, $this->owner_reply_at,
			$this->created_at, $this->updated_at
		);
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) : self {
		$utc  = new DateTimeZone( 'UTC' );
		$date = static fn ( mixed $value ) : ?DateTimeImmutable => is_string( $value ) && '' !== $value ? new DateTimeImmutable( $value, $utc ) : null;
		$status = (string) ( $row['status'] ?? self::STATUS_PENDING );
		$rating = (int) ( $row['rating'] ?? 0 );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['app_type'] ?? '' ),
			(int) ( $row['app_id'] ?? 0 ),
			isset( $row['user_id'] ) && null !== $row['user_id'] ? (int) $row['user_id'] : null,
			(string) ( $row['author_name'] ?? '' ),
			(string) ( $row['author_email_hash'] ?? '' ),
			$rating >= self::MIN_RATING && $rating <= self::MAX_RATING ? $rating : self::MIN_RATING,
			(string) ( $row['title'] ?? '' ),
			(string) ( $row['content'] ?? '' ),
			in_array( $status, self::STATUSES, true ) ? $status : self::STATUS_REJECTED,
			(string) ( $row['owner_reply'] ?? '' ),
			$date( $row['owner_reply_at'] ?? null ),
			$date( $row['created_at'] ?? null ),
			$date( $row['updated_at'] ?? null )
		);
	}
}
