<?php
/**
 * Pricing tier editor class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use InvalidArgumentException;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\Providers\OnsiteProviderInterface;
use SmartLicenseServer\Monetization\Providers\RemoteProvider;
use SmartLicenseServer\Monetization\Sales\SalesUrls;

/**
 * Applies the tier form to a pricing tier, for the admin and the client
 * dashboard alike. It checks input only; callers check permissions and
 * ownership first, then save.
 *
 * Form fields:
 *
 *   tier_name                       Required.
 *   term_unit, term_length          See PricingTier::get_term_units().
 *   max_sites                       Empty for unlimited.
 *   features                        Comma or line separated.
 *   starts_at                       Optional date: licenses start then, not when issued
 *                                   (a launch date, or a trial that starts later).
 *   pricing                         "free" or "paid".
 *   prices[<n>][currency]           ISO 4217 code (paid tiers; at least one).
 *   prices[<n>][amount]             Decimal amount, such as "49.00".
 *   recurring                       "1" to bill every term where the provider can.
 *   offers[<provider ID>][enabled]  "1" to sell through that provider; remote stores
 *                                   use "remote:<service account ID>".
 *   offers[<provider ID>][<field>]  The provider's offer fields (get_offer_schema()).
 */
class TierEditor {

	/**
	 * @param MonetizationRegistry $providers
	 * @param SalesUrls            $sales_urls For the providers' icons.
	 */
	public function __construct(
		private MonetizationRegistry $providers,
		private SalesUrls $sales_urls
	) {}

	/**
	 * The providers an app's tiers can be offered through, for the editor.
	 *
	 * @param HostedAppsInterface $app
	 * @return list<array{provider_id: string, name: string, description: string, icon: string, kind: string, ready: bool, currencies: list<string>, recurring: bool, schema: array<string, array<string, mixed>>}>
	 *         kind is "onsite" or "remote". Remote entries are one per service account,
	 *         with no description or icon ("").
	 */
	public function offer_choices( HostedAppsInterface $app ) : array {
		$choices = [];

		foreach ( $this->providers->get_providers() as $provider ) {
			if ( $provider instanceof RemoteProvider ) {
				foreach ( $provider->get_channels( $app ) as $identifier => $account ) {
					$choices[] = [
						'provider_id' => RemoteProvider::provider_id_for( (string) $identifier ),
						/* translators: %s: service account name. */
						'name'        => sprintf( smliser__( 'Store: %s' ), $account->get_display_name() ),
						'description' => '',
						'icon'        => '',
						'kind'        => 'remote',
						'ready'       => true,
						'currencies'  => [],
						'recurring'   => false,
						'schema'      => $provider->get_offer_schema( $app ),
					];
				}

				continue;
			}

			if ( ! $provider instanceof OnsiteProviderInterface ) {
				continue;
			}

			$choices[] = [
				'provider_id' => $provider::get_id(),
				'name'        => $provider::get_name(),
				'description' => $provider->get_description(),
				'icon'        => $this->sales_urls->provider_icon_url( $provider ),
				'kind'        => 'onsite',
				'ready'       => $provider->is_ready(),
				'currencies'  => array_values( $provider->get_currencies() ),
				'recurring'   => $provider->supports_recurring(),
				'schema'      => $provider->get_offer_schema( $app ),
			];
		}

		return $choices;
	}

	/**
	 * What a tier list shows of a tier.
	 *
	 * @param PricingTier                      $tier
	 * @param list<array<string, mixed>>       $choices offer_choices() of the tier's app.
	 * @param string                           $checkout_url The tier's checkout page.
	 * @return array{id: int, name: string, term: string, sites: string, features: list<string>, price: string, recurring: bool, starts_at: string, offered_by: list<string>, for_sale: bool, archived: bool, checkout_url: string}
	 */
	public function tier_summary( PricingTier $tier, array $choices, string $checkout_url ) : array {
		$names = array_column( $choices, 'name', 'provider_id' );
		$by    = [];

		foreach ( $tier->get_offers() as $offer ) {
			$by[] = (string) ( $names[ $offer->get_provider_id() ] ?? $offer->get_provider_id() );
		}

		$sites = $tier->get_max_sites();

		// Signed-in buyers claim a free tier on its checkout page; any offers are listed after.
		if ( $tier->is_free() ) {
			array_unshift( $by, smliser__( 'Free for signed-in buyers' ) );
		}

		return [
			'id'           => (int) $tier->get_id(),
			'name'         => $tier->get_name(),
			'term'         => $tier->get_term_label(),
			'sites'        => PricingTier::UNLIMITED_SITES === $sites ? smliser__( 'Unlimited' ) : (string) $sites,
			'features'     => $tier->get_features(),
			'price'        => $tier->is_free() ? smliser__( 'Free' ) : implode( ' / ', array_map( static fn ( Price $price ) : string => $price->format(), array_values( $tier->get_prices() ) ) ),
			'recurring'    => $tier->is_recurring(),
			'starts_at'    => (string) $tier->get_starts_at()?->format( 'Y-m-d' ),
			'offered_by'   => $by,
			'for_sale'     => $tier->is_for_sale() && [] !== $by,
			'archived'     => PricingTier::STATUS_ARCHIVED === $tier->get_status(),
			'checkout_url' => $checkout_url,
		];
	}

