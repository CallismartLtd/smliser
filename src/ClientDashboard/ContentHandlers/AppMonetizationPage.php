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
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Monetization\TierEditor;

/**
 * Apps > Monetization in the client dashboard: selling the current owner's
 * apps (OwnerAppScope "monetization").
 *
 * Without an app in the URL, the owner's apps and whether each is for
 * sale. With ?type=&app=, that app's pricing tiers: turn selling on or
 * off, add, edit and delete tiers, each shown only to a role that may do it.
 *
 * A tier is a license template with a price (or free). The owner chooses
 * which ways to pay the checkout lists for it: the on-site providers the
 * platform's administrators set up, and their own stores (service accounts),
 * each with the offer fields it asks for (MonetizationProviderInterface::
 * get_offer_schema()), never its settings or keys. See Monetization\TierEditor.
 * The forms post to ClientDashboard\ActionHandlers\MonetizationActions.
 */
final class AppMonetizationPage {

	/**
	 * Apps per page of the overview.
	 */
	private const PER_PAGE = 20;

	/**
	 * @param OwnerAppScope        $scope      The current owner's apps.
	 * @param URLManager           $urlmanager URLs.
	 * @param TierEditor           $editor     The tier form.
	 * @param SalesUrls            $sales_urls Checkout links.
	 */
	public function __construct(
		private OwnerAppScope $scope,
		private URLManager $urlmanager,
		private TierEditor $editor,
		private SalesUrls $sales_urls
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
	 *   list<array<string, mixed>> $tiers   TierEditor::tier_summary() plus edit_url.
	 *   array<string, mixed>       $form    TierEditor::form_values(): the tier edited, or a new one.
	 *   list<array<string, mixed>> $choices TierEditor::offer_choices(): the ways to pay a tier can list.
	 *   list<array<string, mixed>> $app_settings TierEditor::app_settings_choices(): given once for the app.
	 *   array<string, string> $term_units Unit => label.
	 *   array{status: bool, save: bool, delete: bool, settings: bool} $can
	 *   array{save: string, status: string, delete: string, settings: string} $actions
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
		$choices      = $this->editor->offer_choices( $app );
		$tiers        = [];

		foreach ( null === $monetization ? [] : $monetization->get_tiers() as $tier ) {
			$tiers[] = $this->editor->tier_summary( $tier, $choices, $this->sales_urls->checkout_url( $tier )->url() ) + [
				'edit_url' => $this->page_url( $app, (int) $tier->get_id() ),
			];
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
				'form'         => $this->editor->form_values( $editing ),
				'choices'      => $choices,
				'app_settings' => $this->editor->app_settings_choices( $app ),
				'term_units'   => PricingTier::term_unit_labels(),
				'can'          => [
					'status'   => $this->scope->can( 'monetization_status' ),
					'save'     => $this->scope->can( 'pricing_save' ),
					'delete'   => $this->scope->can( 'pricing_delete' ),
					'settings' => $this->scope->can( 'payment_settings' ),
				],
				'actions'      => [
					'save'     => $this->urlmanager->client_dashboard_url( 'json/apps/monetization/save' )->url(),
					'status'   => $this->urlmanager->client_dashboard_url( 'json/apps/monetization/status' )->url(),
					'delete'   => $this->urlmanager->client_dashboard_url( 'json/apps/monetization/tier-delete' )->url(),
					'settings' => $this->urlmanager->client_dashboard_url( 'json/apps/monetization/app-settings' )->url(),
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
				'status'           => Purchase::status_label( $purchase->get_status() ),
				'status_key'       => $purchase->get_status(),
				'created_at'       => \smliser_format_datetime( $purchase->get_created_at() ),
				'events'           => array_map(
					static fn ( PurchaseEvent $event ) : array => [
						'type'       => $event->get_label(),
						'status'     => '' !== $event->get_status() ? Purchase::status_label( $event->get_status() ) : '',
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
