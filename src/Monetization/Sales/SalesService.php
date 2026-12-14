<?php
/**
 * Sales service class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use Callismart\Background\Queue\JobQueue;
use Callismart\Background\Queue\QueueAwareTrait;
use InvalidArgumentException;
use SmartLicenseServer\Background\Jobs\Purchases\PurchaseEmailJob;
use SmartLicenseServer\Background\Jobs\Purchases\RasterizeReceiptJob;
use SmartLicenseServer\Core\UploadedFile;
use SmartLicenseServer\Events\EventDispatcher;
use SmartLicenseServer\Events\Monetization\SaleProcessed;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\LicensingService;
use SmartLicenseServer\Monetization\Monetization;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Providers\ManualPaymentProvider;
use SmartLicenseServer\Monetization\Providers\OnsiteProviderInterface;
use SmartLicenseServer\Monetization\Providers\RemoteProvider;
use SmartLicenseServer\Monetization\Providers\AppSettingsProviderInterface;
use SmartLicenseServer\Monetization\ProviderAppSettings;
use SmartLicenseServer\Monetization\Providers\SubscriptionProviderInterface;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Security\Actors\User;

/**
 * Sells licenses: starts checkouts, confirms payments, applies what
 * providers report, gives away free tiers, and carries out reviewers'
 * decisions.
 *
 * Every path that changes a purchase's payment or its license comes here,
 * so the guarantees hold whatever the provider (docs/monetization.md):
 *
 *  1. Only the provider's lookup (or a reviewer) proves a payment; browser
 *     data is only a hint for the lookup.
 *  2. A paid amount or currency that differs from the quote issues nothing:
 *     the purchase stays pending, with a note.
 *  3. One license per purchase: confirming again returns the purchase as it is.
 *  4. One purchase per payment: a reference recorded on another purchase is refused.
 *  6. Paid is paid: a payment confirmed for a failed, cancelled or
 *     rejected purchase still issues its license.
 *  7. Renewals, refunds and cancellations are matched through the
 *     references saved on the purchase.
 *  8. Purchases with money attached are never deleted.
 *
 * (5, who may see a purchase, is the controllers' check: CheckoutActions.)
 *
 * Methods do not throw: they return a result or an Exception whose data has
 * an HTTP "status".
 */
class SalesService {
	use QueueAwareTrait;

	/** Provider ID of licenses claimed from free tiers. */
	public const FREE = 'free';

	/**
	 * @param MonetizationRegistry $providers
	 * @param LicensingService     $licensing The only API that issues and changes licenses.
	 * @param Receipts             $receipts  Manual payment receipts.
	 * @param SalesUrls            $urls
	 * @param JobQueue             $job_queue Emails and receipt drawing run in the background.
	 * @param EventDispatcher|null $events    Where SaleProcessed is fired; the app's dispatcher when null.
	 */
	public function __construct(
		protected MonetizationRegistry $providers,
		protected LicensingService $licensing,
		protected Receipts $receipts,
		protected SalesUrls $urls,
		JobQueue $job_queue,
		protected ?EventDispatcher $events = null
	) {
		$this->job_queue = $job_queue;
	}

	/*
	|----------
	| CHECKOUT
	|----------
	*/

	/**
	 * A tier buyers can get a license from now, with its app.
	 *
	 * @param int  $tier_id
	 * @param bool $paid_only Whether the tier must have a price (on-site sales); false lets remote-only tiers through.
	 * @return array{tier: PricingTier, app: AbstractHostedApp}|Exception
	 */
	public function get_sellable_tier( int $tier_id, bool $paid_only = false ) : array|Exception {
		$tier = $tier_id > 0 ? PricingTier::get_by_id( $tier_id ) : null;

		if ( null === $tier ) {
			return new Exception( 'tier_not_found', smliser__( 'This product is not sold here.' ), [ 'status' => 404 ] );
		}

		if ( ! $tier->is_active() ) {
			return new Exception( 'tier_archived', smliser__( 'This option is no longer sold.' ), [ 'status' => 410 ] );
		}

		$monetization = Monetization::get_by_id( $tier->get_monetization_id() );
		$app          = $monetization?->get_app();

		if ( ! $monetization || ! $monetization->is_enabled() || ! $app instanceof AbstractHostedApp || ! $app->is_active() ) {
			return new Exception( 'not_for_sale', smliser__( 'This product is not for sale at the moment.' ), [ 'status' => 410 ] );
		}

		if ( $paid_only && ! $tier->is_for_sale() ) {
			return new Exception( 'no_price', smliser__( 'This option has no price yet and cannot be bought here.' ), [ 'status' => 410 ] );
		}

		return [ 'tier' => $tier, 'app' => $app ];
	}

	/**
	 * The ways to pay for a tier, for its checkout page.
	 *
	 * On-site offers whose provider is ready and can charge at least one of
	 * the tier's currencies, with those currencies; remote offers with their
	 * displayed price and link.
	 *
	 * @param PricingTier $tier
	 * @return array{onsite: list<array{provider_id: string, name: string, description: string, icon: string, currencies: list<string>, recurring: bool}>, remote: list<array{provider_id: string, name: string, price: string, url: string}>}
	 */
	public function get_payment_options( PricingTier $tier ) : array {
		$onsite = [];
		$remote = [];

		foreach ( $tier->get_offers() as $offer ) {
			if ( RemoteProvider::get_id() === $offer->get_provider_type() ) {
				$url = (string) $offer->get( 'checkout_url', '' );

				if ( '' !== $url ) {
					$remote[] = [
						'provider_id' => $offer->get_provider_id(),
						'name'        => RemoteProvider::get_name(),
						'price'       => (string) $offer->get( 'price', '' ),
						'url'         => $url,
					];
				}

				continue;
			}

			$provider = $this->providers->get_onsite_provider( $offer->get_provider_id() );

			if ( null === $provider || $tier->is_free() || ! $provider->is_ready() ) {
				continue;
			}

			$currencies = $this->currencies_for( $tier, $provider );

			if ( [] !== $currencies ) {
				$onsite[] = [
					'provider_id' => $offer->get_provider_id(),
					'name'        => $provider::get_name(),
					'description' => $provider->get_description(),
					'icon'        => $this->urls->provider_icon_url( $provider ),
					'currencies'  => $currencies,
					'recurring'   => $tier->is_recurring() && $provider->supports_recurring(),
				];
			}
		}

		return [ 'onsite' => $onsite, 'remote' => $remote ];
	}

