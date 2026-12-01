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

	private function page() : DashboardPageInterface {
		return new class() implements DashboardPageInterface {
			public function show( Request $request ) : void {}

			public function index_page_handler() : callable {
				return [ $this, 'show' ];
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
