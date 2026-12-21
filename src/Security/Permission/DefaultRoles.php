<?php
/**
 * Canonical default role definitions.
 *
 * Default roles exist to reduce configuration overhead.
 * They are optional presets and are NOT user-editable: their capabilities
 * live here, not in the database (see Role::load_capabilities()).
 *
 * The highest role automatically inherits all registered capabilities.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Security
 */

namespace SmartLicenseServer\Security\Permission;

final class DefaultRoles {

	/*
	|------------------------------------------------------------------
	| Capability groups
	|
	| Roles are built from these, so roles that share a job share its
	| capabilities exactly. Each group lists what one kind of work needs,
	| matched against what the code checks (HostingController,
	| OwnerAppScope, the REST handlers, Monetization\Controller,
	| AppOwnerScope, RequestController).
	|------------------------------------------------------------------
	*/

	/**
	 * Day-to-day work on apps: create and edit them, change their status,
	 * and upload, replace, rename and remove their assets and artifacts
	 * (REST PUT of an existing artifact needs edit_assets), download
	 * their package files, and answer the reviews left on them.
	 *
	 * @var list<string>
	 */
	private const APP_WORK = [
		'hosted_apps.create',
		'hosted_apps.update',
		'hosted_apps.change_status',
		'hosted_apps.upload_assets',
		'hosted_apps.edit_assets',
		'hosted_apps.delete_assets',
		'hosted_apps.access_files',
		'hosted_apps.manage_reviews',
	];

	/**
	 * Monetization of apps, its pricing tiers and its licenses, in full.
	 *
	 * @var list<string>
	 */
	private const MONETIZATION = [
		'monetization.create',
		'monetization.update',
		'monetization.delete',
		'monetization.change_status',
		'monetization.pricing.create',
		'monetization.pricing.update',
		'monetization.pricing.delete',
		'monetization.license.create',
		'monetization.license.update',
		'monetization.license.revoke',
		'monetization.license.deactivate',
		'monetization.license.delete',
		'monetization.license.issue',
		'monetization.license.uninstall_domain',
	];

	/**
	 * Licenses and pricing tiers, without turning monetization on or off,
	 * and without deleting licenses (revoking ends one and keeps its record).
	 *
	 * @var list<string>
	 */
	private const LICENSING = [
		'monetization.pricing.create',
		'monetization.pricing.update',
		'monetization.pricing.delete',
		'monetization.license.create',
		'monetization.license.update',
		'monetization.license.issue',
		'monetization.license.revoke',
		'monetization.license.deactivate',
		'monetization.license.uninstall_domain',
	];

	/**
	 * Seeing apps, downloading their packages, and their statistics.
	 *
	 * @var list<string>
	 */
	private const VISIBILITY = [
		'repository.view',
		'repository.download',
		'analytics.view',
	];

	/**
	 * Service accounts (API keys) of the owner, in full.
	 *
	 * @var list<string>
	 */
	private const SERVICE_ACCOUNTS = [
		'security.service_account.create',
		'security.service_account.update',
		'security.service_account.delete',
		'security.service_account.view',
	];