	/**
	 * The form's current values, for the editor templates.
	 *
	 * @param PricingTier|null $tier The tier being edited; null for a new one.
	 * @return array{id: int, name: string, term_unit: string, term_length: int, max_sites: string, features: string, starts_at: string, pricing: string, prices: list<array{currency: string, amount: string}>, recurring: bool, offers: array<string, array<string, mixed>>}
	 *         prices ends with one empty row for another currency; offers maps a provider ID to its saved fields.
	 */
	public function form_values( ?PricingTier $tier ) : array {
		$prices = [];
		$offers = [];

		foreach ( $tier?->get_prices() ?? [] as $price ) {
			$prices[] = [ 'currency' => $price->currency, 'amount' => $price->to_decimal() ];
		}

		foreach ( $tier?->get_offers() ?? [] as $offer ) {
			$offers[ $offer->get_provider_id() ] = $offer->get_data();
		}

		$prices[] = [ 'currency' => '', 'amount' => '' ];
		$max      = $tier?->get_max_sites() ?? PricingTier::UNLIMITED_SITES;

		return [
			'id'          => (int) ( $tier?->get_id() ?? 0 ),
			'name'        => (string) $tier?->get_name(),
			'term_unit'   => $tier?->get_term_unit() ?? PricingTier::TERM_YEAR,
			'term_length' => $tier?->get_term_length() ?? 1,
			'max_sites'   => PricingTier::UNLIMITED_SITES === $max ? '' : (string) $max,
			'features'    => implode( "\n", $tier?->get_features() ?? [] ),
			'starts_at'   => (string) $tier?->get_starts_at()?->format( 'Y-m-d' ),
			'pricing'     => $tier?->get_pricing() ?? PricingTier::PRICING_PAID,
			'prices'      => $prices,
			'recurring'   => (bool) $tier?->is_recurring(),
			'offers'      => $offers,
		];
	}

	/**
	 * Apply the form to a tier (not saved).
	 *
	 * @param PricingTier         $tier
	 * @param Request             $request
	 * @param HostedAppsInterface $app
	 * @return PricingTier|Exception The tier, or why the input is refused (status 400 and a field_id).
	 */
	public function apply( PricingTier $tier, Request $request, HostedAppsInterface $app ) : PricingTier|Exception {
		$name = trim( (string) $request->get( 'tier_name', '' ) );

		if ( '' === $name ) {
			return $this->refuse( 'tier_name', smliser__( 'Tier name is required' ) );
		}

		$term_unit = (string) $request->get( 'term_unit', '' );

		if ( '' === $term_unit ) {
			return $this->refuse( 'term_unit', smliser__( 'Choose the license term' ) );
		}

		$pricing   = PricingTier::PRICING_FREE === $request->get( 'pricing', PricingTier::PRICING_PAID ) ? PricingTier::PRICING_FREE : PricingTier::PRICING_PAID;
		$max_sites = trim( (string) $request->get( 'max_sites', '' ) );
		// Raw, so line breaks survive; normalize_features() sanitizes each feature.
		$features  = preg_split( '/[,\r\n]+/', (string) $request->get( 'features', '', false ) ) ?: [];
		$prices    = PricingTier::PRICING_PAID === $pricing ? $this->read_prices( $request ) : [];

		if ( $prices instanceof Exception ) {
			return $prices;
		}

		if ( PricingTier::PRICING_PAID === $pricing && [] === $prices ) {
			return $this->refuse( 'prices', smliser__( 'Give a paid tier at least one price.' ) );
		}

		try {
			$tier
				->set_name( $name )
				->set_term( $term_unit, (int) $request->get( 'term_length', 1 ) )
				->set_max_sites( '' === $max_sites ? PricingTier::UNLIMITED_SITES : (int) $max_sites )
				->set_features( $features )
				->set_pricing( $pricing, $prices )
				->set_starts_at( trim( (string) $request->get( 'starts_at', '' ) ) ?: null );

			$tier->set_recurring( PricingTier::PRICING_PAID === $pricing && ! $tier->is_lifetime() && (bool) $request->getTyped( 'recurring', 'boolean', false ) );
		} catch ( InvalidArgumentException $e ) {
			return $this->refuse( '', $e->getMessage() );
		}

		$offers = $this->read_offers( $request, $app, $tier );

		if ( $offers instanceof Exception ) {
			return $offers;
		}

		$tier->set_offers( $offers );

		return $tier;
	}

