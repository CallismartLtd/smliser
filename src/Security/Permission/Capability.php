<?php
/**
 * Capability registry.
 *
 * Canonical definition of everything that can be done in the system.
 * Capabilities are system-defined and MUST NOT be user-generated.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Security
 */

namespace SmartLicenseServer\Security\Permission;

use InvalidArgumentException;

final class Capability {

	/**
	 * A domain name used by extension-registered capabilities.
	 */
	public const DOMAIN_PATTERN = '/^[a-z][a-z0-9_]*$/';

	/**
	 * A capability name: dot-separated lowercase segments.
	 */
	public const CAPABILITY_PATTERN = '/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+$/';

	/**
	 * Capabilities registered by extensions at runtime, grouped by domain.
	 *
	 * @var array<string, array<string, string>>
	 */
	private static array $registered = [];

	/**
	 * Register a capability an extension provides.
	 *
	 * Called while extensions register or boot, before authorization checks
	 * run. The system administrator automatically receives every registered
	 * capability because DefaultRoles derives its list from all(). A built-in
	 * capability cannot be redefined; registering the same extension
	 * capability again with the same definition is harmless (extensions
	 * register on every request).
	 *
	 * @param string $domain      Capability domain; the capability must start with it.
	 * @param string $capability  Machine name, e.g. "backups.restore".
	 * @param string $description Human-readable description (translated by the caller).
	 * @return void
	 * @throws InvalidArgumentException When the domain, name or description is invalid, or a built-in is overridden.
	 */
	public static function register( string $domain, string $capability, string $description ) : void {
		$domain     = trim( $domain );
		$capability = trim( $capability );
		$description = trim( $description );

		if ( 1 !== preg_match( self::DOMAIN_PATTERN, $domain ) ) {
			throw new InvalidArgumentException( sprintf( 'Invalid capability domain "%s".', $domain ) );
		}

		if ( 1 !== preg_match( self::CAPABILITY_PATTERN, $capability ) || ! str_starts_with( $capability, $domain . '.' ) ) {
			throw new InvalidArgumentException( sprintf( 'The capability "%s" is invalid or does not belong to the "%s" domain.', $capability, $domain ) );
		}

		if ( '' === $description ) {
			throw new InvalidArgumentException( sprintf( 'The capability "%s" needs a description.', $capability ) );
		}

		foreach ( self::built_in_definitions() as $built_in ) {
			if ( isset( $built_in[ $capability ] ) ) {
				throw new InvalidArgumentException( sprintf( 'The built-in capability "%s" cannot be redefined.', $capability ) );
			}
		}

		if ( isset( self::$registered[ $domain ][ $capability ] ) && self::$registered[ $domain ][ $capability ] !== $description ) {
			throw new InvalidArgumentException( sprintf( 'The capability "%s" is already registered with another description.', $capability ) );
		}

		self::$registered[ $domain ][ $capability ] = $description;
		self::$flatCache                          = [];
	}

	/**
	 * Remove every extension-registered capability (tests).
	 *
	 * @return void
	 */
	public static function clear_registered() : void {
		self::$registered = [];
		self::$flatCache  = [];
	}

	/**
	 * Capability definitions grouped by domain.
	 *
	 * @return array<string, array<string, string>>
	 */
	protected static function definitions() : array {
		$defined = self::built_in_definitions();

		foreach ( self::$registered as $domain => $capabilities ) {
			$defined[ $domain ] = array_merge( $defined[ $domain ] ?? [], $capabilities );
		}

		return $defined;
	}