	/**
	 * Start a checkout: create the purchase and ask the provider for the first step.
	 *
	 * @param PricingTier $tier
	 * @param string      $provider_id         The on-site provider the buyer chose; it must have an offer on the tier.
	 * @param string      $currency            One of the tier's currencies the provider charges.
	 * @param User|null   $user                The signed-in buyer; null for a guest.
	 * @param string      $name                The name on the license.
	 * @param string      $email               A guest's email; a signed-in buyer's is their account's.
	 * @param string      $browser_hash        A guest's browser binding (SHA-256 hex).
	 * @param int         $renews_license_id   The buyer's license to extend instead of issuing one; 0 for none.
	 * @return array{purchase: Purchase, step: PaymentStep}|Exception
	 */
	public function start(
		PricingTier $tier,
		string $provider_id,
		string $currency,
		?User $user,
		string $name,
		string $email,
		string $browser_hash = '',
		int $renews_license_id = 0
	) : array|Exception {
		$sellable = $this->get_sellable_tier( $tier->get_id(), true );

		if ( $sellable instanceof Exception ) {
			return $sellable;
		}

		$tier     = $sellable['tier'];
		$app      = $sellable['app'];
		$offer    = $tier->get_offer( $provider_id );
		$provider = null === $offer ? null : $this->providers->get_onsite_provider( $provider_id );

		if ( null === $provider || ! $provider->is_ready() ) {
			return new Exception( 'provider_unavailable', smliser__( 'This way of paying is not available for this option.' ), [ 'status' => 400, 'field_id' => 'provider_id' ] );
		}

		$currency = strtoupper( trim( $currency ) );
		$price    = in_array( $currency, $this->currencies_for( $tier, $provider ), true ) ? $tier->get_price( $currency ) : null;

		if ( null === $price ) {
			return new Exception( 'currency_unavailable', smliser__( 'Choose one of the currencies offered.' ), [ 'status' => 400, 'field_id' => 'currency' ] );
		}

		$buyer = $this->check_buyer( $user, $name, $email, $browser_hash );

		if ( $buyer instanceof Exception ) {
			return $buyer;
		}

		if ( $renews_license_id > 0 ) {
			$renewal = $this->check_renewal( $renews_license_id, $tier, $user );

			if ( $renewal instanceof Exception ) {
				return $renewal;
			}
		}

		$purchase = ( new Purchase() )
			->set_checkout_id( bin2hex( random_bytes( 16 ) ) )
			->set_provider_id( $provider_id )
			->set_tier( $tier )
			->set_app( $app->get_id(), $app->get_name() )
			->set_quote( $price, $renews_license_id <= 0 && $tier->is_recurring() && $provider->supports_recurring() )
			->set_renews_license_id( $renews_license_id )
			->set_buyer( $buyer['name'], $buyer['email'], $user?->get_id() ?? 0 )
			->set_browser_hash( $user ? '' : $browser_hash )
			->set_status( Purchase::STATUS_STARTED );

		try {
			Purchase::transactional( static function () use ( $purchase ) : void {
				$purchase->save();
				PurchaseEvent::record( $purchase, PurchaseEvent::STARTED, Purchase::STATUS_STARTED );
			} );
		} catch ( \Throwable $e ) {
			return new Exception( 'checkout_not_saved', smliser__( 'The checkout could not be started. Please try again.' ), [ 'status' => 500 ] );
		}

		$step = $this->pay( $purchase );

		return $step instanceof Exception ? $step : [ 'purchase' => $purchase, 'step' => $step ];
	}

	/**
	 * Ask the provider for the next payment step of a started purchase:
	 * the first time, or again when the buyer returns to pay.
	 *
	 * @param Purchase $purchase
	 * @return PaymentStep|Exception
	 */
	public function pay( Purchase $purchase ) : PaymentStep|Exception {
		if ( Purchase::STATUS_STARTED !== $purchase->get_status() ) {
			return new Exception( 'purchase_not_payable', smliser__( 'This purchase is not waiting for a payment.' ), [ 'status' => 409 ] );
		}

		$provider = $this->providers->get_onsite_provider( $purchase->get_provider_id() );
		$tier     = $purchase->get_tier();

		if ( null === $provider || null === $tier || ! $provider->is_ready() ) {
			return new Exception( 'provider_unavailable', smliser__( 'This way of paying is not available at the moment. Please try again later.' ), [ 'status' => 503 ] );
		}

		try {
			$step = $provider->start_payment( $this->payment_request( $purchase, $tier ) );
		} catch ( \Throwable $e ) {
			$step = new Exception( 'provider_error', $e->getMessage(), [ 'status' => 502 ] );
		}

		if ( $step instanceof Exception ) {
			$this->log_provider_error( $purchase, $step );
			return new Exception( 'payment_not_started', smliser__( 'The payment could not be started. Please try again.' ), [ 'status' => 502 ] );
		}

		try {
			if ( '' !== $step->reference && $step->reference !== $purchase->get_provider_reference() ) {
				$other = Purchase::get_by_provider_reference( $purchase->get_provider_id(), $step->reference );

				if ( $other && $other->get_id() !== $purchase->get_id() ) {
					return new Exception( 'reference_in_use', smliser__( 'The payment could not be started. Please try again.' ), [ 'status' => 409 ] );
				}

				$purchase->set_provider_reference( $step->reference )->save();
			}

			PurchaseEvent::record( $purchase, PurchaseEvent::PAYMENT_STARTED, body: $step->type, reference: $step->reference );
		} catch ( \Throwable $e ) {
			return new Exception( 'checkout_not_saved', smliser__( 'The checkout could not be started. Please try again.' ), [ 'status' => 500 ] );
		}

		return $step;
	}

