<?php
/**
 * Client app monetization page class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard\ContentHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\ContentHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\OwnerAppScope;
use SmartLicenseServer\Monetization\Monetization;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\PricingTier;
use Throwable;

/**
 * Apps > Monetization in the client dashboard: selling the current owner's
 * apps (OwnerAppScope "monetization").
 *
 * Without an app in the URL, the owner's apps and whether each is for
 * sale. With ?type=&app=, that app's pricing tiers: turn selling on or
 * off, add, edit and delete tiers, each shown only to a role that may do it.
 *
 * Tiers are sold by the providers the platform's administrators set up
 * (MonetizationRegistry); the owner picks one and fills in the fields that
 * provider asks for (MonetizationProviderInterface::get_tier_schema()), never
 * its settings or keys. The forms post to ClientDashboard\ActionHandlers\MonetizationActions.
 */
final class AppMonetizationPage {

	/**
	 * Apps per page of the overview.
	 */
	private const PER_PAGE = 20;

	/**
	 * @param OwnerAppScope        $scope      The current owner's apps.
	 * @param URLManager           $urlmanager URLs.
	 * @param MonetizationRegistry $registry   The providers tiers are sold by.
	 */
	public function __construct(
		private OwnerAppScope $scope,
		private URLManager $urlmanager,
		private MonetizationRegistry $registry
	) {}

	/**
	 * The overview, or one app's tiers when the URL names it.
	 *
	 * @param Request $request
	 * @return View
	 */
	public function render( Request $request ) : View {
		if ( $request->hasValue( 'app' ) ) {
			return $this->app( $request );
		}

		$page = max( 1, (int) $request->get( 'paged', 1 ) );

		// The query lists the current owner's apps only.
		$result = HostedApplicationService::get_apps_for_owner( (int) $this->scope->owner_id(), [ 'status' => '', 'page' => $page, 'limit' => self::PER_PAGE ] );
		$labels = HostedAppsRegistry::instance();
		$apps   = [];

		foreach ( $result['items'] as $app ) {
			$monetization = Monetization::get_by_app( $app->get_type(), $app->get_id() );

			$apps[] = [
				'name'    => $app->get_name(),
				'type'    => $labels->get_app_type_label( $app->get_type() ),
				'tiers'   => null === $monetization ? 0 : count( $monetization->get_tiers() ),
				'on_sale' => null !== $monetization && $monetization->is_enabled() && [] !== $monetization->get_tiers(),
				'url'     => $this->page_url( $app ),
			];
		}

		$pagination = $result['pagination'];
		$list_url   = fn ( int $to ) : string => $this->urlmanager->client_dashboard_url( 'apps/monetization', $to > 1 ? [ 'paged' => $to ] : [] )->url();

		return View::make(
			'client.app-monetization-list',
			[
				'apps'       => $apps,
				'pagination' => [
					'page'         => (int) $pagination['page'],
					'total_pages'  => (int) $pagination['total_pages'],
					'previous_url' => $pagination['page'] > 1 ? $list_url( $pagination['page'] - 1 ) : '',
					'next_url'     => $pagination['page'] < $pagination['total_pages'] ? $list_url( $pagination['page'] + 1 ) : '',
				],
			]
		)->set_title( smliser__( 'Monetization' ) );
	}

