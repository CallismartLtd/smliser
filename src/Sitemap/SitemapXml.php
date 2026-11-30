<?php
/**
 * Sitemap XML class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap;

use DateTimeInterface;
use XMLWriter;

/**
 * Writes sitemaps.org documents: a sitemap index and URL sets.
 *
 * Pure rendering: no routing, no database. Locations are written with
 * XMLWriter, which escapes them; entries without an absolute http(s)
 * location are left out.
 *
 * @see https://www.sitemaps.org/protocol.html
 */
final class SitemapXml {

	/**
	 * The sitemaps.org namespace.
	 */
	public const XMLNS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

	/**
	 * The Content-Type of every sitemap response.
	 */
	public const CONTENT_TYPE = 'application/xml; charset=UTF-8';

	/**
	 * Most entries one document may hold (sitemaps.org limit).
	 */
	public const MAX_ENTRIES = 50000;

	/**
	 * A sitemap index.
	 *
	 * @param iterable<array{loc: string, lastmod?: DateTimeInterface|null}> $sitemaps
	 * @return string
	 */
	public static function index( iterable $sitemaps ) : string {
		return self::document( 'sitemapindex', 'sitemap', $sitemaps );
	}

	/**
	 * A URL set.
	 *
	 * @param iterable<array{loc: string, lastmod?: DateTimeInterface|null}> $urls
	 * @return string
	 */
	public static function urlset( iterable $urls ) : string {
		return self::document( 'urlset', 'url', $urls );
	}

	/**
	 * Whether a location can be listed: an absolute http(s) URL.
	 *
	 * @param string $loc
	 * @return bool
	 */
	public static function is_valid_loc( string $loc ) : bool {
		$scheme = strtolower( (string) parse_url( $loc, PHP_URL_SCHEME ) );

		return false !== filter_var( $loc, FILTER_VALIDATE_URL ) && in_array( $scheme, [ 'http', 'https' ], true );
	}

	/**
	 * Writes a document.
	 *
	 * @param string   $root    Root element.
	 * @param string   $element Entry element.
	 * @param iterable $entries Entries.
	 * @return string
	 */
	private static function document( string $root, string $element, iterable $entries ) : string {
		$xml = new XMLWriter();
		$xml->openMemory();
		$xml->setIndent( true );
		$xml->setIndentString( "\t" );
		$xml->startDocument( '1.0', 'UTF-8' );
		$xml->startElementNs( null, $root, self::XMLNS );

		$count = 0;
		$seen  = [];

		foreach ( $entries as $entry ) {
			$loc = (string) ( $entry['loc'] ?? '' );

			if ( isset( $seen[ $loc ] ) || ! self::is_valid_loc( $loc ) ) {
				continue;
			}

			if ( ++$count > self::MAX_ENTRIES ) {
				break;
			}

			$seen[ $loc ] = true;

			$xml->startElement( $element );
			$xml->writeElement( 'loc', $loc );

			$lastmod = $entry['lastmod'] ?? null;

			if ( $lastmod instanceof DateTimeInterface ) {
				$xml->writeElement( 'lastmod', $lastmod->format( DateTimeInterface::ATOM ) );
			}

			$xml->endElement();
		}

		$xml->endElement();
		$xml->endDocument();

		return $xml->outputMemory();
	}
}