	/**
	 * Send a manual payment's proof for review.
	 *
	 * @param Purchase          $purchase          A started purchase of a provider that answered PaymentStep::review().
	 * @param UploadedFile|null $receipt
	 * @param string            $payment_reference The buyer's reference for the payment.
	 * @param string            $note              The buyer's note.
	 * @param string            $ip                Where it came from.
	 * @return Purchase|Exception
	 */
	public function submit_receipt( Purchase $purchase, ?UploadedFile $receipt, string $payment_reference, string $note, string $ip ) : Purchase|Exception {
		if ( ManualPaymentProvider::get_id() !== $purchase->get_provider_id() || Purchase::STATUS_STARTED !== $purchase->get_status() ) {
			return new Exception( 'receipt_not_expected', smliser__( 'This purchase is not waiting for a receipt.' ), [ 'status' => 409 ] );
		}

		if ( '' !== $ip && Purchase::count_awaiting_review_from_ip( $ip ) >= Receipts::MAX_PENDING_PER_IP ) {
			return new Exception( 'too_many_requests', smliser__( 'Too many payments from your network are awaiting review. Please wait until they are reviewed.' ), [ 'status' => 429 ] );
		}

		$problem = $this->receipts->check( $receipt );

		if ( null !== $problem ) {
			return $problem;
		}

		/** @var UploadedFile $receipt */
		$stored = $this->receipts->store( $receipt );

		if ( $stored instanceof Exception ) {
			return $stored;
		}

		try {
			$saved = Purchase::transactional( static function () use ( $purchase, $stored, $payment_reference, $note, $ip ) : Purchase|Exception {
				$current = Purchase::get_by_id_for_update( $purchase->get_id() );

				if ( ! $current || Purchase::STATUS_STARTED !== $current->get_status() ) {
					return new Exception( 'receipt_not_expected', smliser__( 'This purchase is not waiting for a receipt.' ), [ 'status' => 409 ] );
				}

				$current->set_submission( $payment_reference, $note, $stored['file'], $stored['name'], $stored['mime'], $ip )
					->set_status( Purchase::STATUS_PENDING )
					->save();
				PurchaseEvent::record( $current, PurchaseEvent::RECEIPT_SENT, Purchase::STATUS_PENDING );

				return $current;
			} );
		} catch ( \Throwable $e ) {
			\smliser_log_error( $e );
			$saved = new Exception( 'purchase_not_saved', smliser__( 'Your receipt could not be saved. Please try again.' ), [ 'status' => 500 ] );
		}

		if ( $saved instanceof Exception ) {
			$this->receipts->discard( $stored['file'] );
			return $saved;
		}

		$this->email( $saved, PurchaseEmailJob::EVENT_RECEIVED );
		$this->email( $saved, PurchaseEmailJob::EVENT_ADMIN );

		// Reviewers see a PDF as images of its pages, drawn by the worker.
		if ( 'application/pdf' === $stored['mime'] ) {
			$this->dispatch_job( RasterizeReceiptJob::class, [ 'purchase_id' => $saved->get_id() ] );
		}

		return $saved;
	}

	/**
	 * Ask the provider what happened to a purchase's payment, and apply it.
	 *
	 * @param Purchase             $purchase
	 * @param array<string, mixed> $hint What the buyer's browser sent; only used to find the payment.
	 * @return Purchase|Exception The purchase as it is now.
	 */
	public function verify( Purchase $purchase, array $hint = [] ) : Purchase|Exception {
		if ( in_array( $purchase->get_status(), [ Purchase::STATUS_COMPLETED, Purchase::STATUS_REFUNDED ], true ) ) {
			return $purchase;
		}

		$provider = $this->providers->get_onsite_provider( $purchase->get_provider_id() );
		$tier     = $purchase->get_tier();

		if ( null === $provider || null === $tier ) {
			return new Exception( 'provider_unavailable', smliser__( 'The payment cannot be checked at the moment. Please try again later.' ), [ 'status' => 503 ] );
		}

		try {
			$result = $provider->verify_payment( $this->payment_request( $purchase, $tier ), $hint );
		} catch ( \Throwable $e ) {
			$result = new Exception( 'provider_error', $e->getMessage(), [ 'status' => 502 ] );
		}

		if ( $result instanceof Exception ) {
			$this->log_provider_error( $purchase, $result );
			return new Exception( 'verification_failed', smliser__( 'The payment could not be checked. Please try again in a moment.' ), [ 'status' => 502 ] );
		}

		return $this->apply_result( $purchase, $result );
	}

	/**
	 * Apply what a provider found about a purchase's payment.
	 *
	 * @param Purchase      $purchase
	 * @param PaymentResult $result
	 * @param string        $event_id The provider's notification ID, for a webhook; empty otherwise.
	 * @return Purchase|Exception
	 */
	public function apply_result( Purchase $purchase, PaymentResult $result, string $event_id = '' ) : Purchase|Exception {
		if ( $result->is_paid() ) {
			if ( '' === $result->reference ) {
				return new Exception( 'missing_reference', 'The provider reported a payment without a reference.', [ 'status' => 502 ] );
			}

			$quote = $purchase->get_quote();

			if ( null === $quote || $quote->amount_minor !== $result->amount_minor || $quote->currency !== $result->currency ) {
				return $this->record_mismatch( $purchase, $result, $event_id );
			}

			return $this->fulfill( $purchase, PurchaseEvent::PAID, $result->reference, $result->subscription_reference, $event_id );
		}

		if ( PaymentResult::NONE === $result->status ) {
			return $purchase; // Leave it as it is.
		}

		if ( ! $purchase->is_open() ) {
			return $purchase;
		}

		$status = PaymentResult::FAILED === $result->status ? Purchase::STATUS_FAILED : Purchase::STATUS_PENDING;

		if ( $status === $purchase->get_status() && '' === $event_id ) {
			return $purchase;
		}

		try {
			return Purchase::transactional( static function () use ( $purchase, $status, $result, $event_id ) : Purchase {
				$current = Purchase::get_by_id_for_update( $purchase->get_id() ) ?? $purchase;

				if ( ! $current->is_open() ) {
					return $current;
				}

				$current->set_status( $status )->save();
				PurchaseEvent::record( $current, Purchase::STATUS_FAILED === $status ? PurchaseEvent::FAILED : PurchaseEvent::PENDING, $status, $result->message, $event_id );

				return $current;
			} );
		} catch ( \Throwable $e ) {
			return new Exception( 'purchase_not_saved', smliser__( 'The purchase could not be updated. Please try again.' ), [ 'status' => 500 ] );
		}
	}