	/**
	 * One app's pricing tiers.
	 *
	 * View data (template client.app-monetization):
	 *   array{name: string, type: string, id: int, url: string} $app
	 *   array{exists: bool, enabled: bool} $monetization
	 *   list<array{id: int, name: string, term: string, sites: string, features: list<string>,
	 *       provider: string, price: string, checkout_url: string, edit_url: string}> $tiers
	 *   array{id: int, name: string, term_unit: string, term_length: int, max_sites: string,
	 *       features: string, provider: string, provider_data: array<string, mixed>} $form The tier edited, or a new one.
	 *   array<string, array{name: string, fields: array<string, array<string, mixed>>}> $providers
	 *   array<string, string> $term_units Unit => label.
	 *   array{status: bool, save: bool, delete: bool} $can
	 *   array{save: string, status: string, delete: string} $actions
	 *   string $back_url The app's page.
	 *
	 * @param Request $request
	 * @return View
	 */
	private function app( Request $request ) : View {
		$app = $this->scope->find( (string) $request->get( 'type', '' ), (int) $request->get( 'app', 0 ) );

		if ( null === $app ) {
			return View::make(
				'client.not-found',
				[
					'message'    => smliser__( 'This app does not exist, or it belongs to someone else. Switch to its owner to manage it.' ),
					'back_url'   => $this->urlmanager->client_dashboard_url( 'apps/monetization' )->url(),
					'back_label' => smliser__( 'Monetization' ),
				]
			)
				->set_status_code( 404 )
				->set_title( smliser__( 'App not found' ) );
		}

		if ( 'sales' === $request->get( 'view', '' ) ) {
			if ( ! $this->scope->can( 'monetization' ) ) {
				return View::make(
					'client.not-found',
					[
						'message'    => smliser__( 'Your role does not allow viewing sales for this app.' ),
						'back_url'   => $this->urlmanager->client_dashboard_url( 'apps' )->url(),
						'back_label' => smliser__( 'Apps' ),
					]
				)->set_status_code( 403 )->set_title( smliser__( 'Access denied' ) );
			}

			return $this->sales( $app, $request );
		}

		$monetization = Monetization::get_by_app( $app->get_type(), $app->get_id() );
		$providers    = $this->providers( $app );
		$tiers        = [];

		foreach ( null === $monetization ? [] : $monetization->get_tiers() as $tier ) {
			$tiers[] = $this->tier_row( $tier, $app, $providers );
		}

		$editing = null !== $monetization && $request->hasValue( 'tier' ) ? $monetization->get_tier( (int) $request->get( 'tier', 0 ) ) : null;
		$app_url = $this->urlmanager->client_dashboard_url( 'apps' )->add_query_params( [ 'type' => $app->get_type(), 'app' => $app->get_id() ] )->url();

		return View::make(
			'client.app-monetization',
			[
				'app'          => [
					'name' => $app->get_name(),
					'type' => $app->get_type(),
					'id'   => $app->get_id(),
					'url'  => $app_url,
				],
				'monetization' => [
					'exists'  => null !== $monetization,
					'enabled' => null !== $monetization && $monetization->is_enabled(),
				],
				'tiers'        => $tiers,
				'form'         => $this->form( $editing ),
				'providers'    => $providers,
				'term_units'   => self::term_units(),
				'can'          => [
					'status' => $this->scope->can( 'monetization_status' ),
					'save'   => $this->scope->can( 'pricing_save' ),
					'delete' => $this->scope->can( 'pricing_delete' ),
				],
				'actions'      => [
					'save'   => $this->urlmanager->client_dashboard_url( 'json/apps/monetization/save' )->url(),
					'status' => $this->urlmanager->client_dashboard_url( 'json/apps/monetization/status' )->url(),
					'delete' => $this->urlmanager->client_dashboard_url( 'json/apps/monetization/tier-delete' )->url(),
				],
				'new_url'      => $this->page_url( $app ),
				'back_url'     => $app_url,
				'sales_url'    => $this->sales_url( $app ),
			]
		)->set_title( sprintf( /* translators: %s: app name. */ smliser__( 'Selling %s' ), $app->get_name() ) );
	}

	/**
	 * Sales for one app already authorized by OwnerAppScope.
	 */
	private function sales( AbstractHostedApp $app, Request $request ) : View {
		$page   = max( 1, (int) $request->get( 'paged', 1 ) );
		$result = Purchase::get_for_apps( [ $app->get_id() ], $page, self::PER_PAGE );
		$rows   = [];

		foreach ( $result['items'] as $purchase ) {
			$rows[] = [
				'id'               => $purchase->get_id(),
				'product'          => $purchase->get_app_name() . ' — ' . $purchase->get_tier_name(),
				'buyer_name'       => $purchase->get_buyer_name(),
				'buyer_email'      => $purchase->get_buyer_email(),
				'price'            => $purchase->get_price(),
				'amount_minor'     => $purchase->get_amount_minor(),
				'currency'         => $purchase->get_currency(),
				'provider'         => $purchase->get_provider_id(),
				'reference'        => $purchase->get_provider_reference(),
				'status'       => Purchase::status_label( $purchase->get_status(), $purchase->get_purchase_method() ),
				'status_key'   => $purchase->get_status(),
				'created_at'       => \smliser_format_datetime( $purchase->get_created_at() ),
				'events'           => array_map(
					static fn ( PurchaseEvent $event ) : array => [
						'type'       => $event->get_label(),
						'status'     => Purchase::status_label( $event->get_status(), $purchase->get_purchase_method() ),
						'created_at' => \smliser_format_datetime( $event->get_created_at() ),
					],
					PurchaseEvent::get_for_purchase( $purchase->get_id() )
				),
			];
		}

		$pagination = $result['pagination'];

		return View::make(
			'client.app-sales',
			[
				'app'        => [ 'name' => $app->get_name() ],
				'purchases'  => $rows,
				'pagination' => [
					'page'         => $pagination['page'],
					'total_pages'  => $pagination['total_pages'],
					'previous_url' => $pagination['page'] > 1 ? $this->sales_url( $app, $pagination['page'] - 1 ) : '',
					'next_url'     => $pagination['page'] < $pagination['total_pages'] ? $this->sales_url( $app, $pagination['page'] + 1 ) : '',
				],
				'back_url'   => $this->page_url( $app ),
			]
		)->set_title( sprintf( /* translators: %s: app name. */ smliser__( 'Sales for %s' ), $app->get_name() ) );
	}

