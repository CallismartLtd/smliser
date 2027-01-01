<?php
/**
 * Maintenance handlers registry tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/conditional-functions.php';

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Environments\Application\Maintenance\MaintenanceHandlers;
use SmartLicenseServer\Environments\Application\Maintenance\MaintenanceRequestHandlerInterface;

final class MaintenanceHandlersTest extends TestCase {

	public function test_dispatch_returns_null_when_no_handlers() : void {
		$handlers = new MaintenanceHandlers();

		$this->assertNull( $handlers->dispatch( new Request() ) );
	}

	public function test_dispatch_returns_first_non_null_response() : void {
		$handlers = new MaintenanceHandlers();

		$handlers->add( new class implements MaintenanceRequestHandlerInterface {
			public function handle_maintenance_request( Request $request ) : ?Response {
				return null;
			}
		} );

		$answer = new Response( 200, [], 'ok' );

		$handlers->add( new class ( $answer ) implements MaintenanceRequestHandlerInterface {
			public function __construct( private Response $answer ) {}

			public function handle_maintenance_request( Request $request ) : ?Response {
				return $this->answer;
			}
		} );

		$result = $handlers->dispatch( new Request() );

		$this->assertSame( $answer, $result );
		$this->assertSame( 200, $result->get_status_code() );
	}

	public function test_handler_that_throws_is_logged_and_skipped() : void {
		$handlers = new MaintenanceHandlers();

		$handlers->add( new class implements MaintenanceRequestHandlerInterface {
			public function handle_maintenance_request( Request $request ) : ?Response {
				throw new \RuntimeException( 'broken handler' );
			}
		} );

		$answer = new Response( 200, [], 'ok' );

		$handlers->add( new class ( $answer ) implements MaintenanceRequestHandlerInterface {
			public function __construct( private Response $answer ) {}

			public function handle_maintenance_request( Request $request ) : ?Response {
				return $this->answer;
			}
		} );

		$result = $handlers->dispatch( new Request() );

		$this->assertSame( $answer, $result );
	}

	public function test_all_handlers_throw_returns_null() : void {
		$handlers = new MaintenanceHandlers();

		$handlers->add( new class implements MaintenanceRequestHandlerInterface {
			public function handle_maintenance_request( Request $request ) : ?Response {
				throw new \RuntimeException( 'broken handler' );
			}
		} );

		$this->assertNull( $handlers->dispatch( new Request() ) );
	}

	public function test_clear_removes_handlers() : void {
		$handlers = new MaintenanceHandlers();

		$answer = new Response( 200, [], 'ok' );

		$handlers->add( new class ( $answer ) implements MaintenanceRequestHandlerInterface {
			public function __construct( private Response $answer ) {}

			public function handle_maintenance_request( Request $request ) : ?Response {
				return $this->answer;
			}
		} );

		$this->assertSame( $answer, $handlers->dispatch( new Request() ) );

		$handlers->clear();

		$this->assertNull( $handlers->dispatch( new Request() ) );
	}
}