	/*
	|----------
	| WEBHOOKS
	|----------
	*/

	/**
	 * Apply a provider's webhook events.
	 *
	 * @param OnsiteProviderInterface $provider
	 * @param list<PaymentEvent>      $events
	 * @return array{applied: int, skipped: int, failed: int, retry: bool} retry is true when a
	 *         failure could pass on a later delivery (the platform should send it again).
	 */
	public function apply_events( OnsiteProviderInterface $provider, array $events ) : array {
		$summary     = [ 'applied' => 0, 'skipped' => 0, 'failed' => 0, 'retry' => false ];
		$provider_id = $provider::get_id();

		foreach ( $events as $event ) {
			if ( ! $event instanceof PaymentEvent ) {
				$summary['failed']++;
				continue;
			}

			if ( '' !== $event->event_id && PurchaseEvent::provider_event_exists( $provider_id, $event->event_id ) ) {
				$summary['skipped']++;
				continue;
			}

			$outcome = $this->apply_event( $provider_id, $event );

			if ( $outcome instanceof Exception ) {
				$summary['failed']++;
				$summary['retry'] = $summary['retry'] || (int) ( $outcome->get_error_data()['status'] ?? 500 ) >= 500;
			} elseif ( null === $outcome ) {
				$summary['skipped']++;
			} else {
				$summary['applied']++;
			}
		}

		return $summary;
	}

	/**
	 * Apply one webhook event.
	 *
	 * @param string       $provider_id
	 * @param PaymentEvent $event
	 * @return Purchase|Exception|null The purchase changed; null when there was nothing to do.
	 */
	protected function apply_event( string $provider_id, PaymentEvent $event ) : Purchase|Exception|null {
		switch ( $event->type ) {
			case PaymentEvent::PAID:
			case PaymentEvent::FAILED:
			case PaymentEvent::CHECK:
				$purchase = Purchase::get_by_checkout_id( $event->checkout_id );

				if ( null === $purchase || $purchase->get_provider_id() !== $provider_id ) {
					return new Exception( 'purchase_not_found', 'No purchase of this provider has this checkout ID.', [ 'status' => 404 ] );
				}

				return PaymentEvent::CHECK === $event->type
					? $this->verify( $purchase )
					: $this->apply_result( $purchase, $event->to_result(), $event->event_id );

			case PaymentEvent::RENEWED:
				return $this->apply_renewal( $provider_id, $event );

			case PaymentEvent::REFUNDED:
				return $this->apply_refund( $provider_id, $event );

			case PaymentEvent::CANCELLED:
				$purchase = Purchase::get_by_subscription( $provider_id, $event->subscription_reference );

				if ( null === $purchase ) {
					return new Exception( 'subscription_not_found', 'No purchase has this subscription reference.', [ 'status' => 404 ] );
				}

				return $this->record_subscription_cancelled( $purchase, $event->event_id ) ? $purchase : null;
		}

		return new Exception( 'unknown_event', sprintf( 'Unknown payment event "%s".', $event->type ), [ 'status' => 400 ] );
	}

	/**
	 * A subscription was charged again: extend its license.
	 *
	 * @param string       $provider_id
	 * @param PaymentEvent $event
	 * @return Purchase|Exception|null
	 */
	protected function apply_renewal( string $provider_id, PaymentEvent $event ) : Purchase|Exception|null {
		$purchase = Purchase::get_by_subscription( $provider_id, $event->subscription_reference );

		if ( null === $purchase || Purchase::STATUS_COMPLETED !== $purchase->get_status() ) {
			// The first payment may not be confirmed yet: let the platform send the renewal again.
			return new Exception( 'subscription_not_found', 'No completed purchase has this subscription reference.', [ 'status' => null === $purchase ? 404 : 503 ] );
		}

		// The first charge of a subscription is its purchase, not a renewal.
		if ( '' === $event->reference || $event->reference === $purchase->get_provider_reference()
			|| PurchaseEvent::purchase_id_for_reference( $provider_id, $event->reference ) > 0 ) {
			return null;
		}

		$quote = $purchase->get_quote();

		if ( null === $quote || $quote->currency !== $event->currency || $event->amount_minor < $quote->amount_minor ) {
			try {
				PurchaseEvent::record( $purchase, PurchaseEvent::AMOUNT_MISMATCH, body: sprintf( 'Renewal paid %s, expected %s.', $this->format_amount( $event->amount_minor, $event->currency ), $purchase->get_price() ), provider_event_id: $event->event_id, reference: $event->reference );
			} catch ( \Throwable $e ) {
				return new Exception( 'purchase_not_saved', 'The renewal could not be recorded.', [ 'status' => 500 ] );
			}

			return new Exception( 'amount_mismatch', 'The renewal amount does not match the subscription.', [ 'status' => 422 ] );
		}

		$license = License::get_by_id( $purchase->get_license_id() );
		$tier    = $purchase->get_tier();

		if ( null === $license || null === $tier ) {
			return new Exception( 'license_not_found', 'The subscription\'s license or tier no longer exists.', [ 'status' => 404 ] );
		}

		try {
			$result = Purchase::transactional( function () use ( $purchase, $license, $tier, $event ) : true {
				$renewed = $this->licensing->renew( $license, $tier->with_terms( $purchase->get_terms() ), $event->paid_until );

				if ( $renewed instanceof Exception ) {
					throw $renewed;
				}

				PurchaseEvent::record( $purchase, PurchaseEvent::RENEWED, body: $license->get_end_date()?->format( 'Y-m-d H:i:s' ) ?? '', provider_event_id: $event->event_id, reference: $event->reference );

				return true;
			} );
		} catch ( Exception $e ) {
			return $e;
		} catch ( \Throwable $e ) {
			return new Exception( 'renewal_failed', 'The renewal could not be applied.', [ 'status' => 500 ] );
		}

		$this->fire( SaleProcessed::RENEWED, $license, $purchase );

		return true === $result ? $purchase : null;
	}

