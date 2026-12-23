<?php
/**
 * Admin areas class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Admin
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Admin;

use SmartLicenseServer\Security\Context\Principal;

/**
 * Who may use which part of the admin dashboard.
 *
 * The admin dashboard is the platform's: only platform roles reach it
 * (DefaultRoles::PLATFORM_ROLES), through capabilities of the "admin" domain,
 * which organizations never honour. Each page and each admin JSON action
 * belongs to an area, and an area needs one capability on top of
 * admin.access:
 *
 *   overview    admin.access          every platform role
 *   repository  admin.repository      apps, their monetization, files and reviews
 *   licenses    admin.licenses        licenses, purchase requests, license documents
 *   accounts    admin.accounts        users, service accounts, owners, organizations, roles
 *   broadcasts  messaging.send_bulk   bulk messages to app users
 *
 * Anything not listed (settings, modules, tools, background jobs,
 * maintenance, updates, renaming an app's slug, and every page or action
 * added later) is the system administrator's alone: the map fails closed.
 *
 * Passing the area is not the whole check: each action still needs its own
 * capability (hosted_apps.update, monetization.license.revoke, ...) where it
 * is carried out, and admin.all_owners to work on another owner's records.
 */
final class AdminAreas {

	/**
	 * Admin pages (menu keys) and the capability each needs.
	 *
	 * @var array<string, string>
	 */
	public const PAGES = [
		'overview'   => 'admin.access',
		'repository' => 'admin.repository',
		'reviews'    => 'admin.repository',
		'licenses'   => 'admin.licenses',
		'accounts'   => 'admin.accounts',
		'broadcasts' => 'messaging.send_bulk',
	];

	/**
	 * Admin JSON actions (the path after "admin/json/", fnmatch() patterns)
	 * and the capability each needs.
	 *
	 * @var array<string, string>
	 */
	public const ACTIONS = [
		// Apps and their files.
		'save-app'                   => 'admin.repository',
		'set-status'                 => 'admin.repository',
		'upload-app-assets'          => 'admin.repository',
		'app-asset'                  => 'admin.repository',
		'app-artifacts'              => 'admin.repository',
		'app-artifact'               => 'admin.repository',
		'repository-browser'         => 'admin.repository',
		'repository-browser/file'    => 'admin.repository',
		'app-health'                 => 'admin.repository',
		'proxy-asset'                => 'admin.repository',
		'review-approve'             => 'admin.repository',
		'review-reject'              => 'admin.repository',
		'review-delete'              => 'admin.repository',
		'review-bulk'                => 'admin.repository',
		'hello-dolly-quotes'         => 'admin.access',

		// Monetization and pricing of an app.
		'toggle-monetization-status' => 'admin.repository',
		'save-monetization'          => 'admin.repository',
		'save-monetization-app-settings' => 'admin.repository',
		'pricing-tier'               => 'admin.repository',

		// Licenses and purchases.
		'license-save'                => 'admin.licenses',
		'license-uninstall-domain'    => 'admin.licenses',
		'generate-app-download-token' => 'admin.licenses',
		'license-delete'              => 'admin.licenses',
		'purchase-*'                  => 'admin.licenses',

		// Accounts.
		'accounts-form-save'         => 'admin.accounts',
		'service-account-key'        => 'admin.accounts',
		'delete-account'             => 'admin.accounts',
		'delete-organization-member' => 'admin.accounts',
		'search/*'                   => 'admin.accounts',

		// Broadcasts.
		'broadcast-save'             => 'messaging.send_bulk',
	];

	/**
	 * The capability an admin page needs; null when only the system administrator may open it.
	 *
	 * A page an extension registers may name one in its menu data
	 * ("capability"); a core page's is fixed here.
	 *
	 * @param string      $page     Menu key.
	 * @param string|null $declared The "capability" of the page's menu data, if any.
	 * @return string|null
	 */
	public static function page_capability( string $page, ?string $declared = null ) : ?string {
		return self::PAGES[ $page ] ?? ( '' === (string) $declared ? null : $declared );
	}

	/**
	 * The capability an admin JSON action needs; null when only the system administrator may use it.
	 *
	 * @param string $action The path after "admin/json/", without slashes around it.
	 * @return string|null
	 */
	public static function action_capability( string $action ) : ?string {
		$action = trim( $action, '/' );

		if ( isset( self::ACTIONS[ $action ] ) ) {
			return self::ACTIONS[ $action ];
		}

		foreach ( self::ACTIONS as $pattern => $capability ) {
			if ( str_contains( $pattern, '*' ) && fnmatch( $pattern, $action, FNM_PATHNAME ) ) {
				return $capability;
			}
		}

		return null;
	}

	/**
	 * Whether a principal may open the admin dashboard at all.
	 *
	 * @param Principal|null $principal
	 * @return bool
	 */
	public static function may_enter( ?Principal $principal ) : bool {
		return null !== $principal && ( $principal->is( 'system_admin' ) || $principal->can( 'admin.access' ) );
	}

	/**
	 * Whether a principal may use a part of the admin dashboard.
	 *
	 * @param Principal|null $principal
	 * @param string|null    $capability From page_capability() or action_capability().
	 * @return bool
	 */
	public static function allows( ?Principal $principal, ?string $capability ) : bool {
		if ( null === $principal ) {
			return false;
		}

		if ( $principal->is( 'system_admin' ) ) {
			return true;
		}

		return null !== $capability && $principal->can( 'admin.access' ) && $principal->can( $capability );
	}

	/**
	 * Whether a principal may open an admin page.
	 *
	 * @param Principal|null $principal
	 * @param string         $page Menu key.
	 * @return bool
	 */
	public static function allows_page( ?Principal $principal, string $page ) : bool {
		return self::allows( $principal, self::page_capability( $page ) );
	}
}
