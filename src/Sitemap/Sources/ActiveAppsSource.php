<?php
/**
 * Active apps sitemap source class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap\Sources
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap\Sources;

use DateTimeInterface;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\Sitemap\SitemapSource;

/**
 * Every active app listed on public repository pages, as `app_type` and
 * `app_slug`, with the app's last update as lastmod.
 */
final class ActiveAppsSource implements SitemapSource {

	/**
	 * {@inheritdoc}
	 */
	public function count() : int {
		return HostedApplicationService::count_apps( [ 'listed_on_repository' => true ] );
	}

	/**
	 * {@inheritdoc}
	 *
	 * The app service pages by page number, so the slice is read from the
	 * one or two pages of `$limit` apps it overlaps.
	 */
	public function entries( int $offset, int $limit ) : iterable {
		if ( $limit < 1 ) {
			return [];
		}

		$offset = max( 0, $offset );
		$first  = intdiv( $offset, $limit ) + 1;
		$skip   = $offset % $limit;
		$apps   = HostedApplicationService::get_apps( [ 'page' => $first, 'limit' => $limit, 'listed_on_repository' => true ] )['items'];

		if ( $skip > 0 ) {
			$apps = array_merge( $apps, HostedApplicationService::get_apps( [ 'page' => $first + 1, 'limit' => $limit, 'listed_on_repository' => true ] )['items'] );
		}

		$entries = [];

		foreach ( array_slice( $apps, $skip, $limit ) as $app ) {
			try {
				$updated = $app->get_updated_at();
			} catch ( \Error ) {
				$updated = null; // A row without an update time is still listed.
			}

			$entries[] = [
				'params'  => [ 'app_type' => $app->get_type(), 'app_slug' => $app->get_slug() ],
				'lastmod' => $updated instanceof DateTimeInterface ? $updated : null,
			];
		}

		return $entries;
	}
}
