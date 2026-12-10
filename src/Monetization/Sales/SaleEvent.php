<?php
/**
 * Sale event class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Something that happened to a sale, as a provider reports it.
 *
 * A provider that receives webhooks (WebhookProviderInterface) turns each
 * of its notifications into one of these; the core then changes the
 * license (SaleFulfillment). The provider never touches licenses itself.
 *
 * A sale is identified by the provider ID and the provider's reference for
 * it (an order, subscription or checkout ID: whatever stays the same for the
 * life of the sale). The license issued for it carries both, so every later
 * event of the same sale finds it.
 *
 * Types:
 *   purchased  Issue a license from the tier. Repeating it never issues twice.
 *   renewed    Move the license's end: to $ends_at, or one term of its tier
 *              past the later of now and its current end.
 *   refunded   Revoke the license: it stops working everywhere, for good.
 *   cancelled  The sale will not renew. The license keeps working until its
 *              end date; nothing else changes.
 *
 * $event_id is the provider's ID of the notification itself, when it has
 * one: an event already applied to the license is skipped, so a renewal
 * delivered twice extends once.
 */
final class SaleEvent {

	public const PURCHASED = 'purchased';
	public const RENEWED   = 'renewed';
	public const REFUNDED  = 'refunded';
	public const CANCELLED = 'cancelled';

	/**
	 * @param string                 $type           One of the type constants.
	 * @param string                 $provider_id    The provider that sold it, with its channel when it has one
	 *                                               ("<provider>[:<channel>]"): the tier's provider ID.
	 * @param string                 $reference      The provider's reference for the sale.
	 * @param string                 $event_id       The provider's ID of this notification; empty for none.
	 * @param int                    $tier_id        The tier sold (purchased only).
	 * @param string                 $licensee_email Where the license is delivered (purchased only).
	 * @param string                 $licensee_name  The buyer's name (purchased only).
	 * @param DateTimeImmutable|null $ends_at        The license's new end (renewed only); null to add one term.
	 * @param string                 $checkout_id    Core checkout ID, when the sale started on this server.
	 * @param int|null               $amount_minor   Verified payment amount in minor currency units.
	 * @param string                 $currency       Verified ISO 4217 currency code.
	 * @throws InvalidArgumentException For an unknown type or a missing provider ID or reference.
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $provider_id,
		public readonly string $reference,
		public readonly string $event_id = '',
		public readonly int $tier_id = 0,
		public readonly string $licensee_email = '',
		public readonly string $licensee_name = '',
		public readonly ?DateTimeImmutable $ends_at = null,
		public readonly string $checkout_id = '',
		public readonly ?int $amount_minor = null,
		public readonly string $currency = ''
	) {
		if ( ! in_array( $type, self::types(), true ) ) {
			throw new InvalidArgumentException( sprintf( 'Unknown sale event type "%s".', $type ) );
		}

		if ( '' === trim( $provider_id ) || '' === trim( $reference ) ) {
			throw new InvalidArgumentException( 'A sale event needs the provider ID and the sale reference.' );
		}

		if ( null !== $amount_minor && 0 > $amount_minor ) {
			throw new InvalidArgumentException( 'A sale event amount cannot be negative.' );
		}
	}

	/**
	 * A new sale: issue a license from the tier.
	 */
	public static function purchased(
		string $provider_id,
		string $reference,
		int $tier_id,
		string $licensee_email,
		string $licensee_name = '',
		string $event_id = '',
		string $checkout_id = '',
		?int $amount_minor = null,
		string $currency = ''
	) : self {
		return new self(
			self::PURCHASED,
			$provider_id,
			$reference,
			$event_id,
			$tier_id,
			$licensee_email,
			$licensee_name,
			checkout_id: $checkout_id,
			amount_minor: $amount_minor,
			currency: $currency
		);
	}

	/**
	 * A renewal: move the license's end.
	 *
	 * @param DateTimeImmutable|null $ends_at The new end, as the provider has it; null to add one term of the tier.
	 */
	public static function renewed(
		string $provider_id,
		string $reference,
		?DateTimeImmutable $ends_at = null,
		string $event_id = '',
		string $checkout_id = '',
		?int $amount_minor = null,
		string $currency = ''
	) : self {
		return new self(
			self::RENEWED,
			$provider_id,
			$reference,
			$event_id,
			ends_at: $ends_at,
			checkout_id: $checkout_id,
			amount_minor: $amount_minor,
			currency: $currency
		);
	}

	/**
	 * A refund or chargeback: revoke the license.
	 */
	public static function refunded(
		string $provider_id,
		string $reference,
		string $event_id = '',
		string $checkout_id = '',
		?int $amount_minor = null,
		string $currency = ''
	) : self {
		return new self( self::REFUNDED, $provider_id, $reference, $event_id, checkout_id: $checkout_id, amount_minor: $amount_minor, currency: $currency );
	}

	/**
	 * A cancelled subscription: the license runs to its end and is not renewed.
	 */
	public static function cancelled(
		string $provider_id,
		string $reference,
		string $event_id = '',
		string $checkout_id = '',
		?int $amount_minor = null,
		string $currency = ''
	) : self {
		return new self( self::CANCELLED, $provider_id, $reference, $event_id, checkout_id: $checkout_id, amount_minor: $amount_minor, currency: $currency );
	}

	/**
	 * Every type.
	 *
	 * @return list<string>
	 */
	public static function types() : array {
		return [ self::PURCHASED, self::RENEWED, self::REFUNDED, self::CANCELLED ];
	}

	/**
	 * The event as an array, e.g. for a log or an event listener.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array() : array {
		return [
			'type'           => $this->type,
			'provider_id'    => $this->provider_id,
			'reference'      => $this->reference,
			'event_id'       => $this->event_id,
			'tier_id'        => $this->tier_id,
			'licensee_email' => $this->licensee_email,
			'licensee_name'  => $this->licensee_name,
			'ends_at'        => $this->ends_at?->format( DATE_ATOM ),
			'checkout_id'    => $this->checkout_id,
			'amount_minor'   => $this->amount_minor,
			'currency'       => $this->currency,
		];
	}
}
