<?php
/**
 * Provider-reported checkout status event.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use InvalidArgumentException;

/**
 * A payment state update for a checkout initiated by the core.
 *
 * This records operational states without issuing or changing a license.
 */
final class CheckoutStatusEvent {

	public const PENDING   = 'pending';
	public const PROCESSING = 'processing';
	public const FAILED    = 'failed';
	public const CANCELLED = 'cancelled';
	public const EXPIRED   = 'expired';

	/**
	 * @param string   $provider_id
	 * @param string   $checkout_id The opaque ID passed to the provider at checkout.
	 * @param string   $status
	 * @param string   $reference   Provider's payment or checkout reference, when known.
	 * @param string   $event_id    Stable provider event ID for deduplication.
	 * @param int|null $amount_minor Verified amount in minor currency units.
	 * @param string   $currency    Verified ISO 4217 currency code.
	 */
	public function __construct(
		public readonly string $provider_id,
		public readonly string $checkout_id,
		public readonly string $status,
		public readonly string $reference = '',
		public readonly string $event_id = '',
		public readonly ?int $amount_minor = null,
		public readonly string $currency = ''
	) {
		if ( '' === trim( $provider_id ) || '' === trim( $checkout_id ) ) {
			throw new InvalidArgumentException( 'A checkout status event needs its provider and checkout ID.' );
		}

		if ( ! in_array( $status, [ self::PENDING, self::PROCESSING, self::FAILED, self::CANCELLED, self::EXPIRED ], true ) ) {
			throw new InvalidArgumentException( sprintf( 'Unknown checkout status "%s".', $status ) );
		}

		if ( null !== $amount_minor && 0 > $amount_minor ) {
			throw new InvalidArgumentException( 'A checkout status amount cannot be negative.' );
		}
	}
}
