<?php
/**
 * Pricing tier editor class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use DateTimeImmutable;
use SmartLicenseServer\Utils\DateTimeDisplay;
use InvalidArgumentException;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\Providers\AppSettingsProviderInterface;
use SmartLicenseServer\Monetization\Providers\ManualPaymentProvider;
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
 *   prices[<n>][currency]           A code from Currencies::CODES (paid tiers; at least one).
 *   prices[<n>][amount]             Decimal amount, such as "49.00".
 *   recurring                       "1" to bill every term where the provider can.
 *   offers[<provider ID>][enabled]  "1" to sell through that provider.
 *   offers[<provider ID>][<field>]  The provider's offer fields (get_offer_schema()). The
 *                                   remote store's "service_account" picks the account
 *                                   the store uses; its offer is saved as
 *                                   "remote:<service account ID>".
 */
class TierEditor {

	/** The remote store's icon, under assets/. */
	public const REMOTE_ICON = 'images/payment-providers/remote-store.svg';

	/**
	 * @param MonetizationRegistry $providers
	 * @param SalesUrls            $sales_urls For the providers' icons.
	 */
	public function __construct(
		private MonetizationRegistry $providers,
		private SalesUrls $sales_urls
	) {}

	/**
	 * The providers an app's tiers can be offered through, for the editor:
	 * one entry per provider. The remote store's offer names the service
	 * account the store uses (its "service_account" field).
	 *
	 * @param HostedAppsInterface $app
	 * @return list<array{provider_id: string, name: string, description: string, icon: string, kind: string, ready: bool, note: string, currencies: list<string>, recurring: bool, schema: array<string, array<string, mixed>>}>
	 *         kind is "onsite" or "remote". note says why a provider that is not ready cannot sell yet.
	 */
	public function offer_choices( HostedAppsInterface $app ) : array {
		$choices = [];

		foreach ( $this->providers->get_providers() as $provider ) {
			if ( $provider instanceof RemoteProvider ) {
				$ready     = [] !== $provider->get_channels( $app );
				$choices[] = [
					'provider_id' => RemoteProvider::get_id(),
					'name'        => RemoteProvider::get_name(),
					'description' => $provider->get_description(),
					'icon'        => $this->sales_urls->icon_url( self::REMOTE_ICON ),
					'kind'        => 'remote',
					'ready'       => $ready,
					'note'        => $ready ? '' : smliser__( 'Needs an active service account that can work on this app.' ),
					'currencies'  => [],
					'recurring'   => false,
					'schema'      => $provider->get_offer_schema( $app ),
				];

				continue;
			}

			if ( ! $provider instanceof OnsiteProviderInterface ) {
				continue;
			}

			$ready     = $provider->is_ready();
			$choices[] = [
				'provider_id' => $provider::get_id(),
				'name'        => $provider::get_name(),
				'description' => $provider->get_description(),
				'icon'        => $this->sales_urls->provider_icon_url( $provider ),
				'kind'        => 'onsite',
				'ready'       => $ready,
				'note'        => $ready ? '' : smliser__( 'Not set up yet: hidden from buyers until an administrator sets it up.' ),
				'currencies'  => array_values( $provider->get_currencies() ),
				'recurring'   => $provider->supports_recurring(),
				'schema'      => $provider->get_offer_schema( $app ),
			];
		}

		return $choices;
	}

