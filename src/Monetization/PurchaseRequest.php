<?php
/**
 * PurchaseRequest class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Monetization;

use Callismart\DBPrism\Database;
use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Utils\DatePropertyAwareTrait;
use SmartLicenseServer\Utils\SanitizeAwareTrait;

/**
 * The shared purchase record. PurchaseRequest remains the compatibility
 * model used by the manual-payment review workflow.
 *
 * The request carries the receipt and the price the buyer was shown. It is
 * pending until an admin approves it, which issues the license, or rejects
 * it with a reason. A rejected request can still be approved later; an
 * approved one is final. A request is never edited by the buyer after
 * submission.
 */
class PurchaseRequest extends DataStore {
	use SanitizeAwareTrait, DatePropertyAwareTrait;

	public const STATUS_PENDING  = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_STARTED  = 'started';
	public const STATUS_PROCESSING = 'processing';
	public const STATUS_FULFILLED = 'fulfilled';
	public const STATUS_FAILED   = 'failed';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_EXPIRED  = 'expired';
	public const STATUS_REFUNDED = 'refunded';

	protected int $id = 0;

	protected string $checkout_id = '';

	protected int $legacy_request_id = 0;

	protected string $purchase_method = 'manual';

	protected string $provider_id = 'local';

	protected string $provider_reference = '';

	protected int $tier_id = 0;

	protected int $app_id = 0;

	protected string $app_name = '';

	protected string $tier_name = '';

	protected string $price = '';

	protected ?int $amount_minor = null;

	protected string $currency = '';

	protected string $buyer_name = '';

	protected string $buyer_email = '';

	protected int $user_id = 0;

	protected bool $create_account = false;

	protected string $payment_reference = '';

	protected string $note = '';

	protected string $receipt_file = '';

	protected string $receipt_name = '';

	protected string $receipt_mime = '';

	protected string $ip_address = '';

	protected string $status = self::STATUS_PENDING;

	protected string $review_note = '';

	protected int $reviewed_by = 0;

	protected ?DateTimeImmutable $reviewed_at = null;

	protected int $license_id = 0;

	protected ?DateTimeImmutable $created_at = null;

	protected ?DateTimeImmutable $updated_at = null;

	/*
	|---------
	| SETTERS
	|---------
	*/

	/**
	 * @param int $tier_id The pricing tier bought.
	 * @return static
	 */
	public function set_tier_id( $tier_id ) : static {
		$this->tier_id = max( 0, (int) $tier_id );
		return $this;
	}

