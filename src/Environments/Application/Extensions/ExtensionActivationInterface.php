<?php
/**
 * Extension activation hooks interface file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

use SmartLicenseServer\Core\Container\Container;

/**
 * Optional: code an extension runs when it is enabled.
 *
 * Implement it on the entry class (the one implementing ExtensionInterface).
 * Both hooks run once, in the request that enables the extension (the admin
 * dashboard or `smliser extension enable`), not on every request:
 *
 *  - before_activation() runs after the app has checked that the extension
 *    can be enabled, before it is recorded as enabled. Throw to refuse: the
 *    extension stays disabled and the admin sees the exception's message.
 *    Check what the extension needs here (a PHP extension, a setting, a
 *    service that answers).
 *  - after_activation() runs once it is recorded as enabled. Create the
 *    tables the extension needs (SchemaInstaller), seed default settings.
 *    If it throws, the extension is disabled again and the admin sees the
 *    message, so make it safe to run again.
 *
 * The app is booted and the database is ready. The extension's classes and
 * libraries, and those of the extensions it depends on, can be loaded, but
 * register() and boot() have not run for it in this request: build what the
 * hook needs from the container. Enabling an extension that is already
 * enabled runs neither hook.
 */
interface ExtensionActivationInterface {

	/**
	 * Run before the extension is enabled; throw to refuse enabling it.
	 *
	 * @param Container $container The dependency injection container.
	 * @return void
	 */
	public function before_activation( Container $container ) : void;

	/**
	 * Run once the extension is enabled; throwing disables it again.
	 *
	 * @param Container $container The dependency injection container.
	 * @return void
	 */
	public function after_activation( Container $container ) : void;
}
