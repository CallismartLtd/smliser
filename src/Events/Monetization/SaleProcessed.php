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
use SmartLicenseServer\Monetization\Sales\SaleEvent;

/**
 * A provider's sale event changed a license.
 *
 * Fired by SaleFulfillment after the license is saved, once per change:
 * not for a repeated purchase or an event already applied. Listen to it to
 * email the buyer, notify the seller, or sync another system:
 *
 *   smliser_events()->listen( SaleProcessed::class, function ( SaleProcessed $event ) {
 *       if ( SaleProcessed::ISSUED === $event->outcome ) { ... $event->license ... }
 *   } );
 */
final class SaleProcessed extends AbstractEvent {

	/** A license was issued for a new sale. */
	public const ISSUED = 'issued';

	/** The license's end moved. */
	public const RENEWED = 'renewed';

	/** The license was revoked. */
	public const REVOKED = 'revoked';

	/** The sale will not renew; the license runs to its end. */
	public const CANCELLED = 'cancelled';

	/**
	 * @param SaleEvent $sale    The provider's event.
	 * @param License   $license The license as saved.
	 * @param string    $outcome What changed: one of the constants.
	 */
	public function __construct(
		public readonly SaleEvent $sale,
		public readonly License $license,
		public readonly string $outcome
	) {
		parent::__construct();
	}
}
