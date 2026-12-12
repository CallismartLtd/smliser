<?php
/**
 * Purchase class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types = 1 );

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
 * One on-site checkout: one buyer buying one tier through one provider.
 *
 * It holds what was quoted (price, recurring), the license template the
 * buyer was shown (terms), who is buying, and what happened (status and
 * PurchaseEvent history). SalesService is the only writer of its status
 * and its license; the setters here do no checks of their own.
 *
 * Statuses:
 *   started    The checkout was created; nothing was paid yet.
 *   pending    The buyer says they paid (a receipt to review), or the
 *              provider reports the payment is not settled yet.
 *   completed  Paid: the license was issued (or renewed).
 *   failed     The provider reported the payment failed.
 *   cancelled  The buyer gave up before paying.
 *   rejected   A reviewer found no payment.
 *   refunded   The payment was refunded; the license was revoked.
 */
final class Purchase extends DataStore {
	use SanitizeAwareTrait, DatePropertyAwareTrait;

	public const STATUS_STARTED   = 'started';
	public const STATUS_PENDING   = 'pending';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_FAILED    = 'failed';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_REJECTED  = 'rejected';
	public const STATUS_REFUNDED  = 'refunded';

	/** Statuses whose purchase can still be paid or reviewed. */
	public const OPEN_STATUSES = [ self::STATUS_STARTED, self::STATUS_PENDING ];

	/** Statuses whose purchase never reached a payment: only these can be deleted. */
	public const DELETABLE_STATUSES = [ self::STATUS_STARTED, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_REJECTED ];

	private int $id = 0;
	private string $checkout_id = '';
	private string $provider_id = '';
	private string $provider_reference = '';
	private string $subscription_reference = '';
	private int $tier_id = 0;
	private int $app_id = 0;
	private string $app_name = '';
	private string $tier_name = '';
	private ?int $amount_minor = null;
	private string $currency = '';
	private string $price = '';
	private bool $recurring = false;
	/** @var array<string, mixed> */
	private array $terms = [];
	private int $renews_license_id = 0;
	private string $buyer_name = '';
	private string $buyer_email = '';
	private int $user_id = 0;
	private string $browser_hash = '';
	private string $status = self::STATUS_STARTED;
	private string $payment_reference = '';
	private string $note = '';
	private string $receipt_file = '';
	private string $receipt_name = '';
	private string $receipt_mime = '';
	private string $ip_address = '';
	private string $review_note = '';
	private int $reviewed_by = 0;
	private int $license_id = 0;
	private string $purchase_method = '';
	protected ?DateTimeImmutable $reviewed_at = null;
	protected ?DateTimeImmutable $created_at = null;
	protected ?DateTimeImmutable $updated_at = null;

	/*
	|---------
	| GETTERS
	|---------
	*/

	public function get_id() : int {
		return $this->id;
	}

	/** The server's ID for the checkout: 32 hex characters; empty for purchases migrated from 0.2.10. */
	public function get_checkout_id() : string {
		return $this->checkout_id;
	}

	public function get_provider_id() : string {
		return $this->provider_id;
	}

	/** The provider's ID of the payment; empty until the provider gives one. */
	public function get_provider_reference() : string {
		return $this->provider_reference;
	}

	/** The provider's ID of the subscription, for a recurring purchase. */
	public function get_subscription_reference() : string {
		return $this->subscription_reference;
	}

	public function get_tier_id() : int {
		return $this->tier_id;
	}

