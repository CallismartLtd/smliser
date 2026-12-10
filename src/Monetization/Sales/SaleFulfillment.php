<?php
/**
 * Sale fulfillment class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use DateTimeImmutable;
use DateTimeZone;
use Callismart\DBPrism\Database;
use SmartLicenseServer\Events\EventDispatcher;
use SmartLicenseServer\Events\Monetization\SaleProcessed;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\LicensingService;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Security\Actors\User;

/**
 * Turns a provider's sale events into license changes.
 *
 * Providers report what happened (SaleEvent); this class decides what it
 * means for the license, through the Licensing API (LicensingService), the
 * same way for every provider:
 *
 *   purchased  issue a license from the tier; a repeated purchase returns
 *              the license already issued for that reference.
 *   renewed    move its end to the event's date, or one term of its tier
 *              past the later of now and its current end.
 *   refunded   revoke it.
 *   cancelled  record that the sale will not renew; it runs to its end.
 *
 * An event whose $event_id the license has already applied is skipped, so a
 * notification delivered twice changes the license once. Each change fires
 * SaleProcessed.
 *
 * Methods do not throw: they return the result, or an Exception whose data
 * has an HTTP "status" (4xx: retrying cannot help; 5xx: it may).
 */
class SaleFulfillment {

	/**
	 * License meta key: the provider event IDs already applied, newest last.
	 */
	public const META_APPLIED_EVENTS = 'sale_applied_events';

	/**
	 * License meta key: when the sale was cancelled (it will not renew).
	 */
	public const META_CANCELLED_AT = 'sale_cancelled_at';

	/**
	 * @param LicensingService     $licensing The Licensing API.
	 * @param EventDispatcher|null $events    Where SaleProcessed is fired; the app's dispatcher when null.
	 * @param PurchaseLedger|null  $purchases The shared purchase ledger.
	 */
	public function __construct(
		protected LicensingService $licensing,
		protected ?EventDispatcher $events = null,
		protected ?PurchaseLedger $purchases = null
	) {}

	/**
	 * Apply a sale event to its license.
	 *
	 * @param SaleEvent $sale The event, as the provider reported it.
	 * @return array{license: License, outcome: string}|Exception The license and what happened to it:
	 *         a SaleProcessed outcome, or "unchanged" for a repeat.
	 */
	public function process( SaleEvent $sale ) : array|Exception {
		return $this->process_event( $sale );
	}

	/**
	 * Complete a browser-bound hosted checkout only if its original purchase
	 * still matches under the same locks used by refunds and deletion.
	 */
	public function process_verified_checkout( SaleEvent $sale, int $purchase_id, string $browser_hash, ?User $buyer = null ) : array|Exception {
		if ( SaleEvent::PURCHASED !== $sale->type || $purchase_id <= 0 || '' === $sale->checkout_id
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/', $browser_hash ) ) {
			return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
		}
		return $this->process_event( $sale, static function () use ( $sale, $purchase_id, $browser_hash, $buyer ) : true|Exception {
			$purchase = Purchase::get_by_id_for_update( $purchase_id );
			$expected = $purchase?->hosted_checkout_expected_payment();
			if ( ! $purchase || 'provider' !== $purchase->get_purchase_method()
				|| ! in_array( $purchase->get_status(), [ Purchase::STATUS_STARTED, Purchase::STATUS_PENDING, Purchase::STATUS_PROCESSING, Purchase::STATUS_FULFILLED, Purchase::STATUS_CANCELLED, Purchase::STATUS_FAILED, Purchase::STATUS_EXPIRED ], true )
				|| $purchase->get_checkout_id() !== $sale->checkout_id
				|| $purchase->get_provider_id() !== $sale->provider_id
				|| $purchase->get_provider_reference() !== $sale->reference
				|| $purchase->get_tier_id() !== $sale->tier_id
				|| null === $expected || $expected['amount_minor'] !== $sale->amount_minor || $expected['currency'] !== $sale->currency
				|| ! ( $buyer ? $purchase->belongs_to_buyer( $buyer ) : $purchase->is_bound_to_browser( $browser_hash ) ) ) {
				return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
			}
			return true;
		} );
	}