	/**
	 * The core capability definitions, grouped by domain.
	 *
	 * @return array<string, array<string, string>>
	 */
	protected static function built_in_definitions() : array {
		return [

			/**
			 * Hosted Applications (Plugin, Theme, Software).
			 */
			'hosted_apps' => [
				'hosted_apps.create'        => smliser__( 'Create hosted applications' ),
				'hosted_apps.update'        => smliser__( 'Update hosted application details' ),
				'hosted_apps.delete'        => smliser__( 'Delete hosted applications' ),
				'hosted_apps.change_status' => smliser__( 'Change hosted application status' ),
				'hosted_apps.upload_assets' => smliser__( 'Upload application assets' ),
				'hosted_apps.edit_assets'   => smliser__( 'Edit application assets' ),
				'hosted_apps.delete_assets' => smliser__( 'Delete application assets' ),
				'hosted_apps.access_files'  => smliser__( 'Access application package files' ),
				'hosted_apps.transfer'      => smliser__( 'Transfer hosted applications to another owner' ),
				'hosted_apps.manage_reviews' => smliser__( 'Reply to and delete reviews of hosted applications' ),
			],

			/**
			 * Monetization & Licensing
			 */
			'monetization' => [
				'monetization.create'         => smliser__( 'Create app monetization' ),
				'monetization.update'         => smliser__( 'Update app monetization' ),
				'monetization.delete'         => smliser__( 'Delete app monetization' ),
				'monetization.change_status'  => smliser__( 'Change the status of app monetization' ),
				'monetization.pricing.create' => smliser__( 'Create monetization pricing tiers' ),
				'monetization.pricing.update' => smliser__( 'Update monetization pricing tiers' ),
				'monetization.pricing.delete' => smliser__( 'Delete monetization pricing tiers' ),

				'monetization.license.create'           => smliser__( 'Create licenses' ),
				'monetization.license.update'           => smliser__( 'Update licenses' ),
				'monetization.license.revoke'           => smliser__( 'Revoke licenses' ),
				'monetization.license.deactivate'       => smliser__( 'Deactivate licenses' ),
				'monetization.license.delete'           => smliser__( 'Delete licenses' ),
				'monetization.license.issue'            => smliser__( 'Issue licenses' ),
				'monetization.license.uninstall_domain' => smliser__( 'Uninstall domain from license' ),
			],

			/**
			 * Repository & Downloads
			 */
			'repository' => [
				'repository.view'     => smliser__( 'View repository contents' ),
				'repository.download' => smliser__( 'Download application packages' ),
			],

			/**
			 * Analytics & Reporting
			 */
			'analytics' => [
				'analytics.view' => smliser__( 'View analytics data' ),
			],

			/**
			 * Messaging
			 */
			'messaging' => [
				'messaging.send_bulk' => smliser__( 'Send bulk messages' ),
			],

			/**
			 * Platform administration (the admin dashboard).
			 *
			 * Honoured only outside organizations (Principal::can()), so no
			 * organization role can reach the admin dashboard or other owners'
			 * records, whatever capabilities it lists.
			 */
			'admin' => [
				'admin.access'     => smliser__( 'Open the admin dashboard' ),
				'admin.all_owners' => smliser__( 'Work on every owner\'s apps, monetization and licenses' ),
				'admin.repository' => smliser__( 'Use the admin Repository area' ),
				'admin.licenses'   => smliser__( 'Use the admin Licenses area' ),
				'admin.accounts'   => smliser__( 'Use the admin Accounts area' ),
			],

			/**
			 * Security & Identity Management
			 */
			'security' => [
				'security.owner.create' => smliser__( 'Create owners' ),
				'security.owner.update' => smliser__( 'Update owners' ),
				'security.owner.delete' => smliser__( 'Delete owners' ),
				'security.owner.view'   => smliser__( 'View owners' ),

				'security.organization.create'         => smliser__( 'Create organizations' ),
				'security.organization.update'         => smliser__( 'Update organizations' ),
				'security.organization.delete'         => smliser__( 'Delete organizations' ),
				'security.organization.view'           => smliser__( 'View organizations' ),
				'security.organization.add_members'    => smliser__( 'Add members to organizations' ),
				'security.organization.update_members' => smliser__( 'Update organization members' ),
				'security.organization.remove_members' => smliser__( 'Remove members from organizations' ),

				'security.user.create' => smliser__( 'Create users' ),
				'security.user.update' => smliser__( 'Update users' ),
				'security.user.delete' => smliser__( 'Delete users' ),
				'security.user.view'   => smliser__( 'View users' ),
				'security.user.invite' => smliser__( 'Invite users' ),

				'security.service_account.create' => smliser__( 'Create service accounts' ),
				'security.service_account.update' => smliser__( 'Update service accounts' ),
				'security.service_account.delete' => smliser__( 'Delete service accounts' ),
				'security.service_account.view'   => smliser__( 'View service accounts' ),

				'security.role.create' => smliser__( 'Create roles' ),
				'security.role.update' => smliser__( 'Update roles' ),
				'security.role.delete' => smliser__( 'Delete roles' ),
				'security.role.assign' => smliser__( 'Assign roles' ),

				'security.capability.assign' => smliser__( 'Assign capabilities to roles' ),
			],
		];
	}

	/**
	 * Cached flattened capability list.
	 *
	 * @var array<string, string>|null
	 */
	private static array $flatCache = [];

	/**
	 * Prevent instantiation.
	 */
	private function __construct() {}

	/**
	 * Get all registered capabilities flattened into a key-value array.
	 *
	 * @return array<string, string> Flat list [ capability_slug => description ]
	 */
	public static function all() : array {
		// Descriptions follow the current language, so cache per locale.
		$locale = smliser_get_locale();

		return self::$flatCache[ $locale ] ??= array_merge( ...array_values( self::definitions() ) );
	}

	/**
	 * Check whether a capability exists.
	 *
	 * @param string $capability
	 * @return bool
	 */
	public static function exists( string $capability ) : bool {
		return isset( self::all()[ $capability ] );
	}

	/**
	 * Assert that a capability exists.
	 *
	 * @param string $capability
	 * @throws InvalidArgumentException
	 */
	public static function assert_exists( string $capability ) : void {
		if ( ! self::exists( $capability ) ) {
			throw new InvalidArgumentException(
				sprintf( 'Unknown capability "%s".', $capability )
			);
		}
	}

	/**
	 * Get capabilities by domain.
	 *
	 * @param string $domain
	 * @return array<string, string>
	 */
	public static function by_domain( string $domain ) : array {
		return self::definitions()[ $domain ] ?? [];
	}

	/**
	 * Get all capabilities grouped by domain.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function get_caps() : array {
		return self::definitions();
	}

	/**
	 * Get all capability domains.
	 *
	 * @return string[]
	 */
	public static function domains() : array {
		return array_keys( self::definitions() );
	}
}
