<?php
/**
 * App transfer class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Transfers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Transfers;

use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Security\Owner;

/**
 * An offer to move an app from its owner to another person or organization.
 *
 * The recipient is a subject (to_type: Owner::TYPE_INDIVIDUAL with a user
 * ID, or Owner::TYPE_ORGANIZATION with an organization ID), because a
 * person who has never owned an app has no owner record yet. Only the
 * hash of the emailed token is kept.
 *
 * Immutable: AppTransferRepository::resolve() records the outcome.
 */
final class AppTransfer {

	public const STATUS_PENDING   = 'pending';
	public const STATUS_ACCEPTED  = 'accepted';
	public const STATUS_DECLINED  = 'declined';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_EXPIRED   = 'expired';

	/**
	 * Every status.
	 *
	 * @var list<string>
	 */
	public const STATUSES = [ self::STATUS_PENDING, self::STATUS_ACCEPTED, self::STATUS_DECLINED, self::STATUS_CANCELLED, self::STATUS_EXPIRED ];

	/**
	 * @param int                    $id            0 until stored.
	 * @param string                 $app_type
	 * @param int                    $app_id
	 * @param int                    $from_owner_id The owner record that offers the app.
	 * @param string                 $to_type       Owner::TYPE_INDIVIDUAL or Owner::TYPE_ORGANIZATION.
	 * @param int                    $to_subject_id The user's or the organization's ID.
	 * @param int                    $requested_by  The user who made the offer.
	 * @param string                 $token_hash    SHA-256 hash of the emailed token.
	 * @param string                 $status        One of STATUSES.
	 * @param DateTimeImmutable      $created_at
	 * @param DateTimeImmutable      $expires_at
	 * @param DateTimeImmutable|null $resolved_at
	 * @param int                    $resolved_by   The user who answered; 0 for none (expired).
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $app_type,
		public readonly int $app_id,
		public readonly int $from_owner_id,
		public readonly string $to_type,
		public readonly int $to_subject_id,
		public readonly int $requested_by,
		public readonly string $token_hash,
		public readonly string $status,
		public readonly DateTimeImmutable $created_at,
		public readonly DateTimeImmutable $expires_at,
		public readonly ?DateTimeImmutable $resolved_at = null,
		public readonly int $resolved_by = 0
	) {}

	/**
	 * Whether it waits for an answer and has not expired.
	 *
	 * @param DateTimeImmutable $now
	 * @return bool
	 */
	public function is_open( DateTimeImmutable $now ) : bool {
		return self::STATUS_PENDING === $this->status && $this->expires_at > $now;
	}

	/**
	 * Whether it is still marked pending although its time is up.
	 *
	 * @param DateTimeImmutable $now
	 * @return bool
	 */
	public function is_overdue( DateTimeImmutable $now ) : bool {
		return self::STATUS_PENDING === $this->status && $this->expires_at <= $now;
	}

	/**
	 * Whether the recipient is a person.
	 *
	 * @return bool
	 */
	public function is_for_individual() : bool {
		return Owner::TYPE_INDIVIDUAL === $this->to_type;
	}

	/**
	 * The same offer with an outcome.
	 *
	 * @param string            $status
	 * @param int               $by
	 * @param DateTimeImmutable $at
	 * @return self
	 */
	public function with_outcome( string $status, int $by, DateTimeImmutable $at ) : self {
		return new self(
			$this->id, $this->app_type, $this->app_id, $this->from_owner_id, $this->to_type, $this->to_subject_id,
			$this->requested_by, $this->token_hash, $status, $this->created_at, $this->expires_at, $at, $by
		);
	}

	/**
	 * The same offer with its stored ID.
	 *
	 * @param int $id
	 * @return self
	 */
	public function with_id( int $id ) : self {
		return new self(
			$id, $this->app_type, $this->app_id, $this->from_owner_id, $this->to_type, $this->to_subject_id,
			$this->requested_by, $this->token_hash, $this->status, $this->created_at, $this->expires_at, $this->resolved_at, $this->resolved_by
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

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['app_type'] ?? '' ),
			(int) ( $row['app_id'] ?? 0 ),
			(int) ( $row['from_owner_id'] ?? 0 ),
			(string) ( $row['to_type'] ?? '' ),
			(int) ( $row['to_subject_id'] ?? 0 ),
			(int) ( $row['requested_by'] ?? 0 ),
			(string) ( $row['token_hash'] ?? '' ),
			in_array( $status, self::STATUSES, true ) ? $status : self::STATUS_CANCELLED,
			$date( $row['created_at'] ?? null ) ?? new DateTimeImmutable( '@0' ),
			$date( $row['expires_at'] ?? null ) ?? new DateTimeImmutable( '@0' ),
			$date( $row['resolved_at'] ?? null ),
			(int) ( $row['resolved_by'] ?? 0 )
		);
	}
}