	/**
	 * The providers with settings the app's seller gives once for every
	 * tier (AppSettingsProviderInterface), with the app's saved values.
	 *
	 * @param HostedAppsInterface $app
	 * @return list<array{provider_id: string, name: string, icon: string, schema: array<string, array<string, mixed>>, values: array<string, mixed>}>
	 */
	public function app_settings_choices( HostedAppsInterface $app ) : array {
		$choices = [];

		foreach ( $this->providers->get_providers() as $provider ) {
			if ( ! $provider instanceof AppSettingsProviderInterface ) {
				continue;
			}

			$choices[] = [
				'provider_id' => $provider::get_id(),
				'name'        => $provider::get_name(),
				'icon'        => $provider instanceof OnsiteProviderInterface ? $this->sales_urls->provider_icon_url( $provider ) : '',
				'schema'      => $provider->get_app_settings_schema( $app ),
				'values'      => ProviderAppSettings::get( $app, $provider::get_id() ),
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
	 * @return array{id: int, name: string, term: string, sites: string, features: list<string>, price: string, recurring: bool, starts_at: string, offered_by: list<string>, ways: list<array{name: string, icon: string}>, for_sale: bool, archived: bool, checkout_url: string, form: array<string, mixed>}
	 *         starts_at is the start day as the site shows dates ("" for none); form is form_values() of the tier, for the editor.
	 */
	public function tier_summary( PricingTier $tier, array $choices, string $checkout_url ) : array {
		$by_id = array_column( $choices, null, 'provider_id' );
		$ways  = [];

		foreach ( $tier->get_offers() as $offer ) {
			$choice = $by_id[ $offer->get_provider_type() ] ?? null;
			$name   = (string) ( $choice['name'] ?? $offer->get_provider_id() );

			if ( RemoteProvider::get_id() === $offer->get_provider_type() ) {
				$accounts = (array) ( $choice['schema']['service_account']['options'] ?? [] );
				$account  = (string) ( $accounts[ $offer->get_channel() ] ?? $offer->get_channel() );
				/* translators: 1: "Remote store", 2: service account name. */
				$name     = sprintf( smliser__( '%1$s (%2$s)' ), $name, $account );
			}

			$ways[] = [ 'name' => $name, 'icon' => (string) ( $choice['icon'] ?? '' ) ];
		}

		$sites = $tier->get_max_sites();

		// Signed-in buyers claim a free tier on its checkout page; any offers are listed after.
		if ( $tier->is_free() ) {
			array_unshift( $ways, [ 'name' => smliser__( 'Free for signed-in buyers' ), 'icon' => '' ] );
		}

		return [
			'id'           => (int) $tier->get_id(),
			'name'         => $tier->get_name(),
			'term'         => $tier->get_term_label(),
			'sites'        => PricingTier::UNLIMITED_SITES === $sites ? smliser__( 'Unlimited' ) : (string) $sites,
			'features'     => $tier->get_features(),
			'price'        => $tier->is_free() ? smliser__( 'Free' ) : implode( ' / ', array_map( static fn ( Price $price ) : string => $price->format(), array_values( $tier->get_prices() ) ) ),
			'recurring'    => $tier->is_recurring(),
			'starts_at'    => \smliser_format_date( $tier->get_starts_at() ),
			'offered_by'   => array_column( $ways, 'name' ),
			'ways'         => $ways,
			'for_sale'     => $tier->is_for_sale() && [] !== $ways,
			'archived'     => PricingTier::STATUS_ARCHIVED === $tier->get_status(),
			'checkout_url' => $checkout_url,
			'form'         => $this->form_values( $tier ),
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
			$data = $offer->get_data();

			if ( RemoteProvider::get_id() === $offer->get_provider_type() ) {
				// One remote offer per tier; the form names its service account.
				$offers[ RemoteProvider::get_id() ] = [ 'service_account' => $offer->get_channel() ] + $data;
				continue;
			}

			if ( ManualPaymentProvider::get_id() === $offer->get_provider_id() ) {
				$data = ManualPaymentProvider::offer_form_values( $data );
			}

			$offers[ $offer->get_provider_id() ] = $data;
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
			'starts_at'   => DateTimeDisplay::local_date( $tier?->get_starts_at(), \smliser_display_timezone() ),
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
		$prices    = PricingTier::PRICING_PAID === $pricing ? $this->read_prices( $request, $tier ) : [];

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
				->set_starts_at( $this->read_starts_at( $request ) );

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
	 * A currency must be one the editors offer (Currencies::CODES). A tier
	 * keeps a price it already has in any other currency, so an older or
	 * retired code does not block saving the tier.
	 *
	 * @param Request     $request
	 * @param PricingTier $tier    The tier being saved.
	 * @return list<Price>|Exception
	 */
	private function read_prices( Request $request, PricingTier $tier ) : array|Exception {
		$rows   = $request->get( 'prices', [], false );
		$prices = [];
		$seen   = [];
		$kept   = array_keys( $tier->get_prices() );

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

			if ( ! in_array( $price->currency, Currencies::CODES, true ) && ! in_array( $price->currency, $kept, true ) ) {
				/* translators: %s: currency code. */
				return $this->refuse( $field, sprintf( smliser__( '"%s" is not a currency a price can be given in. Choose one from the list.' ), $price->currency ) );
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

			$provider_id = $choice['provider_id'];

			if ( 'remote' === $choice['kind'] ) {
				// Saved per service account: only that account issues the tier's licenses.
				$provider_id = RemoteProvider::provider_id_for( (string) $data['service_account'] );
				unset( $data['service_account'] );
			}

			$offers[] = new TierOffer( $provider_id, $data, (int) $tier->get_id() );
		}

		return $offers;
	}

	/**
	 * The tier's start date: the day starts at midnight in the site's timezone.
	 *
	 * @param Request $request
	 * @return DateTimeImmutable|string|null Null for none; other text as given, for the tier to read.
	 */
	private function read_starts_at( Request $request ) : DateTimeImmutable|string|null {
		$value = trim( (string) $request->get( 'starts_at', '' ) );

		if ( '' === $value ) {
			return null;
		}

		return DateTimeDisplay::from_local_date( $value, \smliser_display_timezone() ) ?? $value;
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
