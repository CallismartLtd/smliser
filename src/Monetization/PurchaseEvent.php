<?php
/**
 * Purchase event class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Utils\DatePropertyAwareTrait;
use SmartLicenseServer\Utils\SanitizeAwareTrait;

/**
 * One entry in a purchase's history: something the provider reported or a
 * person did. Entries are only added, never changed.
 *
 * `provider_event_id` is the provider's ID of a notification: it is unique
 * per provider, so a notification delivered twice is recorded (and applied)
 * once. `reference` is a payment reference (a renewal's payment), so a
 * refund of that payment finds the purchase.
 */
final class PurchaseEvent extends DataStore {
	use DatePropertyAwareTrait;
	use SanitizeAwareTrait;

	/** The checkout was created. */
	public const STARTED = 'started';
	/** The provider started taking the payment. */
	public const PAYMENT_STARTED = 'payment_started';
	/** The buyer sent proof of a manual payment. */
	public const RECEIPT_SENT = 'receipt_sent';
	/** The provider says the payment is not settled yet. */
	public const PENDING = 'pending';
	/** The provider confirmed the payment. */
	public const PAID = 'paid';
	/** The provider confirmed a payment that differs from the quote. */
	public const AMOUNT_MISMATCH = 'amount_mismatch';
	/** The provider says the payment failed. */
	public const FAILED = 'failed';
	/** The buyer cancelled the checkout. */
	public const CANCELLED = 'cancelled';
	/** A reviewer confirmed the payment. */
	public const CONFIRMED = 'confirmed';
	/** A reviewer found no payment. */
	public const REJECTED = 'rejected';
	/** A reviewer's note. */
	public const NOTE = 'note';
	/** The subscription was charged again: the license was extended. */
	public const RENEWED = 'renewed';
	/** The payment was refunded: the license was revoked. */
	public const REFUNDED = 'refunded';
	/** The subscription will not renew. */
	public const SUBSCRIPTION_CANCELLED = 'subscription_cancelled';
	/** The buyer closed the payment widget before paying; the purchase is unchanged. */
	public const PAYMENT_ABANDONED = 'payment_abandoned';

	private int $id = 0;

	protected ?DateTimeImmutable $created_at = null;

	/**
	 * @param array<string, mixed> $metadata
	 */
	public function __construct(
		private int $purchase_id = 0,
		private string $event_type = '',
		private string $status = '',
		private string $provider_id = '',
		private string $provider_event_id = '',
		private string $reference = '',
		private string $body = '',
		private int $author_id = 0,
		private bool $sent_to_buyer = false,
		private array $metadata = []
	) {}

	public function get_id() : int {
		return $this->id;
	}

	public function get_purchase_id() : int {
		return $this->purchase_id;
	}

	public function get_event_type() : string {
		return $this->event_type;
	}

	/** The purchase status after this event; empty when it did not change it. */
	public function get_status() : string {
		return $this->status;
	}

	public function get_provider_id() : string {
		return $this->provider_id;
	}

	public function get_reference() : string {
		return $this->reference;
	}

	public function get_body() : string {
		return $this->body;
	}

	public function get_author_id() : int {
		return $this->author_id;
	}

	public function get_created_at() : ?DateTimeImmutable {
		return $this->created_at;
	}