	/**
	 * A payment was refunded: revoke its license.
	 *
	 * @param string       $provider_id
	 * @param PaymentEvent $event
	 * @return Purchase|Exception|null
	 */
	protected function apply_refund( string $provider_id, PaymentEvent $event ) : Purchase|Exception|null {
		$purchase = Purchase::get_by_provider_reference( $provider_id, $event->reference );
		$own      = null !== $purchase;
		$purchase ??= Purchase::get_by_id( PurchaseEvent::purchase_id_for_reference( $provider_id, $event->reference ) );

		if ( null === $purchase ) {
			return new Exception( 'payment_not_found', 'No purchase has this payment reference.', [ 'status' => 404 ] );
		}

		if ( Purchase::STATUS_REFUNDED === $purchase->get_status() ) {
			return null;
		}

		$license = License::get_by_id( $purchase->get_license_id() ?: $purchase->get_renews_license_id() );

		try {
			Purchase::transactional( function () use ( $purchase, $license, $event, $own ) : void {
				if ( $license ) {
					$revoked = $this->licensing->set_status( $license, License::STATUS_REVOKED, [ 'comment' => 'Revoked: the payment was refunded.' ] );

					if ( $revoked instanceof Exception ) {
						throw $revoked;
					}
				}

				if ( $own ) {
					$purchase->set_status( Purchase::STATUS_REFUNDED )->save();
				}

				PurchaseEvent::record( $purchase, PurchaseEvent::REFUNDED, $own ? Purchase::STATUS_REFUNDED : '', provider_event_id: $event->event_id, reference: $event->reference );
			} );
		} catch ( Exception $e ) {
			return $e;
		} catch ( \Throwable $e ) {
			return new Exception( 'refund_failed', 'The refund could not be applied.', [ 'status' => 500 ] );
		}

		if ( $license ) {
			$this->fire( SaleProcessed::REVOKED, $license, $purchase );
		}

		return $purchase;
	}

	/*
	|---------------
	| SUBSCRIPTIONS
	|---------------
	*/

	/**
	 * How a license renews, for My licenses.
	 *
	 * @param License $license
	 * @return array{automatic: bool, can_stop: bool, purchase: Purchase|null}
	 *         automatic: a provider bills it every term; can_stop: the buyer can stop that here.
	 */
	public function get_renewal_state( License $license ) : array {
		$purchase  = Purchase::get_by_license_id( (int) $license->get_id() );
		$automatic = null !== $purchase && $purchase->is_recurring() && '' !== $purchase->get_subscription_reference()
			&& Purchase::STATUS_COMPLETED === $purchase->get_status() && ! $this->has_event( $purchase, PurchaseEvent::SUBSCRIPTION_CANCELLED );
		$provider  = $automatic ? $this->providers->get_onsite_provider( $purchase->get_provider_id() ) : null;

		return [ 'automatic' => $automatic, 'can_stop' => $provider instanceof SubscriptionProviderInterface, 'purchase' => $purchase ];
	}

	/**
	 * Stop a license's automatic renewal at its provider. The license keeps
	 * working to its end.
	 *
	 * @param License $license The buyer's license (the caller checks it is theirs).
	 * @return true|Exception
	 */
	public function stop_renewal( License $license ) : true|Exception {
		$state = $this->get_renewal_state( $license );

		if ( ! $state['automatic'] || ! $state['can_stop'] || null === $state['purchase'] ) {
			return new Exception( 'not_renewing', smliser__( 'This license does not renew automatically.' ), [ 'status' => 409 ] );
		}

		$purchase = $state['purchase'];
		$provider = $this->providers->get_onsite_provider( $purchase->get_provider_id() );

		if ( ! $provider instanceof SubscriptionProviderInterface ) {
			return new Exception( 'not_renewing', smliser__( 'This license does not renew automatically.' ), [ 'status' => 409 ] );
		}

		try {
			$cancelled = $provider->cancel_subscription( $purchase->get_subscription_reference() );
		} catch ( \Throwable $e ) {
			$cancelled = new Exception( 'provider_error', $e->getMessage(), [ 'status' => 502 ] );
		}

		if ( $cancelled instanceof Exception ) {
			$this->log_provider_error( $purchase, $cancelled );
			return new Exception( 'renewal_not_stopped', smliser__( 'Automatic renewal could not be stopped. Please try again later.' ), [ 'status' => 502 ] );
		}

		$this->record_subscription_cancelled( $purchase, '' );

		return true;
	}

	/*
	|------------
	| FREE TIERS
	|------------
	*/

	/**
	 * Give a signed-in buyer a license from a free tier.
	 *
	 * Each account gets one license per free tier, so a free tier with a
	 * short term works as a trial.
	 *
	 * @param PricingTier $tier
	 * @param User        $user A user with a verified email.
	 * @return License|Exception
	 */
	public function claim_free( PricingTier $tier, User $user ) : License|Exception {
		$sellable = $this->get_sellable_tier( $tier->get_id() );

		if ( $sellable instanceof Exception ) {
			return $sellable;
		}

		$tier = $sellable['tier'];

		if ( ! $tier->is_free() ) {
			return new Exception( 'not_free', smliser__( 'This option is not free.' ), [ 'status' => 400 ] );
		}

		if ( ! $user->is_email_verified() ) {
			return new Exception( 'email_not_verified', smliser__( 'Verify your email address to get this license.' ), [ 'status' => 403 ] );
		}

		$reference = sprintf( 'tier-%d-user-%d', $tier->get_id(), $user->get_id() );

		if ( License::get_by_source( self::FREE, $reference ) ) {
			return new Exception( 'already_claimed', smliser__( 'You already have a license from this option. Find it in My licenses.' ), [ 'status' => 409 ] );
		}

		$license = $this->licensing->issue( $tier, $user->get_email(), $user->get_display_name(), self::FREE, $reference );

		if ( $license instanceof License ) {
			$this->fire( SaleProcessed::ISSUED, $license, null, self::FREE );
		}

		return $license;
	}

	/*
	|--------
	| REVIEW
	|--------
	*/

