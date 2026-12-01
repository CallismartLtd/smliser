<?php
/**
 * Sitemap builder class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap;

use SmartLicenseServer\Routing\Route;
use SmartLicenseServer\Routing\RouteUrlBuilder;
use SmartLicenseServer\Routing\Router;

/**
 * Builds the sitemap from the router.
 *
 * Every route marked with `->sitemap( $group, $source )` is listed in its
 * group, in registration order: a route without parameters as its own URL,
 * a route with parameters once per parameter set its source yields. Each
 * URL is built from the route by RouteUrlBuilder, so the sitemap always
 * matches the routes. A group is split into pages of PER_SITEMAP URLs.
 *
 * Database-free: sources and absolute URLs come from the two callables.
 */
final class SitemapBuilder {

	/**
	 * URLs per sitemap page.
	 */
	public const PER_SITEMAP = 1000;

	/**
	 * Resolved sources, keyed by route index.
	 *
	 * @var array<int, SitemapSource>
	 */
	private array $sources = [];

	/**
	 * Constructor.
	 *
	 * @param Router                          $router   The router whose routes are listed.
	 * @param callable(mixed): SitemapSource  $resolve  Turns a route's source (class name, object, ...) into a source.
	 * @param callable(string): string        $absolute Turns a route path into an absolute URL.
	 */
	public function __construct(
		private Router $router,
		private $resolve,
		private $absolute
	) {}

	/**
	 * The groups with URLs, and how many each has, in first-registered order.
	 *
	 * @return array<string, int>
	 */
	public function groups() : array {
		$groups = [];

		foreach ( $this->listed() as $index => [ $route, $group ] ) {
			$groups[ $group ] = ( $groups[ $group ] ?? 0 ) + $this->count( $index, $route );
		}

		return array_filter( $groups );
	}

	/**
	 * The sitemap pages: one entry per page of every group.
	 *
	 * @return list<array{group: string, page: int, path: string}>
	 */
	public function pages() : array {
		$pages = [];

		foreach ( $this->groups() as $group => $total ) {
			for ( $page = 1; $page <= (int) ceil( $total / self::PER_SITEMAP ); $page++ ) {
				$pages[] = [ 'group' => $group, 'page' => $page, 'path' => self::path( $group, $page ) ];
			}
		}

		return $pages;
	}

	/**
	 * The URLs on one page of a group.
	 *
	 * @param string $group
	 * @param int    $page From 1.
	 * @return list<array{loc: string, lastmod?: \DateTimeInterface|null}> Empty for an unknown group or page.
	 */
	public function urls( string $group, int $page ) : array {
		if ( $page < 1 ) {
			return [];
		}

		$offset = ( $page - 1 ) * self::PER_SITEMAP;
		$wanted = self::PER_SITEMAP;
		$urls   = [];

		foreach ( $this->listed() as $index => [ $route, $route_group ] ) {
			if ( $wanted < 1 ) {
				break;
			}

			if ( $route_group !== $group ) {
				continue;
			}

			$count = $this->count( $index, $route );

			if ( $offset >= $count ) {
				$offset -= $count;
				continue;
			}

			$entries = isset( $this->sources[ $index ] )
				? $this->sources[ $index ]->entries( $offset, $wanted )
				: [ [ 'params' => [] ] ];

			foreach ( $entries as $entry ) {
				$urls[] = [
					'loc'     => ( $this->absolute )( RouteUrlBuilder::build( $route, (array) ( $entry['params'] ?? [] ) ) ),
					'lastmod' => $entry['lastmod'] ?? null,
				];

				if ( --$wanted < 1 ) {
					break;
				}
			}

			$offset = 0;
		}

		return $urls;
	}

	/**
	 * The path of one sitemap page, relative to the site root.
	 *
	 * @param string $group
	 * @param int    $page
	 * @return string E.g. "sitemap-apps-1.xml".
	 */
	public static function path( string $group, int $page ) : string {
		return sprintf( 'sitemap-%s-%d.xml', $group, $page );
	}

	/**
	 * The GET routes in the sitemap, keyed by route index.
	 *
	 * @return array<int, array{0: Route, 1: string}>
	 */
	private function listed() : array {
		$listed = [];

		foreach ( $this->router->getRoutes() as $index => $route ) {
			$sitemap = $route->getSitemap();

			if ( null !== $sitemap && in_array( 'GET', $route->methods, true ) ) {
				$listed[ $index ] = [ $route, $sitemap['group'] ];
			}
		}

		return $listed;
	}

	/**
	 * How many URLs a listed route has.
	 *
	 * @param int   $index
	 * @param Route $route
	 * @return int
	 */
	private function count( int $index, Route $route ) : int {
		$source = $route->getSitemap()['source'] ?? null;

		if ( null === $source ) {
			return 1;
		}

		$this->sources[ $index ] ??= ( $this->resolve )( $source );

		return max( 0, $this->sources[ $index ]->count() );
	}
}
