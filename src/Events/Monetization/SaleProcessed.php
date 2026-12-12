<?php
/**
 * Sale processed event class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Events\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Events\Monetization;

use SmartLicenseServer\Events\AbstractEvent;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\Purchase;

/**
 * A sale changed a license.
 *
 * Fired after the license is saved, once per change: not for a repeated
 * confirmation or a notification already applied. Fired for on-site sales
 * (SalesService), free claims and remote stores (the Licensing API).
 *
 *   smliser_events()->listen( SaleProcessed::class, function ( SaleProcessed $event ) : void {
 *       if ( SaleProcessed::ISSUED === $event->outcome ) { ... $event->license ... }
 *   } );
 */
final class SaleProcessed extends AbstractEvent {

	/** A license was issued. */
	public const ISSUED = 'issued';

	/** The license's end moved (a renewal). */
	public const RENEWED = 'renewed';

	/** The license was revoked (a refund). */
	public const REVOKED = 'revoked';

	/** The subscription will not renew; the license runs to its end. */
	public const CANCELLED = 'cancelled';

	/**
	 * @param string        $outcome     What changed: one of the constants.
	 * @param License       $license     The license as saved.
	 * @param string        $provider_id Who sold it: an on-site provider, "remote:<service account ID>", or "free".
	 * @param Purchase|null $purchase    The on-site purchase; null for remote sales and free claims.
	 */
	public function __construct(
		public readonly string $outcome,
		public readonly License $license,
		public readonly string $provider_id,
		public readonly ?Purchase $purchase = null
	) {
		parent::__construct();
	}
}
