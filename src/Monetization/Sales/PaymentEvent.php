<?php
/**
 * Payment event class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use DateTimeImmutable;

/**
 * Something a provider's webhook reports (WebhookProviderInterface).
 *
 *   paid( $checkout_id, $reference, $amount_minor, $currency, $subscription_reference, $event_id )
 *       The purchase was paid: handled exactly like PaymentResult::paid().
 *   check( $checkout_id )
 *       Something changed: the server calls verify_payment() for the purchase.
 *   failed( $checkout_id, $event_id )
 *       The payment failed; ignored once the purchase is paid.
 *   renewed( $subscription_reference, $reference, $amount_minor, $currency, $event_id, $paid_until )
 *       The subscription was charged again: the license is extended one
 *       term, or to $paid_until.
 *   refunded( $reference, $event_id )
 *       The payment with this reference was refunded: its license is revoked.
 *   cancelled( $subscription_reference, $event_id )
 *       The subscription will not renew; the license runs to its end.
 *
 * $event_id is the platform's ID of the notification: an event recorded
 * before is skipped.
 */
final class PaymentEvent {

	public const PAID      = 'paid';
	public const CHECK     = 'check';
	public const FAILED    = 'failed';
	public const RENEWED   = 'renewed';
	public const REFUNDED  = 'refunded';
	public const CANCELLED = 'cancelled';

	private function __construct(
		public readonly string $type,
		public readonly string $checkout_id = '',
		public readonly string $reference = '',
		public readonly int $amount_minor = 0,
		public readonly string $currency = '',
		public readonly string $subscription_reference = '',
		public readonly string $event_id = '',
		public readonly ?DateTimeImmutable $paid_until = null
	) {}

	public static function paid( string $checkout_id, string $reference, int $amount_minor, string $currency, string $subscription_reference = '', string $event_id = '' ) : self {
		return new self( self::PAID, strtolower( trim( $checkout_id ) ), trim( $reference ), $amount_minor, strtoupper( trim( $currency ) ), trim( $subscription_reference ), trim( $event_id ) );
	}

	public static function check( string $checkout_id ) : self {
		return new self( self::CHECK, strtolower( trim( $checkout_id ) ) );
	}

	public static function failed( string $checkout_id, string $event_id = '' ) : self {
		return new self( self::FAILED, strtolower( trim( $checkout_id ) ), event_id: trim( $event_id ) );
	}

	public static function renewed( string $subscription_reference, string $reference, int $amount_minor, string $currency, string $event_id = '', ?DateTimeImmutable $paid_until = null ) : self {
		return new self( self::RENEWED, '', trim( $reference ), $amount_minor, strtoupper( trim( $currency ) ), trim( $subscription_reference ), trim( $event_id ), $paid_until );
	}

	public static function refunded( string $reference, string $event_id = '' ) : self {
		return new self( self::REFUNDED, reference: trim( $reference ), event_id: trim( $event_id ) );
	}

	public static function cancelled( string $subscription_reference, string $event_id = '' ) : self {
		return new self( self::CANCELLED, subscription_reference: trim( $subscription_reference ), event_id: trim( $event_id ) );
	}

	/**
	 * The payment this event reports as a PaymentResult (for paid events).
	 *
	 * @return PaymentResult
	 */
	public function to_result() : PaymentResult {
		return self::PAID === $this->type
			? PaymentResult::paid( $this->reference, $this->amount_minor, $this->currency, $this->subscription_reference )
			: ( self::FAILED === $this->type ? PaymentResult::failed() : PaymentResult::pending() );
	}
}
