<?php
/**
 * Theme management action handler class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Admin\ActionHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Admin\ActionHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Environments\Application\Theming\ThemeException;
use SmartLicenseServer\Environments\Application\Theming\ThemeInstaller;
use SmartLicenseServer\Environments\Application\Theming\ThemeManager;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Environments\Application\Update\ModuleLicense;
use SmartLicenseServer\Environments\Application\Update\ModulePreferences;

/**
 * Admin actions on site themes (admin/json/themes/*), from the Modules >
 * Themes and Modules > Marketplace pages (ModulesPage, modules.js).
 *
 * System administrators only: a theme's templates run PHP on every public
 * page. See ThemeInstaller for how packages are verified and installed.
 *
 * Response: { success, data: { message, warnings?: string[], updates?: array } }
 */
class ThemeManagement {

	/**
	 * Constructor.
	 *
	 * @param ThemeManager   $themes    The installed themes and the active one.
	 * @param ThemeInstaller $installer Installs, updates and removes themes.
	 * @param Guard          $guard     The signed-in principal.
	 */
	public function __construct(
		protected ThemeManager $themes,
		protected ThemeInstaller $installer,
		protected Guard $guard,
		protected ModulePreferences $preferences
	) {}

	/**
	 * POST themes/activate
	 *
	 * Fields: slug ("default" for the built-in theme).
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function activate( Request $request ) : Response {
		return $this->run( function () use ( $request ) : Response {
			$theme = $this->themes->activate( $this->slug( $request ) );

			return $this->ok( \sprintf( smliser__( '%s now renders the public pages.' ), $theme->name ) );
		} );
	}

	/**
	 * POST themes/install
	 *
	 * Install a theme from the marketplace, or update it when it is installed
	 * (however it was installed).
	 *
	 * Fields: license_key and service_id (a paid theme's license), slug, activate ("1" activates it once installed).
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function install( Request $request ) : Response {
		return $this->run( function () use ( $request ) : Response {
			$slug   = $this->slug( $request );
			$license = $this->resolve_license( $request, $slug );
			$result = $this->installer->install_from_marketplace( $slug, null, $license );

			if ( null !== $license && '1' === (string) $request->get( 'remember_license', '' ) ) {
				$this->preferences->save_license( 'theme', $slug, $license );
			}

			if ( null === $result ) {
				return $this->ok( \sprintf( smliser__( 'The theme "%s" is already the latest version.' ), $slug ) );
			}

			return $this->installed( $result, '1' === (string) $request->get( 'activate', '' ) );
		} );
	}

	/**
	 * POST themes/upload (multipart)
	 *
	 * Files: package (.zip), checksums (.sha256, optional), signature
	 * (.sha256.sig, optional). Fields: trust_unsigned ("1" accepts a package
	 * without a valid signature), replace ("1" replaces an installed theme
	 * of the same slug), activate ("1").
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function upload( Request $request ) : Response {
		return $this->run( function () use ( $request ) : Response {
			$package = $request->get_file( 'package' );

			if ( null === $package ) {
				return $this->fail( smliser__( 'Choose the theme package (.zip) to upload.' ), 400 );
			}

			$result = $this->installer->install_upload(
				$package,
				$request->get_file( 'checksums' ),
				$request->get_file( 'signature' ),
				'1' === (string) $request->get( 'trust_unsigned', '' ),
				'1' === (string) $request->get( 'replace', '' )
			);

			return $this->installed( $result, '1' === (string) $request->get( 'activate', '' ) );
		} );
	}

	/**
	 * POST themes/update
	 *
	 * Fields: slug, license_key and service_id (a paid theme's license).
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function update( Request $request ) : Response {
		return $this->run( function () use ( $request ) : Response {
			$slug   = $this->slug( $request );
			$license = $this->resolve_license( $request, $slug );
			$result = $this->installer->update( $slug, null, $license );

			if ( null !== $license && '1' === (string) $request->get( 'remember_license', '' ) ) {
				$this->preferences->save_license( 'theme', $slug, $license );
			}

			// A successful update invalidates the cached check so the next
			// page load doesn't show a stale "update available" badge.
			if ( null !== $result ) {
				$this->installer->invalidateCachedCheck();
			}

			return null === $result
				? $this->ok( \sprintf( smliser__( 'The theme "%s" is up to date.' ), $slug ) )
				: $this->installed( $result, false );
		} );
	}

	/**
	 * POST themes/check
	 *
	 * Ask the marketplace for the latest version of every installed theme it
	 * publishes (see ModuleInstaller::check_updates()).
	 *
	 * @param Request $request
	 * @return Response data.updates: { slug: { installed, latest, update, error, marketplace, paid } }
	 */
	public function check( Request $request ) : Response {
		return $this->run( function () : Response {
			$updates   = $this->installer->check_updates( null, true );
			$available = \count( \array_filter( $updates, static fn ( array $u ) : bool => $u['update'] ) );
			$failed    = \count( \array_filter( $updates, static fn ( array $u ) : bool => null !== $u['error'] ) );

			$message = match ( true ) {
				[] === $updates => smliser__( 'The marketplace publishes none of the installed themes.' ),
				$failed > 0     => \sprintf( smliser__( 'The marketplace could not be asked about %d theme(s); see the Version column.' ), $failed ),
				$available > 0  => \sprintf( smliser__( '%d theme update(s) available.' ), $available ),
				default         => smliser__( 'Every marketplace theme is up to date.' ),
			};

			return $this->ok( $message, [ 'updates' => $updates ] );
		} );
	}

