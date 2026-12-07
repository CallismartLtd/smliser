<?php
/**
 * Extension deactivation hook interface file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

use SmartLicenseServer\Core\Container\Container;

/**
 * Optional: code an extension runs when it is disabled.
 *
 * Implement it on the entry class. after_deactivation() runs once, in the
 * request that disables the extension, after it is recorded as disabled:
 * stop what it started (cancel its scheduled jobs, clear its cache). Keep
 * its data: the admin may enable it again. Delete data in the uninstall hook
 * (ExtensionUninstallInterface).
 *
 * The extension is already disabled, so the hook cannot stop that. If it
 * throws, the error is logged and shown to the admin as a warning.
 * Disabling an extension that is not enabled runs nothing.
 */
interface ExtensionDeactivationInterface {

	/**
	 * Run once the extension is disabled.
	 *
	 * @param Container $container The dependency injection container.
	 * @return void
	 */
	public function after_deactivation( Container $container ) : void;
}
