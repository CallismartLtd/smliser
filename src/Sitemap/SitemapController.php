<?php
/**
 * Sitemap controller class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\CorePages;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\RESTAPI\RESTProviderInterface;
use SmartLicenseServer\RESTAPI\RouteCatalog;

/**
 * The XML sitemap of the public site.
 *
 *   GET /sitemap.xml                    index  The sitemap index.
 *   GET /sitemap-pages.xml              pages  Home, documentation (and its categories),
 *                                              signing key, the repository and its app type pages.
 *   GET /sitemap-{app_type}-{page}.xml  apps   One page (PER_SITEMAP) of the active apps
 *                                              of a type, with their lastmod.
 *
 * The index lists the pages sitemap and one sitemap per page of active apps
 * of every registered app type (types without apps are left out). An
 * unregistered type, or a page past the last, answers 404.
 */
final class SitemapController {

	/**
	 * App URLs per app sitemap.
	 */
	public const PER_SITEMAP = 1000;

	/**
	 * How long clients may cache a sitemap, in seconds.
	 */
	public const MAX_AGE = 3600;

	/**
	 * Constructor.
	 *
	 * @param HostedAppsRegistry    $registry      The app types.
	 * @param URLManager            $urls          URL API.
	 * @param RESTProviderInterface $rest_provider The REST API, for the documentation categories.
	 */
	public function __construct(
		private HostedAppsRegistry $registry,
		private URLManager $urls,
		private RESTProviderInterface $rest_provider
	) {}

	/**
	 * GET /sitemap.xml — the sitemap index.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function index( Request $request ) : Response {
		$sitemaps = [ [ 'loc' => $this->urls->url( 'sitemap-pages.xml' )->url() ] ];

		foreach ( $this->registry->app_types() as $type ) {
			$total = HostedApplicationService::count_apps( [ 'types' => [ $type ] ] );

			foreach ( self::app_sitemap_pages( $total ) as $page ) {
				$sitemaps[] = [ 'loc' => $this->urls->url( self::app_sitemap_path( $type, $page ) )->url() ];
			}
		}

		return self::xml( SitemapXml::index( $sitemaps ) );
	}

	/**
	 * GET /sitemap-pages.xml — the site's public pages.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function pages( Request $request ) : Response {
		$urls = [
			[ 'loc' => $this->urls->url( '/' )->url() ],
			[ 'loc' => $this->urls->url( 'documentation' )->url() ],
		];

		foreach ( $this->documentation_categories() as $category ) {
			$urls[] = [ 'loc' => $this->urls->url( 'documentation' )->append_path( $category )->url() ];
		}

		$urls[] = [ 'loc' => $this->urls->url( CorePages::SIGNING_KEY_PATH )->url() ];
		$urls[] = [ 'loc' => $this->urls->repository_url()->url() ];

		foreach ( $this->registry->app_types() as $type ) {
			$urls[] = [ 'loc' => $this->urls->repository_url( $type )->url() ];
		}

		return self::xml( SitemapXml::urlset( $urls ) );
	}

	/**
	 * GET /sitemap-{app_type}-{page}.xml — one page of the active apps of a type.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function apps( Request $request ) : Response {
		$param = (string) $request->route_param( 'app_type', '' );
		$page  = (int) $request->route_param( 'page', 0 );

		if ( $page < 1 || '' === $param || ! $this->registry->is_app_type_registered( $param ) ) {
			return self::not_found();
		}

		$type   = $this->registry->normalize_app_type( $param );
		$result = HostedApplicationService::get_apps( [ 'types' => [ $type ], 'page' => $page, 'limit' => self::PER_SITEMAP ] );

		if ( [] === $result['items'] ) {
			return self::not_found();
		}

		$urls = [];

		foreach ( $result['items'] as $app ) {
			$urls[] = [
				'loc'     => $this->urls->app_repository_url( $app->get_type(), $app->get_slug() )->url(),
				'lastmod' => $app->get_updated_at(),
			];
		}

		return self::xml( SitemapXml::urlset( $urls ) );
	}

	/**
	 * The path of one app sitemap, relative to the site root.
	 *
	 * @param string $type App type.
	 * @param int    $page Page, from 1.
	 * @return string E.g. "sitemap-wordpress-plugin-1.xml".
	 */
	public static function app_sitemap_path( string $type, int $page ) : string {
		return sprintf( 'sitemap-%s-%d.xml', $type, $page );
	}

	/**
	 * The pages of app sitemaps a number of active apps needs.
	 *
	 * @param int $total Active apps.
	 * @return list<int> From 1; empty for none.
	 */
	public static function app_sitemap_pages( int $total ) : array {
		$pages = (int) ceil( max( 0, $total ) / self::PER_SITEMAP );

		return $pages > 0 ? range( 1, $pages ) : [];
	}

	/**
	 * Every documentation category of every REST API version.
	 *
	 * @return list<string>
	 */
	private function documentation_categories() : array {
		$categories = [];

		foreach ( $this->rest_provider->version_instances() as $version ) {
			foreach ( ( new RouteCatalog( $version ) )->categories() as $key ) {
				$categories[ (string) $key ] = true;
			}
		}

		ksort( $categories );

		return array_map( 'strval', array_keys( $categories ) );
	}

	/**
	 * An XML response.
	 *
	 * @param string $body
	 * @return Response
	 */
	private static function xml( string $body ) : Response {
		return Response::make(
			$body,
			200,
			[
				'Content-Type'           => SitemapXml::CONTENT_TYPE,
				'Cache-Control'          => 'public, max-age=' . self::MAX_AGE,
				'X-Content-Type-Options' => 'nosniff',
			]
		);
	}

	/**
	 * A 404 for a sitemap that does not exist.
	 *
	 * @return Response
	 */
	private static function not_found() : Response {
		return Response::make( '', 404, [ 'Content-Type' => 'text/plain; charset=UTF-8' ] );
	}
}
