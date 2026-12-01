<?php
/**
 * Documentation categories sitemap source class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap\Sources
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap\Sources;

use SmartLicenseServer\RESTAPI\RESTProviderInterface;
use SmartLicenseServer\RESTAPI\RouteCatalog;

/**
 * Every REST documentation category of every API version, as `category`.
 */
final class DocumentationCategoriesSource extends ListSource {

	/**
	 * Constructor.
	 *
	 * @param RESTProviderInterface $rest_provider
	 */
	public function __construct( RESTProviderInterface $rest_provider ) {
		$categories = [];

		foreach ( $rest_provider->version_instances() as $version ) {
			foreach ( ( new RouteCatalog( $version ) )->categories() as $key ) {
				$categories[ (string) $key ] = true;
			}
		}

		ksort( $categories );

		parent::__construct(
			array_map(
				static fn( $category ) : array => [ 'params' => [ 'category' => (string) $category ] ],
				array_keys( $categories )
			)
		);
	}
}