	public function is_sent_to_buyer() : bool {
		return $this->sent_to_buyer;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_metadata() : array {
		return $this->metadata;
	}

	/**
	 * What happened, as people read it. Types written before 0.2.12 are
	 * named the way their purchases are now.
	 *
	 * @return string
	 */
	public function get_label() : string {
		return match ( $this->event_type ) {
			self::STARTED, 'checkout_started'                     => smliser__( 'Checkout started' ),
			self::PAYMENT_STARTED, 'hosted_checkout_ready', 'inline_checkout_ready' => smliser__( 'Payment started' ),
			self::RECEIPT_SENT, 'manual_submitted'                => smliser__( 'Receipt sent for review' ),
			self::PENDING, 'provider_pending', 'provider_processing' => smliser__( 'Payment pending' ),
			self::PAID, 'sale_purchased'                          => smliser__( 'Payment confirmed' ),
			self::AMOUNT_MISMATCH                                 => smliser__( 'Amount does not match' ),
			self::FAILED, 'provider_failed', 'provider_expired', 'checkout_initialization_failed' => smliser__( 'Payment failed' ),
			self::CANCELLED, 'provider_cancelled'                 => smliser__( 'Cancelled by the buyer' ),
			self::CONFIRMED, 'manual_approved', 'admin_provider_confirmed', 'admin_payment_attested' => smliser__( 'Payment confirmed by a reviewer' ),
			self::REJECTED, 'manual_rejected'                     => smliser__( 'Rejected' ),
			self::NOTE, 'review_note'                             => smliser__( 'Note' ),
			self::RENEWED, 'sale_renewed'                         => smliser__( 'Renewed' ),
			self::REFUNDED, 'sale_refunded'                       => smliser__( 'Refunded' ),
			self::SUBSCRIPTION_CANCELLED, 'sale_cancelled'        => smliser__( 'Automatic renewal stopped' ),
			self::PAYMENT_ABANDONED                               => smliser__( 'Payment abandoned' ),
			default                                               => smliser__( 'Event' ),
		};
	}

	/**
	 * Add an entry to a purchase's history.
	 *
	 * @param Purchase             $purchase
	 * @param string               $event_type        One of the class constants.
	 * @param string               $status            The purchase status after it; empty for no change.
	 * @param string               $body              Plain text: a note, a reason.
	 * @param string               $provider_event_id The provider's ID of the notification; empty for none.
	 * @param string               $reference         A payment reference; empty for none.
	 * @param int                  $author_id         The person who did it; 0 for the provider or the buyer.
	 * @param bool                 $sent_to_buyer     Whether the body was emailed to the buyer.
	 * @param array<string, mixed> $metadata
	 * @return self
	 * @throws DatabaseException When it cannot be saved, e.g. a provider event ID recorded before.
	 */
	public static function record(
		Purchase $purchase,
		string $event_type,
		string $status = '',
		string $body = '',
		string $provider_event_id = '',
		string $reference = '',
		int $author_id = 0,
		bool $sent_to_buyer = false,
		array $metadata = []
	) : self {
		$event = new self(
			$purchase->get_id(),
			static::sanitize_text( $event_type ),
			static::sanitize_text( $status ),
			$purchase->get_provider_id(),
			substr( static::sanitize_text( $provider_event_id ), 0, 191 ),
			substr( static::sanitize_text( $reference ), 0, 191 ),
			static::sanitize_textarea( $body ),
			max( 0, $author_id ),
			$sent_to_buyer,
			$metadata
		);
		$event->save();

		return $event;
	}

	/**
	 * Whether a provider's notification was recorded before.
	 *
	 * @param string $provider_id
	 * @param string $provider_event_id
	 * @return bool
	 */
	public static function provider_event_exists( string $provider_id, string $provider_event_id ) : bool {
		if ( '' === $provider_id || '' === $provider_event_id ) {
			return false;
		}

		$sql = static::query()->select( 'id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', $provider_id )
			->where( 'provider_event_id', '=', $provider_event_id )
			->limit( 1 );

		return (bool) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * Whether this purchase already recorded a payment abandonment since a
	 * moment, so a widget that reports dismissal repeatedly is not recorded
	 * again.
	 *
	 * @param int               $purchase_id
	 * @param DateTimeImmutable $since
	 * @return bool
	 */
	public static function abandoned_since( int $purchase_id, DateTimeImmutable $since ) : bool {
		if ( $purchase_id <= 0 ) {
			return false;
		}

		$sql = static::query()->select( 'id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'purchase_id', '=', $purchase_id )
			->where( 'event_type', '=', self::PAYMENT_ABANDONED )
			->where( 'created_at', '>=', $since->format( 'Y-m-d H:i:s' ) )
			->limit( 1 );

		return (bool) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * The purchase whose history holds a payment reference (a renewal's payment).
	 *
	 * @param string $provider_id
	 * @param string $reference
	 * @return int The purchase ID; 0 for none.
	 */
	public static function purchase_id_for_reference( string $provider_id, string $reference ) : int {
		if ( '' === $provider_id || '' === $reference ) {
			return 0;
		}

		$sql = static::query()->select( 'purchase_id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', $provider_id )
			->where( 'reference', '=', $reference )
			->order_by( 'id', 'ASC' )->limit( 1 );

		return (int) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * @param int $id
	 * @return self|null
	 */
	public static function get_by_id( int $id ) : ?self {
		$data = $id > 0 ? static::fetch_by( 'id', $id, TableName::PURCHASE_EVENTS->table() ) : null;

		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * A purchase's history, oldest first.
	 *
	 * @param int $purchase_id
	 * @return list<self>
	 */
	public static function get_for_purchase( int $purchase_id ) : array {
		$sql = static::query()->select( '*' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'purchase_id', '=', $purchase_id )
			->order_by( 'id', 'ASC' );

		return array_map( [ static::class, 'from_array' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) );
	}

	/**
	 * @return bool
	 * @throws DatabaseException
	 */
	public function save() : bool {
		$now    = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$result = static::$DB->insert( TableName::PURCHASE_EVENTS->table(), [
			'purchase_id'       => $this->purchase_id,
			'provider_id'       => '' !== $this->provider_id ? $this->provider_id : null,
			'provider_event_id' => '' !== $this->provider_event_id ? $this->provider_event_id : null,
			'reference'         => '' !== $this->reference ? $this->reference : null,
			'event_type'        => $this->event_type,
			'status'            => '' !== $this->status ? $this->status : null,
			'author_id'         => $this->author_id ?: null,
			'body'              => $this->body,
			'sent_to_buyer'     => $this->sent_to_buyer ? 1 : 0,
			'metadata'          => [] === $this->metadata ? null : json_encode( $this->metadata, JSON_THROW_ON_ERROR ),
			'created_at'        => $now->format( 'Y-m-d H:i:s' ),
		] );

		if ( false === $result ) {
			throw new DatabaseException( 'insert_failed', static::$DB->get_last_error() );
		}

		$this->id         = (int) $result;
		$this->created_at = $now;

		return true;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return self
	 */
	public static function from_array( array $data ) : self {
		$metadata = json_decode( (string) ( $data['metadata'] ?? '' ), true );
		$event    = new self(
			(int) ( $data['purchase_id'] ?? 0 ),
			(string) ( $data['event_type'] ?? '' ),
			(string) ( $data['status'] ?? '' ),
			(string) ( $data['provider_id'] ?? '' ),
			(string) ( $data['provider_event_id'] ?? '' ),
			(string) ( $data['reference'] ?? '' ),
			(string) ( $data['body'] ?? '' ),
			(int) ( $data['author_id'] ?? 0 ),
			! empty( $data['sent_to_buyer'] ),
			is_array( $metadata ) ? $metadata : []
		);
		$event->id = (int) ( $data['id'] ?? 0 );
		$event->set_date_prop( $data['created_at'] ?? null, 'created_at' );

		return $event;
	}
}
