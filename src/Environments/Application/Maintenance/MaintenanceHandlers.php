<?php
/**
 * Maintenance handlers registry file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Maintenance
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Environments\Application\Maintenance;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use Throwable;

/**
 * Web request handlers that may answer during Maintenance mode.
 *
 * Extensions register handlers in boot(). The DowntimeExecutionHandler asks
 * this registry before answering 503; the first handler that returns a
 * Response owns the request. A handler that throws is logged and skipped so
 * one broken maintenance endpoint cannot replace the 503 page with a fatal
 * error.
 */
final class MaintenanceHandlers {

	/**
	 * Registered handlers, in registration order.
	 *
	 * @var MaintenanceRequestHandlerInterface[]
	 */
	private array $handlers = [];

	/**
	 * Register a maintenance request handler.
	 *
	 * @param MaintenanceRequestHandlerInterface $handler
	 * @return void
	 */
	public function add( MaintenanceRequestHandlerInterface $handler ) : void {
		$this->handlers[] = $handler;
	}

	/**
	 * Ask registered handlers to answer a maintenance request.
	 *
	 * @param Request $request The incoming request.
	 * @return Response|null The first response returned, or null when no handler claimed the request.
	 */
	public function dispatch( Request $request ) : ?Response {
		foreach ( $this->handlers as $handler ) {
			try {
				$response = $handler->handle_maintenance_request( $request );
			} catch ( Throwable $e ) {
				\smliser_log_error(
					sprintf(
						'[Maintenance] %s failed for %s: %s',
						$handler::class,
						$request->path(),
						$e->getMessage()
					)
				);
				continue;
			}

			if ( null !== $response ) {
				return $response;
			}
		}

		return null;
	}

	/**
	 * Remove every handler (tests).
	 *
	 * @return void
	 */
	public function clear() : void {
		$this->handlers = [];
	}
}