	private function process_event( SaleEvent $sale, ?callable $validate_locked = null ) : array|Exception {
		try {
			$result = $this->with_locked_sale( $sale, function () use ( $sale, $validate_locked ) : array {
				if ( null !== $validate_locked ) {
					$valid = $validate_locked();
					if ( $valid instanceof Exception ) {
						throw $valid;
					}
				}
				$result = $this->process_locked( $sale );
				if ( $result instanceof Exception ) {
					throw $result;
				}

				return $result;
			} );
		} catch ( DatabaseException $e ) {
			return new Exception( 'purchase_event_not_recorded', smliser__( 'The provider event could not be recorded.' ), [ 'status' => 500 ] );
		} catch ( Exception $e ) {
			return $e;
		} catch ( \Throwable $e ) {
			return new Exception( 'purchase_event_not_recorded', smliser__( 'The provider event could not be recorded.' ), [ 'status' => 500 ] );
		}

		if ( isset( $result['previous_status'] ) ) {
			$this->licensing->log_status_change( $result['license'], $result['previous_status'], [
				'comment' => sprintf( 'Revoked: the sale %s was refunded (%s)', $sale->reference, $sale->provider_id ),
			] );
			unset( $result['previous_status'] );
		}
		if ( 'unchanged' !== $result['outcome'] ) {
			$this->fire( $sale, $result['license'], $result['outcome'] );
		}

		return $result;
	}

	/**
	 * Use the same tier-then-purchase lock order as deletion and checkout.
	 * The preliminary lookup only selects the lock; validation runs afterwards.
	 */
	protected function with_locked_sale( SaleEvent $sale, callable $work ) : array {
		$context = ( $this->purchases ?? new PurchaseLedger() )->sale_lock_context( $sale );
		$tier_id = $context['tier_id'];
		$purchase_id = $context['purchase_id'];
		$transaction_db = null;
		$result = Purchase::transactional( function ( Database $db ) use ( $tier_id, $purchase_id, $work, $sale, &$transaction_db ) : array {
			$transaction_db = $db;
			if ( $db->get_last_error() ) {
				throw new DatabaseException( 'transaction_failed', $db->get_last_error() );
			}
			$locked = false;
			if ( $tier_id > 0 ) {
				$locked = Purchase::lock_tier( $tier_id );
				if ( $db->get_last_error() ) {
					throw new DatabaseException( 'transaction_failed', $db->get_last_error() );
				}
				if ( ! $locked && SaleEvent::PURCHASED === $sale->type ) {
					$valid = $this->validate_sale_checkout( $sale );
					if ( $valid instanceof Exception ) {
						throw $valid;
					}
					throw new DatabaseException( 'transaction_failed', 'The pricing tier could not be locked.' );
				}
			}
			if ( $purchase_id > 0 ) {
				$current = Purchase::get_by_id_for_update( $purchase_id );
				if ( $db->get_last_error() ) {
					throw new DatabaseException( 'transaction_failed', $db->get_last_error() );
				}
				if ( $current && $current->get_tier_id() !== $tier_id ) {
					throw new DatabaseException( 'transaction_failed', 'The purchase tier changed while acquiring its lock.' );
				}
			}
			if ( ! $locked && SaleEvent::PURCHASED !== $sale->type ) {
				if ( ! ( $this->purchases ?? new PurchaseLedger() )->lock_sale_license( $sale ) ) {
					$valid = $this->validate_sale_checkout( $sale );
					if ( $valid instanceof Exception ) {
						throw $valid;
					}
					throw $this->sale_not_found( $sale );
				}
			}

			return $work();
		} );
		if ( $transaction_db?->get_last_error() ) {
			$error = $transaction_db->get_last_error();
			$transaction_db->rollback();
			throw new DatabaseException( 'transaction_failed', $error );
		}

		return $result;
	}

