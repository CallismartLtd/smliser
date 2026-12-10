<?php
/**
 * Purchase event record.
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
 * An append-only normalized provider or reviewer event for a purchase.
 */
final class PurchaseEvent extends DataStore {
	use DatePropertyAwareTrait;
	use SanitizeAwareTrait;

	protected ?DateTimeImmutable $created_at = null;

	public function __construct(
		private int $purchase_id = 0,
		private string $event_type = '',
		private string $status = '',
		private string $provider_id = '',
		private string $provider_event_id = '',
		private string $body = '',
		private int $author_id = 0,
		private bool $sent_to_buyer = false,
		private array $metadata = []
	) {}

	public function get_purchase_id() : int {
		return $this->purchase_id;
	}

	public function get_event_type() : string {
		return $this->event_type;
	}

	public function get_status() : string {
		return $this->status;
	}

	public function get_label() : string {
		return match ( $this->event_type ) {
			'checkout_started' => smliser__( 'Started' ),
			'inline_checkout_ready', 'hosted_checkout_ready', 'provider_pending', 'manual_submitted' => smliser__( 'Pending' ),
			'provider_processing', 'checkout_initialization_uncertain' => smliser__( 'Processing' ),
			'sale_reference' => smliser__( 'Provider reference' ),
			'checkout_initialization_failed', 'provider_failed' => smliser__( 'Failed' ),
			'provider_cancelled', 'sale_cancelled' => smliser__( 'Cancelled' ),
			'provider_expired' => smliser__( 'Expired' ),
			'sale_purchased' => smliser__( 'Purchase' ),
			'sale_renewed' => smliser__( 'Updated' ),
			'sale_refunded' => smliser__( 'Refunded' ),
			'manual_approved' => smliser__( 'Approved' ),
			'admin_provider_confirmed' => smliser__( 'Provider payment verified by administrator' ),
			'admin_payment_attested' => smliser__( 'Payment attested by administrator' ),
			'manual_rejected' => smliser__( 'Rejected' ),
			'review_note' => smliser__( 'Notes' ),
			default => smliser__( 'Event' ),
		};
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
	 * Store one event. The provider event ID is unique per provider.
	 *
	 * @param array<string,mixed> $metadata
	 */
	public static function record(
		PurchaseRequest $purchase,
		string $event_type,
		string $status = '',
		string $provider_id = '',
		string $provider_event_id = '',
		string $body = '',
		array $metadata = [],
		int $author_id = 0,
		bool $sent_to_buyer = false
	) : self {
		$event = new self(
			$purchase->get_id(),
			static::sanitize_text( $event_type ),
			static::sanitize_text( $status ),
			static::sanitize_text( $provider_id ?: $purchase->get_provider_id() ),
			static::sanitize_text( $provider_event_id ),
			static::sanitize_textarea( $body ),
			max( 0, $author_id ),
			$sent_to_buyer,
			$metadata
		);
		$event->save();

		return $event;
	}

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

	public static function sale_reference_exists( int $purchase_id, string $provider_id, string $reference ) : bool {
		if ( $purchase_id <= 0 || '' === $provider_id || '' === $reference ) {
			return false;
		}

		$sql = static::query()->select( 'id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'purchase_id', '=', $purchase_id )
			->where( 'provider_id', '=', $provider_id )
			->where( 'event_type', '=', 'sale_reference' )
			->where( 'body', '=', $reference )
			->limit( 1 );

		return (bool) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	public static function provider_event_purchase_id( string $provider_id, string $provider_event_id ) : int {
		if ( '' === $provider_id || '' === $provider_event_id ) {
			return 0;
		}
		$sql = static::query()->select( 'purchase_id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', $provider_id )
			->where( 'provider_event_id', '=', $provider_event_id )
			->limit( 1 );
		return (int) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * @return list<self>
	 */
	public static function get_for_purchase( int $purchase_id ) : array {
		$sql = static::query()->select( '*' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'purchase_id', '=', $purchase_id )
			->order_by( 'id', 'ASC' );

		return array_map( [ static::class, 'from_array' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) );
	}

	public function save() : bool {
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$result = static::$DB->insert(
			TableName::PURCHASE_EVENTS->table(),
			[
				'purchase_id'      => $this->purchase_id,
				'provider_id'      => '' !== $this->provider_id ? $this->provider_id : null,
				'provider_event_id' => '' !== $this->provider_event_id ? $this->provider_event_id : null,
				'event_type'       => $this->event_type,
				'status'           => '' !== $this->status ? $this->status : null,
				'author_id'        => $this->author_id ?: null,
				'body'             => $this->body,
				'sent_to_buyer'    => $this->sent_to_buyer ? 1 : 0,
				'metadata'         => [] === $this->metadata ? null : json_encode( $this->metadata, JSON_THROW_ON_ERROR ),
				'created_at'       => $now->format( 'Y-m-d H:i:s' ),
			]
		);

		if ( false === $result ) {
			throw new DatabaseException( 'insert_failed', static::$DB->get_last_error() );
		}

		return true;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function from_array( array $data ) : self {
		$event = new self(
			(int) ( $data['purchase_id'] ?? 0 ),
			(string) ( $data['event_type'] ?? '' ),
			(string) ( $data['status'] ?? '' ),
			(string) ( $data['provider_id'] ?? '' ),
			(string) ( $data['provider_event_id'] ?? '' ),
			(string) ( $data['body'] ?? '' ),
			(int) ( $data['author_id'] ?? 0 ),
			(bool) ( $data['sent_to_buyer'] ?? false ),
			json_decode( (string) ( $data['metadata'] ?? '' ), true ) ?: []
		);
		$event->set_date_prop( $data['created_at'] ?? null, 'created_at' );

		return $event;
	}
}
