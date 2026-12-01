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
use SmartLicenseServer\Routing\InvalidRouteException;
use SmartLicenseServer\Sitemap\SitemapBuilder;
use SmartLicenseServer\Sitemap\SitemapController;
use SmartLicenseServer\Sitemap\SitemapPage;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Sitemap\Sources\ListSource;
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

	public function test_browsers_get_html_and_crawlers_get_xml() : void {
		$browser = [ 'Sec-Fetch-Dest' => 'document', 'Accept' => 'text/html,application/xml;q=0.9,*/*;q=0.8' ];

		$this->assertTrue( SitemapController::wants_html( new Request( [], $browser, 'GET', '/sitemap.xml' ) ) );
		$this->assertFalse( SitemapController::wants_html( new Request( [ 'format' => 'xml' ], $browser, 'GET', '/sitemap.xml' ) ) );
		$this->assertFalse( SitemapController::wants_html( new Request( [], [ 'Accept' => 'text/html,application/xml' ], 'GET', '/sitemap.xml' ) ) );
		$this->assertFalse( SitemapController::wants_html( new Request( [], [], 'GET', '/sitemap.xml' ) ) );
	}

	public function test_html_page_lists_and_escapes_entries() : void {
		$html = SitemapPage::render(
			false,
			[
				[ 'loc' => 'https://example.com/a?x=1&y=<2>', 'lastmod' => new DateTimeImmutable( '2026-01-02T03:04:05+00:00' ) ],
				[ 'loc' => 'javascript:alert(1)' ],
			],
			'https://example.com/',
			'https://example.com/sitemap.xml',
			'https://example.com/sitemap-pages-1.xml?format=xml'
		);

		$this->assertStringContainsString( '2026-01-02 03:04', $html );
		$this->assertStringNotContainsString( '<2>', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringContainsString( 'https://example.com/sitemap.xml', $html );
	}

	public function test_builder_lists_marked_routes_from_the_router() : void {
		$builder = $this->builder( 2500 );

		$this->assertSame( [ 'pages' => 4, 'apps' => 2500 ], $builder->groups() );
		$this->assertSame(
			[ 'sitemap-pages-1.xml', 'sitemap-apps-1.xml', 'sitemap-apps-2.xml', 'sitemap-apps-3.xml' ],
			array_column( $builder->pages(), 'path' )
		);

		$this->assertSame(
			[ 'https://example.com/', 'https://example.com/docs', 'https://example.com/docs/auth', 'https://example.com/docs/licenses' ],
			array_column( $builder->urls( 'pages', 1 ), 'loc' )
		);

		$third = $builder->urls( 'apps', 3 );
		$this->assertCount( 500, $third );
		$this->assertSame( 'https://example.com/repository/plugin/app-2000', $third[0]['loc'] );
		$this->assertSame( [], $builder->urls( 'apps', 4 ) );
		$this->assertSame( [], $builder->urls( 'nope', 1 ) );
		$this->assertSame( [], $builder->urls( 'pages', 0 ) );
	}

	public function test_route_with_parameters_needs_a_source() : void {
		$this->expectException( InvalidRouteException::class );
		( new Router() )->get( 'repository/{slug:slug}', 'h' )->sitemap();
	}

	public function test_routes_match_their_handlers() : void {
		$router = new Router();
		$router->get( 'sitemap.xml', [ SitemapController::class, 'index' ] );
		$router->get( 'sitemap-{group:slug}-{page:int}.xml', [ SitemapController::class, 'group' ] );

		$this->assertSame( [ SitemapController::class, 'index' ], $router->dispatch( 'GET', '/sitemap.xml' )->route->handler );

		$page = $router->dispatch( 'GET', '/sitemap-apps-12.xml' );
		$this->assertSame( [ SitemapController::class, 'group' ], $page->route->handler );
		$this->assertSame( 'apps', $page->params['group'] );
		$this->assertSame( '12', (string) $page->params['page'] );

		$this->assertSame( DispatchStatus::NotFound, $router->dispatch( 'GET', '/sitemap-apps.xml' )->status );
	}

	private function builder( int $apps ) : SitemapBuilder {
		$router = new Router();
		$router->get( '/', 'home' )->sitemap();
		$router->post( 'form', 'post' );
		$router->get( 'private', 'private' );
		$router->group( 'docs', function ( Router $r ) {
			$r->get( '/', 'docs' )->sitemap();
			$r->get( '{category:slug}', 'cat' )->sitemap( 'pages', new ListSource( [
				[ 'params' => [ 'category' => 'auth' ] ],
				[ 'params' => [ 'category' => 'licenses' ] ],
			] ) );
		} );
		$router->get( 'repository/{app_type:slug}/{app_slug:slug}', 'app' )->sitemap( 'apps', 'apps-source' );

		$source = new ListSource( array_map(
			static fn( int $i ) : array => [ 'params' => [ 'app_type' => 'plugin', 'app_slug' => "app-$i" ] ],
			range( 0, $apps - 1 )
		) );

		return new SitemapBuilder(
			$router,
			static fn( mixed $s ) => $s instanceof ListSource ? $s : $source,
			static fn( string $path ) : string => 'https://example.com/' . ltrim( $path, '/' )
		);
	}
}
