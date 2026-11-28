<?php
/**
 * Client dashboard overview page class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard\ContentHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\ContentHandlers;

use SmartLicenseServer\ClientDashboard\AppOwnerScope;
use SmartLicenseServer\ClientDashboard\ClientContext;
use SmartLicenseServer\ClientDashboard\Contracts\ClientPageInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\HostedApps\OwnerAppScope;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\PurchaseRequest;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;

/**
 * The client dashboard's first page: who is signed in, who they act for,
 * and counts of what that context holds.
 *
 * The counts follow the context (ClientContext), as the menu does:
 *   licenses, purchases   the person's own; personal context only
 *   apps                  the current owner's (OwnerAppScope "view")
 *   app-licenses          licenses of the current owner's apps
 *                         (AppOwnerScope::can_view_licenses())
 *
 * After a personal page was asked for in an organization context, the
 * dispatcher redirects here with ?notice=personal-only: the page then
 * offers to switch back to the personal account.
 */
final class OverviewPage implements ClientPageInterface {

	/**
	 * Constructor.
	 *
	 * @param Guard         $guard      The signed-in principal.
	 * @param URLManager    $urlmanager URL API.
	 * @param OwnerAppScope $apps       The current owner's apps.
	 * @param AppOwnerScope $licenses   The licenses of the current owner's apps.
	 */
	public function __construct(
		private Guard $guard,
		private URLManager $urlmanager,
		private OwnerAppScope $apps,
		private AppOwnerScope $licenses
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function get_menu_key() : string {
		return 'overview';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_menu_data() : array {
		return [
			'title'      => smliser__( 'Overview' ),
			'slug'       => 'overview',
			'handler'    => $this,
			'icon'       => 'ti ti-home',
			'visibility' => true,
		];
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_submenu() : array {
		return [];
	}

	/**
	 * {@inheritdoc}
	 */
	public function index_page_handler() : callable {
		return [ $this, 'overview' ];
	}

	/**
	 * GET <client dashboard prefix>/ and /overview/.
	 *
	 * Template 'client.overview'. Data:
	 *   string $name       The signed-in user's display name.
	 *   string $email      The signed-in user's email address.
	 *   string $role       The user's role where they act.
	 *   string $acting_for The organization they act for; "" in the personal context.
	 *   list<array{key: string, label: string, count: int, url: string}> $cards
	 *       Counts of what the current context holds (see card_keys()).
	 *   array{message: string, action: string, context: string}|null $notice
	 *       The offer to switch back to the personal account (a form posting
	 *       "context" to action), or null.
	 *
	 * @param Request $request
	 * @return View
	 */
	public function overview( Request $request ) : View {
		$principal = $this->guard->principal();
		$actor     = $principal->get_actor();
		$context   = new ClientContext( $this->guard );
		$owner     = $principal->get_owner();
		$labels    = [
			'licenses'     => smliser__( 'My licenses' ),
			'purchases'    => smliser__( 'My purchases' ),
			'apps'         => smliser__( 'Apps' ),
			'app-licenses' => smliser__( 'App licenses' ),
		];
		$cards     = [];

		foreach ( $this->card_keys() as $key ) {
			$cards[] = [
				'key'   => $key,
				'label' => $labels[ $key ],
				'count' => $this->count( $key, $context ),
				'url'   => $this->urlmanager->client_dashboard_url( $key )->url(),
			];
		}

		$notice = null;

		if ( ClientContext::NOTICE_PERSONAL_ONLY === (string) $request->get( ClientContext::NOTICE_ARG, '' ) && $context->in_organization() && '' !== $context->personal_switch_value() ) {
			$notice = [
				'message' => ClientContext::personal_only_message(),
				'action'  => $this->urlmanager->client_dashboard_url( 'json/context' )->url(),
				'context' => $context->personal_switch_value(),
			];
		}

		return View::make(
			'client.overview',
			[
				'name'       => (string) $principal->get_display_name(),
				'email'      => $actor instanceof User ? $actor->get_email() : '',
				'role'       => (string) $principal->get_role()->get_label(),
				'acting_for' => $context->in_organization() ? (string) $owner?->get_name() : '',
				'cards'      => $cards,
				'notice'     => $notice,
			]
		);
	}

	/**
	 * The counts the current context shows, by the slug of their page.
	 *
	 * @return list<string>
	 */
	public function card_keys() : array {
		$keys = [];

		if ( ( new ClientContext( $this->guard ) )->is_personal() ) {
			$keys[] = 'licenses';
			$keys[] = 'purchases';
		}

		if ( $this->apps->can( 'view' ) ) {
			$keys[] = 'apps';
		}

		if ( $this->licenses->can_view_licenses() ) {
			$keys[] = 'app-licenses';
		}

		return $keys;
	}

	/**
	 * How many of something the current context holds.
	 *
	 * @param string        $key     A key of card_keys().
	 * @param ClientContext $context
	 * @return int
	 */
	private function count( string $key, ClientContext $context ) : int {
		$user = $context->personal_user();

		return match ( $key ) {
			'licenses'     => $user && $user->is_email_verified() ? (int) License::search_for_user( (int) $user->get_id(), [ 'limit' => 1 ] )['pagination']['total'] : 0,
			'purchases'    => $user ? (int) PurchaseRequest::get_for_buyer( $user, 1, 1 )['pagination']['total'] : 0,
			'apps'         => HostedApplicationService::count_apps_for_owner( (int) $this->apps->owner_id() ),
			'app-licenses' => $this->count_app_licenses(),
			default        => 0,
		};
	}

	/**
	 * Licenses issued for the current owner's apps.
	 *
	 * @return int
	 */
	private function count_app_licenses() : int {
		$apps = array_keys( $this->licenses->owned_apps() );

		return [] === $apps ? 0 : (int) License::search_for_apps( $apps, [ 'limit' => 1 ] )['pagination']['total'];
	}
}