	/**
	 * POST themes/marketplace
	 *
	 * The themes the marketplace publishes, with what is installed here. Read
	 * by modules.js to draw the Modules > Marketplace page.
	 *
	 * Fields: search (matched against the theme's slug, name and author; optional), paged (page number, from 1).
	 *
	 * @param Request $request
	 * @return Response data.modules: list of {slug, name, version, summary, author, icon, homepage, installed, update,
	 *                  paid} (no description or screenshots: see preview());
	 *                  data.pagination: {total, page, limit, total_pages}
	 */
	public function marketplace( Request $request ) : Response {
		return $this->run( function () use ( $request ) : Response {
			$listing = $this->installer->marketplace(
				\trim( (string) $request->get( 'search', '' ) ),
				\max( 1, (int) $request->get( 'paged', 1 ) )
			);

			return $this->ok(
				smliser__( 'The marketplace was read.' ),
				[
					'modules'    => $listing[ ThemeInstaller::LIST_KEY ],
					'pagination' => $listing['pagination'],
				]
			);
		} );
	}

	/**
	 * POST themes/preview
	 *
	 * One theme the marketplace publishes, with its description and
	 * screenshots. Read by modules.js when a Marketplace card is previewed.
	 *
	 * Fields: slug.
	 *
	 * @param Request $request
	 * @return Response data.module: {slug, name, version, summary, author, icon, homepage, installed, update, paid,
	 *                  description (sanitized HTML), cover, screenshots: list of {src, caption}};
	 *                  404 when the marketplace does not publish it.
	 */
	public function preview( Request $request ) : Response {
		return $this->run( function () use ( $request ) : Response {
			return $this->ok(
				smliser__( 'The marketplace was read.' ),
				[ 'module' => $this->installer->marketplace_app( $this->slug( $request ) ) ]
			);
		} );
	}

	/**
	 * Save or remove a theme's marketplace license credentials.
	 */
	public function manage_license( Request $request ) : Response {
		return $this->run( function () use ( $request ) : Response {
			$slug = $this->slug( $request );
			if ( ! array_key_exists( $slug, $this->themes->installed() ) ) {
				return $this->fail( smliser__( 'The requested theme is not installed.' ), 404 );
			}

			if ( 'delete' === (string) $request->get( 'operation', '' ) ) {
				$this->preferences->delete_license( 'theme', $slug );

				return $this->ok( smliser__( 'Saved license credentials removed.' ), [ 'saved' => false ] );
			}

			$license = ModuleLicense::from( $request->get( 'license_key' ), $request->get( 'service_id' ) );

			if ( null === $license ) {
				return $this->fail( smliser__( 'Enter both the license key and the service ID.' ), 400 );
			}

			$this->preferences->save_license( 'theme', $slug, $license );

			return $this->ok( smliser__( 'License credentials saved securely.' ), [ 'saved' => true ] );
		} );
	}

	/**
	 * Change a theme's automatic-update preference.
	 */
	public function automatic_updates( Request $request ) : Response {
		return $this->run( function () use ( $request ) : Response {
			$slug = $this->slug( $request );
			if ( ! array_key_exists( $slug, $this->themes->installed() ) ) {
				return $this->fail( smliser__( 'The requested theme is not installed.' ), 404 );
			}
			$value = (string) $request->get( 'enabled', '' );

			if ( ! in_array( $value, [ '0', '1' ], true ) ) {
				return $this->fail( smliser__( 'Choose whether automatic updates are enabled.' ), 400 );
			}

			$enabled = '1' === $value;
			$this->preferences->set_automatic_updates( 'theme', $slug, $enabled );

			return $this->ok(
				$enabled ? smliser__( 'Automatic updates enabled.' ) : smliser__( 'Automatic updates disabled.' ),
				[ 'enabled' => $enabled ]
			);
		} );
	}