	/**
	 * A reviewer confirms they saw the payment: issue (or renew) the license
	 * at the quoted price.
	 *
	 * @param Purchase $purchase    Any purchase not yet completed or refunded.
	 * @param int      $reviewer_id
	 * @param string   $evidence    How they saw it; required, kept in the history.
	 * @return Purchase|Exception
	 */
	public function confirm( Purchase $purchase, int $reviewer_id, string $evidence ) : Purchase|Exception {
		if ( '' === trim( $evidence ) ) {
			return new Exception( 'missing_evidence', smliser__( 'Write how you confirmed the payment.' ), [ 'status' => 400, 'field_id' => 'evidence' ] );
		}

		if ( in_array( $purchase->get_status(), [ Purchase::STATUS_COMPLETED, Purchase::STATUS_REFUNDED ], true ) ) {
			return new Exception( 'purchase_decided', smliser__( 'This purchase is already completed.' ), [ 'status' => 409 ] );
		}

		return $this->fulfill( $purchase, PurchaseEvent::CONFIRMED, '', '', '', $reviewer_id, $evidence );
	}

	/**
	 * A reviewer found no payment. The reason is emailed to the buyer.
	 *
	 * @param Purchase $purchase An open purchase.
	 * @param int      $reviewer_id
	 * @param string   $reason
	 * @return Purchase|Exception
	 */
	public function reject( Purchase $purchase, int $reviewer_id, string $reason ) : Purchase|Exception {
		if ( '' === trim( $reason ) ) {
			return new Exception( 'missing_reason', smliser__( 'Write the reason; it is emailed to the buyer.' ), [ 'status' => 400, 'field_id' => 'reason' ] );
		}

		try {
			$result = Purchase::transactional( static function () use ( $purchase, $reviewer_id, $reason ) : Purchase|Exception {
				$current = Purchase::get_by_id_for_update( $purchase->get_id() );

				if ( ! $current || ! $current->is_open() ) {
					return new Exception( 'purchase_decided', smliser__( 'Only an open purchase can be rejected.' ), [ 'status' => 409 ] );
				}

				$current->set_status( Purchase::STATUS_REJECTED )->set_review( $reviewer_id, $reason )->save();
				PurchaseEvent::record( $current, PurchaseEvent::REJECTED, Purchase::STATUS_REJECTED, $reason, author_id: $reviewer_id, sent_to_buyer: true );

				return $current;
			} );
		} catch ( \Throwable $e ) {
			return new Exception( 'purchase_not_saved', smliser__( 'The purchase could not be updated. Please try again.' ), [ 'status' => 500 ] );
		}

		if ( $result instanceof Purchase ) {
			$this->email( $result, PurchaseEmailJob::EVENT_REJECTED );
		}

		return $result;
	}

	/**
	 * Add a reviewer's note, optionally emailing it to the buyer.
	 *
	 * @param Purchase $purchase
	 * @param int      $author_id
	 * @param string   $body
	 * @param bool     $send_to_buyer
	 * @return PurchaseEvent|Exception
	 */
	public function add_note( Purchase $purchase, int $author_id, string $body, bool $send_to_buyer ) : PurchaseEvent|Exception {
		if ( '' === trim( $body ) ) {
			return new Exception( 'missing_note', smliser__( 'Write the note.' ), [ 'status' => 400, 'field_id' => 'note' ] );
		}

		try {
			$note = PurchaseEvent::record( $purchase, PurchaseEvent::NOTE, body: $body, author_id: $author_id, sent_to_buyer: $send_to_buyer );
		} catch ( \Throwable $e ) {
			return new Exception( 'note_not_saved', smliser__( 'The note could not be saved. Please try again.' ), [ 'status' => 500 ] );
		}

		if ( $send_to_buyer ) {
			$this->email( $purchase, PurchaseEmailJob::EVENT_NOTE, [ 'note_id' => $note->get_id() ] );
		}

		return $note;
	}

	/**
	 * The buyer gives up a purchase they have not paid (or withdraws a
	 * receipt awaiting review). Nothing is cancelled at the provider.
	 *
	 * @param Purchase $purchase
	 * @return Purchase|Exception
	 */
	public function cancel( Purchase $purchase ) : Purchase|Exception {
		try {
			return Purchase::transactional( static function () use ( $purchase ) : Purchase|Exception {
				$current = Purchase::get_by_id_for_update( $purchase->get_id() );

				if ( ! $current || ! ( Purchase::STATUS_STARTED === $current->get_status() || $current->awaits_review() ) ) {
					return new Exception( 'purchase_not_cancellable', smliser__( 'This purchase can no longer be cancelled. Contact the seller about any payment.' ), [ 'status' => 409 ] );
				}

				$current->set_status( Purchase::STATUS_CANCELLED )->save();
				PurchaseEvent::record( $current, PurchaseEvent::CANCELLED, Purchase::STATUS_CANCELLED );

				return $current;
			} );
		} catch ( \Throwable $e ) {
			return new Exception( 'purchase_not_saved', smliser__( 'The purchase could not be cancelled. Please try again.' ), [ 'status' => 500 ] );
		}
	}