	/**
	 * Validate and apply the event while holding the serialization locks.
	 */
	protected function process_locked( SaleEvent $sale ) : array|Exception {
		$valid = $this->validate_sale_checkout( $sale );

		if ( $valid instanceof Exception ) {
			return $valid;
		}

		if ( SaleEvent::PURCHASED === $sale->type ) {
			return $this->purchase( $sale );
		}

		$license = $this->licensing->find_by_reference( $sale->provider_id, $sale->reference );

		if ( null === $license ) {
			return $this->sale_not_found( $sale );
		}

		if ( $this->already_applied( $license, $sale ) ) {
			$ledger = $this->record_purchase( $sale, $license );

			if ( $ledger instanceof Exception ) {
				return $ledger;
			}

			return [ 'license' => $license, 'outcome' => 'unchanged' ];
		}

		$previous_status = SaleEvent::REFUNDED === $sale->type ? $license->get_status() : null;
		$result = match ( $sale->type ) {
			SaleEvent::RENEWED  => $this->renew( $license, $sale ),
			SaleEvent::REFUNDED => $this->licensing->set_status( $license, License::STATUS_REVOKED ),
			default             => true,
		};

		if ( $result instanceof Exception ) {
			return $result;
		}

		if ( SaleEvent::CANCELLED === $sale->type ) {
			$license->set_meta( self::META_CANCELLED_AT, $this->now()->format( 'Y-m-d H:i:s' ) );
		}

		$this->remember( $license, $sale );

		$outcome = match ( $sale->type ) {
			SaleEvent::RENEWED  => SaleProcessed::RENEWED,
			SaleEvent::REFUNDED => SaleProcessed::REVOKED,
			default             => SaleProcessed::CANCELLED,
		};

		$saved = $this->persist( $license );

		if ( $saved instanceof Exception ) {
			return $saved;
		}

		$ledger = $this->record_purchase( $sale, $license );

		if ( $ledger instanceof Exception ) {
			return $ledger;
		}

		$result = [ 'license' => $license, 'outcome' => $outcome ];
		if ( null !== $previous_status ) {
			$result['previous_status'] = $previous_status;
		}

		return $result;
	}

	private function sale_not_found( SaleEvent $sale ) : Exception {
		return new Exception(
			'sale_not_found',
			/* translators: 1: the provider's reference for the sale, 2: the provider ID. */
			sprintf( smliser__( 'No license was issued for the sale "%1$s" of the provider "%2$s".' ), $sale->reference, $sale->provider_id ),
			[ 'status' => 404 ]
		);
	}

	protected function validate_sale_checkout( SaleEvent $sale ) : true|Exception {
		return ( $this->purchases ?? new PurchaseLedger() )->validate_sale_checkout( $sale );
	}

	/**
	 * Issue the license of a new sale.
	 *
	 * @param SaleEvent $sale
	 * @return array{license: License, outcome: string}|Exception
	 */
	protected function purchase( SaleEvent $sale ) : array|Exception {
		$existing = $this->licensing->find_by_reference( $sale->provider_id, $sale->reference );

		if ( null !== $existing ) {
			$ledger = $this->record_purchase( $sale, $existing );

			if ( $ledger instanceof Exception ) {
				return $ledger;
			}

			return [ 'license' => $existing, 'outcome' => 'unchanged' ];
		}

		$tier = $this->find_tier( $sale->tier_id );

		if ( null === $tier ) {
			return new Exception( 'tier_not_found', smliser__( 'The pricing tier does not exist.' ), [ 'status' => 404 ] );
		}

		$license = $this->licensing->issue( $tier, $sale->licensee_email, $sale->licensee_name, $sale->provider_id, $sale->reference );

		if ( $license instanceof Exception ) {
			return $license;
		}

		if ( '' !== $sale->event_id ) {
			$this->remember( $license, $sale );
			$saved = $this->persist( $license );

			if ( $saved instanceof Exception ) {
				return $saved;
			}
		}

		$ledger = $this->record_purchase( $sale, $license );

		if ( $ledger instanceof Exception ) {
			return $ledger;
		}

		return [ 'license' => $license, 'outcome' => SaleProcessed::ISSUED ];
	}

