<?php
/**
 * Admin areas class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Admin
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Admin;

use InvalidArgumentException;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Permission\Capability;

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
	 * Pages an extension registered a capability for, by menu key.
	 *
	 * @var array<string, string>
	 */
	private static array $extension_pages = [];

	/**
	 * Admin JSON action patterns an extension registered, and their capability.
	 *
	 * @var array<string, string>
	 */
	private static array $extension_actions = [];

	/**
	 * Register the capability of an extension's admin page.
	 *
	 * An extension page may instead name "capability" in its menu data; both
	 * paths are checked here. A core page cannot be changed.
	 *
	 * @param string $page       Menu key.
	 * @param string $capability A registered capability.
	 * @return void
	 * @throws InvalidArgumentException When the page key or capability is invalid.
	 */
	public static function register_page( string $page, string $capability ) : void {
		$page = trim( $page, '/' );

		if ( '' === $page || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/i', $page ) || isset( self::PAGES[ $page ] ) || isset( self::ACTIONS[ $page ] ) ) {
			throw new InvalidArgumentException( sprintf( 'The admin page "%s" cannot be registered.', $page ) );
		}

		self::assert_capability( $capability );

		if ( isset( self::$extension_pages[ $page ] ) && self::$extension_pages[ $page ] !== $capability ) {
			throw new InvalidArgumentException( sprintf( 'The admin page "%s" is already registered for another capability.', $page ) );
		}

		self::$extension_pages[ $page ] = $capability;
	}

	/**
	 * Register an admin JSON action pattern and the capability it needs.
	 *
	 * The pattern is the path after "admin/json/", optionally with "*"
	 * wildcards (fnmatch(), FNM_PATHNAME). A core action or pattern cannot be
	 * overridden; the first matching registered pattern wins.
	 *
	 * @param string $pattern    Action pattern.
	 * @param string $capability A registered capability.
	 * @return void
	 * @throws InvalidArgumentException When the pattern or capability is invalid.
	 */
	public static function register_action( string $pattern, string $capability ) : void {
		$pattern = trim( $pattern, '/' );

		if (
			'' === $pattern
			|| str_contains( $pattern, '..' )
			|| 1 !== preg_match( '/^[a-z0-9][a-z0-9_\-\/]*(?:\*[a-z0-9_\-\/]*)*$/i', $pattern )
		) {
			throw new InvalidArgumentException( sprintf( 'The admin action pattern "%s" is invalid.', $pattern ) );
		}

		if ( str_contains( $pattern, '**' ) || self::overlaps_core( $pattern ) ) {
			throw new InvalidArgumentException( sprintf( 'The admin action pattern "%s" is already defined by the app.', $pattern ) );
		}

		self::assert_capability( $capability );

		foreach ( self::$extension_actions as $existing => $existing_capability ) {
			if ( $existing === $pattern && $existing_capability === $capability ) {
				// The same extension may register its patterns again (e.g. in tests).
				return;
			}

			if ( self::patterns_overlap( $existing, $pattern ) ) {
				throw new InvalidArgumentException( sprintf( 'The admin action pattern "%s" overlaps the registered pattern "%s".', $pattern, $existing ) );
			}
		}

		self::$extension_actions[ $pattern ] = $capability;
	}

	/**
	 * Register several admin JSON action patterns for one capability.
	 *
	 * @param string[] $patterns
	 * @param string   $capability
	 * @return void
	 */
	public static function register_actions( array $patterns, string $capability ) : void {
		foreach ( $patterns as $pattern ) {
			if ( ! is_string( $pattern ) ) {
				throw new InvalidArgumentException( 'Admin action patterns must be strings.' );
			}

			self::register_action( $pattern, $capability );
		}
	}

	/**
	 * Remove every extension-registered page and action (tests).
	 *
	 * @return void
	 */
	public static function clear_registered() : void {
		self::$extension_pages   = [];
		self::$extension_actions = [];
	}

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
		$declared = '' === (string) $declared ? null : (string) $declared;

		return self::PAGES[ $page ] ?? self::$extension_pages[ $page ] ?? $declared;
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
			if ( self::matches_pattern( $pattern, $action ) ) {
				return $capability;
			}
		}

		if ( isset( self::$extension_actions[ $action ] ) ) {
			return self::$extension_actions[ $action ];
		}

		foreach ( self::$extension_actions as $pattern => $capability ) {
			if ( self::matches_pattern( $pattern, $action ) ) {
				return $capability;
			}
		}

		return null;
	}

	/**
	 * Whether a pattern matches an action path.
	 *
	 * @param string $pattern
	 * @param string $action
	 * @return bool
	 */
	private static function matches_pattern( string $pattern, string $action ) : bool {
		return str_contains( $pattern, '*' ) && fnmatch( $pattern, $action, FNM_PATHNAME );
	}

	/**
	 * Whether a pattern overlaps any core action or pattern.
	 *
	 * @param string $pattern
	 * @return bool
	 */
	private static function overlaps_core( string $pattern ) : bool {
		foreach ( array_keys( self::ACTIONS ) as $core_pattern ) {
			if ( self::patterns_overlap( $core_pattern, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether two action patterns can match the same action path.
	 *
	 * Exact patterns are compared, and each wildcard pattern is tested
	 * against the other (its wildcards as literal characters), which covers
	 * an exact action covered by a wildcard and wildcard prefixes that
	 * contain one another.
	 *
	 * @param string $first
	 * @param string $second
	 * @return bool
	 */
	private static function patterns_overlap( string $first, string $second ) : bool {
		if ( $first === $second ) {
			return true;
		}

		if ( self::matches_pattern( $first, $second ) || self::matches_pattern( $second, $first ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Assert that a capability is registered.
	 *
	 * @param string $capability
	 * @return void
	 * @throws InvalidArgumentException
	 */
	private static function assert_capability( string $capability ) : void {
		if ( ! Capability::exists( $capability ) ) {
			throw new InvalidArgumentException( sprintf( 'Unknown capability "%s".', $capability ) );
		}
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