	public function get_tier() : ?PricingTier {
		return $this->tier_id > 0 ? PricingTier::get_by_id( $this->tier_id ) : null;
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

	/** The quoted price; null for purchases migrated without one. */
	public function get_quote() : ?Price {
		if ( null === $this->amount_minor || '' === $this->currency ) {
			return null;
		}

		try {
			return new Price( $this->amount_minor, $this->currency );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	public function get_amount_minor() : ?int {
		return $this->amount_minor;
	}

	public function get_currency() : string {
		return $this->currency;
	}

	/** The price as the buyer was shown it: "USD 49.00". */
	public function get_price() : string {
		return $this->get_quote()?->format() ?? $this->price;
	}

	/** Whether the provider was asked to bill every term. */
	public function is_recurring() : bool {
		return $this->recurring;
	}

	/**
	 * The license template saved when the checkout started (PricingTier::to_terms()).
	 *
	 * @return array<string, mixed>
	 */
	public function get_terms() : array {
		return $this->terms;
	}

	/** The license this checkout renews; 0 for a new license. */
	public function get_renews_license_id() : int {
		return $this->renews_license_id;
	}

	public function get_buyer_name() : string {
		return $this->buyer_name;
	}

	public function get_buyer_email() : string {
		return $this->buyer_email;
	}

	/** The signed-in buyer; 0 for a guest. */
	public function get_user_id() : int {
		return $this->user_id;
	}

	public function get_status() : string {
		return $this->status;
	}

	/** What a buyer paying by manual payment typed as their payment's reference. */
	public function get_payment_reference() : string {
		return $this->payment_reference;
	}

	/** The buyer's note to the reviewer. */
	public function get_note() : string {
		return $this->note;
	}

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

	/** The reviewer's last decision note (a rejection reason, a confirmation's evidence). */
	public function get_review_note() : string {
		return $this->review_note;
	}

	public function get_reviewed_by() : int {
		return $this->reviewed_by;
	}

	public function get_reviewed_at() : ?DateTimeImmutable {
		return $this->reviewed_at;
	}

	/** The license this purchase issued; 0 for none (or for a renewal: see get_renews_license_id()). */
	public function get_license_id() : int {
		return $this->license_id;
	}

	public function get_created_at() : ?DateTimeImmutable {
		return $this->created_at;
	}

	public function get_updated_at() : ?DateTimeImmutable {
		return $this->updated_at;
	}

	/** Whether it can still be paid, confirmed or rejected. */
	public function is_open() : bool {
		return in_array( $this->status, self::OPEN_STATUSES, true );
	}

	/** Whether it can be deleted: it never reached a payment and issued no license. */
	public function is_deletable() : bool {
		return in_array( $this->status, self::DELETABLE_STATUSES, true ) && 0 === $this->license_id;
	}

	/** Whether the buyer sent proof of a manual payment, now awaiting review. */
	public function awaits_review() : bool {
		return self::STATUS_PENDING === $this->status && '' !== $this->receipt_file;
	}

	/**
	 * Whether a signed-in user is this purchase's buyer: the user who started
	 * it, or, for a guest purchase, a user whose verified email matches it.
	 *
	 * @param User $user
	 * @return bool
	 */
	public function belongs_to_buyer( User $user ) : bool {
		if ( $this->user_id > 0 ) {
			return $this->user_id === $user->get_id();
		}

		return $user->is_email_verified() && '' !== $this->buyer_email
			&& hash_equals( strtolower( trim( $this->buyer_email ) ), strtolower( trim( $user->get_email() ) ) );
	}

	/**
	 * Whether a guest purchase was started in the browser with this hash.
	 *
	 * @param string $browser_hash SHA-256 of the browser's checkout token.
	 * @return bool
	 */
	public function is_bound_to_browser( string $browser_hash ) : bool {
		return 0 === $this->user_id && '' !== $this->browser_hash && 1 === preg_match( '/^[a-f0-9]{64}$/', $browser_hash )
			&& hash_equals( $this->browser_hash, $browser_hash );
	}

	/**
	 * A status as people read it.
	 *
	 * @param string $status
	 * @return string
	 */
	public static function status_label( string $status ) : string {
		return match ( $status ) {
			self::STATUS_STARTED   => smliser__( 'Started' ),
			self::STATUS_PENDING   => smliser__( 'Pending' ),
			self::STATUS_COMPLETED => smliser__( 'Completed' ),
			self::STATUS_FAILED    => smliser__( 'Failed' ),
			self::STATUS_CANCELLED => smliser__( 'Cancelled' ),
			self::STATUS_REJECTED  => smliser__( 'Rejected' ),
			self::STATUS_REFUNDED  => smliser__( 'Refunded' ),
			default                => $status,
		};
	}

	/**
	 * The statuses, in the order they are listed.
	 *
	 * @return list<string>
	 */
	public static function get_statuses() : array {
		return [ self::STATUS_STARTED, self::STATUS_PENDING, self::STATUS_COMPLETED, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_REJECTED, self::STATUS_REFUNDED ];
	}

	/*
	|---------
	| SETTERS
	|---------
	*/

	public function set_checkout_id( string $checkout_id ) : static {
		$this->checkout_id = strtolower( $checkout_id );
		return $this;
	}

	public function set_provider_id( string $provider_id ) : static {
		$this->provider_id = static::sanitize_text( $provider_id );
		return $this;
	}

	public function set_provider_reference( string $reference ) : static {
		$this->provider_reference = substr( static::sanitize_text( $reference ), 0, 191 );
		return $this;
	}

	public function set_subscription_reference( string $reference ) : static {
		$this->subscription_reference = substr( static::sanitize_text( $reference ), 0, 191 );
		return $this;
	}

	public function set_tier( PricingTier $tier ) : static {
		$this->tier_id   = $tier->get_id();
		$this->tier_name = $tier->get_name();
		$this->terms     = $tier->to_terms();
		return $this;
	}

	public function set_app( int $id, string $name ) : static {
		$this->app_id   = max( 0, $id );
		$this->app_name = static::sanitize_text( $name );
		return $this;
	}

	public function set_quote( Price $price, bool $recurring ) : static {
		$this->amount_minor = $price->amount_minor;
		$this->currency     = $price->currency;
		$this->price        = $price->format();
		$this->recurring    = $recurring;
		return $this;
	}

	public function set_renews_license_id( int $license_id ) : static {
		$this->renews_license_id = max( 0, $license_id );
		return $this;
	}

	public function set_buyer( string $name, string $email, int $user_id = 0 ) : static {
		$this->buyer_name  = static::sanitize_text( $name );
		$this->buyer_email = strtolower( trim( $email ) );
		$this->user_id     = max( 0, $user_id );
		return $this;
	}

	public function set_browser_hash( string $hash ) : static {
		$this->browser_hash = 1 === preg_match( '/^[a-f0-9]{64}$/', $hash ) ? $hash : '';
		return $this;
	}

	public function set_status( string $status ) : static {
		if ( in_array( $status, static::get_statuses(), true ) ) {
			$this->status = $status;
		}

		return $this;
	}

	/**
	 * What a buyer paying by manual payment sends for review.
	 *
	 * @param string $payment_reference Their payment's reference, as they typed it.
	 * @param string $note              Their note to the reviewer.
	 * @param string $file              The stored receipt, relative to the receipts directory.
	 * @param string $name              The file's name on the buyer's device.
	 * @param string $mime              The detected type.
	 * @param string $ip                Where it came from.
	 */
	public function set_submission( string $payment_reference, string $note, string $file, string $name, string $mime, string $ip ) : static {
		$this->payment_reference = substr( static::sanitize_text( $payment_reference ), 0, 255 );
		$this->note              = static::sanitize_textarea( $note );
		$this->receipt_file      = $file;
		$this->receipt_name      = static::sanitize_text( $name );
		$this->receipt_mime      = $mime;
		$this->ip_address        = substr( $ip, 0, 45 );
		return $this;
	}

	public function clear_receipt_file() : static {
		$this->receipt_file = '';
		return $this;
	}

	public function set_review( int $reviewer_id, string $note ) : static {
		$this->reviewed_by = max( 0, $reviewer_id );
		$this->review_note = static::sanitize_textarea( $note );
		$this->reviewed_at = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		return $this;
	}

	public function set_license_id( int $license_id ) : static {
		$this->license_id = max( 0, $license_id );
		return $this;
	}

	/*
	|---------
	| READERS
	|---------
	*/

	public static function get_by_id( int $id ) : ?static {
		$data = $id > 0 ? static::fetch_by( 'id', $id, TableName::PURCHASES->table() ) : null;

		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * Read a purchase and lock its row until the transaction ends.
	 *
	 * @param int $id
	 * @return static|null
	 */
	public static function get_by_id_for_update( int $id ) : ?static {
		if ( $id <= 0 ) {
			return null;
		}

		$sql  = static::query()->select( '*' )->from( TableName::PURCHASES->table() )
			->where( 'id', '=', $id )->limit( 1 )->lock_for_update();
		$data = static::$DB->get_row( $sql->build(), $sql->get_bindings() );

		return $data ? static::from_array( $data ) : null;
	}

	public static function get_by_checkout_id( string $checkout_id ) : ?static {
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $checkout_id ) ) {
			return null;
		}

		$data = static::fetch_by( 'checkout_id', $checkout_id, TableName::PURCHASES->table() );

		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * The purchase a provider's payment reference was recorded on.
	 *
	 * @param string $provider_id
	 * @param string $reference
	 * @return static|null
	 */
	public static function get_by_provider_reference( string $provider_id, string $reference ) : ?static {
		return static::get_one_by( [ 'provider_id' => $provider_id, 'provider_reference' => $reference ] );
	}

	/**
	 * The purchase that started a subscription.
	 *
	 * @param string $provider_id
	 * @param string $subscription_reference
	 * @return static|null The first purchase with it.
	 */
	public static function get_by_subscription( string $provider_id, string $subscription_reference ) : ?static {
		return static::get_one_by( [ 'provider_id' => $provider_id, 'subscription_reference' => $subscription_reference ] );
	}

	/**
	 * The purchase that issued a license.
	 *
	 * @param int $license_id
	 * @return static|null
	 */
	public static function get_by_license_id( int $license_id ) : ?static {
		return $license_id > 0 ? static::get_one_by( [ 'license_id' => $license_id ] ) : null;
	}

	/**
	 * The latest open purchase of a license's renewal by its holder, if any.
	 *
	 * @param int $license_id
	 * @param int $user_id
	 * @return static|null
	 */
	public static function open_renewal( int $license_id, int $user_id ) : ?static {
		if ( $license_id <= 0 || $user_id <= 0 ) {
			return null;
		}

		$sql = static::query()->select( '*' )->from( TableName::PURCHASES->table() )
			->where( 'renews_license_id', '=', $license_id )
			->where( 'user_id', '=', $user_id )
			->where( 'status', '=', self::STATUS_PENDING )
			->order_by( 'id', 'DESC' )->limit( 1 );
		$data = static::$DB->get_row( $sql->build(), $sql->get_bindings() );

		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * Purchases for the review lists.
	 *
	 * @param int       $page
	 * @param int       $limit
	 * @param string    $status  One of the STATUS_* constants; empty for every status.
	 * @param list<int>|null $app_ids Only these apps; null for every app.
	 * @return array{items: list<static>, pagination: array{page: int, limit: int, total: int, total_pages: int}}
	 */
	public static function get_all( int $page = 1, int $limit = 20, string $status = '', ?array $app_ids = null ) : array {
		$page  = max( 1, $page );
		$limit = max( 1, $limit );
		$table = TableName::PURCHASES->table();
		$sql   = static::query()->select( '*' )->from( $table );
		$count = static::query()->select( 'COUNT(*)' )->from( $table );

		if ( null !== $app_ids ) {
			$app_ids = array_values( array_unique( array_filter( array_map( 'intval', $app_ids ), static fn ( int $id ) : bool => $id > 0 ) ) );

			if ( [] === $app_ids ) {
				return static::page( [], $page, $limit, 0 );
			}

			$sql->where_in( 'app_id', $app_ids );
			$count->where_in( 'app_id', $app_ids );
		}

		if ( '' !== $status ) {
			$sql->where( 'status', '=', $status );
			$count->where( 'status', '=', $status );
		}

		$sql->order_by( 'id', 'DESC' )->limit( $limit )->offset( static::$DB->calculate_query_offset( $page, $limit ) );

		$rows  = static::$DB->get_results( $sql->build(), $sql->get_bindings() );
		$total = (int) static::$DB->get_var( $count->build(), $count->get_bindings() );

		return static::page( array_map( [ static::class, 'from_array' ], $rows ), $page, $limit, $total );
	}

	/**
	 * A buyer's purchases: started by them, or a guest's with their verified email.
	 *
	 * @param User $user
	 * @param int  $page
	 * @param int  $limit
	 * @return array{items: list<static>, pagination: array{page: int, limit: int, total: int, total_pages: int}}
	 */
	public static function get_for_buyer( User $user, int $page = 1, int $limit = 20 ) : array {
		$page    = max( 1, $page );
		$limit   = max( 1, $limit );
		$user_id = (int) $user->get_id();

		if ( $user_id <= 0 ) {
			return static::page( [], $page, $limit, 0 );
		}

		$table = TableName::PURCHASES->table();
		$sql   = static::query()->select( '*' )->from( $table );
		$count = static::query()->select( 'COUNT(*)' )->from( $table );
		$email = $user->is_email_verified() ? strtolower( trim( $user->get_email() ) ) : '';

		foreach ( [ $sql, $count ] as $query ) {
			$query->where_group( static function ( $group ) use ( $user_id, $email ) : void {
				$group->where( 'user_id', '=', $user_id );

				if ( '' !== $email ) {
					$group->or_where_group( static function ( $guest ) use ( $email ) : void {
						$guest->where_null( 'user_id' )->where( 'buyer_email', '=', $email );
					} );
				}
			} );
		}

		$sql->order_by( 'id', 'DESC' )->limit( $limit )->offset( static::$DB->calculate_query_offset( $page, $limit ) );

		$rows  = static::$DB->get_results( $sql->build(), $sql->get_bindings() );
		$total = (int) static::$DB->get_var( $count->build(), $count->get_bindings() );

		return static::page( array_map( [ static::class, 'from_array' ], $rows ), $page, $limit, $total );
	}

	/**
	 * Purchases for apps the caller already authorized.
	 *
	 * @param list<int> $app_ids
	 * @param int       $page
	 * @param int       $limit
	 * @return array{items: list<static>, pagination: array{page: int, limit: int, total: int, total_pages: int}}
	 */
	public static function get_for_apps( array $app_ids, int $page = 1, int $limit = 20 ) : array {
		return static::get_all( $page, $limit, '', $app_ids );
	}

	/**
	 * The number of purchases in each status.
	 *
	 * @return array<string, int> Status => count, for every status.
	 */
	public static function count_by_status() : array {
		$sql    = static::query()->select( 'status', 'COUNT(*) as total' )->from( TableName::PURCHASES->table() )->group_by( 'status' );
		$counts = array_fill_keys( static::get_statuses(), 0 );

		foreach ( static::$DB->get_results( $sql->build(), $sql->get_bindings() ) as $row ) {
			if ( isset( $counts[ $row['status'] ?? '' ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	/**
	 * The number of manual payments awaiting review.
	 *
	 * @return int
	 */
	public static function count_awaiting_review() : int {
		$sql = static::query()->select( 'COUNT(*)' )->from( TableName::PURCHASES->table() )
			->where( 'status', '=', self::STATUS_PENDING )
			->where( 'receipt_file', '!=', '' );

		return (int) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * The number of manual payments awaiting review sent from an IP address.
	 *
	 * @param string $ip
	 * @return int
	 */
	public static function count_awaiting_review_from_ip( string $ip ) : int {
		$sql = static::query()->select( 'COUNT(*)' )->from( TableName::PURCHASES->table() )
			->where( 'ip_address', '=', substr( $ip, 0, 45 ) )
			->where( 'status', '=', self::STATUS_PENDING )
			->where( 'receipt_file', '!=', '' );

		return (int) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * Decided purchases that still keep a receipt file, decided before a date.
	 *
	 * @param DateTimeImmutable $before
	 * @param int               $limit
	 * @return list<static>
	 */
	public static function get_with_receipts_decided_before( DateTimeImmutable $before, int $limit = 100 ) : array {
		$moment = $before->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$sql    = static::query()->select( '*' )->from( TableName::PURCHASES->table() )
			->where_not_in( 'status', self::OPEN_STATUSES )
			->where( 'receipt_file', '!=', '' )
			->where( 'updated_at', '<', $moment )
			->order_by( 'id', 'ASC' )
			->limit( max( 1, $limit ) );

		return array_map( [ static::class, 'from_array' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) );
	}

	/**
	 * Which of the given receipt files a purchase refers to.
	 *
	 * @param list<string> $files Relative paths.
	 * @return list<string>
	 */
	public static function get_referenced_receipt_files( array $files ) : array {
		if ( [] === $files ) {
			return [];
		}

		$sql = static::query()->select( 'receipt_file' )->from( TableName::PURCHASES->table() )->where_in( 'receipt_file', $files );

		return array_values( array_map( 'strval', (array) static::$DB->get_col( $sql->build(), $sql->get_bindings() ) ) );
	}

	/**
	 * The purchases a user made: theirs, or a guest's with their email.
	 *
	 * Used by account export and deletion.
	 *
	 * @param int    $user_id
	 * @param string $email
	 * @return list<static>
	 */
	public static function get_for_account( int $user_id, string $email ) : array {
		$email = strtolower( trim( $email ) );
		$sql   = static::query()->select( '*' )->from( TableName::PURCHASES->table() )
			->where_group( static function ( $group ) use ( $user_id, $email ) : void {
				$group->where( 'user_id', '=', $user_id );

				if ( '' !== $email ) {
					$group->or_where( 'buyer_email', '=', $email );
				}
			} )
			->order_by( 'id', 'ASC' );

		return array_map( [ static::class, 'from_array' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) );
	}

	/*
	|---------
	| WRITERS
	|---------
	*/

	/**
	 * Run work in one database transaction.
	 *
	 * @template T
	 * @param callable(Database): T $work
	 * @return T
	 */
	public static function transactional( callable $work ) : mixed {
		return static::$DB->transactional( $work );
	}

	/**
	 * Save the purchase.
	 *
	 * @return bool
	 * @throws DatabaseException When the database refuses the write.
	 */
	public function save() : bool {
		$now   = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$table = TableName::PURCHASES->table();
		$data  = [
			'checkout_id'            => '' !== $this->checkout_id ? $this->checkout_id : null,
			'purchase_method'        => '' !== $this->purchase_method ? $this->purchase_method : ( 'local' === $this->provider_id ? 'manual' : 'provider' ),
			'provider_id'            => $this->provider_id,
			'provider_reference'     => '' !== $this->provider_reference ? $this->provider_reference : null,
			'subscription_reference' => '' !== $this->subscription_reference ? $this->subscription_reference : null,
			'tier_id'                => $this->tier_id,
			'app_id'                 => $this->app_id ?: null,
			'app_name'               => $this->app_name,
			'tier_name'              => $this->tier_name,
			'price'                  => $this->get_price(),
			'amount_minor'           => $this->amount_minor,
			'currency'               => '' !== $this->currency ? $this->currency : null,
			'recurring'              => $this->recurring ? 1 : 0,
			'terms'                  => [] !== $this->terms ? json_encode( $this->terms, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) : null,
			'renews_license_id'      => $this->renews_license_id ?: null,
			'buyer_name'             => $this->buyer_name,
			'buyer_email'            => $this->buyer_email,
			'user_id'                => $this->user_id ?: null,
			'browser_hash'           => '' !== $this->browser_hash ? $this->browser_hash : null,
			'status'                 => $this->status,
			'payment_reference'      => $this->payment_reference,
			'note'                   => $this->note,
			'receipt_file'           => $this->receipt_file,
			'receipt_name'           => $this->receipt_name,
			'receipt_mime'           => $this->receipt_mime,
			'ip_address'             => $this->ip_address,
			'review_note'            => $this->review_note,
			'reviewed_by'            => $this->reviewed_by ?: null,
			'reviewed_at'            => $this->reviewed_at?->format( 'Y-m-d H:i:s' ),
			'license_id'             => $this->license_id ?: null,
			'updated_at'             => $now->format( 'Y-m-d H:i:s' ),
		];

		if ( $this->id ) {
			$result = static::$DB->update( $table, $data, [ 'id' => $this->id ] );
		} else {
			$data['created_at'] = $now->format( 'Y-m-d H:i:s' );
			$result             = static::$DB->insert( $table, $data );
		}

		if ( false === $result ) {
			throw new DatabaseException( $this->id ? 'update_failed' : 'insert_failed', static::$DB->get_last_error() );
		}

		if ( ! $this->id ) {
			$this->id         = (int) $result;
			$this->created_at = $now;
		}

		$this->updated_at = $now;

		return true;
	}

	/**
	 * Delete the purchase and its history. Only a deletable purchase
	 * (is_deletable()) is deleted; the caller removes its receipt file.
	 *
	 * @return bool Whether it was deleted.
	 * @throws DatabaseException When the database refuses the delete.
	 */
	public function delete() : bool {
		if ( ! $this->id ) {
			return false;
		}

		return (bool) static::$DB->transactional( function ( Database $db ) : bool {
			$current = static::get_by_id_for_update( $this->id );

			if ( ! $current || ! $current->is_deletable() ) {
				return false;
			}

			if ( false === $db->delete( TableName::PURCHASE_EVENTS->table(), [ 'purchase_id' => $this->id ] )
				|| false === $db->delete( TableName::PURCHASES->table(), [ 'id' => $this->id ] ) ) {
				throw new DatabaseException( 'delete_failed', $db->get_last_error() );
			}

			return true;
		} );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * @param array<string, mixed> $where Column => value, all of them.
	 * @return static|null
	 */
	private static function get_one_by( array $where ) : ?static {
		$sql = static::query()->select( '*' )->from( TableName::PURCHASES->table() );

		foreach ( $where as $column => $value ) {
			if ( '' === $value ) {
				return null;
			}

			$sql->where( $column, '=', $value );
		}

		$data = static::$DB->get_row( $sql->order_by( 'id', 'ASC' )->limit( 1 )->build(), $sql->get_bindings() );

		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * @param list<static> $items
	 * @return array{items: list<static>, pagination: array{page: int, limit: int, total: int, total_pages: int}}
	 */
	private static function page( array $items, int $page, int $limit, int $total ) : array {
		return [
			'items'      => $items,
			'pagination' => [ 'page' => $page, 'limit' => $limit, 'total' => $total, 'total_pages' => (int) ceil( $total / $limit ) ],
		];
	}

	/**
	 * Build a purchase from a stored row.
	 *
	 * @param array<string, mixed> $data
	 * @return static
	 */
	public static function from_array( array $data ) : static {
		$static = new static();
		$terms  = json_decode( (string) ( $data['terms'] ?? '' ), true );

		$static->id                     = (int) ( $data['id'] ?? 0 );
		$static->checkout_id            = (string) ( $data['checkout_id'] ?? '' );
		$static->purchase_method        = (string) ( $data['purchase_method'] ?? '' );
		$static->provider_id            = (string) ( $data['provider_id'] ?? '' );
		$static->provider_reference     = (string) ( $data['provider_reference'] ?? '' );
		$static->subscription_reference = (string) ( $data['subscription_reference'] ?? '' );
		$static->tier_id                = (int) ( $data['tier_id'] ?? 0 );
		$static->app_id                 = (int) ( $data['app_id'] ?? 0 );
		$static->app_name               = (string) ( $data['app_name'] ?? '' );
		$static->tier_name              = (string) ( $data['tier_name'] ?? '' );
		$static->price                  = (string) ( $data['price'] ?? '' );
		$static->amount_minor           = isset( $data['amount_minor'] ) ? (int) $data['amount_minor'] : null;
		$static->currency               = (string) ( $data['currency'] ?? '' );
		$static->recurring              = ! empty( $data['recurring'] );
		$static->terms                  = is_array( $terms ) ? $terms : [];
		$static->renews_license_id      = (int) ( $data['renews_license_id'] ?? 0 );
		$static->buyer_name             = (string) ( $data['buyer_name'] ?? '' );
		$static->buyer_email            = (string) ( $data['buyer_email'] ?? '' );
		$static->user_id                = (int) ( $data['user_id'] ?? 0 );
		$static->browser_hash           = (string) ( $data['browser_hash'] ?? '' );
		$static->status                 = (string) ( $data['status'] ?? self::STATUS_STARTED );
		$static->payment_reference      = (string) ( $data['payment_reference'] ?? '' );
		$static->note                   = (string) ( $data['note'] ?? '' );
		$static->receipt_file           = (string) ( $data['receipt_file'] ?? '' );
		$static->receipt_name           = (string) ( $data['receipt_name'] ?? '' );
		$static->receipt_mime           = (string) ( $data['receipt_mime'] ?? '' );
		$static->ip_address             = (string) ( $data['ip_address'] ?? '' );
		$static->review_note            = (string) ( $data['review_note'] ?? '' );
		$static->reviewed_by            = (int) ( $data['reviewed_by'] ?? 0 );
		$static->license_id             = (int) ( $data['license_id'] ?? 0 );
		$static->set_date_prop( $data['reviewed_at'] ?? null, 'reviewed_at' );
		$static->set_date_prop( $data['created_at'] ?? null, 'created_at' );
		$static->set_date_prop( $data['updated_at'] ?? null, 'updated_at' );

		return $static;
	}
}