	private function sales_url( AbstractHostedApp $app, int $page = 1 ) : string {
		$query = [ 'type' => $app->get_type(), 'app' => $app->get_id(), 'view' => 'sales' ];

		if ( $page > 1 ) {
			$query['paged'] = $page;
		}

		return $this->urlmanager->client_dashboard_url( 'apps/monetization', $query )->url();
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Each provider the platform offers, with the tier fields it asks for on this app.
	 *
	 * @param AbstractHostedApp $app
	 * @return array<string, array{name: string, fields: array<string, array<string, mixed>>}>
	 */
	private function providers( AbstractHostedApp $app ) : array {
		$providers = [];

		foreach ( array_keys( $this->registry->all() ) as $id ) {
			$provider = $this->registry->get_provider( (string) $id );

			if ( null === $provider ) {
				continue;
			}

			try {
				$fields = $provider->get_tier_schema( $app );
			} catch ( Throwable ) {
				$fields = [];
			}

			$providers[ (string) $id ] = [ 'name' => $provider::get_name(), 'fields' => $fields ];
		}

		return $providers;
	}

	/**
	 * What the tiers table shows of a tier, with the offer its provider makes buyers.
	 *
	 * @param PricingTier                                                    $tier
	 * @param AbstractHostedApp                                              $app
	 * @param array<string, array{name: string, fields: array<string, mixed>}> $providers
	 * @return array<string, mixed>
	 */
	private function tier_row( PricingTier $tier, AbstractHostedApp $app, array $providers ) : array {
		$parts    = MonetizationRegistry::parse_provider_id( $tier->get_provider_id() );
		$provider = '' === $parts['provider'] ? null : $this->registry->get_provider( $tier->get_provider_id() );
		$offer    = [ 'price' => '', 'checkout_url' => '' ];

		if ( null !== $provider ) {
			try {
				$offer = $provider->get_offer( $tier ) + $offer;
			} catch ( Throwable ) {
				// An offer the provider cannot make now is shown as no price.
			}
		}

		$sites = $tier->get_max_sites();

		return [
			'id'           => $tier->get_id(),
			'name'         => $tier->get_name(),
			'term'         => self::term_label( $tier ),
			'sites'        => PricingTier::UNLIMITED_SITES === $sites ? smliser__( 'Unlimited' ) : (string) $sites,
			'features'     => $tier->get_features(),
			'provider'     => '' === $parts['provider'] ? smliser__( 'None' ) : ( $providers[ $parts['provider'] ]['name'] ?? $parts['provider'] ),
			'price'        => (string) $offer['price'],
			'checkout_url' => (string) $offer['checkout_url'],
			'edit_url'     => $this->page_url( $app, $tier->get_id() ),
		];
	}

	/**
	 * The tier form's values: the tier edited, or a new one.
	 *
	 * @param PricingTier|null $tier
	 * @return array<string, mixed>
	 */
	private function form( ?PricingTier $tier ) : array {
		if ( null === $tier ) {
			return [ 'id' => 0, 'name' => '', 'term_unit' => PricingTier::TERM_YEAR, 'term_length' => 1, 'max_sites' => '', 'features' => '', 'provider' => '', 'provider_data' => [] ];
		}

		$sites = $tier->get_max_sites();

		return [
			'id'            => $tier->get_id(),
			'name'          => $tier->get_name(),
			'term_unit'     => $tier->get_term_unit(),
			'term_length'   => max( 1, $tier->get_term_length() ),
			'max_sites'     => PricingTier::UNLIMITED_SITES === $sites ? '' : (string) $sites,
			'features'      => implode( "\n", $tier->get_features() ),
			'provider'      => MonetizationRegistry::parse_provider_id( $tier->get_provider_id() )['provider'],
			'provider_data' => $tier->get_provider_data(),
		];
	}

	/**
	 * The license terms a tier can have, as people read them.
	 *
	 * @return array<string, string>
	 */
	public static function term_units() : array {
		return [
			PricingTier::TERM_YEAR     => smliser__( 'Years' ),
			PricingTier::TERM_MONTH    => smliser__( 'Months' ),
			PricingTier::TERM_DAY      => smliser__( 'Days' ),
			PricingTier::TERM_LIFETIME => smliser__( 'Lifetime' ),
		];
	}

	/**
	 * A tier's term, translated: "Lifetime", "1 year", "3 months".
	 *
	 * @param PricingTier $tier
	 * @return string
	 */
	public static function term_label( PricingTier $tier ) : string {
		$length = $tier->get_term_length();

		return match ( $tier->get_term_unit() ) {
			/* translators: %d: number of years. */
			PricingTier::TERM_YEAR  => sprintf( smliser_n( '%d year', '%d years', $length ), $length ),
			/* translators: %d: number of months. */
			PricingTier::TERM_MONTH => sprintf( smliser_n( '%d month', '%d months', $length ), $length ),
			/* translators: %d: number of days. */
			PricingTier::TERM_DAY   => sprintf( smliser_n( '%d day', '%d days', $length ), $length ),
			default                 => smliser__( 'Lifetime' ),
		};
	}

	/**
	 * An app's monetization page; with a tier, that tier's edit form.
	 *
	 * @param AbstractHostedApp $app
	 * @param int               $tier_id
	 * @return string
	 */
	private function page_url( AbstractHostedApp $app, int $tier_id = 0 ) : string {
		return $this->urlmanager->client_dashboard_url( 'apps/monetization' )
			->add_query_params( array_filter( [ 'type' => $app->get_type(), 'app' => $app->get_id(), 'tier' => $tier_id ] ) )
			->url();
	}
}
