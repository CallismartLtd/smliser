<?php
/**
 * The public repository app page's tabs: keys, default and ?tab= handling.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\HostedApps;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\HostedApps\ContentHandlers\RepositoryPages;

final class RepositoryAppTabsTest extends TestCase {

	/**
	 * The tabs of an app page, in display order: key => heading.
	 *
	 * @return list<array{key: string, label: string}>
	 */
	private static function expected_tabs() : array {
		return [
			[ 'key' => 'description', 'label' => 'Description' ],
			[ 'key' => 'licenses', 'label' => 'Licenses' ],
			[ 'key' => 'screenshots', 'label' => 'Screenshots' ],
			[ 'key' => 'changelog', 'label' => 'Changelog' ],
			[ 'key' => 'reviews', 'label' => 'Reviews & Ratings' ],
			[ 'key' => 'faq', 'label' => 'FAQ' ],
		];
	}

	public function test_tabs_constant_has_expected_keys_and_order() : void {
		$reflection = new ReflectionClass( RepositoryPages::class );
		$constant   = $reflection->getConstant( 'TABS' );
		$this->assertIsArray( $constant );

		$keys = array_keys( $constant );
		$this->assertSame(
			array_column( self::expected_tabs(), 'key' ),
			$keys,
			'TABS keys must match in display order'
		);

		foreach ( self::expected_tabs() as $expected ) {
			$this->assertArrayHasKey( $expected['key'], $constant );
			$this->assertSame( $expected['label'], $constant[ $expected['key'] ] );
		}
	}

	public function test_default_tab_is_description() : void {
		$reflection = new ReflectionClass( RepositoryPages::class );
		$this->assertSame( 'description', $reflection->getConstant( 'DEFAULT_TAB' ) );
	}

	/**
	 * Invoke the private tab() method via reflection.
	 *
	 * @param Request $request
	 * @return string
	 */
	private function tab( Request $request ) : string {
		$reflection = new ReflectionClass( RepositoryPages::class );

		// tab() only reads the request; none of the constructor dependencies
		// are touched, so instantiate without running the constructor.
		$instance = $reflection->newInstanceWithoutConstructor();
		$method   = $reflection->getMethod( 'tab' );
		$method->setAccessible( true );

		return $method->invoke( $instance, $request );
	}

	public function test_tab_defaults_to_description_without_query_param() : void {
		$this->assertSame( 'description', $this->tab( new Request() ) );
	}

	public function test_tab_defaults_to_description_for_invalid_tab() : void {
		$this->assertSame( 'description', $this->tab( new Request( [ 'tab' => 'not-a-tab' ] ) ) );
		$this->assertSame( 'description', $this->tab( new Request( [ 'tab' => '' ] ) ) );
		$this->assertSame( 'description', $this->tab( new Request( [ 'tab' => '  ' ] ) ) );
	}

	public function test_tab_returns_valid_key() : void {
		foreach ( [ 'description', 'licenses', 'screenshots', 'changelog', 'reviews', 'faq' ] as $key ) {
			$this->assertSame( $key, $this->tab( new Request( [ 'tab' => $key ] ) ), "$key tab" );
		}
	}
}
