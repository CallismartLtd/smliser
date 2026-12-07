<?php
/**
 * Admin request dispatcher class file.
 * 
 * @author Callistus Nwachukwu
 */

namespace SmartLicenseServer\Admin\Page;

use SmartLicenseServer\Admin\AdminDashboardRegistry;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\SiteFavicon;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Templates\TemplateLocator;

/**
 * The admin request dispatcher class.
 * 
 * Controls and handles all request to the admin routes.
 */
final class Dispatcher {
	public function __construct(
		protected Guard $guard,
		protected URLManager $urlmanager,
		protected AdminDashboardRegistry $registry,
		protected TemplateLocator $locator,
		protected AssetsManager $assets_manager,
		protected SiteFavicon $favicon
	) {}

	/**
	 * Renders the admin dashboard.
	 * 
	 * The route callback to handle the admin dashboard page.
	 */
	public function render_admin_dashboard( Request $request ) : Response {

		$renderer = new Shell(
			$this->registry,
			$this->locator,
			$request, $this->guard,
			$this->assets_manager,
			$this->urlmanager,
			$this->favicon
		);
		$rest_base = $this->urlmanager->client_dashboard_url();
		$response  = $renderer->asResponse( $rest_base->url() );

		// A page or tab no menu registers: the shell shows "not found".
		$page = (string) $request->route_param( 'page', 'overview' );
		$tab  = (string) $request->route_param( 'tab', '' );

		$resolved = $this->registry->resolve_page( $page, $tab );

		if ( null === $resolved ) {
			$response->set_status_code( 404 );
		} elseif ( ! $this->registry->is_page_allowed( $resolved ) ) {
			// A page this role's areas do not include (AdminAreas): the shell says so.
			$response->set_status_code( 403 );
		}

		return $response;
	}
}
