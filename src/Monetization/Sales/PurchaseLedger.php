<?php
/**
 * Purchase ledger service.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\Monetization;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseDeletion;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Schema\TableName;

/**
 * Creates purchase attempts and records normalized provider lifecycle events.
 */
final class PurchaseLedger extends DataStore {

	/**
	 * Resolve the lock without starting a transaction snapshot. All fields are
	 * revalidated after the lock is held.
	 *
	 * @return array{tier_id:int, purchase_id:int}
	 */
	public function sale_lock_context( SaleEvent $event ) : array {
		$purchase = '' !== $event->checkout_id
			? Purchase::get_by_checkout_id( $event->checkout_id )
			: Purchase::get_by_provider_reference( $event->provider_id, $event->reference );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'sale_lock_lookup_failed', static::$DB->get_last_error() );
		}

		$tier_id = $purchase?->get_tier_id() ?? 0;
		if ( $tier_id <= 0 ) {
			$tier_id = $event->tier_id;
			if ( $tier_id <= 0 ) {
				$license = License::get_by_source( $event->provider_id, $event->reference );
				if ( null === $license ) {
					$deleted_license_id = PurchaseDeletion::license_id_for_reference( $event->provider_id, $event->reference );
					$license = $deleted_license_id > 0 ? License::get_by_id( $deleted_license_id ) : null;
				}
				$tier_id = $license?->get_tier_id() ?? 0;
				if ( static::$DB->get_last_error() ) {
					throw new DatabaseException( 'sale_lock_lookup_failed', static::$DB->get_last_error() );
				}
			}
		}

		return [ 'tier_id' => $tier_id, 'purchase_id' => $purchase?->get_id() ?? 0 ];
	}

	/**
	 * Serialize lifecycle changes when the pricing tier no longer exists.
	 * Must be called inside a transaction, after locking any purchase row.
	 */
	public function lock_sale_license( SaleEvent $event ) : bool {
		$query = static::query()->select( 'id' )->from( TableName::LICENSES->table() )
			->where( 'provider_id', '=', $event->provider_id )
			->where( 'external_ref', '=', $event->reference )
			->limit( 1 )->lock_for_update();
		$id = static::$DB->get_var( $query->build(), $query->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'sale_lock_failed', static::$DB->get_last_error() );
		}

		if ( ! $id ) {
			$purchase = Purchase::get_by_provider_reference( $event->provider_id, $event->reference );
			if ( static::$DB->get_last_error() ) {
				throw new DatabaseException( 'sale_lock_failed', static::$DB->get_last_error() );
			}
			$license_id = $purchase?->get_license_id() ?? 0;
			if ( $license_id <= 0 ) {
				$license_id = PurchaseDeletion::license_id_for_reference( $event->provider_id, $event->reference );
			}

			if ( $license_id > 0 ) {
				$alias_query = static::query()->select( 'id' )->from( TableName::LICENSES->table() )
					->where( 'provider_id', '=', $event->provider_id )
					->where( 'id', '=', $license_id )
					->limit( 1 )->lock_for_update();
				$id = static::$DB->get_var( $alias_query->build(), $alias_query->get_bindings() );
				if ( static::$DB->get_last_error() ) {
					throw new DatabaseException( 'sale_lock_failed', static::$DB->get_last_error() );
				}
			}
		}

		return (bool) $id;
	}

	public function validate_sale_checkout( SaleEvent $event ) : true|Exception {
		try {
			if ( PurchaseDeletion::matches( $event->provider_id, $event->checkout_id, $event->reference, $event->event_id ) ) {
				if ( SaleEvent::PURCHASED !== $event->type && PurchaseDeletion::matches( $event->provider_id, '', $event->reference ) ) {
					return true;
				}

				return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
			}
		} catch ( DatabaseException $e ) {
			return new Exception( 'purchase_guard_failed', smliser__( 'The provider event could not be recorded.' ), [ 'status' => 500 ] );
		}

		if ( '' === $event->checkout_id ) {
			return true;
		}

		$purchase = Purchase::get_by_checkout_id( $event->checkout_id );

		if ( null === $purchase || $event->provider_id !== $purchase->get_provider_id() || ( $event->tier_id > 0 && $event->tier_id !== $purchase->get_tier_id() ) ) {
			return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
		}

		return true;
	}

	/**
	 * Lifecycle events may update the retained license without a ledger entry.
	 */
	public function is_deleted_reference( SaleEvent $event ) : bool|Exception {
		try {
			return PurchaseDeletion::matches( $event->provider_id, '', $event->reference );
		} catch ( DatabaseException $e ) {
			return new Exception( 'purchase_guard_failed', smliser__( 'The provider event could not be recorded.' ), [ 'status' => 500 ] );
		}
	}

	public function start_checkout( CheckoutRequest $request ) : Purchase|Exception {
		if ( '' === $request->checkout_id ) {
			return new Exception( 'checkout_id_missing', smliser__( 'The checkout could not be recorded.' ), [ 'status' => 500 ] );
		}

		if ( $request->user_id <= 0 && 1 !== preg_match( '/^[a-f0-9]{64}$/', $request->browser_hash ) ) {
			return new Exception( 'checkout_browser_missing', smliser__( 'The checkout could not be recorded.' ), [ 'status' => 400 ] );
		}

		$purchase = ( new Purchase() )
			->set_checkout_id( $request->checkout_id )
			->set_purchase_method( 'provider' )
			->set_provider_id( $request->provider_id )
			->set_tier_id( $request->tier->get_id() )
			->set_app( $request->app->get_id(), $request->app->get_name() )
			->set_tier_name( $request->tier->get_name() )
			->set_price( $request->price )
			->set_buyer_email( $request->licensee_email )
			->set_buyer_name( $request->licensee_name )
			->set_user_id( $request->user_id )
			->set_purchase_status( Purchase::STATUS_STARTED );

		try {
			$result = Purchase::transactional( static function () use ( $purchase, $request ) : Purchase|Exception {
				if ( ! Purchase::lock_tier( $request->tier->get_id() ) ) {
					return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
				}

				$unresolved = $request->user_id > 0
					? Purchase::unresolved_for_user( $request->tier->get_id(), $request->user_id, $request->email_verified ? $request->licensee_email : '' )
					: Purchase::unresolved_for_browser( $request->tier->get_id(), $request->browser_hash );

				if ( null !== $unresolved || PurchaseDeletion::buyer_retry_blocked( $request->tier->get_id(), $request->user_id, $request->email_verified ? $request->licensee_email : '', $request->browser_hash ) ) {
					return new Exception( 'checkout_unresolved', smliser__( 'An earlier purchase for this option is unresolved. Contact the seller before trying to pay again.' ), [ 'status' => 409 ] );
				}

				$purchase->save();
				PurchaseEvent::record(
					$purchase,
					'checkout_started',
					Purchase::STATUS_STARTED,
					$request->provider_id
				);

				if ( $request->user_id <= 0 ) {
					PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $request->browser_hash );
				}

				return $purchase;
			} );
		} catch ( DatabaseException $e ) {
			return new Exception( 'purchase_not_recorded', smliser__( 'The checkout could not be recorded.' ), [ 'status' => 500 ] );
		}

		return $result;
	}

	/**
	 * Save buyer details while the bound checkout is still awaiting payment.
	 */
	public function update_buyer_details( Purchase $purchase, string $browser_hash, string $name, string $email ) : Purchase|Exception {
		$name = trim( $name );
		$email = trim( $email );
		if ( '' === $name || strlen( $name ) > 191 || strlen( $email ) > 254 || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return new Exception( 'invalid_buyer_details', smliser__( 'The checkout details could not be saved. Please try again.' ), [ 'status' => 422 ] );
		}

		try {
			return Purchase::transactional( static function () use ( $purchase, $browser_hash, $name, $email ) : Purchase|Exception {
				$current = Purchase::get_by_id_for_update( $purchase->get_id() );
				if ( ! $current || $current->get_checkout_id() !== $purchase->get_checkout_id()
					|| $current->get_tier_id() !== $purchase->get_tier_id()
					|| $current->get_provider_id() !== $purchase->get_provider_id()
					|| 'provider' !== $current->get_purchase_method()
					|| $current->get_license_id() > 0
					|| ! in_array( $current->get_status(), [ Purchase::STATUS_STARTED, Purchase::STATUS_PENDING, Purchase::STATUS_PROCESSING ], true )
					|| ( 0 === $current->get_user_id() && ! $current->is_bound_to_browser( $browser_hash ) ) ) {
					return new Exception( 'checkout_not_editable', smliser__( 'The checkout details could not be saved. Please try again.' ), [ 'status' => 409 ] );
				}

				$current->set_buyer_name( $name )->set_buyer_email( $email )->save();
				PurchaseEvent::record( $current, 'buyer_details_saved', $current->get_status(), $current->get_provider_id() );
				return $current;
			} );
		} catch ( DatabaseException $e ) {
			return new Exception( 'buyer_details_not_saved', smliser__( 'The checkout details could not be saved. Please try again.' ), [ 'status' => 500 ] );
		}
	}

	/**
	 * Update a local checkout state after the provider initializes or fails.
	 */
	public function update_checkout(
		Purchase $purchase,
		string $status,
		string $event_type,
		string $provider_reference = '',
		string $provider_event_id = '',
		?int $amount_minor = null,
		string $currency = ''
	) : Purchase|Exception {
		try {
			$result = Purchase::transactional( function () use ( $purchase, $event_type, $status, $provider_reference, $provider_event_id, $amount_minor, $currency ) : Purchase|Exception {
				$current = Purchase::get_by_id_for_update( $purchase->get_id() );

				if ( null === $current || $current->get_provider_id() !== $purchase->get_provider_id() ) {
					return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
				}

				if ( PurchaseEvent::provider_event_exists( $current->get_provider_id(), $provider_event_id ) ) {
					return $current;
				}

				$terminal = in_array( $current->get_status(), [ Purchase::STATUS_FULFILLED, Purchase::STATUS_REFUNDED, Purchase::STATUS_CANCELLED ], true );

				if ( ! $terminal ) {
					$current->set_purchase_status( $status );

					if ( '' !== $provider_reference ) {
						$current->set_provider_reference( $provider_reference );
					}

					if ( null !== $amount_minor || '' !== $currency ) {
						$current->set_amount( $amount_minor ?? $current->get_amount_minor(), $currency ?: $current->get_currency() );
					}

					$current->save();
				}

				if ( 'inline_checkout_ready' === $event_type && '' !== $provider_reference ) {
					PurchaseEvent::record( $current, 'checkout_provider_reference', body: $provider_reference );
				}

				PurchaseEvent::record(
					$current,
					$terminal ? 'provider_status_ignored' : $event_type,
					$status,
					$current->get_provider_id(),
					$provider_event_id,
					metadata: $this->amount_metadata( $amount_minor, $currency )
				);

				return $current;
			} );
		} catch ( DatabaseException $e ) {
			return new Exception( 'purchase_update_failed', smliser__( 'The purchase status could not be recorded.' ), [ 'status' => 500 ] );
		}

		return $result;
	}

	/**
	 * Apply an authenticated provider status notification to a core checkout.
	 */
	public function record_checkout_status( CheckoutStatusEvent $event ) : Purchase|Exception {
		$purchase = Purchase::get_by_checkout_id( $event->checkout_id );

		if ( null === $purchase || $purchase->get_provider_id() !== $event->provider_id ) {
			return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
		}

		return $this->update_checkout(
			$purchase,
			$event->status,
			'provider_' . $event->status,
			$event->reference,
			$event->event_id,
			$event->amount_minor,
			$event->currency
		);
	}

	/**
	 * Persist a normalized sale event and connect it to its license.
	 *
	 * @param string $status The purchase status after the event.
	 */
	public function record_sale(
		SaleEvent $event,
		?License $license,
		string $status
	) : Purchase|Exception {
		$valid = $this->validate_sale_checkout( $event );
		if ( $valid instanceof Exception ) {
			return $valid;
		}
		$deleted = $this->is_deleted_reference( $event );
		if ( $deleted instanceof Exception ) {
			return $deleted;
		}
		if ( $deleted ) {
			return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
		}

		$purchase = '' !== $event->checkout_id
			? Purchase::get_by_checkout_id( $event->checkout_id )
			: null;

		if ( '' !== $event->checkout_id && ( null === $purchase || $event->provider_id !== $purchase->get_provider_id() || ( $event->tier_id > 0 && $event->tier_id !== $purchase->get_tier_id() ) ) ) {
			return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
		}

		$purchase ??= Purchase::get_by_provider_reference( $event->provider_id, $event->reference );

		if ( null === $purchase ) {
			$tier_id = $event->tier_id > 0 ? $event->tier_id : ( $license?->get_tier_id() ?? 0 );
			$tier    = PricingTier::get_by_id( $tier_id );
			$monetization = $tier ? Monetization::get_by_id( $tier->get_monetization_id() ) : null;
			$app = $monetization?->get_app();

			if ( null === $tier || ! $app instanceof AbstractHostedApp ) {
				return new Exception( 'purchase_context_missing', smliser__( 'The purchase could not be connected to an app and pricing tier.' ), [ 'status' => 422 ] );
			}

			$purchase = ( new Purchase() )
				->set_purchase_method( 'provider' )
				->set_provider_id( $event->provider_id )
				->set_provider_reference( $event->reference )
				->set_checkout_id( $event->checkout_id )
				->set_tier_id( $tier->get_id() )
				->set_app( $app->get_id(), $app->get_name() )
				->set_tier_name( $tier->get_name() )
				->set_price( '' )
				->set_buyer_email( $event->licensee_email ?: ( $license?->get_licensee_email() ?? '' ) )
				->set_buyer_name( $event->licensee_name ?: ( $license?->get_licensee_fullname() ?? '' ) )
				->set_user_id( $license?->get_user_id() ?? 0 )
				->set_purchase_status( $status );
		}

		try {
			$result = Purchase::transactional( function () use ( $purchase, $event, $status, $license ) : Purchase|Exception {
				$current = $purchase->get_id() ? Purchase::get_by_id_for_update( $purchase->get_id() ) : $purchase;

				if ( null === $current || $current->get_provider_id() !== $event->provider_id || ( $event->tier_id > 0 && $current->get_tier_id() !== $event->tier_id ) ) {
					return new Exception( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), [ 'status' => 404 ] );
				}

				if ( PurchaseEvent::provider_event_exists( $event->provider_id, $event->event_id ) ) {
					return $current;
				}

				$current->set_purchase_status( $status );
				if ( '' === $current->get_provider_reference() ) {
					$current->set_provider_reference( $event->reference );
				}
				$current->set_checkout_id( $event->checkout_id ?: $current->get_checkout_id() );

				if ( null !== $event->amount_minor || '' !== $event->currency ) {
					$current->set_amount( $event->amount_minor ?? $current->get_amount_minor(), $event->currency ?: $current->get_currency() );
				}

				if ( null !== $license ) {
					$current->set_license_id( (int) $license->get_id() );
				}

				$current->save();
				if ( '' !== $event->reference && ! PurchaseEvent::sale_reference_exists( $current->get_id(), $event->provider_id, $event->reference ) ) {
					PurchaseEvent::record( $current, 'sale_reference', $status, $event->provider_id, body: $event->reference );
				}
				PurchaseEvent::record(
					$current,
					'sale_' . $event->type,
					$status,
					$event->provider_id,
					$event->event_id,
					metadata: $this->amount_metadata( $event->amount_minor, $event->currency )
				);

				return $current;
			} );
		} catch ( DatabaseException $e ) {
			return new Exception( 'purchase_event_not_recorded', smliser__( 'The provider event could not be recorded.' ), [ 'status' => 500 ] );
		}

		return $result;
	}

	/**
	 * @return array{amount_minor?:int,currency?:string}
	 */
	private function amount_metadata( ?int $amount_minor, string $currency ) : array {
		$metadata = [];

		if ( null !== $amount_minor ) {
			$metadata['amount_minor'] = $amount_minor;
		}

		if ( '' !== $currency ) {
			$metadata['currency'] = strtoupper( $currency );
		}

		return $metadata;
	}
}
