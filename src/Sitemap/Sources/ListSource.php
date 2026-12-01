<?php
/**
 * List sitemap source class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap\Sources
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap\Sources;

use SmartLicenseServer\Sitemap\SitemapSource;

/**
 * A source over a list already in memory, for small sets.
 */
class ListSource implements SitemapSource {

	/**
	 * Constructor.
	 *
	 * @param list<array{params: array<string, scalar>, lastmod?: \DateTimeInterface|null}> $entries
	 */
	public function __construct( private array $entries ) {
		$this->entries = array_values( $entries );
	}

	/**
	 * {@inheritdoc}
	 */
	public function count() : int {
		return count( $this->entries );
	}

	/**
	 * {@inheritdoc}
	 */
	public function entries( int $offset, int $limit ) : iterable {
		return array_slice( $this->entries, max( 0, $offset ), max( 0, $limit ) );
	}
}
