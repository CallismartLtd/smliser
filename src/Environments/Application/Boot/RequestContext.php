<?php
/**
 * Request context class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer
 * @since 0.6.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Boot;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URLManager;

/**
 * Class RequestContext
 *
 * Detects which part of the application the current web request is being
 * served from: the admin dashboard, the client dashboard or the frontend
 * (repository, checkout, login, etc.).
 *
 * The context is resolved once, from the request path compared against the
 * URL manager's admin and client-dashboard prefixes. Everything else is the
 * frontend.
 *
 * Use it to gate context-specific service booting. For example, the theming
 * API should only boot for the client dashboard and the frontend, never for
 * the admin area, and some JS constants only make sense in one context.
 *
 * @package SmartLicenseServer\Environments\Application\Boot
 * @since 0.6.0
 */
final class RequestContext {

	public const ADMIN            = 'admin';
	public const CLIENT_DASHBOARD = 'client-dashboard';
	public const FRONTEND         = 'frontend';

	/**
	 * The detected context: one of the ADMIN/CLIENT_DASHBOARD/FRONTEND constants.
	 *
	 * @var string
	 */
	private string $context;

	/**
	 * Class constructor.
	 *
	 * @param Request    $request    The current HTTP request.
	 * @param URLManager $urlmanager The URL manager, for the URL prefixes.
	 */
	public function __construct(
		protected Request $request,
		protected URLManager $urlmanager
	) {
		$this->context = $this->detect();
	}

	/**
	 * Get the detected context.
	 *
	 * @return string One of the ADMIN, CLIENT_DASHBOARD or FRONTEND constants.
	 */
	public function context() : string {
		return $this->context;
	}

	/**
	 * Whether the current request is in the admin dashboard area.
	 *
	 * @return bool
	 */
	public function isAdmin() : bool {
		return self::ADMIN === $this->context;
	}

	/**
	 * Whether the current request is in the client dashboard area.
	 *
	 * @return bool
	 */
	public function isClientDashboard() : bool {
		return self::CLIENT_DASHBOARD === $this->context;
	}

	/**
	 * Whether the current request is on the frontend (repository, checkout,
	 * login, etc.).
	 *
	 * @return bool
	 */
	public function isFrontend() : bool {
		return self::FRONTEND === $this->context;
	}

	/**
	 * Detect the context from the request path.
	 *
	 * @return string One of the ADMIN, CLIENT_DASHBOARD or FRONTEND constants.
	 */
	private function detect() : string {
		$path = $this->app_path( $this->request->path() );

		$adminPrefix = '/' . trim( $this->urlmanager->admin_url_prefix(), '/' );
		if ( '' !== $adminPrefix && ( $path === $adminPrefix || str_starts_with( $path, $adminPrefix . '/' ) ) ) {
			return self::ADMIN;
		}

		$dashboardPrefix = '/' . trim( $this->urlmanager->client_dashboard_url_prefix(), '/' );
		if ( '' !== $dashboardPrefix && ( $path === $dashboardPrefix || str_starts_with( $path, $dashboardPrefix . '/' ) ) ) {
			return self::CLIENT_DASHBOARD;
		}

		return self::FRONTEND;
	}

	/**
	 * The request path relative to the application root (the base URL is
	 * stripped), mirroring HttpDispatcher::app_path() so subdirectory
	 * installs are detected correctly.
	 *
	 * @param string $path Request path.
	 * @return string Path relative to the application root, "/" for the root itself.
	 */
	private function app_path( string $path ) : string {
		$base = rtrim( (string) $this->urlmanager->url()->get_path(), '/' );

		if ( '' !== $base && ( $path === $base || str_starts_with( $path, $base . '/' ) ) ) {
			$path = substr( $path, strlen( $base ) );
		}

		return '' === $path ? '/' : $path;
	}
}
