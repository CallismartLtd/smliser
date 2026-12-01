<?php
/**
 * Sitemap source interface file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap;

use DateTimeInterface;

/**
 * Supplies the parameter sets a route with parameters is listed with.
 *
 * Attach one to a route with `->sitemap( 'group', Source::class )`; the
 * sitemap builds each URL from the route through the router, so the
 * listing follows the route if its path changes.
 */
interface SitemapSource {

	/**
	 * How many parameter sets there are.
	 *
	 * @return int
	 */
	public function count() : int;

	/**
	 * A slice of the parameter sets, in a stable order.
	 *
	 * @param int $offset From 0.
	 * @param int $limit  At most this many.
	 * @return iterable<array{params: array<string, scalar>, lastmod?: DateTimeInterface|null}>
	 */
	public function entries( int $offset, int $limit ) : iterable;
}
