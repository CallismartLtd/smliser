<?php
/**
 * Grant app transfer migration class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Schema\Migrations
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Migrations;

/**
 * Lets the roles that fully own resources offer an app to another owner.
 *
 * resource_owner and organization_admin get hosted_apps.transfer, as
 * DefaultRoles now defines them. down() takes it away only from the roles
 * this migration gave it to (GrantRoleCapability).
 */
final class GrantAppTransfer extends GrantRoleCapability {

	public static function get_description() : string {
		return smliser__( 'Let app owners transfer their apps to another owner' );
	}

	protected function capability() : string {
		return 'hosted_apps.transfer';
	}

	protected function roles() : array {
		return [ 'resource_owner', 'organization_admin' ];
	}
}
