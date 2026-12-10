<?php
/**
 * Server-verified completion of opt-in hosted checkouts.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\ActionHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Providers\InlineCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\RecoverableHostedCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\LicenseDelivery;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Monetization\Sales\SaleFulfillment;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\CSRF\CSRF;

final class HostedCheckoutActions {

	public function __construct(
		private MonetizationRegistry $providers,
		private SaleFulfillment $fulfillment,
		private LicenseDelivery $delivery,
		private Guard $guard,
		private CSRF $csrf,
		private URLManager $urls
	) {}

	public function verify( Request $request ) : Response {
		$id = $request->json( 'checkout_id' );
		$tier_id = (int) $request->route_param( 'tier_id', 0 );
		if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			return $this->error();
		}

		try {
			$purchase = Purchase::get_by_checkout_id( $id );
			$browser_hash = hash( 'sha256', $this->csrf->token( 'checkout-browser' ) );
			if ( ! $purchase || $purchase->get_tier_id() !== $tier_id || ! $this->current_purchase_matches( $purchase, $purchase, $browser_hash ) ) {
				return $this->error();
			}
			$provider = $this->providers->get_provider( $purchase->get_provider_id() );
			if ( ! $provider instanceof RecoverableHostedCheckoutProviderInterface || $provider instanceof InlineCheckoutProviderInterface || '' === $purchase->get_provider_reference() ) {
				return $this->error();
			}
			$expected = $purchase->hosted_checkout_expected_payment();
			if ( null === $expected ) {
				return $this->error();
			}
			$result = $provider->verify_hosted_checkout( $purchase );
			if ( $result instanceof Exception ) {
				return $this->error( 409 );
			}
			if ( $result instanceof CheckoutSession ) {
				$current = Purchase::get_by_checkout_id( $id );
				if ( ! $current || ! $this->current_purchase_matches( $current, $purchase, $browser_hash )
					|| $current->hosted_checkout_expected_payment() !== $expected
					|| $result->reference !== $purchase->get_provider_reference() || ! $this->safe_resume_url( $result->url )
					|| $current->get_license_id() > 0 || Purchase::STATUS_FULFILLED === $current->get_status() ) {
					return $this->error();
				}
				return $this->response( [ 'success' => false, 'resume_url' => $result->url ] );
			}
			if ( SaleEvent::PURCHASED !== $result->type || $id !== $result->checkout_id
				|| $tier_id !== $result->tier_id || $purchase->get_provider_id() !== $result->provider_id
				|| $purchase->get_provider_reference() !== $result->reference
				|| $expected['amount_minor'] !== $result->amount_minor || $expected['currency'] !== $result->currency ) {
				return $this->error();
			}
			$current = Purchase::get_by_checkout_id( $id );
			if ( ! $current || ! $this->current_purchase_matches( $current, $purchase, $browser_hash ) ) {
				return $this->error();
			}
			$fulfilled = $this->fulfillment->process_verified_checkout( $result, $purchase->get_id(), $browser_hash );
			if ( $fulfilled instanceof Exception ) {
				return $this->error( 409 );
			}
			$current = Purchase::get_by_checkout_id( $id );
			if ( ! $current || ! $this->current_purchase_matches( $current, $purchase, $browser_hash )
				|| $current->hosted_checkout_expected_payment() !== $expected
				|| ( $current->get_license_id() > 0 && $current->get_license_id() !== (int) $fulfilled['license']->get_id() ) ) {
				return $this->error();
			}
			$delivery = $this->delivery->prepare( $fulfilled['license'] );
			if ( $delivery instanceof Exception ) {
				return $this->error( 409 );
			}
			$current = Purchase::get_by_checkout_id( $id );
			if ( ! $current || ! $this->current_purchase_matches( $current, $purchase, $browser_hash )
				|| $current->hosted_checkout_expected_payment() !== $expected
				|| ( $current->get_license_id() > 0 && $current->get_license_id() !== (int) $fulfilled['license']->get_id() ) ) {
				return $this->error();
			}
			return $this->response( [
				'success' => true,
				'license_document_url' => $delivery['license_document_url'],
				'app_download_url' => $delivery['app_download_url'],
				'account_signup_url' => ! $this->guard->has_principal() && '' !== $delivery['account_signup_url']
					? $this->urls->login_url( 'signup' )->url() : '',
				'download_links_expires' => $delivery['expires_at'],
			] );
		} catch ( \Throwable $e ) {
			return $this->error();
		}
	}

	private function current_purchase_matches( Purchase $current, Purchase $original, string $browser_hash ) : bool {
		$actor = $this->guard->get_principal()?->get_actor();
		return $current->get_id() === $original->get_id()
			&& $current->get_checkout_id() === $original->get_checkout_id()
			&& $current->get_tier_id() === $original->get_tier_id()
			&& 'provider' === $current->get_purchase_method()
			&& $current->get_provider_id() === $original->get_provider_id()
			&& $current->get_provider_reference() === $original->get_provider_reference()
			&& in_array( $current->get_status(), [ Purchase::STATUS_STARTED, Purchase::STATUS_PENDING, Purchase::STATUS_PROCESSING, Purchase::STATUS_FULFILLED ], true )
			&& $current->is_bound_to_browser( $browser_hash )
			&& ( ! $actor instanceof User || $current->get_user_id() <= 0 || $actor->get_id() === $current->get_user_id() )
			&& ( ! $actor instanceof User || $current->get_user_id() > 0 || '' === $current->get_buyer_email()
				|| ( $actor->is_email_verified() && strtolower( trim( $actor->get_email() ) ) === strtolower( trim( $current->get_buyer_email() ) ) ) );
	}

	private function safe_resume_url( string $url ) : bool {
		$parts = parse_url( $url );
		return false !== filter_var( $url, FILTER_VALIDATE_URL )
			&& is_array( $parts ) && in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true )
			&& ! empty( $parts['host'] ) && ! array_key_exists( 'user', $parts ) && ! array_key_exists( 'pass', $parts );
	}

	private function error( int $status = 404 ) : Response {
		return $this->response( [ 'success' => false, 'message' => smliser__( 'The checkout could not be found.' ) ], $status );
	}

	private function response( array $body, int $status = 200 ) : Response {
		return Response::json( $body, $status )
			->set_header( 'Cache-Control', 'no-store, private' )
			->set_header( 'Referrer-Policy', 'no-referrer' );
	}
}