	/**
	 * Counts of all purchases by their payment method.
	 *
	 * @return array{manual:int,provider:int}
	 */
	public static function count_by_method() : array {
		$sql    = static::query()->select( 'purchase_method', 'COUNT(*) as total' )->from( TableName::PURCHASES->table() )->group_by( 'purchase_method' );
		$counts = [ 'manual' => 0, 'provider' => 0 ];

		foreach ( static::$DB->get_results( $sql->build(), $sql->get_bindings() ) as $row ) {
			if ( isset( $counts[ $row['purchase_method'] ?? '' ] ) ) {
				$counts[ $row['purchase_method'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	public function set_checkout_id( string $checkout_id ) : static {
		$this->checkout_id = static::sanitize_text( $checkout_id );
		return $this;
	}

	public function set_legacy_request_id( int $id ) : static {
		$this->legacy_request_id = max( 0, $id );
		return $this;
	}

	public function set_purchase_method( string $method ) : static {
		$this->purchase_method = 'manual' === $method ? 'manual' : 'provider';
		return $this;
	}

	public function set_provider_id( string $provider_id ) : static {
		$this->provider_id = static::sanitize_text( $provider_id );
		return $this;
	}

	public function set_provider_reference( string $reference ) : static {
		$this->provider_reference = static::sanitize_text( $reference );
		return $this;
	}

	public function set_app( int $id, string $name ) : static {
		$this->app_id   = max( 0, $id );
		$this->app_name = static::sanitize_text( $name );
		return $this;
	}

	public function set_tier_name( string $name ) : static {
		$this->tier_name = static::sanitize_text( $name );
		return $this;
	}

	public function set_amount( ?int $amount_minor, string $currency = '' ) : static {
		$this->amount_minor = null === $amount_minor ? null : max( 0, $amount_minor );
		$this->currency     = strtoupper( substr( static::sanitize_text( $currency ), 0, 3 ) );
		return $this;
	}

	public function set_purchase_status( string $status ) : static {
		$this->status = static::sanitize_text( $status );
		return $this;
	}

	public function set_license_id( int $license_id ) : static {
		$this->license_id = max( 0, $license_id );
		return $this;
	}

	/**
	 * @param string $price The price the buyer was shown.
	 * @return static
	 */
	public function set_price( $price ) : static {
		$this->price = static::sanitize_text( (string) $price );
		return $this;
	}

	/**
	 * @param string $name The buyer's name.
	 * @return static
	 */
	public function set_buyer_name( $name ) : static {
		$this->buyer_name = static::sanitize_text( (string) $name );
		return $this;
	}

	/**
	 * @param string $email The buyer's email address; stored lowercase.
	 * @return static
	 */
	public function set_buyer_email( $email ) : static {
		$this->buyer_email = strtolower( trim( (string) $email ) );
		return $this;
	}

	/**
	 * @param int $user_id The signed-in buyer; 0 for a guest.
	 * @return static
	 */
	public function set_user_id( $user_id ) : static {
		$this->user_id = max( 0, (int) $user_id );
		return $this;
	}

	/**
	 * @param bool $create Whether a guest asked for an account with the license.
	 * @return static
	 */
	public function set_create_account( $create ) : static {
		$this->create_account = (bool) $create;
		return $this;
	}

	/**
	 * @param string $reference The buyer's payment reference, e.g. a transfer ID.
	 * @return static
	 */
	public function set_payment_reference( $reference ) : static {
		$this->payment_reference = static::sanitize_text( (string) $reference );
		return $this;
	}

	/**
	 * @param string $note The buyer's note to the reviewer.
	 * @return static
	 */
	public function set_note( $note ) : static {
		$this->note = static::sanitize_textarea( (string) $note );
		return $this;
	}

	/**
	 * Set the stored receipt.
	 *
	 * @param string $file Path relative to the receipts directory.
	 * @param string $name The file name the buyer uploaded.
	 * @param string $mime The detected MIME type.
	 * @return static
	 */
	public function set_receipt( string $file, string $name, string $mime ) : static {
		$this->receipt_file = $file;
		$this->receipt_name = static::sanitize_text( $name );
		$this->receipt_mime = $mime;
		return $this;
	}

	/**
	 * Forget the stored receipt file once it is deleted (receipt retention).
	 *
	 * The uploaded name and type are kept, so the request still says what
	 * the buyer sent.
	 *
	 * @return static
	 */
	public function clear_receipt_file() : static {
		$this->receipt_file = '';
		return $this;
	}

	/**
	 * @param string $ip The IP address the request came from.
	 * @return static
	 */
	public function set_ip_address( $ip ) : static {
		$this->ip_address = substr( (string) $ip, 0, 45 );
		return $this;
	}

	/**
	 * Record a review.
	 *
	 * @param string $status      STATUS_APPROVED or STATUS_REJECTED.
	 * @param int    $reviewer_id The user who reviewed it.
	 * @param string $note        Why it was rejected; shown to the buyer.
	 * @param int    $license_id  The license issued, for an approval.
	 * @return static
	 * @throws \InvalidArgumentException When the status is not a review outcome.
	 */
	public function set_review( string $status, int $reviewer_id, string $note = '', int $license_id = 0 ) : static {
		if ( ! in_array( $status, [ self::STATUS_APPROVED, self::STATUS_REJECTED ], true ) ) {
			throw new \InvalidArgumentException( sprintf( '"%s" is not a review outcome.', $status ) );
		}

		$this->status      = $status;
		$this->reviewed_by = max( 0, $reviewer_id );
		$this->review_note = static::sanitize_textarea( $note );
		$this->license_id  = max( 0, $license_id );
		$this->reviewed_at = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		return $this;
	}

	/*
	|---------
	| GETTERS
	|---------
	*/

	public function get_id() : int {
		return $this->id;
	}

	public function get_checkout_id() : string {
		return $this->checkout_id;
	}

	public function get_purchase_method() : string {
		return $this->purchase_method;
	}

	public function get_provider_id() : string {
		return $this->provider_id;
	}

	public function get_provider_reference() : string {
		return $this->provider_reference;
	}

	public function get_app_id() : int {
		return $this->app_id;
	}

	public function get_app_name() : string {
		return $this->app_name;
	}

	public function get_tier_name() : string {
		return $this->tier_name;
	}

	public function get_amount_minor() : ?int {
		return $this->amount_minor;
	}

	public function get_currency() : string {
		return $this->currency;
	}

	public function get_tier_id() : int {
		return $this->tier_id;
	}

	/**
	 * The tier bought; null when it was deleted.
	 *
	 * @return PricingTier|null
	 */
	public function get_tier() : ?PricingTier {
		return PricingTier::get_by_id( $this->tier_id );
	}

	public function get_price() : string {
		return $this->price;
	}

	public function get_buyer_name() : string {
		return $this->buyer_name;
	}

	public function get_buyer_email() : string {
		return $this->buyer_email;
	}

	public function get_user_id() : int {
		return $this->user_id;
	}

	public function wants_account() : bool {
		return $this->create_account;
	}

	public function get_payment_reference() : string {
		return $this->payment_reference;
	}

	public function get_note() : string {
		return $this->note;
	}

	/**
	 * The receipt's path relative to the receipts directory.
	 *
	 * @return string
	 */
	public function get_receipt_file() : string {
		return $this->receipt_file;
	}

	public function get_receipt_name() : string {
		return $this->receipt_name;
	}

	public function get_receipt_mime() : string {
		return $this->receipt_mime;
	}

	public function get_ip_address() : string {
		return $this->ip_address;
	}

	public function get_status() : string {
		return $this->status;
	}

	public static function status_label( string $status, string $method = '' ) : string {
		return match ( $status ) {
			self::STATUS_STARTED    => smliser__( 'Started' ),
			self::STATUS_PENDING    => 'manual' === $method ? smliser__( 'Awaiting review' ) : smliser__( 'Pending' ),
			self::STATUS_PROCESSING => smliser__( 'Processing' ),
			self::STATUS_FULFILLED  => smliser__( 'Fulfilled' ),
			self::STATUS_APPROVED   => smliser__( 'Approved' ),
			self::STATUS_REJECTED   => smliser__( 'Rejected' ),
			self::STATUS_FAILED     => smliser__( 'Failed' ),
			self::STATUS_CANCELLED  => smliser__( 'Cancelled' ),
			self::STATUS_EXPIRED    => smliser__( 'Expired' ),
			self::STATUS_REFUNDED   => smliser__( 'Refunded' ),
			default                 => $status,
		};
	}

	public function is_pending() : bool {
		return self::STATUS_PENDING === $this->status;
	}

	/**
	 * Whether the request can be approved: it is pending, or it was rejected
	 * and is being reconsidered (e.g. a disputed payment that was resolved).
	 * An approved request is final: its license exists.
	 *
	 * @return bool
	 */
	public function can_approve() : bool {
		return 'manual' === $this->purchase_method && in_array( $this->status, [ self::STATUS_PENDING, self::STATUS_REJECTED ], true );
	}

	/**
	 * Whether the request can be rejected: only while it is pending.
	 *
	 * @return bool
	 */
	public function can_reject() : bool {
		return 'manual' === $this->purchase_method && self::STATUS_PENDING === $this->status;
	}

	/**
	 * Whether an administrator may confirm this provider checkout.
	 */
	public function can_confirm_provider_payment() : bool {
		return 'provider' === $this->purchase_method
			&& '' !== $this->checkout_id
			&& 0 === $this->license_id
			&& in_array( $this->status, [
				self::STATUS_STARTED,
				self::STATUS_PENDING,
				self::STATUS_PROCESSING,
				self::STATUS_FAILED,
				self::STATUS_CANCELLED,
				self::STATUS_EXPIRED,
			], true );
	}

	public function get_review_note() : string {
		return $this->review_note;
	}

	public function get_reviewed_by() : int {
		return $this->reviewed_by;
	}

	public function get_reviewed_at() : ?DateTimeImmutable {
		return $this->reviewed_at;
	}

	public function get_license_id() : int {
		return $this->license_id;
	}

	public function get_created_at() : ?DateTimeImmutable {
		return $this->created_at;
	}

	public function get_updated_at() : ?DateTimeImmutable {
		return $this->updated_at;
	}

	/*
	|---------
	| READERS
	|---------
	*/

	/**
	 * Get a request by ID.
	 *
	 * @param int $id
	 * @return static|null
	 */
	public static function get_by_id( int $id ) : ?static {
		$data = $id > 0 ? static::fetch_by( 'id', $id, TableName::PURCHASES->table() ) : null;

		return $data ? static::from_array( $data ) : null;
	}

	public static function get_by_legacy_id( int $id ) : ?static {
		$data = $id > 0 ? static::fetch_by( 'legacy_request_id', $id, TableName::PURCHASES->table() ) : null;

		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * Get requests, newest first.
	 *
	 * @param int    $page   Page number.
	 * @param int    $limit  Requests per page.
	 * @param string $status Only purchases with this status; empty for all.
	 * @param string $method Only manual or provider purchases; all for either.
	 * @return array{
	 *  items: static[],
	 *  pagination: array{page: int, limit: int, total: int, total_pages: int}
	 * }
	 */
	public static function get_all( int $page = 1, int $limit = 20, string $status = '', string $method = 'all' ) : array {
		$page   = max( 1, $page );
		$limit  = max( 1, $limit );
		$table  = TableName::PURCHASES->table();
		$offset = static::$DB->calculate_query_offset( $page, $limit );

		$sql   = static::query()->select( '*' )->from( $table );
		$count = static::query()->select( 'COUNT(*)' )->from( $table );

		if ( '' !== $status ) {
			$sql->where( 'status', '=', $status );
			$count->where( 'status', '=', $status );
		}

		if ( in_array( $method, [ 'manual', 'provider' ], true ) ) {
			$sql->where( 'purchase_method', '=', $method );
			$count->where( 'purchase_method', '=', $method );
		}

		$sql->order_by( 'id', 'DESC' )->limit( $limit )->offset( $offset );

		$items = array_map( [ static::class, 'from_array' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) );
		$total = (int) static::$DB->get_var( $count->build(), $count->get_bindings() );

		return [
			'items'      => $items,
			'pagination' => [
				'page'        => $page,
				'limit'       => $limit,
				'total'       => $total,
				'total_pages' => (int) ceil( $total / $limit ),
			],
		];
	}

	/**
	 * Get a buyer's requests, newest first.
	 *
	 * The buyer's requests are those made while signed in to their account,
	 * and, once they verified their email address, those made as a guest with
	 * it: the same rule that links licenses to an account.
	 *
	 * @param User $user  The buyer.
	 * @param int  $page  Page number.
	 * @param int  $limit Requests per page.
	 * @return array{
	 *  items: static[],
	 *  pagination: array{page: int, limit: int, total: int, total_pages: int}
	 * }
	 */
	public static function get_for_buyer( User $user, int $page = 1, int $limit = 20 ) : array {
		$page    = max( 1, $page );
		$limit   = max( 1, $limit );
		$table   = TableName::PURCHASES->table();
		$sql     = static::query()->select( '*' )->from( $table );
		$count   = static::query()->select( 'COUNT(*)' )->from( $table );
		$user_id = (int) $user->get_id();
		$email   = $user->is_email_verified() ? strtolower( trim( $user->get_email() ) ) : '';

		foreach ( [ $sql, $count ] as $query ) {
			$query->where_group(
				static function ( $group ) use ( $user_id, $email ) : void {
					$group->where( 'user_id', '=', $user_id );

					if ( '' !== $email ) {
						$group->or_where_group( static function ( $guest ) use ( $email ) : void {
							$guest->where_null( 'user_id' )->where( 'buyer_email', '=', $email );
						} );
					}
				}
			);
		}

		$sql->order_by( 'id', 'DESC' )->limit( $limit )->offset( static::$DB->calculate_query_offset( $page, $limit ) );

		$total = $user_id > 0 ? (int) static::$DB->get_var( $count->build(), $count->get_bindings() ) : 0;
		$rows  = $user_id > 0 ? static::$DB->get_results( $sql->build(), $sql->get_bindings() ) : [];

		return [
			'items'      => array_map( [ static::class, 'from_array' ], $rows ),
			'pagination' => [
				'page'        => $page,
				'limit'       => $limit,
				'total'       => $total,
				'total_pages' => (int) ceil( $total / $limit ),
			],
		];
	}

	/**
	 * Whether the email address already has a request for the tier awaiting review.
	 *
	 * @param string $email   Buyer email address.
	 * @param int    $tier_id Pricing tier ID.
	 * @return bool
	 */
	public static function has_pending( string $email, int $tier_id ) : bool {
		$sql = static::query()->select( 'id' )->from( TableName::PURCHASES->table() )
			->where( 'buyer_email', '=', strtolower( trim( $email ) ) )
			->where( 'tier_id', '=', $tier_id )
			->where( 'purchase_method', '=', 'manual' )
			->where( 'status', '=', self::STATUS_PENDING )
			->limit( 1 );

		return (bool) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * Number of requests from an IP address awaiting review.
	 *
	 * @param string $ip
	 * @return int
	 */
	public static function count_pending_from_ip( string $ip ) : int {
		$sql = static::query()->select( 'COUNT(*)' )->from( TableName::PURCHASES->table() )
			->where( 'ip_address', '=', substr( $ip, 0, 45 ) )
			->where( 'purchase_method', '=', 'manual' )
			->where( 'status', '=', self::STATUS_PENDING );

		return (int) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * Number of requests awaiting review.
	 *
	 * @return int
	 */
	public static function count_pending() : int {
		$sql = static::query()->select( 'COUNT(*)' )->from( TableName::PURCHASES->table() )
			->where( 'purchase_method', '=', 'manual' )
			->where( 'status', '=', self::STATUS_PENDING );

		return (int) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * Number of requests with each status.
	 *
	 * @return array{pending: int, approved: int, rejected: int} A status with no requests counts 0.
	 */
	public static function count_by_status() : array {
		$sql    = static::query()->select( 'status', 'COUNT(*) as total' )->from( TableName::PURCHASES->table() )
			->where( 'purchase_method', '=', 'manual' )
			->group_by( 'status' );
		$counts = [ self::STATUS_PENDING => 0, self::STATUS_APPROVED => 0, self::STATUS_REJECTED => 0 ];

		foreach ( static::$DB->get_results( $sql->build(), $sql->get_bindings() ) as $row ) {
			if ( isset( $counts[ $row['status'] ?? '' ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	/**
	 * Decided requests whose receipt file is still stored and that were
	 * reviewed before a moment, oldest first (receipt retention).
	 *
	 * A decided request without a review date (set outside the review
	 * actions) counts from when it was last updated.
	 *
	 * @param DateTimeImmutable $before Reviewed before this moment.
	 * @param int               $limit  Most requests returned.
	 * @return static[]
	 */
	public static function get_with_receipts_reviewed_before( DateTimeImmutable $before, int $limit = 100 ) : array {
		$moment = $before->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$sql    = static::query()->select( '*' )->from( TableName::PURCHASES->table() )
			->where( 'purchase_method', '=', 'manual' )
			->where_in( 'status', [ self::STATUS_APPROVED, self::STATUS_REJECTED ] )
			->where( 'receipt_file', '!=', '' )
			->where_group(
				static function ( $group ) use ( $moment ) : void {
					$group->where( 'reviewed_at', '<', $moment )
						->or_where_group(
							static function ( $undated ) use ( $moment ) : void {
								$undated->where_null( 'reviewed_at' )->where( 'updated_at', '<', $moment );
							}
						);
				}
			)
			->order_by( 'id', 'ASC' )
			->limit( max( 1, $limit ) );

		return array_map( [ static::class, 'from_array' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) );
	}

	/**
	 * Which of these receipt files a request still refers to.
	 *
	 * @param list<string> $files Paths relative to the receipts directory, e.g. "2026/10/<name>.pdf".
	 * @return list<string> The files that belong to a request.
	 */
	public static function get_referenced_receipt_files( array $files ) : array {
		if ( [] === $files ) {
			return [];
		}

		$sql = static::query()->select( 'receipt_file' )->from( TableName::PURCHASES->table() )
			->where_in( 'receipt_file', $files );

		return array_values( array_map( 'strval', (array) static::$DB->get_col( $sql->build(), $sql->get_bindings() ) ) );
	}

	/*
	|---------
	| WRITERS
	|---------
	*/

	public static function transactional( callable $work ) : mixed {
		return static::$DB->transactional( $work );
	}

	/**
	 * Delete the purchase and its events, retaining hashed provider replay guards.
	 *
	 * Only the records: the receipt file is the caller's to delete
	 * (PurchaseRequestService::delete()), and a license issued from the
	 * request is kept.
	 *
	 * @return bool
	 * @throws DatabaseException When the database refuses the delete.
	 */
	public function delete() : bool {
		if ( ! $this->id ) {
			return false;
		}

		$table        = TableName::PURCHASES->table();
		$lock_query   = static::query()->select( '*' )->from( $table )->where( 'id', '=', $this->id )->limit( 1 );
		$event_query  = static::query()->select( 'provider_event_id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'purchase_id', '=', $this->id )->where_not_null( 'provider_event_id' );
		$delete_notes = static::query()->delete( TableName::PURCHASE_EVENTS->table() )
			->where( 'purchase_id', '=', $this->id );
		$delete_row   = static::query()->delete( $table )->where( 'id', '=', $this->id );
		$tier_query   = static::query()->select( 'tier_id' )->from( $table )
			->where( 'id', '=', $this->id )->limit( 1 );
		$tier_id = (int) static::$DB->get_var( $tier_query->build(), $tier_query->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'delete_failed', static::$DB->get_last_error() );
		}

		$deleted = (bool) static::$DB->transactional( function ( Database $db ) use ( $lock_query, $event_query, $delete_notes, $delete_row, $tier_id ) {
			if ( $db->get_last_error() ) {
				throw new DatabaseException( 'delete_failed', $db->get_last_error() );
			}
			if ( $tier_id > 0 ) {
				Purchase::lock_tier( $tier_id );
				if ( $db->get_last_error() ) {
					throw new DatabaseException( 'delete_failed', $db->get_last_error() );
				}
			}
			$current = $db->get_row( $lock_query->lock_for_update()->build(), $lock_query->get_bindings() );
			if ( ! $current ) {
				throw new DatabaseException( 'delete_failed', 'The purchase request was already deleted.' );
			}
			if ( (int) $current['tier_id'] !== $tier_id ) {
				throw new DatabaseException( 'delete_failed', 'The purchase tier changed while acquiring its lock.' );
			}

			$event_ids = [];
			$checkout_references = [];
			if ( 'provider' === $current['purchase_method'] ) {
				$event_ids = $db->get_results( $event_query->build(), $event_query->get_bindings() );
				if ( ! empty( $db->get_last_error() ) ) {
					throw new DatabaseException( 'delete_failed', $db->get_last_error() );
				}
				$reference_query = static::query()->select( 'body' )->from( TableName::PURCHASE_EVENTS->table() )
					->where( 'purchase_id', '=', $this->id )->where_in( 'event_type', [ 'checkout_provider_reference', 'sale_reference' ] );
				$reference_rows = $db->get_results( $reference_query->build(), $reference_query->get_bindings() );
				if ( $db->get_last_error() ) {
					throw new DatabaseException( 'delete_failed', $db->get_last_error() );
				}
				$checkout_references = array_values( array_unique( array_filter( array_map(
					static fn ( array $row ) : string => (string) $row['body'], $reference_rows
				), static fn ( string $value ) : bool => '' !== $value ) ) );
			}

			$withdrawn = 'manual' === $current['purchase_method'] && self::STATUS_CANCELLED === $current['status'];
			$unresolved = ! $withdrawn && ( empty( $current['license_id'] )
				|| ( 'provider' === $current['purchase_method']
					&& in_array( (string) $current['status'], [ self::STATUS_STARTED, self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_EXPIRED ], true ) ) );
			if ( $unresolved ) {
				$tier_id = (int) $current['tier_id'];
				$user_id = (int) ( $current['user_id'] ?? 0 );
				$case = [
					'purchase_id' => $this->id,
					'tier_id' => $tier_id,
					'method' => (string) $current['purchase_method'],
					'status' => (string) $current['status'],
					'provider' => (string) ( $current['provider_id'] ?? '' ),
					'checkout' => (string) ( $current['checkout_id'] ?? '' ),
					'reference' => (string) ( $current['provider_reference'] ?? '' ),
					'checkout_references' => $checkout_references,
					'payment_reference' => (string) ( $current['payment_reference'] ?? '' ),
				];
				if ( $user_id > 0 ) {
					PurchaseDeletion::record_retry_guard( 'user', $tier_id, (string) $user_id, $case );
				} else {
					$email = strtolower( trim( (string) ( $current['buyer_email'] ?? '' ) ) );
					PurchaseDeletion::record_retry_guard( 'email', $tier_id, $email, $case );
					$browser_query = static::query()->select( 'body' )->from( TableName::PURCHASE_EVENTS->table() )
						->where( 'purchase_id', '=', $this->id )->where( 'event_type', '=', 'checkout_browser_binding' )->limit( 1 );
					$browser = (string) $db->get_var( $browser_query->build(), $browser_query->get_bindings() );
					if ( $db->get_last_error() ) {
						throw new DatabaseException( 'delete_failed', $db->get_last_error() );
					}
					if ( 1 === preg_match( '/^[a-f0-9]{64}$/', $browser ) ) {
						PurchaseDeletion::record_retry_guard( 'browser', $tier_id, $browser, $case );
					}
				}
			}

			// A request may have no notes, so 0 fails only with an error.
			if ( 0 === $db->execute( $delete_notes->build(), $delete_notes->get_bindings() ) && ! empty( $db->get_last_error() ) ) {
				throw new DatabaseException( 'delete_failed', $db->get_last_error() );
			}

			if ( 0 === $db->execute( $delete_row->build(), $delete_row->get_bindings() ) ) {
				throw new DatabaseException( 'delete_failed', $db->get_last_error() ?: 'The purchase request could not be deleted.' );
			}

			if ( 'provider' === $current['purchase_method'] ) {
				$provider = (string) $current['provider_id'];
				$license_id = (int) ( $current['license_id'] ?? 0 );
				PurchaseDeletion::record( $provider, 'checkout', (string) ( $current['checkout_id'] ?? '' ) );
				PurchaseDeletion::record( $provider, 'reference', (string) ( $current['provider_reference'] ?? '' ), $license_id );
				foreach ( $checkout_references as $reference ) {
					if ( $reference !== (string) ( $current['provider_reference'] ?? '' ) ) {
						PurchaseDeletion::record( $provider, 'reference', $reference, $license_id );
					}
				}
				foreach ( $event_ids as $event ) {
					PurchaseDeletion::record( $provider, 'event', (string) $event['provider_event_id'] );
				}
			}

			return true;
		} );
		if ( static::$DB->get_last_error() ) {
			$error = static::$DB->get_last_error();
			static::$DB->rollback();
			throw new DatabaseException( 'delete_failed', $error );
		}
		if ( $deleted ) {
			$this->id = 0;
		}

		return $deleted;
	}

	/**
	 * Save the request.
	 *
	 * @return bool
	 * @throws DatabaseException When the database refuses the write.
	 */
	public function save() : bool {
		return (bool) static::$DB->transactional( function ( Database $db ) {
			$now   = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
			$table = TableName::PURCHASES->table();
			$data  = [
				'checkout_id'        => '' !== $this->checkout_id ? $this->checkout_id : null,
				'legacy_request_id'  => $this->legacy_request_id ?: null,
				'purchase_method'    => $this->purchase_method,
				'provider_id'        => $this->provider_id,
				'provider_reference' => '' !== $this->provider_reference ? $this->provider_reference : null,
				'tier_id'           => $this->tier_id,
				'app_id'            => $this->app_id ?: null,
				'app_name'          => $this->app_name,
				'tier_name'         => $this->tier_name,
				'price'             => $this->price,
				'amount_minor'      => $this->amount_minor,
				'currency'          => '' !== $this->currency ? $this->currency : null,
				'buyer_name'        => $this->buyer_name,
				'buyer_email'       => $this->buyer_email,
				'user_id'           => $this->user_id ?: null,
				'create_account'    => $this->create_account ? 1 : 0,
				'payment_reference' => $this->payment_reference,
				'note'              => $this->note,
				'receipt_file'      => $this->receipt_file,
				'receipt_name'      => $this->receipt_name,
				'receipt_mime'      => $this->receipt_mime,
				'ip_address'        => $this->ip_address,
				'status'            => $this->status,
				'review_note'       => $this->review_note,
				'reviewed_by'       => $this->reviewed_by ?: null,
				'reviewed_at'       => $this->reviewed_at?->format( 'Y-m-d H:i:s' ),
				'license_id'        => $this->license_id ?: null,
				'updated_at'        => $now->format( 'Y-m-d H:i:s' ),
			];

			if ( $this->id ) {
				$result = $db->update( $table, $data, [ 'id' => $this->id ] );
			} else {
				$data['created_at'] = $now->format( 'Y-m-d H:i:s' );
				$result             = $db->insert( $table, $data );
			}

			if ( false === $result ) {
				throw new DatabaseException( $this->id ? 'update_failed' : 'insert_failed', $db->get_last_error() );
			}

			if ( ! $this->id ) {
				$this->id         = (int) $result;
				$this->created_at = $now;
			}

			$this->updated_at = $now;

			return true;
		} );
	}

	/*
	|----------
	| HYDRATION
	|----------
	*/

	/**
	 * @param array<string, mixed> $data A database row.
	 * @return static
	 */
	public static function from_array( array $data ) : static {
		$static = new static();

		$static->id                = (int) ( $data['id'] ?? 0 );
		$static->checkout_id       = (string) ( $data['checkout_id'] ?? '' );
		$static->legacy_request_id = (int) ( $data['legacy_request_id'] ?? 0 );
		$static->purchase_method   = (string) ( $data['purchase_method'] ?? 'manual' );
		$static->provider_id       = (string) ( $data['provider_id'] ?? 'local' );
		$static->provider_reference = (string) ( $data['provider_reference'] ?? '' );
		$static->tier_id           = (int) ( $data['tier_id'] ?? 0 );
		$static->app_id            = (int) ( $data['app_id'] ?? 0 );
		$static->app_name          = (string) ( $data['app_name'] ?? '' );
		$static->tier_name         = (string) ( $data['tier_name'] ?? '' );
		$static->price             = (string) ( $data['price'] ?? '' );
		$static->amount_minor      = isset( $data['amount_minor'] ) ? (int) $data['amount_minor'] : null;
		$static->currency          = (string) ( $data['currency'] ?? '' );
		$static->buyer_name        = (string) ( $data['buyer_name'] ?? '' );
		$static->buyer_email       = (string) ( $data['buyer_email'] ?? '' );
		$static->user_id           = (int) ( $data['user_id'] ?? 0 );
		$static->create_account    = (bool) ( $data['create_account'] ?? false );
		$static->payment_reference = (string) ( $data['payment_reference'] ?? '' );
		$static->note              = (string) ( $data['note'] ?? '' );
		$static->receipt_file      = (string) ( $data['receipt_file'] ?? '' );
		$static->receipt_name      = (string) ( $data['receipt_name'] ?? '' );
		$static->receipt_mime      = (string) ( $data['receipt_mime'] ?? '' );
		$static->ip_address        = (string) ( $data['ip_address'] ?? '' );
		$static->status            = (string) ( $data['status'] ?? self::STATUS_PENDING );
		$static->review_note       = (string) ( $data['review_note'] ?? '' );
		$static->reviewed_by       = (int) ( $data['reviewed_by'] ?? 0 );
		$static->license_id        = (int) ( $data['license_id'] ?? 0 );
		$static->set_date_prop( $data['reviewed_at'] ?? null, 'reviewed_at' );
		$static->set_date_prop( $data['created_at'] ?? null, 'created_at' );
		$static->set_date_prop( $data['updated_at'] ?? null, 'updated_at' );

		return $static;
	}
}
