<?php
/**
 * Sitemap controller class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap;

use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Routing\Router;
use UnexpectedValueException;

/**
 * The XML sitemap, built from the routes marked with `->sitemap()`.
 *
 *   GET /sitemap.xml                 The index: one sitemap per page of every group.
 *   GET /sitemap-{group}-{page}.xml  One page of a group's URLs.
 *
 * Crawlers get the XML. A browser opening a sitemap as a page gets the
 * same entries as a readable, sortable HTML page (browsers no longer
 * apply XSL stylesheets reliably); `?format=xml` shows the XML instead.
 */
final class SitemapController {

	/**
	 * How long clients may cache a sitemap, in seconds.
	 */
	public const MAX_AGE = 3600;

	/**
	 * Constructor.
	 *
	 * @param Router     $router    The application router.
	 * @param Container  $container Resolves route sources given as class names.
	 * @param URLManager $urls      URL API.
	 */
	public function __construct(
		private Router $router,
		private Container $container,
		private URLManager $urls
	) {}

	/**
	 * GET /sitemap.xml — the sitemap index.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function index( Request $request ) : Response {
		$sitemaps = array_map(
			fn( array $page ) : array => [ 'loc' => $this->absolute( $page['path'] ) ],
			$this->builder()->pages()
		);

		if ( self::wants_html( $request ) ) {
			return self::html( SitemapPage::render( true, $sitemaps, $this->absolute( '/' ), $this->absolute( 'sitemap.xml' ), $this->absolute( 'sitemap.xml' ) . '?format=xml' ) );
		}

		return self::xml( SitemapXml::index( $sitemaps ) );
	}

	/**
	 * GET /sitemap-{group}-{page}.xml — one page of a group.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function group( Request $request ) : Response {
		$group = (string) $request->route_param( 'group', '' );
		$page  = (int) $request->route_param( 'page', 0 );
		$urls  = '' === $group ? [] : $this->builder()->urls( $group, $page );

		if ( [] === $urls ) {
			return Response::make( '', 404, [ 'Content-Type' => 'text/plain; charset=UTF-8' ] );
		}

		if ( self::wants_html( $request ) ) {
			$self = $this->absolute( SitemapBuilder::path( $group, $page ) );

			return self::html( SitemapPage::render( false, $urls, $this->absolute( '/' ), $this->absolute( 'sitemap.xml' ), $self . '?format=xml' ) );
		}

		return self::xml( SitemapXml::urlset( $urls ) );
	}

	/**
	 * The builder over the application router.
	 *
	 * @return SitemapBuilder
	 */
	private function builder() : SitemapBuilder {
		return new SitemapBuilder( $this->router, $this->resolve( ... ), $this->absolute( ... ) );
	}

	/**
	 * Resolves a route's sitemap source.
	 *
	 * @param mixed $source A SitemapSource, its class name, or a callable returning either.
	 * @return SitemapSource
	 * @throws UnexpectedValueException When it resolves to something else.
	 */
	private function resolve( mixed $source ) : SitemapSource {
		if ( is_string( $source ) && class_exists( $source ) ) {
			$source = $this->container->get( $source );
		} elseif ( is_callable( $source ) ) {
			$source = $source();
		}

		if ( ! $source instanceof SitemapSource ) {
			throw new UnexpectedValueException( 'A sitemap source must resolve to a ' . SitemapSource::class . '.' );
		}

		return $source;
	}

	/**
	 * An absolute URL for a path relative to the site root.
	 *
	 * @param string $path
	 * @return string
	 */
	private function absolute( string $path ) : string {
		return $this->urls->url( '' === $path ? '/' : $path )->url();
	}

	/**
	 * Whether the request is a person opening the sitemap in a browser.
	 *
	 * Browsers mark top-level page loads with `Sec-Fetch-Dest: document`
	 * and accept HTML; crawlers send neither, so they always get XML.
	 *
	 * @param Request $request
	 * @return bool
	 */
	public static function wants_html( Request $request ) : bool {
		if ( 'xml' === (string) $request->get( 'format', '' ) ) {
			return false;
		}

		return 'document' === strtolower( $request->get_header( 'sec-fetch-dest' ) )
			&& str_contains( strtolower( $request->get_header( 'accept' ) ), 'text/html' );
	}

	/**
	 * An HTML response.
	 *
	 * @param string $body
	 * @return Response
	 */
	private static function html( string $body ) : Response {
		return Response::make(
			$body,
			200,
			[
				'Content-Type'           => 'text/html; charset=UTF-8',
				'Cache-Control'          => 'public, max-age=' . self::MAX_AGE,
				'Vary'                   => 'Sec-Fetch-Dest, Accept',
				'X-Content-Type-Options' => 'nosniff',
			]
		);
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
				'Vary'                   => 'Sec-Fetch-Dest, Accept',
				'X-Content-Type-Options' => 'nosniff',
			]
		);
	}
}
