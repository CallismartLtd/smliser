<?php
/**
 * Marketplace listing and preview helpers.
 *
 * The listing asks the marketplace for a card's fields only (the REST
 * listing's "fields" argument); a preview reads one module and keeps only
 * http(s) screenshots, with plain-text captions.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Update;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SmartLicenseServer\Environments\Application\Modules\ModuleInstaller;
use SmartLicenseServer\Environments\Application\Update\UpdateException;
use SmartLicenseServer\Environments\Application\Update\UpdateServer;
use SmartLicenseServer\RESTAPI\Handlers\HostedApps;

final class MarketplacePreviewTest extends TestCase {

	public function test_listing_fields_leave_out_description_and_screenshots() : void {
		$this->assertNotContains( 'sections', ModuleInstaller::MARKETPLACE_LIST_FIELDS );
		$this->assertNotContains( 'screenshots', ModuleInstaller::MARKETPLACE_LIST_FIELDS );
		$this->assertContains( 'slug', ModuleInstaller::MARKETPLACE_LIST_FIELDS );
		$this->assertContains( 'is_monetized', ModuleInstaller::MARKETPLACE_LIST_FIELDS );
	}

	public function test_rest_listing_fields_accept_a_list_or_a_comma_separated_string() : void {
		$this->assertSame( [ 'slug', 'name' ], HostedApps::requested_fields( 'slug, name,,slug' ) );
		$this->assertSame( [ 'slug', 'version' ], HostedApps::requested_fields( [ 'slug', ' version ', 3, '' ] ) );
		$this->assertSame( [], HostedApps::requested_fields( null ) );
	}

	public function test_rest_listing_keeps_only_the_fields_asked_for() : void {
		$apps = [
			[ 'slug' => 'a', 'name' => 'A', 'sections' => [ 'description' => '<p>long</p>' ], 'screenshots' => [ 'x' ] ],
			[ 'slug' => 'b', 'name' => 'B' ],
		];

		$this->assertSame(
			[ [ 'slug' => 'a', 'name' => 'A' ], [ 'slug' => 'b', 'name' => 'B' ] ],
			HostedApps::only_fields( $apps, [ 'slug', 'name', 'unknown' ] )
		);
	}

	public function test_preview_screenshots_keep_http_urls_and_plain_captions() : void {
		$shots = ModuleInstaller::preview_screenshots( [
			'https://example.com/1.png',
			[ 'src' => 'http://example.com/2.png', 'caption' => '<b>Two</b> &amp; more' ],
			[ 'url' => 'https://example.com/3.png', 'title' => 'Three' ],
			'javascript:alert(1)',
			[ 'src' => 'data:image/png;base64,AAAA', 'caption' => 'data' ],
			[ 'src' => '/relative.png' ],
			[ 'src' => "https://example.com/\"onerror=\"x.png" ],
			42,
		] );

		$this->assertSame(
			[
				[ 'src' => 'https://example.com/1.png', 'caption' => '' ],
				[ 'src' => 'http://example.com/2.png', 'caption' => 'Two & more' ],
				[ 'src' => 'https://example.com/3.png', 'caption' => 'Three' ],
			],
			$shots
		);
	}

	public function test_preview_screenshots_are_capped() : void {
		$urls = array_map( static fn( int $i ) : string => "https://example.com/{$i}.png", range( 1, 50 ) );

		$this->assertCount( ModuleInstaller::PREVIEW_MAX_SCREENSHOTS, ModuleInstaller::preview_screenshots( $urls ) );
		$this->assertSame( [], ModuleInstaller::preview_screenshots( 'https://example.com/1.png' ) );
	}

	public function test_not_published_follows_the_cause_chain() : void {
		$missing = new RuntimeException( 'wrapped', 0, new UpdateException( 'gone', UpdateServer::NOT_PUBLISHED ) );
		$other   = new RuntimeException( 'wrapped', 0, new UpdateException( 'down' ) );

		$this->assertTrue( ModuleInstaller::not_published( $missing ) );
		$this->assertFalse( ModuleInstaller::not_published( $other ) );
	}
}
