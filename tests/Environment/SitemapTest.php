<?php
/**
 * The XML sitemap: its documents and its routes.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Routing\DispatchStatus;
use SmartLicenseServer\Routing\Router;
use SmartLicenseServer\Sitemap\SitemapController;
use SmartLicenseServer\Sitemap\SitemapXml;

final class SitemapTest extends TestCase {

	public function test_urlset_is_valid_and_escapes_locations() : void {
		$xml = SitemapXml::urlset(
			[
				[ 'loc' => 'https://example.com/repository/plugin/a?x=1&y=<2>', 'lastmod' => new DateTimeImmutable( '2026-01-02T03:04:05+00:00' ) ],
				[ 'loc' => 'https://example.com/' ],
			]
		);

		$doc = simplexml_load_string( $xml );

		$this->assertNotFalse( $doc );
		$this->assertSame( 'urlset', $doc->getName() );
		$this->assertSame( SitemapXml::XMLNS, $doc->getNamespaces()[''] );
		$this->assertStringContainsString( 'a?x=1&amp;y=&lt;2&gt;', $xml );
		$this->assertSame( '2026-01-02T03:04:05+00:00', (string) $doc->url[0]->lastmod );
		$this->assertCount( 2, $doc->url );
		$this->assertSame( 0, $doc->url[1]->lastmod->count() );
	}

	public function test_invalid_and_duplicate_locations_are_left_out() : void {
		$doc = simplexml_load_string(
			SitemapXml::urlset(
				[
					[ 'loc' => 'javascript:alert(1)' ],
					[ 'loc' => '/relative' ],
					[ 'loc' => '' ],
					[ 'loc' => 'https://example.com/a' ],
					[ 'loc' => 'https://example.com/a' ],
				]
			)
		);

		$this->assertCount( 1, $doc->url );
	}

	public function test_index_lists_sitemaps() : void {
		$doc = simplexml_load_string( SitemapXml::index( [ [ 'loc' => 'https://example.com/sitemap-pages.xml' ] ] ) );

		$this->assertSame( 'sitemapindex', $doc->getName() );
		$this->assertSame( 'https://example.com/sitemap-pages.xml', (string) $doc->sitemap[0]->loc );
	}

	public function test_app_sitemap_pages() : void {
		$this->assertSame( [], SitemapController::app_sitemap_pages( 0 ) );
		$this->assertSame( [ 1 ], SitemapController::app_sitemap_pages( SitemapController::PER_SITEMAP ) );
		$this->assertSame( [ 1, 2 ], SitemapController::app_sitemap_pages( SitemapController::PER_SITEMAP + 1 ) );
		$this->assertSame( 'sitemap-wordpress-plugin-2.xml', SitemapController::app_sitemap_path( 'wordpress-plugin', 2 ) );
	}

	public function test_routes_match_their_handlers() : void {
		$router = new Router();
		$router->get( 'sitemap.xml', [ SitemapController::class, 'index' ] );
		$router->get( 'sitemap-pages.xml', [ SitemapController::class, 'pages' ] );
		$router->get( 'sitemap-{app_type:slug}-{page:int}.xml', [ SitemapController::class, 'apps' ] );

		$this->assertSame( [ SitemapController::class, 'index' ], $router->dispatch( 'GET', '/sitemap.xml' )->route->handler );
		$this->assertSame( [ SitemapController::class, 'pages' ], $router->dispatch( 'GET', '/sitemap-pages.xml' )->route->handler );

		$apps = $router->dispatch( 'GET', '/sitemap-wordpress-plugin-12.xml' );
		$this->assertSame( [ SitemapController::class, 'apps' ], $apps->route->handler );
		$this->assertSame( 'wordpress-plugin', $apps->params['app_type'] );
		$this->assertSame( '12', (string) $apps->params['page'] );

		$this->assertSame( DispatchStatus::NotFound, $router->dispatch( 'GET', '/sitemap-plugin.xml' )->status );
		$this->assertSame( DispatchStatus::NotFound, $router->dispatch( 'GET', '/sitemapxml' )->status );
	}
}
