<?php
/**
 * Downtime execution handler tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/conditional-functions.php';
require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Environments\Application\Maintenance\MaintenanceHandlers;
use SmartLicenseServer\Environments\Application\Maintenance\MaintenanceRequestHandlerInterface;
use SmartLicenseServer\Environments\Application\Web\DowntimeExecutionHandler;

final class DowntimeExecutionHandlerTest extends TestCase {

	public function test_no_handlers_returns_503() : void {
		$handler = new DowntimeExecutionHandler( 'Site is down.', 300, new MaintenanceHandlers(), new Request() );

		$exitCode = $handler->handle();

		$this->assertSame( 1, $exitCode );
		$this->assertSame( 503, $handler->getResponse()->get_status_code() );
	}

	public function test_handler_response_is_sent() : void {
		$maintenanceHandlers = new MaintenanceHandlers();

		$maintenanceHandlers->add( new class implements MaintenanceRequestHandlerInterface {
			public function handle_maintenance_request( Request $request ) : ?Response {
				return new Response( 200, [], 'ok' );
			}
		} );

		$handler = new DowntimeExecutionHandler( 'Site is down.', 300, $maintenanceHandlers, new Request() );

		$exitCode = $handler->handle();

		$this->assertSame( 0, $exitCode );
		$this->assertSame( 200, $handler->getResponse()->get_status_code() );
	}

	public function test_handler_that_returns_null_falls_back_to_503() : void {
		$maintenanceHandlers = new MaintenanceHandlers();

		$maintenanceHandlers->add( new class implements MaintenanceRequestHandlerInterface {
			public function handle_maintenance_request( Request $request ) : ?Response {
				return null;
			}
		} );

		$handler = new DowntimeExecutionHandler( 'Site is down.', 300, $maintenanceHandlers, new Request() );

		$exitCode = $handler->handle();

		$this->assertSame( 1, $exitCode );
		$this->assertSame( 503, $handler->getResponse()->get_status_code() );
	}

	public function test_handler_that_throws_is_skipped_and_falls_back_to_503() : void {
		$maintenanceHandlers = new MaintenanceHandlers();

		$maintenanceHandlers->add( new class implements MaintenanceRequestHandlerInterface {
			public function handle_maintenance_request( Request $request ) : ?Response {
				throw new \RuntimeException( 'boom' );
			}
		} );

		$handler = new DowntimeExecutionHandler( 'Site is down.', 300, $maintenanceHandlers, new Request() );

		$exitCode = $handler->handle();

		$this->assertSame( 1, $exitCode );
		$this->assertSame( 503, $handler->getResponse()->get_status_code() );
	}
}
