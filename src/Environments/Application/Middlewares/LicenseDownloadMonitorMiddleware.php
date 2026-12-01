<?php
/**
 * License download monitor middleware class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Middlewares
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Environments\Application\Middlewares;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Security\Licensing\LicenseMonitor;

/**
 * Rate-limits download token exchanges: LicenseMonitor::DOWNLOAD_LIMIT per
 * license per hour, and wrong keys count towards the failure blocks.
 */
class LicenseDownloadMonitorMiddleware extends LicenseMonitorMiddleware {

	/**
	 * {@inheritdoc}
	 */
	protected function action() : ?string {
		return LicenseMonitor::ACTION_DOWNLOAD;
	}

	/**
	 * {@inheritdoc}
	 */
	protected function limit( Request $request ) : ?int {
		return LicenseMonitor::DOWNLOAD_LIMIT;
	}
}
