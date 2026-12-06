<?php
/**
 * Dashboard menu index page tests.
 *
 * @package SmartLicenseServer\Tests
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Admin;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Contracts\AbstractDashboardRegistry;
use SmartLicenseServer\Contracts\DashboardPageInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\EnvironmentBootstrapException;

final class MenuIndexTest extends TestCase {

	public function test_a_menu_names_its_own_page_for_its_submenu() : void {
		$registry = $this->registry();
		$page     = $this->page();

		$registry->register( 'licenses', [ 'title' => 'Licenses', 'index_title' => 'All licenses', 'slug' => 'licenses', 'handler' => $page, 'visibility' => true ] );
		$registry->register( 'tools', [ 'title' => 'Tools', 'slug' => 'tools', 'handler' => $page, 'visibility' => true ] );

		$this->assertSame( 'All licenses', $registry->get( 'licenses' )['index_title'] );
		$this->assertSame( 'Tools', $registry->get( 'tools' )['index_title'] );
	}

	public function test_an_index_submenu_is_refused() : void {
		$registry = $this->registry();
		$page     = $this->page();

		$registry->register( 'settings', [ 'title' => 'Settings', 'slug' => 'settings', 'handler' => $page, 'visibility' => true ] );

		$this->expectException( EnvironmentBootstrapException::class );
		$registry->add_submenu( 'settings', [ 'title' => 'General', 'slug' => 'index', 'callback' => [ $page, 'show' ], 'visibility' => true ] );
	}

	public function test_a_menu_whose_page_is_a_submenu_resolves_to_that_submenu() : void {
		$registry = $this->registry();
		$page     = $this->page( 'first' );

		$registry->register( 'tools', [ 'title' => 'Tools', 'slug' => 'tools', 'handler' => $page, 'visibility' => true ] );
		$registry->add_submenu( 'tools', [ 'title' => 'First', 'slug' => 'first', 'callback' => [ $page, 'first' ], 'visibility' => true ] );
		$registry->add_submenu( 'tools', [ 'title' => 'Second', 'slug' => 'second', 'callback' => [ $page, 'second' ], 'visibility' => true ] );

		$this->assertSame( 'first', $registry->get_index_submenu( 'tools' )['slug'] );

		$index = $registry->resolve_page( 'tools' );
		$this->assertSame( 'first', $index['submenu']['slug'], 'the menu URL marks its page\'s submenu as current' );
		$this->assertSame( [ $page, 'first' ], $index['callback'] );

		$this->assertSame( [ $page, 'second' ], $registry->resolve_page( 'tools', 'second' )['callback'] );
	}

	public function test_a_menu_with_its_own_page_has_no_index_submenu() : void {
		$registry = $this->registry();
		$page     = $this->page();

		$registry->register( 'licenses', [ 'title' => 'Licenses', 'slug' => 'licenses', 'handler' => $page, 'visibility' => true ] );
		$registry->add_submenu( 'licenses', [ 'title' => 'First', 'slug' => 'first', 'callback' => [ $page, 'first' ], 'visibility' => true ] );

		$this->assertNull( $registry->get_index_submenu( 'licenses' ) );

		$index = $registry->resolve_page( 'licenses' );
		$this->assertNull( $index['submenu'] );
		$this->assertSame( [ $page, 'show' ], $index['callback'] );
	}

	public function test_unknown_pages_and_tabs_do_not_resolve() : void {
		$registry = $this->registry();
		$page     = $this->page( 'first' );

		$registry->register( 'tools', [ 'title' => 'Tools', 'slug' => 'tools', 'handler' => $page, 'visibility' => true ] );
		$registry->add_submenu( 'tools', [ 'title' => 'First', 'slug' => 'first', 'callback' => [ $page, 'first' ], 'visibility' => true ] );
		$registry->add_submenu( 'tools', [ 'title' => 'Hidden', 'slug' => 'hidden', 'callback' => [ $page, 'second' ], 'visibility' => false ] );

		$this->assertNull( $registry->resolve_page( 'nope' ) );
		$this->assertNull( $registry->resolve_page( 'tools', 'bogus' ), 'an unknown tab is not the menu\'s page' );
		$this->assertSame( 'hidden', $registry->resolve_page( 'tools', 'hidden' )['submenu']['slug'], 'hidden from the menu, still reachable' );
	}

	private function registry() : AbstractDashboardRegistry {
		return new class() extends AbstractDashboardRegistry {
			protected function boot() : void {
				$this->booted = true;
			}

			protected function page_contract() : string {
				return DashboardPageInterface::class;
			}

			public function is_root_menu( string $key ) : bool {
				return false;
			}
		};
	}

	private function page( string $index = 'show' ) : DashboardPageInterface {
		return new class( $index ) implements DashboardPageInterface {
			public function __construct( private string $index ) {}

			public function show( Request $request ) : void {}

			public function first( Request $request ) : void {}

			public function second( Request $request ) : void {}

			public function index_page_handler() : callable {
				return [ $this, $this->index ];
			}

			public function get_menu_key() : string {
				return 'page';
			}

			public function get_menu_data() : array {
				return [];
			}

			public function get_submenu() : array {
				return [];
			}
		};
	}
}