	/**
	 * Delete a purchase that never reached a payment, with its history and receipt.
	 *
	 * @param Purchase $purchase
	 * @return true|Exception
	 */
	public function delete( Purchase $purchase ) : true|Exception {
		if ( ! $purchase->is_deletable() ) {
			return new Exception( 'purchase_kept', smliser__( 'Purchases that were paid, are awaiting a decision or issued a license are kept.' ), [ 'status' => 409 ] );
		}

		try {
			if ( ! $purchase->delete() ) {
				return new Exception( 'purchase_kept', smliser__( 'Purchases that were paid, are awaiting a decision or issued a license are kept.' ), [ 'status' => 409 ] );
			}
		} catch ( \Throwable $e ) {
			return new Exception( 'purchase_not_deleted', smliser__( 'The purchase could not be deleted. Please try again.' ), [ 'status' => 500 ] );
		}

		$this->receipts->delete_for( $purchase );

		return true;
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Issue or renew a purchase's license and complete it. Idempotent.
	 *
	 * @param Purchase $purchase
	 * @param string   $event_type             PurchaseEvent::PAID or ::CONFIRMED.
	 * @param string   $reference              The provider's payment reference; empty for a reviewer.
	 * @param string   $subscription_reference
	 * @param string   $event_id               The provider's notification ID.
	 * @param int      $reviewer_id
	 * @param string   $evidence
	 * @return Purchase|Exception
	 */
	protected function fulfill( Purchase $purchase, string $event_type, string $reference, string $subscription_reference, string $event_id, int $reviewer_id = 0, string $evidence = '' ) : Purchase|Exception {
		$outcome = '';
		$license = null;

		try {
			$current = Purchase::transactional( function () use ( $purchase, $event_type, $reference, $subscription_reference, $event_id, $reviewer_id, $evidence, &$outcome, &$license ) : Purchase {
				$current = Purchase::get_by_id_for_update( $purchase->get_id() );

				if ( null === $current ) {
					throw new Exception( 'purchase_not_found', smliser__( 'The purchase does not exist.' ), [ 'status' => 404 ] );
				}

				if ( '' !== $reference && $reference !== $current->get_provider_reference() ) {
					$other = Purchase::get_by_provider_reference( $current->get_provider_id(), $reference );

					if ( $other && $other->get_id() !== $current->get_id() ) {
						throw new Exception( 'reference_in_use', 'This payment is already recorded on another purchase.', [ 'status' => 409 ] );
					}
				}

				if ( in_array( $current->get_status(), [ Purchase::STATUS_COMPLETED, Purchase::STATUS_REFUNDED ], true ) ) {
					// A reviewer confirmed it first: link the provider's payment to the same license
					// (replacing the reference of the payment session it was started with).
					if ( '' !== $reference && $reference !== $current->get_provider_reference() && ! $this->has_event( $current, PurchaseEvent::PAID ) ) {
						$current->set_provider_reference( $reference );

						if ( '' !== $subscription_reference && '' === $current->get_subscription_reference() ) {
							$current->set_subscription_reference( $subscription_reference );
						}

						$current->save();
						PurchaseEvent::record( $current, PurchaseEvent::PAID, provider_event_id: $event_id, reference: $reference );
					}

					return $current;
				}

				$tier = $current->get_tier();

				if ( null === $tier ) {
					throw new Exception( 'tier_not_found', smliser__( 'The pricing tier of this purchase no longer exists.' ), [ 'status' => 404 ] );
				}

				// The buyer was quoted while the tier was for sale: honor it even if archived since.
				$template = $tier->with_terms( $current->get_terms() )->set_status( PricingTier::STATUS_ACTIVE );

				if ( $current->get_renews_license_id() > 0 ) {
					$license = License::get_by_id( $current->get_renews_license_id() );

					if ( null === $license ) {
						throw new Exception( 'license_not_found', smliser__( 'The license being renewed no longer exists.' ), [ 'status' => 404 ] );
					}

					$renewed = $this->licensing->renew( $license, $template );

					if ( $renewed instanceof Exception ) {
						throw $renewed;
					}

					$outcome = SaleProcessed::RENEWED;
				} else {
					$license = $this->licensing->issue( $template, $current->get_buyer_email(), $current->get_buyer_name(), $current->get_provider_id(), $current->get_checkout_id() );

					if ( $license instanceof Exception ) {
						throw $license;
					}

					$current->set_license_id( (int) $license->get_id() );
					$outcome = SaleProcessed::ISSUED;
				}

				if ( '' !== $reference ) {
					$current->set_provider_reference( $reference );
				}

				if ( '' !== $subscription_reference ) {
					$current->set_subscription_reference( $subscription_reference );
				}

				if ( $reviewer_id > 0 ) {
					$current->set_review( $reviewer_id, $evidence );
				}

				$current->set_status( Purchase::STATUS_COMPLETED )->save();
				PurchaseEvent::record( $current, $event_type, Purchase::STATUS_COMPLETED, $evidence, $event_id, $reference, $reviewer_id );

				return $current;
			} );
		} catch ( Exception $e ) {
			return $e;
		} catch ( \Throwable $e ) {
			return new Exception( 'fulfillment_failed', smliser__( 'The license could not be issued. Please try again.' ), [ 'status' => 500 ] );
		}

		if ( '' !== $outcome && $license instanceof License ) {
			$this->fire( $outcome, $license, $current );
		}

		return $current;
	}

	/**
	 * Keep a purchase whose payment differs from the quote pending, with a note.
	 *
	 * @param Purchase      $purchase
	 * @param PaymentResult $result
	 * @param string        $event_id
	 * @return Purchase|Exception
	 */
	protected function record_mismatch( Purchase $purchase, PaymentResult $result, string $event_id ) : Purchase|Exception {
		if ( ! $purchase->is_open() && Purchase::STATUS_FAILED !== $purchase->get_status() ) {
			return $purchase;
		}

		$body = sprintf( 'The provider reports %s paid (reference %s); the quote was %s.', $this->format_amount( $result->amount_minor, $result->currency ), $result->reference, $purchase->get_price() );

		foreach ( PurchaseEvent::get_for_purchase( $purchase->get_id() ) as $event ) {
			if ( PurchaseEvent::AMOUNT_MISMATCH === $event->get_event_type() && $event->get_body() === $body ) {
				return $purchase;
			}
		}

		try {
			$purchase->set_status( Purchase::STATUS_PENDING )->save();
			PurchaseEvent::record( $purchase, PurchaseEvent::AMOUNT_MISMATCH, Purchase::STATUS_PENDING, $body, $event_id );
		} catch ( \Throwable $e ) {
			return new Exception( 'purchase_not_saved', smliser__( 'The purchase could not be updated. Please try again.' ), [ 'status' => 500 ] );
		}

		$this->email( $purchase, PurchaseEmailJob::EVENT_ADMIN );

		return $purchase;
	}

	/**
	 * Record that a subscription will not renew, once.
	 *
	 * @param Purchase $purchase
	 * @param string   $event_id
	 * @return bool Whether it was recorded now.
	 */
	protected function record_subscription_cancelled( Purchase $purchase, string $event_id ) : bool {
		if ( $this->has_event( $purchase, PurchaseEvent::SUBSCRIPTION_CANCELLED ) ) {
			return false;
		}

		try {
			PurchaseEvent::record( $purchase, PurchaseEvent::SUBSCRIPTION_CANCELLED, provider_event_id: $event_id );
		} catch ( \Throwable $e ) {
			return false;
		}

		$license = License::get_by_id( $purchase->get_license_id() );

		if ( $license ) {
			$this->fire( SaleProcessed::CANCELLED, $license, $purchase );
		}

		return true;
	}

	/**
	 * Whether a purchase's history holds an event type.
	 *
	 * @param Purchase $purchase
	 * @param string   $type
	 * @return bool
	 */
	protected function has_event( Purchase $purchase, string $type ) : bool {
		foreach ( PurchaseEvent::get_for_purchase( $purchase->get_id() ) as $event ) {
			if ( $type === $event->get_event_type() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check who is buying.
	 *
	 * @return array{name: string, email: string}|Exception
	 */
	protected function check_buyer( ?User $user, string $name, string $email, string $browser_hash ) : array|Exception {
		$name  = trim( $name );
		$email = $user ? $user->get_email() : trim( $email );
		$name  = '' === $name && $user ? $user->get_display_name() : $name;

		if ( '' === $name || mb_strlen( $name ) > 191 ) {
			return new Exception( 'missing_name', smliser__( 'Enter the name the license is issued to.' ), [ 'status' => 400, 'field_id' => 'buyer_name' ] );
		}

		if ( strlen( $email ) > 254 || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return new Exception( 'invalid_email', smliser__( 'Enter a valid email address; the license is sent there.' ), [ 'status' => 400, 'field_id' => 'buyer_email' ] );
		}

		if ( ! $user && 1 !== preg_match( '/^[a-f0-9]{64}$/', $browser_hash ) ) {
			return new Exception( 'checkout_browser_missing', smliser__( 'The checkout could not be started. Please reload the page and try again.' ), [ 'status' => 400 ] );
		}

		return [ 'name' => $name, 'email' => $email ];
	}

	/**
	 * Check that a buyer may renew a license through a tier.
	 *
	 * @return true|Exception
	 */
	protected function check_renewal( int $license_id, PricingTier $tier, ?User $user ) : true|Exception {
		$license = License::get_by_id( $license_id );

		if ( null === $user || null === $license || (int) $license->get_user_id() !== $user->get_id() ) {
			return new Exception( 'license_not_found', smliser__( 'The license does not exist.' ), [ 'status' => 404 ] );
		}

		if ( $license->get_tier_id() !== $tier->get_id() || $tier->is_lifetime() ) {
			return new Exception( 'not_renewable', smliser__( 'This license cannot be renewed with this option.' ), [ 'status' => 400 ] );
		}

		if ( in_array( $license->get_status( 'edit' ), [ License::STATUS_REVOKED, License::STATUS_SUSPENDED ], true ) ) {
			return new Exception( 'not_renewable', smliser__( 'This license is suspended or revoked. Contact the seller.' ), [ 'status' => 409 ] );
		}

		if ( $this->get_renewal_state( $license )['automatic'] ) {
			return new Exception( 'renews_automatically', smliser__( 'This license already renews automatically.' ), [ 'status' => 409 ] );
		}

		return true;
	}

	/**
	 * The tier's currencies a provider can charge.
	 *
	 * @param PricingTier             $tier
	 * @param OnsiteProviderInterface $provider
	 * @return list<string>
	 */
	protected function currencies_for( PricingTier $tier, OnsiteProviderInterface $provider ) : array {
		$supported = array_map( 'strtoupper', $provider->get_currencies() );

		return array_values( array_filter(
			array_keys( $tier->get_prices() ),
			static fn ( string $currency ) : bool => [] === $supported || in_array( $currency, $supported, true )
		) );
	}

	/**
	 * @param Purchase    $purchase
	 * @param PricingTier $tier
	 * @return PaymentRequest
	 */
	protected function payment_request( Purchase $purchase, PricingTier $tier ) : PaymentRequest {
		$provider_id = $purchase->get_provider_id();
		$settings    = $this->providers->get_provider( $provider_id ) instanceof AppSettingsProviderInterface
			? $this->app_settings( $tier, $provider_id )
			: [];

		return PaymentRequest::from_purchase( $purchase, $tier->get_offer( $provider_id ), $this->urls->purchase_url( $purchase )->url(), $settings );
	}

	/**
	 * The settings the tier's app gives a provider.
	 *
	 * @param PricingTier $tier
	 * @param string      $provider_id
	 * @return array<string, mixed>
	 */
	protected function app_settings( PricingTier $tier, string $provider_id ) : array {
		return ProviderAppSettings::for_tier( $tier, $provider_id );
	}

	/**
	 * @param int    $amount_minor
	 * @param string $currency
	 * @return string
	 */
	protected function format_amount( int $amount_minor, string $currency ) : string {
		try {
			return ( new \SmartLicenseServer\Monetization\Price( max( 0, $amount_minor ), $currency ) )->format();
		} catch ( InvalidArgumentException ) {
			return sprintf( '%d %s', $amount_minor, $currency );
		}
	}

	/**
	 * Keep a provider's error in the purchase history for reviewers; buyers see a generic message.
	 *
	 * @param Purchase  $purchase
	 * @param Exception $error
	 * @return void
	 */
	protected function log_provider_error( Purchase $purchase, Exception $error ) : void {
		try {
			PurchaseEvent::record( $purchase, PurchaseEvent::NOTE, body: sprintf( 'Provider error: %s', $error->get_error_message() ) );
		} catch ( \Throwable $e ) {
			// Losing the note loses no money.
		}
	}

	/**
	 * Queue an email about a purchase (PurchaseEmailJob).
	 *
	 * @param Purchase             $purchase
	 * @param string               $event A PurchaseEmailJob::EVENT_* value.
	 * @param array<string, mixed> $extra
	 * @return void
	 */
	protected function email( Purchase $purchase, string $event, array $extra = [] ) : void {
		$this->dispatch_job( PurchaseEmailJob::class, array_merge( [ 'purchase_id' => $purchase->get_id(), 'event' => $event ], $extra ) );
	}

	/**
	 * Fire SaleProcessed.
	 *
	 * @param string        $outcome
	 * @param License       $license
	 * @param Purchase|null $purchase
	 * @param string        $provider_id Defaults to the purchase's.
	 * @return void
	 */
	protected function fire( string $outcome, License $license, ?Purchase $purchase, string $provider_id = '' ) : void {
		try {
			( $this->events ?? EventDispatcher::instance() )->dispatch(
				new SaleProcessed( $outcome, $license, '' !== $provider_id ? $provider_id : (string) $purchase?->get_provider_id(), $purchase )
			);
		} catch ( \Throwable $e ) {
			// A listener's failure never undoes a sale.
		}
	}
}