	/**
	 * System default role definitions.
	 *
	 * These are canonical: their capabilities are read from here on every
	 * request and never stored, so a change here applies to every
	 * installation with the next update, and no installation can drift
	 * from it. Only custom roles keep their capabilities in the database.
	 *
	 * @var array<string, array{
	 *     label: string,
	 *     is_canonical: bool,
	 *     slug: string,
	 *     capabilities: string[]|callable(): string[]
	 * }>
	 */
	protected static array $roles = [

		/**
		 * System Administrator.
		 *
		 * Full unrestricted access.
		 * Automatically inherits ALL registered capabilities.
		 */
		'system_admin' => [
			'label'        => 'System Administrator',
			'is_canonical' => true,
			'slug'         => 'system_admin',
			'capabilities' => [ self::class, 'all_capabilities' ],
		],

		/**
		 * Resource Owner.
		 *
		 * Owns hosted applications: everything about their own apps,
		 * including deleting them and handing them to another owner, their
		 * monetization, and the organizations and service accounts they run.
		 */
		'resource_owner' => [
			'label'        => 'Resource Owner',
			'is_canonical' => true,
			'slug'         => 'resource_owner',
			'capabilities' => [
				...self::APP_WORK,
				'hosted_apps.delete',
				'hosted_apps.transfer',
				...self::MONETIZATION,
				...self::VISIBILITY,

				'security.organization.create',
				'security.organization.update',
				'security.organization.delete',
				'security.organization.view',
				'security.user.invite',
				...self::SERVICE_ACCOUNTS,
			],
		],

		/**
		 * Organization Administrator.
		 *
		 * Runs an organization: everything a resource owner does for the
		 * organization's apps, plus its settings, members, invitations and
		 * service accounts. Held only inside an organization; the user who
		 * creates one gets it there.
		 */
		'organization_admin' => [
			'label'        => 'Organization Administrator',
			'is_canonical' => true,
			'slug'         => 'organization_admin',
			'capabilities' => [
				...self::APP_WORK,
				'hosted_apps.delete',
				'hosted_apps.transfer',
				...self::MONETIZATION,
				...self::VISIBILITY,

				'security.organization.update',
				'security.organization.delete',
				'security.organization.view',
				'security.organization.add_members',
				'security.organization.update_members',
				'security.organization.remove_members',
				'security.user.invite',
				...self::SERVICE_ACCOUNTS,
			],
		],

		/**
		 * Resource Administrator.
		 *
		 * Manages the apps and their monetization in full, including
		 * deleting them, but not who owns them (no transfer) and not the
		 * owner's people or API keys.
		 */
		'resource_admin' => [
			'label'        => 'Resource Administrator',
			'is_canonical' => true,
			'slug'         => 'resource_admin',
			'capabilities' => [
				...self::APP_WORK,
				'hosted_apps.delete',
				...self::MONETIZATION,
				...self::VISIBILITY,
			],
		],

		/**
		 * Security Administrator.
		 *
		 * A platform role. Identity, access control and role management:
		 * every security capability and the admin Accounts area, and nothing
		 * about apps or money.
		 */
		'security_admin' => [
			'label'        => 'Security Administrator',
			'is_canonical' => true,
			'slug'         => 'security_admin',
			'capabilities' => [ self::class, 'security_capabilities' ],
		],

		/**
		 * Repository Administrator.
		 *
		 * A platform role: runs the repository for every owner from the
		 * admin dashboard. Every owner's apps, their monetization and
		 * licenses, purchase reviews and broadcasts. Not who owns an app
		 * (transfers), not accounts, not the server (settings, modules,
		 * tools and updates stay the system administrator's).
		 */
		'repository_admin' => [
			'label'        => 'Repository Administrator',
			'is_canonical' => true,
			'slug'         => 'repository_admin',
			'capabilities' => [
				'admin.access',
				'admin.all_owners',
				'admin.repository',
				'admin.licenses',
				...self::APP_WORK,
				'hosted_apps.delete',
				...self::MONETIZATION,
				...self::VISIBILITY,
				'messaging.send_bulk',
			],
		],

		/**
		 * Support Agent.
		 *
		 * A platform role for helping customers from the admin dashboard:
		 * sees every owner's apps, licenses and accounts, frees licensed
		 * sites, changes a license's status and reviews purchase requests
		 * (approving one issues the license). Deletes nothing, edits no
		 * app, account, price or setting.
		 */
		'support_agent' => [
			'label'        => 'Support Agent',
			'is_canonical' => true,
			'slug'         => 'support_agent',
			'capabilities' => [
				'admin.access',
				'admin.all_owners',
				'admin.repository',
				'admin.licenses',
				'admin.accounts',
				...self::VISIBILITY,
				'monetization.license.update',
				'monetization.license.uninstall_domain',
				'monetization.license.issue',
				'security.owner.view',
				'security.organization.view',
				'security.user.view',
				'security.service_account.view',
			],
		],

		/**
		 * Application Manager.
		 *
		 * Day-to-day app management: publishing new versions, editing apps
		 * and their assets and artifacts, changing their status, and seeing
		 * their downloads and statistics. Not deleting apps, not handing
		 * them over, not money.
		 */
		'app_manager' => [
			'label'        => 'Application Manager',
			'is_canonical' => true,
			'slug'         => 'app_manager',
			'capabilities' => [
				...self::APP_WORK,
				...self::VISIBILITY,
			],
		],

		/**
		 * License & Pricing Manager.
		 *
		 * Licenses and pricing tiers of the apps, and seeing those apps.
		 */
		'license_manager' => [
			'label'        => 'License Manager',
			'is_canonical' => true,
			'slug'         => 'license_manager',
			'capabilities' => [
				...self::LICENSING,
				'repository.view',
			],
		],

		/**
		 * Analyst.
		 *
		 * Statistics, and the apps they are about; changes nothing.
		 */
		'analyst' => [
			'label'        => 'Analyst',
			'is_canonical' => true,
			'slug'         => 'analyst',
			'capabilities' => [
				'analytics.view',
			],
		],

		/**
		 * Viewer.
		 *
		 * Sees apps and downloads their packages; changes nothing.
		 */
		'viewer' => [
			'label'        => 'Viewer',
			'is_canonical' => true,
			'slug'         => 'viewer',
			'capabilities' => [
				'repository.view',
				'repository.download',
			],
		],
	];

