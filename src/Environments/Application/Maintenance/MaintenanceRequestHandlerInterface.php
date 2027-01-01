<?php
/**
 * Maintenance request handler interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Maintenance
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Environments\Application\Maintenance;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;

/**
 * A narrow web endpoint that answers while the application is in Maintenance mode.
 *
 * Normal routing, sessions and the database are unavailable during
 * Maintenance, so a maintenance handler must not rely on them. It is meant
 * for operations that deliberately replace or restart the application (for
 * example a full backup restore) and need a status or control endpoint the
 * initiating browser can still reach.
 *
 * Only maintenance-eligible extensions register handlers (see ExtensionBootstrapper).
 * Every handler must check its own request authentication (a high-entropy
 * token stored in SMLISER_CONTROL_DIR is the usual way) before answering;
 * handlers run for every visitor while maintenance is active.
 */
interface MaintenanceRequestHandlerInterface {

	/**
	 * Handle a maintenance-mode web request.
	 *
	 * @param Request $request The incoming request.
	 * @return Response|null A response to send, or null to leave the request to other handlers.
	 */
	public function handle_maintenance_request( Request $request ) : ?Response;
}
