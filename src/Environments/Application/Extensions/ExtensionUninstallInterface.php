<?php
/**
 * Extension uninstall hook interface file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

use SmartLicenseServer\Core\Container\Container;

/**
 * Optional: code an extension runs when it is removed.
 *
 * Implement it on the entry class. uninstall() runs once, in the request
 * that removes the extension (it must be disabled first), before its files
 * are deleted: drop the tables it created (SchemaInstaller), delete its
 * settings and the files it wrote outside its own folder. Its own folder,
 * vendor/ included, and its published assets are deleted by the app.
 *
 * If it throws, nothing is removed and the admin sees the message, so make
 * it safe to run again. Updating an extension does not run it.
 */
interface ExtensionUninstallInterface {

	/**
	 * Delete what the extension created, before its files are removed.
	 *
	 * @param Container $container The dependency injection container.
	 * @return void
	 */
	public function uninstall( Container $container ) : void;
}