	/**
	 * The roles a member can hold inside an organization, most powerful first.
	 *
	 * Fixed: platform roles (system_admin, security_admin) and custom roles
	 * are left out, because their capabilities are not limited to one
	 * organization.
	 *
	 * @var list<string>
	 */
	public const ORGANIZATION_ROLES = [ 'organization_admin', 'resource_admin', 'app_manager', 'license_manager', 'analyst', 'viewer' ];

	/**
	 * The platform roles: held outside organizations, they open the admin
	 * dashboard (admin.* capabilities, which organizations never honour).
	 *
	 * @var list<string>
	 */
	public const PLATFORM_ROLES = [ 'system_admin', 'security_admin', 'repository_admin', 'support_agent' ];

	/**
	 * Prevent instantiation.
	 */
	private function __construct() {}

	/**
	 * Get all default role definitions.
	 *
	 * @return array<string, array{
	 *      label: string, 
	 *      is_canonical: bool,
	 *      slug: string,
	 *      capabilities: string[]
	 * }>
	 */
	public static function all() : array {
		$roles = [];

		foreach ( static::$roles as $key => $role ) {
			$roles[ $key ] = [
				'label'        => $role['label'],
				'is_canonical' => $role['is_canonical'],
				'slug'         => $role['slug'],
				'capabilities' => array_values( array_unique( static::resolve_capabilities( $role['capabilities'] ) ) ),
			];
		}

		return $roles;
	}

	/**
	 * Resolve role capabilities.
	 *
	 * @param string[]|callable(): string[] $caps
	 * @return string[]
	 */
	protected static function resolve_capabilities( mixed $caps ) : array {
		return is_callable( $caps ) ? (array) call_user_func( $caps ) : (array) $caps;
	}

	/**
	 * Get all registered capabilities.
	 *
	 * Used by the highest-privilege role.
	 *
	 * @return string[]
	 */
	protected static function all_capabilities() : array {
		return array_keys( Capability::all() );
	}

	/**
	 * Every capability of the security domain.
	 *
	 * Used by the security administrator.
	 *
	 * @return string[]
	 */
	protected static function security_capabilities() : array {
		return [ ...array_keys( Capability::by_domain( 'security' ) ), 'admin.access', 'admin.accounts' ];
	}

	/**
	 * Check if a default role exists.
	 */
	public static function exists( string $name ) : bool {
		return isset( static::$roles[ $name ] );
	}

	/**
	 * Retrieve a default role definition.
	 *
	 * @param string $name
	 * @return array{
	 *      label: string, 
	 *      is_canonical: bool,
	 *      slug: string,
	 *      capabilities: string[]
	 * }
	 * @throws \InvalidArgumentException
	 */
	public static function get( string $name ) : array {
		if ( ! static::exists( $name ) ) {
			throw new \InvalidArgumentException(
				sprintf( 'Unknown default role "%s".', $name )
			);
		}

		return static::all()[ $name ];
	}
}