	/**
	 * POST themes/remove
	 *
	 * Fields: slug.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function remove( Request $request ) : Response {
		return $this->run( function () use ( $request ) : Response {
			$slug     = $this->slug( $request );
			$warnings = $this->installer->remove_theme( $slug );
			$this->preferences->delete_license( 'theme', $slug );
			$this->preferences->set_automatic_updates( 'theme', $slug, false );

			return $this->ok( \sprintf( smliser__( 'The theme "%s" was removed.' ), $slug ), [ 'warnings' => $warnings ] );
		} );
	}

	/**
	 * POST themes/publish
	 *
	 * Publish every installed theme's assets in public/ again.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function publish( Request $request ) : Response {
		return $this->run( function () : Response {
			$results = $this->installer->publish_all( true );
			$lines   = [];

			foreach ( $results as $slug => $result ) {
				$lines[] = \sprintf( '%s: %s', $slug, $result );
			}

			return $this->ok( [] === $lines ? smliser__( 'No theme is installed.' ) : smliser__( 'Theme assets published: ' ) . \implode( '; ', $lines ) . '.' );
		} );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Run an action for a system administrator, answering failures as JSON.
	 *
	 * @param callable(): Response $action
	 * @return Response
	 */
	private function run( callable $action ) : Response {
		$principal = $this->guard->get_principal();

		if ( null === $principal || ! $principal->is( 'system_admin' ) ) {
			return $this->fail( smliser__( 'Only system administrators can manage themes.' ), 403 );
		}

		try {
			return $action();
		} catch ( ThemeException $e ) {
			if ( ThemeInstaller::needs_license( $e ) ) {
				return $this->fail( $e->getMessage(), 402, 'license_required' );
			}

			if ( ThemeInstaller::not_published( $e ) ) {
				return $this->fail( $e->getMessage(), 404, 'not_found' );
			}

			return $this->fail( $e->getMessage(), 400 );
		}
	}

	/**
	 * The answer to an install or update, activating the theme when asked.
	 *
	 * @param array{theme: \SmartLicenseServer\Environments\Application\Theming\Theme, previous: ?string, record: array<string, mixed>, warnings: string[]} $result
	 * @param bool $activate
	 * @return Response
	 * @throws ThemeException When activating fails.
	 */
	private function installed( array $result, bool $activate ) : Response {
		$theme   = $result['theme'];
		$message = null === $result['previous']
			? \sprintf( smliser__( 'Installed %s %s.' ), $theme->name, $theme->version )
			: \sprintf( smliser__( 'Updated %s from %s to %s.' ), $theme->name, $result['previous'], $theme->version );

		if ( $activate ) {
			$this->themes->activate( $theme->slug );
			$message .= smliser__( ' It now renders the public pages.' );
		}

		return $this->ok( $message, [ 'warnings' => $result['warnings'] ] );
	}

	/**
	 * The slug field.
	 *
	 * @param Request $request
	 * @return string
	 * @throws ThemeException When it is missing.
	 */
	private function slug( Request $request ) : string {
		$slug = \trim( (string) $request->get( 'slug', '' ) );

		if ( '' === $slug ) {
			throw new ThemeException( smliser__( 'Name the theme (its slug).' ) );
		}

		return $slug;
	}

	/**
	 * The license_key and service_id fields: a paid module's license; null unless both are given.
	 *
	 * @param Request $request
	 * @return ModuleLicense|null
	 */
	private function resolve_license( Request $request, string $slug ) : ?ModuleLicense {
		return ModuleLicense::from( $request->get( 'license_key', '' ), $request->get( 'service_id', '' ) )
			?? $this->preferences->license( 'theme', $slug );
	}

	/**
	 * A success response.
	 *
	 * @param string               $message
	 * @param array<string, mixed> $data
	 * @return Response
	 */
	private function ok( string $message, array $data = [] ) : Response {
		return Response::json( data: [ 'success' => true, 'data' => [ 'message' => $message ] + $data ], status_code: 200 );
	}

	/**
	 * A failure response.
	 *
	 * @param string      $message
	 * @param int         $status
	 * @param string|null $code    Machine-readable reason, e.g. "license_required" (modules.js asks for the key).
	 * @return Response
	 */
	private function fail( string $message, int $status, ?string $code = null ) : Response {
		$data = [ 'message' => $message ];

		if ( null !== $code ) {
			$data['code'] = $code;
		}

		return Response::json( data: [ 'success' => false, 'data' => $data ], status_code: $status );
	}
}
