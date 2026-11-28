<?php
/**
 * App transfers page class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard\ContentHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\ContentHandlers;

use SmartLicenseServer\ClientDashboard\Contracts\ClientPageInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\OwnerAppScope;
use SmartLicenseServer\HostedApps\Transfers\AppTransfer;
use SmartLicenseServer\HostedApps\Transfers\AppTransferPolicy;
use SmartLicenseServer\HostedApps\Transfers\AppTransferService;
use SmartLicenseServer\Security\Context\ContextServiceProvider;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\OwnerSubjects\Organization;

/**
 * App transfers: offers of apps to whoever the user acts for, to accept or
 * decline, and the offers that owner has made, to cancel.
 *
 * Offers to the user themselves show in their own context; offers to an
 * organization in that organization's context, where answering them needs
 * an organization administrator (AppTransferPolicy). The page shows when
 * there is an offer to answer, or when the user's role can see apps.
 *
 * Opened from an offer email (?transfer=<token>), it points the user to
 * the offer, or tells them which of their contexts to switch to. The token
 * only finds the offer; answering it still needs the recipient signed in.
 * A token for someone else reads as unknown.
 */
final class TransfersPage implements ClientPageInterface {

	/**
	 * @param Guard              $guard      The signed-in principal.
	 * @param OwnerAppScope      $scope      The current owner's apps.
	 * @param AppTransferService $transfers  App transfers.
	 * @param URLManager         $urlmanager URL API.
	 */
	public function __construct(
		private Guard $guard,
		private OwnerAppScope $scope,
		private AppTransferService $transfers,
		private URLManager $urlmanager
	) {}

	public function get_menu_key() : string {
		return 'transfers';
	}

	public function get_menu_data() : array {
		return [
			'title'      => smliser__( 'App transfers' ),
			'slug'       => 'transfers',
			'handler'    => $this,
			'icon'       => 'ti ti-transfer',
			'visibility' => fn () : bool => null !== AppTransferPolicy::user( $this->guard->get_principal() )
				&& ( $this->scope->can( 'view' ) || [] !== $this->transfers->incoming( $this->guard->get_principal() ) ),
		];
	}

	public function get_submenu() : array {
		return [];
	}

	public function index_page_handler() : callable {
		return [ $this, 'transfers' ];
	}

	/**
	 * The page.
	 *
	 * View data (template client.transfers):
	 *   list<array{id: int, app_name: string, app_type: string, from: string, to: string,
	 *       expires: string, can_respond: bool, highlight: bool}> $incoming
	 *   list<array{id: int, app_name: string, app_type: string, to: string, expires: string,
	 *       app_url: string, can_cancel: bool}> $outgoing
	 *   array{state: 'invalid'|'switch'|'here', context?: string, name?: string}|null $link
	 *       The offer of ?transfer=: unknown or closed, for another of the user's contexts, or shown here.
	 *   array{accept: string, decline: string, cancel: string, switch: string} $actions
	 *
	 * @param Request $request
	 * @return View
	 */
	public function transfers( Request $request ) : View {
		$principal = $this->guard->get_principal();
		$token     = trim( (string) $request->get( 'transfer', '' ) );
		$link      = '' !== $token ? $this->link( $token ) : null;
		$highlight = (int) ( $link['id'] ?? 0 );
		$registry  = HostedAppsRegistry::instance();
		$incoming  = [];
		$outgoing  = [];

		foreach ( $this->transfers->incoming( $principal ) as $transfer ) {
			$app        = $this->transfers->app( $transfer );
			$incoming[] = [
				'id'          => $transfer->id,
				'app_name'    => (string) $app?->get_name(),
				'app_type'    => $registry->get_app_type_label( $transfer->app_type ),
				'from'        => $this->transfers->sender_name( $transfer ),
				'to'          => $this->transfers->recipient_name( $transfer ),
				'expires'     => $this->date( $transfer ),
				'can_respond' => AppTransferPolicy::can_respond( $principal, $transfer ),
				'highlight'   => $highlight === $transfer->id,
			];
		}

		foreach ( $this->transfers->outgoing( $principal ) as $transfer ) {
			$app        = $this->transfers->app( $transfer );
			$outgoing[] = [
				'id'         => $transfer->id,
				'app_name'   => (string) $app?->get_name(),
				'app_type'   => $registry->get_app_type_label( $transfer->app_type ),
				'to'         => $this->transfers->recipient_name( $transfer ),
				'expires'    => $this->date( $transfer ),
				'app_url'    => null !== $app ? $this->urlmanager->client_dashboard_url( 'apps', [ 'type' => $app->get_type(), 'app' => $app->get_id() ] )->url() : '',
				'can_cancel' => AppTransferPolicy::can_cancel( $principal, $transfer ),
			];
		}

		unset( $link['id'] );

		return View::make(
			'client.transfers',
			[
				'incoming' => $incoming,
				'outgoing' => $outgoing,
				'link'     => $link,
				'actions'  => [
					'accept'  => $this->urlmanager->client_dashboard_url( 'json/transfers/accept' )->url(),
					'decline' => $this->urlmanager->client_dashboard_url( 'json/transfers/decline' )->url(),
					'cancel'  => $this->urlmanager->client_dashboard_url( 'json/apps/transfer/cancel' )->url(),
					'switch'  => $this->urlmanager->client_dashboard_url( 'json/context' )->url(),
				],
			]
		)->set_header( 'Cache-Control', 'no-store' )
			->set_header( 'Referrer-Policy', 'no-referrer' );
	}

	/**
	 * What to say about the offer of an emailed link.
	 *
	 * @param string $token
	 * @return array{state: 'invalid'|'switch'|'here', id?: int, context?: string, name?: string}
	 */
	private function link( string $token ) : array {
		$principal = $this->guard->get_principal();
		$user      = AppTransferPolicy::user( $principal );
		$transfer  = $this->transfers->find_by_token( $token );

		if ( null === $transfer || null === $user ) {
			return [ 'state' => 'invalid' ];
		}

		if ( AppTransferPolicy::is_recipient( $principal, $transfer ) ) {
			return [ 'state' => 'here', 'id' => $transfer->id ];
		}

		// Addressed to one of the user's other contexts: say which, nothing more.
		if ( $transfer->is_for_individual() && $transfer->to_subject_id === $user->get_id() ) {
			return [ 'state' => 'switch', 'context' => sprintf( '%s:%d', Owner::TYPE_INDIVIDUAL, $user->get_id() ), 'name' => smliser__( 'yourself' ) ];
		}

		if ( Owner::TYPE_ORGANIZATION === $transfer->to_type ) {
			$organization = Organization::get_by_id( $transfer->to_subject_id );

			if ( null !== $organization && null !== ContextServiceProvider::get_context_role( $user, $organization ) ) {
				return [ 'state' => 'switch', 'context' => sprintf( '%s:%d', Owner::TYPE_ORGANIZATION, $organization->get_id() ), 'name' => $organization->get_display_name() ];
			}
		}

		return [ 'state' => 'invalid' ];
	}

	/**
	 * When an offer lapses.
	 *
	 * @param AppTransfer $transfer
	 * @return string
	 */
	private function date( AppTransfer $transfer ) : string {
		return $transfer->expires_at->format( \smliser_datetime_format() );
	}
}
