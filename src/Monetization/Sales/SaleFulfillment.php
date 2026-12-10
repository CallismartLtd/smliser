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
use SmartLicenseServer\Monetization\PurchaseDeletion;
use SmartLicenseServer\Monetization\PurchaseEvent;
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

	/**
	 * Commit a provider's authoritative verification and the license issuance
	 * in one transaction. The provider adapter must have resolved one payment.
	 */
	public function confirm_provider_checkout( Purchase $purchase, SaleEvent $sale, int $reviewer_id ) : array|Exception {
		return $this->admin_provider_checkout( $purchase, $sale, $reviewer_id, 'admin_provider_confirmed' );
	}

	/**
	 * Commit an administrator's explicit payment attestation and license issuance.
	 * The evidence is a reviewer note, not a transaction ID or provider assertion.
	 */
	public function attest_provider_checkout( Purchase $purchase, SaleEvent $sale, int $reviewer_id, string $evidence ) : array|Exception {
		$evidence = trim( $evidence );

		if ( strlen( $evidence ) < 12 || strlen( $evidence ) > 2000 ) {
			return new Exception( 'payment_attestation_required', smliser__( 'Describe how you confirmed this payment (at least 12 characters).' ), [ 'status' => 400, 'field_id' => 'evidence' ] );
		}

		return $this->admin_provider_checkout( $purchase, $sale, $reviewer_id, 'admin_payment_attested', $evidence );
	}

	private function admin_provider_checkout( Purchase $purchase, SaleEvent $sale, int $reviewer_id, string $audit_type, string $evidence = '' ) : array|Exception {
		$attested = 'admin_payment_attested' === $audit_type;
		$failure_message = $attested
			? smliser__( 'This provider checkout cannot be safely matched to later payment events.' )
			: smliser__( 'The provider could not verify one settled payment for this checkout.' );

		if ( $reviewer_id <= 0 || SaleEvent::PURCHASED !== $sale->type
			|| $purchase->get_id() <= 0 || '' === $purchase->get_checkout_id()
			|| $sale->checkout_id !== $purchase->get_checkout_id()
			|| $sale->provider_id !== $purchase->get_provider_id()
			|| $sale->tier_id !== $purchase->get_tier_id()
			|| ( $attested && ( '' === $sale->reference || null === $sale->amount_minor || $sale->amount_minor <= 0 ) )
			|| strlen( $sale->reference ) > 191 || strlen( $sale->event_id ) > 191
			|| null === $sale->amount_minor || 1 !== preg_match( '/^[A-Z]{3}$/', $sale->currency ) ) {
			return new Exception( 'provider_verification_failed', $failure_message, [ 'status' => 409 ] );
		}
		try {
			$expected = $purchase->hosted_checkout_expected_payment();
		} catch ( \Throwable $e ) {
			return new Exception( 'provider_verification_failed', $failure_message, [ 'status' => 409 ] );
		}
		if ( null !== $expected && ( $expected['amount_minor'] !== $sale->amount_minor || $expected['currency'] !== $sale->currency ) ) {
			return new Exception( 'provider_verification_failed', $failure_message, [ 'status' => 409 ] );
		}
		if ( ! $purchase->can_confirm_provider_payment() ) {
			return new Exception( 'purchase_not_confirmable', smliser__( 'This provider purchase cannot be confirmed here.' ), [ 'status' => 409 ] );
		}
		if ( $attested && ( false === filter_var( $sale->licensee_email, FILTER_VALIDATE_EMAIL )
			|| ( '' !== $purchase->get_buyer_email() && 0 !== strcasecmp( $purchase->get_buyer_email(), $sale->licensee_email ) ) ) ) {
			return new Exception( 'payment_attestation_email_invalid', smliser__( 'The license delivery email does not match this purchase.' ), [ 'status' => 409 ] );
		}
		if ( '' !== $sale->event_id && PurchaseEvent::provider_event_purchase_id( $sale->provider_id, $sale->event_id ) > 0 ) {
			return new Exception( 'provider_event_already_recorded', smliser__( 'This provider payment has already been recorded.' ), [ 'status' => 409 ] );
		}

		if ( $attested && ( $sale->reference !== $purchase->get_provider_reference() || '' !== $sale->event_id ) ) {
			return new Exception( 'payment_attestation_not_correlated', smliser__( 'This provider checkout cannot be safely matched to later payment events.' ), [ 'status' => 409 ] );
		}

		return $this->process_event( $sale, static function () use ( $purchase, $sale, $expected, $attested, $reviewer_id ) : true|Exception {
			$current = Purchase::get_by_id_for_update( $purchase->get_id() );
			if ( null === $current || 'provider' !== $current->get_purchase_method()
				|| $current->get_provider_id() !== $purchase->get_provider_id()
				|| $current->get_checkout_id() !== $purchase->get_checkout_id()
				|| $current->get_tier_id() !== $purchase->get_tier_id()
				|| $current->get_provider_reference() !== $purchase->get_provider_reference()
				|| $current->hosted_checkout_expected_payment() !== $expected
				|| ( $attested && $sale->reference !== $current->get_provider_reference() )
				|| $sale->provider_id !== $current->get_provider_id()
				|| $sale->checkout_id !== $current->get_checkout_id()
				|| $sale->tier_id !== $current->get_tier_id()
				|| ! $current->can_confirm_provider_payment() ) {
				return new Exception( 'purchase_not_confirmable', smliser__( 'This provider purchase cannot be confirmed here.' ), [ 'status' => 409 ] );
			}
			if ( $attested && '' === $current->get_buyer_email() ) {
				$current->set_buyer_email( $sale->licensee_email )->set_buyer_name( $sale->licensee_name )->save();
				PurchaseEvent::record( $current, 'buyer_details_saved', $current->get_status(), $current->get_provider_id(), author_id: $reviewer_id );
			}
			$recorded_purchase = PurchaseEvent::provider_event_purchase_id( $current->get_provider_id(), $sale->event_id );
			if ( $recorded_purchase > 0 ) {
				return new Exception( 'provider_event_already_recorded', smliser__( 'This provider payment has already been recorded.' ), [ 'status' => 409 ] );
			}
			return true;
		}, [
			'purchase_id' => $purchase->get_id(),
			'reviewer_id' => $reviewer_id,
			'sale' => $sale,
			'event_type' => $audit_type,
			'evidence' => $evidence,
		] );
	}

	private function process_event( SaleEvent $sale, ?callable $validate_locked = null, ?array $admin_confirmation = null ) : array|Exception {
		try {
			$result = $this->with_locked_sale( $sale, function () use ( $sale, $validate_locked, $admin_confirmation ) : array {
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
				if ( null !== $admin_confirmation ) {
					$confirmed = Purchase::get_by_id_for_update( (int) $admin_confirmation['purchase_id'] );
					if ( null === $confirmed || $confirmed->get_license_id() !== $result['license']->get_id() ) {
						throw new DatabaseException( 'purchase_update_failed', 'The confirmed purchase could not be reloaded.' );
					}
					$confirmation_metadata = [
						'checkout_id' => $sale->checkout_id,
						'provider_reference' => $sale->reference,
						'provider_event_id' => $sale->event_id,
						'tier_id' => $sale->tier_id,
						'amount_minor' => $sale->amount_minor,
						'currency' => $sale->currency,
					];
					if ( '' !== (string) ( $admin_confirmation['evidence'] ?? '' ) ) {
						$confirmation_metadata['attestation_evidence'] = (string) $admin_confirmation['evidence'];
					}
					PurchaseEvent::record(
						$confirmed,
						(string) $admin_confirmation['event_type'],
						Purchase::STATUS_FULFILLED,
						$confirmed->get_provider_id(),
						body: '' !== (string) ( $admin_confirmation['evidence'] ?? '' )
							? (string) $admin_confirmation['evidence']
							: json_encode( $confirmation_metadata, JSON_THROW_ON_ERROR ),
						metadata: $confirmation_metadata,
						author_id: (int) $admin_confirmation['reviewer_id']
					);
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

		$license = $this->find_sale_license( $sale );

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
		$existing = $this->find_sale_license( $sale );
		$checkout_purchase = '' !== $sale->checkout_id ? Purchase::get_by_checkout_id( $sale->checkout_id ) : null;
		$reference_license = $this->licensing->find_by_reference( $sale->provider_id, $sale->reference );
		$reference_purchase = Purchase::get_by_provider_reference( $sale->provider_id, $sale->reference );
		if ( '' !== $sale->checkout_id && null === $checkout_purchase ) {
			return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
		}
		if ( ( $reference_license && (
			! $existing
			|| $reference_license->get_id() !== $existing->get_id()
			|| ( $checkout_purchase && $checkout_purchase->get_license_id() !== $reference_license->get_id() )
		) )
			|| ( $reference_purchase && '' !== $sale->checkout_id && $reference_purchase->get_checkout_id() !== $sale->checkout_id ) ) {
			return new Exception( 'sale_reference_collision', smliser__( 'The provider reference is already linked to a different purchase.' ), [ 'status' => 409 ] );
		}
		if ( $checkout_purchase && $checkout_purchase->get_license_id() > 0 ) {
			$linked = $existing && $existing->get_id() === $checkout_purchase->get_license_id()
				? $existing
				: License::get_by_id( $checkout_purchase->get_license_id() );
			if ( ! $linked || $linked->get_tier_id() !== $checkout_purchase->get_tier_id()
				|| $checkout_purchase->get_provider_id() !== $sale->provider_id ) {
				return new Exception( 'purchase_license_mismatch', smliser__( 'The provider purchase is already linked to a different license.' ), [ 'status' => 409 ] );
			}
			$existing = $linked;
		}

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

		$purchase = $checkout_purchase ?? $reference_purchase;
		$email = $purchase ? $purchase->get_buyer_email() : $sale->licensee_email;
		$name = $purchase ? $purchase->get_buyer_name() : $sale->licensee_name;
		if ( $purchase && false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return new Exception( 'missing_email', smliser__( 'The licensee email is required.' ), [ 'status' => 409 ] );
		}
		$license = $this->licensing->issue( $tier, $email, $name, $sale->provider_id, $sale->reference );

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
	 * Resolve lifecycle events through the checkout's linked license or a
	 * previously recorded provider-reference alias as well as the original source.
	 */
	private function find_sale_license( SaleEvent $sale ) : ?License {
		if ( '' !== $sale->checkout_id ) {
			$purchase = Purchase::get_by_checkout_id( $sale->checkout_id );
			if ( null !== $purchase ) {
				if ( $purchase->get_provider_id() !== $sale->provider_id
					|| ( $purchase->get_provider_reference() !== $sale->reference && ! $purchase->is_bound_to_provider_reference( $sale->reference ) ) ) {
					return null;
				}
				if ( $purchase->get_license_id() > 0 ) {
					$source = $this->licensing->find_by_reference( $sale->provider_id, $sale->reference );
					if ( $source ) {
						return $source->get_id() === $purchase->get_license_id()
							&& $source->get_tier_id() === $purchase->get_tier_id()
							? $source
							: null;
					}
					return $this->linked_purchase_license( $purchase, $sale );
				}
				$source = $this->licensing->find_by_reference( $sale->provider_id, $sale->reference );
				return $source && $source->get_tier_id() === $purchase->get_tier_id() ? $source : null;
			}
		}

		$license = $this->licensing->find_by_reference( $sale->provider_id, $sale->reference );
		if ( $license ) {
			return $license;
		}
		$purchase = Purchase::get_by_provider_reference( $sale->provider_id, $sale->reference );
		if ( null !== $purchase && $purchase->get_provider_id() === $sale->provider_id && $purchase->get_license_id() > 0 ) {
			return $this->linked_purchase_license( $purchase, $sale );
		}

		try {
			$deleted_license_id = PurchaseDeletion::license_id_for_reference( $sale->provider_id, $sale->reference );
		} catch ( DatabaseException $e ) {
			return null;
		}

		$deleted_license = $deleted_license_id > 0 ? License::get_by_id( $deleted_license_id ) : null;

		return $deleted_license
			&& $deleted_license->get_provider_id() === $sale->provider_id
			&& ( $sale->tier_id <= 0 || $deleted_license->get_tier_id() === $sale->tier_id )
			? $deleted_license
			: null;
	}

	private function linked_purchase_license( Purchase $purchase, SaleEvent $sale ) : ?License {
		$license = License::get_by_id( $purchase->get_license_id() );

		return $license
			&& $license->get_provider_id() === $sale->provider_id
			&& $license->get_tier_id() === $purchase->get_tier_id()
			? $license
			: null;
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
