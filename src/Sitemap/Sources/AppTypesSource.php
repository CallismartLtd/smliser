<?php
/**
 * App types sitemap source class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap\Sources
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap\Sources;

use SmartLicenseServer\HostedApps\HostedAppsRegistry;

/**
 * Every registered app type, as `app_type`.
 */
final class AppTypesSource extends ListSource {

	/**
	 * Constructor.
	 *
	 * @param HostedAppsRegistry $registry
	 */
	public function __construct( HostedAppsRegistry $registry ) {
		parent::__construct(
			array_map(
				static fn( string $type ) : array => [ 'params' => [ 'app_type' => $type ] ],
				array_values( array_map( 'strval', $registry->app_types() ) )
			)
		);
	}
}
