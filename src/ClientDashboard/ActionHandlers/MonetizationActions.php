<?php
/**
 * Client monetization actions class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard\ActionHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\ActionHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\OwnerAppScope;
use SmartLicenseServer\Monetization\Controller as MonetizationController;
use SmartLicenseServer\Monetization\Monetization;

/**
 * Selling the current owner's apps from the client dashboard
 * (<client dashboard prefix>/json/apps/monetization/…).
 *
 *   POST apps/monetization/save         pricing_save: "app_type", "app_id", optional "tier_id",
 *                                       "tier_name", "term_unit", "term_length", "max_sites",
 *                                       "features", "starts_at", "pricing", "prices[n][currency|amount]",
 *                                       "recurring", "offers[<provider>][enabled|<field>]" (see TierEditor).
 *                                       The first tier turns monetization on for the app.
 *   POST apps/monetization/status       monetization_status: "app_type", "app_id", "enabled" (1 or 0).
 *   POST apps/monetization/tier-delete  pricing_delete: "app_type", "app_id", "tier_id".
 *   POST apps/monetization/app-settings payment_settings: "app_type", "app_id", "provider_id",
 *                                       "settings[<field>]": a way to pay's settings for every
 *                                       tier of the app (manual payment's instructions).
 *
 * Tiers are sold through the providers the platform's administrators set
 * up (MonetizationRegistry); an owner ticks the ones to offer and fills in
 * the fields each asks for, never the provider's own settings or keys.
 *
 * The app is the current owner's (OwnerAppScope) or it is not found; its
 * monetization is looked up from the app, never taken from the request.
 * Each action is then carried out by Monetization\Controller, whose
 * capability and ownership checks run again, shared with the admin
 * dashboard. The answer is { success, message, redirect? } for page-forms.js.
 */
final class MonetizationActions {

	/**
	 * @param OwnerAppScope          $scope        The current owner's apps.
	 * @param MonetizationController $monetization Shared monetization rules.
	 * @param URLManager             $urlmanager   Redirects.
	 */
	public function __construct(
		private OwnerAppScope $scope,
		private MonetizationController $monetization,
		private URLManager $urlmanager
	) {}

	/**
	 * Add or edit a pricing tier.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function save( Request $request ) : Response {
		$app = $this->owned_app( $request );

		if ( null === $app ) {
			return $this->not_found();
		}

		if ( ! $this->scope->can( 'pricing_save' ) ) {
			return $this->forbidden();
		}

		return $this->relay( $this->monetization->save_monetization( $request ), $this->page_url( $app ), smliser__( 'The pricing tier is saved.' ) );
	}

	/**
	 * Save a way to pay's settings for the app.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function app_settings( Request $request ) : Response {
		$app = $this->owned_app( $request );

		if ( null === $app ) {
			return $this->not_found();
		}

		if ( ! $this->scope->can( 'payment_settings' ) ) {
			return $this->forbidden();
		}

		return $this->relay( $this->monetization->save_app_provider_settings( $request ), $this->page_url( $app ), smliser__( 'The payment settings are saved.' ) );
	}

	/**
	 * Turn selling the app on or off.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function status( Request $request ) : Response {
		$app = $this->owned_app( $request );

		if ( null === $app ) {
			return $this->not_found();
		}

		if ( ! $this->scope->can( 'monetization_status' ) ) {
			return $this->forbidden();
		}

		$monetization = Monetization::get_by_app( $app->get_type(), $app->get_id() );

		if ( null === $monetization ) {
			return $this->failure( new RequestException( 'no_tiers', smliser__( 'Add a pricing tier first.' ), [ 'status' => 409 ] ) );
		}

		$enabled = '1' === (string) $request->get( 'enabled', '' );
		$request->set( 'monetization_id', $monetization->get_id() );
		$request->set( 'enabled', $enabled ? '1' : '0' );

		return $this->relay(
			$this->monetization->toggle_monetization( $request ),
			$this->page_url( $app ),
			$enabled ? smliser__( 'The app is for sale.' ) : smliser__( 'The app is no longer for sale. Its licenses keep working.' )
		);
	}

	/**
	 * Delete a pricing tier.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function delete_tier( Request $request ) : Response {
		$app = $this->owned_app( $request );

		if ( null === $app ) {
			return $this->not_found();
		}

		if ( ! $this->scope->can( 'pricing_delete' ) ) {
			return $this->forbidden();
		}

		$monetization = Monetization::get_by_app( $app->get_type(), $app->get_id() );

		if ( null === $monetization || null === $monetization->get_tier( (int) $request->get( 'tier_id', 0 ) ) ) {
			return $this->failure( new RequestException( 'resource_not_found', smliser__( 'This app has no such pricing tier.' ), [ 'status' => 404 ] ) );
		}

		$request->set( 'monetization_id', $monetization->get_id() );

		return $this->relay( $this->monetization->delete_monetization_tier( $request ), $this->page_url( $app ), smliser__( 'The pricing tier is deleted.' ) );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * The current owner's app the request names by type and ID; the request
	 * then names it exactly as found.
	 *
	 * @param Request $request
	 * @return AbstractHostedApp|null Null for an app of any other owner.
	 */
	private function owned_app( Request $request ) : ?AbstractHostedApp {
		$app = $this->scope->find( (string) $request->get( 'app_type', '' ), (int) $request->get( 'app_id', 0 ) );

		if ( null !== $app ) {
			$request->set( 'app_type', $app->get_type() );
			$request->set( 'app_id', $app->get_id() );
		}

		return $app;
	}

	/**
	 * The app's monetization page.
	 *
	 * @param AbstractHostedApp $app
	 * @return string
	 */
	private function page_url( AbstractHostedApp $app ) : string {
		return $this->urlmanager->client_dashboard_url( 'apps/monetization' )
			->add_query_params( [ 'type' => $app->get_type(), 'app' => $app->get_id() ] )
			->url();
	}

	/**
	 * Turn a Monetization\Controller answer into page-forms.js's.
	 *
	 * @param Response $response The controller's answer.
	 * @param string   $redirect Where to go after success.
	 * @param string   $message  The message on success.
	 * @return Response
	 */
	private function relay( Response $response, string $redirect, string $message ) : Response {
		if ( $response->has_errors() ) {
			$data = $response->get_error_data();
			$data = is_array( $data ) ? $data : [];

			return $this->failure( new RequestException( (string) $response->get_error_code(), (string) $response->get_error_message(), [ 'status' => (int) ( $data['status'] ?? $response->get_status_code() ) ] ) );
		}

		return Response::json( [ 'success' => true, 'message' => $message, 'redirect' => $redirect ], 200 );
	}

	private function not_found() : Response {
		return $this->failure( new RequestException( 'resource_not_found', smliser__( 'This app does not exist.' ), [ 'status' => 404 ] ) );
	}

	private function forbidden() : Response {
		return $this->failure( new RequestException( 'unauthorized_scope', smliser__( 'Your role here does not allow this.' ), [ 'status' => 403 ] ) );
	}

	/**
	 * @param Exception $e With a "status".
	 * @return Response
	 */
	private function failure( Exception $e ) : Response {
		$data   = $e->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 400 ) : 400;

		return Response::json( [ 'success' => false, 'message' => $e->get_error_message() ], $status >= 400 ? $status : 400 );
	}
}