	/**
	 * The submitted prices.
	 *
	 * @param Request $request
	 * @return list<Price>|Exception
	 */
	private function read_prices( Request $request ) : array|Exception {
		$rows   = $request->get( 'prices', [], false );
		$prices = [];
		$seen   = [];

		foreach ( is_array( $rows ) ? $rows : [] as $index => $row ) {
			$currency = strtoupper( trim( (string) ( is_array( $row ) ? ( $row['currency'] ?? '' ) : '' ) ) );
			$amount   = trim( (string) ( is_array( $row ) ? ( $row['amount'] ?? '' ) : '' ) );

			if ( '' === $currency && '' === $amount ) {
				continue;
			}

			$field = sprintf( 'prices_%s', is_scalar( $index ) ? (string) $index : '0' );
			$price = '' !== $currency && '' !== $amount ? Price::from_decimal( $amount, $currency ) : null;

			if ( null === $price || $price->is_zero() ) {
				/* translators: %s: what the seller typed, such as "USD 49". */
				return $this->refuse( $field, sprintf( smliser__( '"%s" is not a price. Give a currency code such as USD and an amount above zero, such as 49.00.' ), trim( $currency . ' ' . $amount ) ) );
			}

			if ( isset( $seen[ $price->currency ] ) ) {
				/* translators: %s: currency code. */
				return $this->refuse( $field, sprintf( smliser__( 'The tier has two prices in %s. Give one price per currency.' ), $price->currency ) );
			}

			$seen[ $price->currency ] = true;
			$prices[]                 = $price;
		}

		return $prices;
	}

	/**
	 * The submitted offers, checked by their providers.
	 *
	 * Free tiers are claimed on the checkout page, so they keep remote offers only.
	 *
	 * @param Request             $request
	 * @param HostedAppsInterface $app
	 * @param PricingTier         $tier
	 * @return list<TierOffer>|Exception
	 */
	private function read_offers( Request $request, HostedAppsInterface $app, PricingTier $tier ) : array|Exception {
		$submitted = $request->get( 'offers', [], false );
		$submitted = is_array( $submitted ) ? $submitted : [];
		$offers    = [];

		foreach ( $this->offer_choices( $app ) as $choice ) {
			$input = $submitted[ $choice['provider_id'] ] ?? null;

			if ( ! is_array( $input ) || empty( $input['enabled'] ) ) {
				continue;
			}

			if ( 'onsite' === $choice['kind'] && $tier->is_free() ) {
				continue;
			}

			unset( $input['enabled'] );

			$provider = $this->providers->get_provider( $choice['provider_id'] );
			$data     = $provider?->prepare_offer_data( $input, $app );

			if ( null === $data ) {
				continue;
			}

			if ( $data instanceof Exception ) {
				$error = $data->get_error_data();
				$field = is_array( $error ) && isset( $error['field_id'] ) ? (string) $error['field_id'] : 'enabled';

				return $this->refuse( sprintf( 'offers_%s_%s', $choice['provider_id'], $field ), $data->get_error_message() );
			}

			$offers[] = new TierOffer( $choice['provider_id'], $data, (int) $tier->get_id() );
		}

		return $offers;
	}

	/**
	 * @param string $field_id
	 * @param string $message
	 * @return Exception
	 */
	private function refuse( string $field_id, string $message ) : Exception {
		return new Exception( 'invalid_input', $message, [ 'status' => 400, 'field_id' => $field_id ] );
	}
}
