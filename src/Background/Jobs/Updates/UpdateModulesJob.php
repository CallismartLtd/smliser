<?php
/**
 * Update modules job class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Background\Jobs\Updates
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Background\Jobs\Updates;

use Callismart\Background\Jobs\JobHandlerInterface;
use SmartLicenseServer\Environments\Application\Update\ModuleAutoUpdater;

/**
 * Checks opted-in themes and extensions for marketplace updates and installs available versions.
 */
final class UpdateModulesJob implements JobHandlerInterface {

	public function __construct( private ModuleAutoUpdater $updater ) {}

	/**
	 * @return array{updated: int, skipped: int, errors: array<string, string>}
	 */
	public function handle( array $payload = [] ) : mixed {
		return $this->updater->run();
	}

	public static function get_job_name() : string {
		return smliser__( 'Update Themes and Extensions' );
	}

	public static function get_job_description() : string {
		return smliser__( 'Checks opted-in themes and extensions for updates and installs available marketplace versions.' );
	}
}