	/**
	 * Move the end of a renewed license.
	 *
	 * @param License   $license
	 * @param SaleEvent $sale
	 * @return true|Exception
	 */
	protected function renew( License $license, SaleEvent $sale ) : true|Exception {
		if ( null !== $sale->ends_at ) {
			$license->set_meta( self::META_CANCELLED_AT, '' );

			return $this->licensing->extend( $license, $sale->ends_at );
		}

		$tier = $this->find_tier( $license->get_tier_id() );

		if ( null === $tier ) {
			return new Exception( 'tier_not_found', smliser__( 'The license has no pricing tier to renew it by; report the new end date instead.' ), [ 'status' => 422 ] );
		}

		$now  = $this->now();
		$end  = $license->get_end_date();
		$from = null !== $end && $end > $now ? $end : $now;

		$license->set_meta( self::META_CANCELLED_AT, '' );

		return $this->licensing->extend( $license, $tier->calculate_end_date( $from ) );
	}

	/**
	 * Whether the license has already applied this event.
	 *
	 * @param License   $license
	 * @param SaleEvent $sale
	 * @return bool
	 */
	protected function already_applied( License $license, SaleEvent $sale ) : bool {
		return '' !== $sale->event_id && in_array( self::event_key( $sale->event_id ), $this->applied_events( $license ), true );
	}

	/**
	 * Remember that the license applied this event.
	 *
	 * @param License   $license
	 * @param SaleEvent $sale
	 * @return void
	 */
	protected function remember( License $license, SaleEvent $sale ) : void {
		if ( '' === $sale->event_id ) {
			return;
		}

		$applied   = $this->applied_events( $license );
		$applied[] = self::event_key( $sale->event_id );

		// Comma-separated: stored license meta keeps commas, not line breaks.
		$license->set_meta( self::META_APPLIED_EVENTS, implode( ',', $applied ) );
	}

	/**
	 * The event IDs a license has applied.
	 *
	 * @param License $license
	 * @return list<string>
	 */
	protected function applied_events( License $license ) : array {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $license->get_meta( self::META_APPLIED_EVENTS, '' ) ) ) ) );
	}

	/**
	 * An event ID as stored: without commas or spaces, at most 100 characters.
	 *
	 * @param string $event_id
	 * @return string
	 */
	private static function event_key( string $event_id ) : string {
		return substr( (string) preg_replace( '/[\s,]+/', '_', trim( $event_id ) ), 0, 100 );
	}

	/**
	 * Fire SaleProcessed.
	 *
	 * @param SaleEvent $sale
	 * @param License   $license
	 * @param string    $outcome
	 * @return void
	 */
	protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {
		( $this->events ?? EventDispatcher::instance() )->dispatch( new SaleProcessed( $sale, $license, $outcome ) );
	}

	/**
	 * A pricing tier by ID.
	 *
	 * @param int $id
	 * @return PricingTier|null
	 */
	protected function find_tier( int $id ) : ?PricingTier {
		return $id > 0 ? PricingTier::get_by_id( $id ) : null;
	}

	/**
	 * Save a license whose meta changed.
	 *
	 * @param License $license
	 * @return true|Exception
	 */
	protected function persist( License $license ) : true|Exception {
		return $license->save()
			? true
			: new Exception( 'license_not_saved', smliser__( 'The license could not be saved.' ), [ 'status' => 500 ] );
	}

	/**
	 * Synchronize a successfully applied provider event to the shared ledger.
	 *
	 * @param SaleEvent $sale
	 * @param License   $license
	 * @return true|Exception
	 */
	protected function record_purchase( SaleEvent $sale, License $license ) : true|Exception {
		$ledger = $this->purchases ?? new PurchaseLedger();
		$deleted = $ledger->is_deleted_reference( $sale );
		if ( $deleted instanceof Exception ) {
			return $deleted;
		}
		if ( $deleted && SaleEvent::PURCHASED !== $sale->type ) {
			return true;
		}

		$status = match ( $sale->type ) {
			SaleEvent::REFUNDED => Purchase::STATUS_REFUNDED,
			SaleEvent::CANCELLED => Purchase::STATUS_CANCELLED,
			default => Purchase::STATUS_FULFILLED,
		};
		$result = $ledger->record_sale( $sale, $license, $status );

		return $result instanceof Exception ? $result : true;
	}

	/**
	 * Now, in UTC.
	 *
	 * @return DateTimeImmutable
	 */
	protected function now() : DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}
}
