<?php
/**
 * Smart License Server build script.
 *
 * Usage:
 *   php tools/build/build.php [options]
 *   php tools/build/build.php --link [options]
 *   php tools/build/build.php --generate-key=<path>
 *   php tools/build/build.php --release [--out=<dir>] [--gh=<path>] [--prerelease]
 *   php tools/build/build.php --publish [--sign-key=<path>] [build options] [--gh=<path>] [--prerelease]
 *
 * Every build writes the application folder and the release artifacts:
 *   <out>/                                   The built application, with server/ (nginx,
 *                                            Caddy, Apache configs) and manifest.json.
 *   <out>/../release/<name>-<version>.zip
 *                    <name>-<version>.tar.gz
 *                    <name>-<version>-setup.php   Single-file installer.
 *                    <name>-<version>.sha256      Checksums of the above.
 *                    <name>-<version>.sha256.sig  Signature of the checksums (signed builds).
 *                    <name>-<version>-standalone.zip, .sha256, .sha256.sig
 *                                                 With --legacy-package only: the update package
 *                                                 under the names installations of 0.4.9 and
 *                                                 older ask for.
 * <name> comes from composer.json, <version> from SMLISER_VER under src/.
 *
 * With --link, nothing is copied or released. The output folder is the release layout
 * with this checkout standing in for the copy: entry points and server files are
 * generated, and src/, templates/, assets/, themes/ and vendor/ are linked, so an edit
 * is live on the next request. Running it again only repairs links; .env, storage/ and
 * the installation are kept. Installs vendor/ with Composer when it is missing. Use a
 * normal build to test what ships.
 *
 * Releasing is two commands: build and sign, then create the GitHub release.
 *   php tools/build/build.php --production --sign-key=<key>
 *   (commit and push changelog.md if the build dated it)
 *   php tools/build/build.php --release
 * A production build dates the changelog: when changelog.md has no "## [<version>]"
 * section, its "## [Unreleased]" entries become "## [<version>] - <today>", under a new
 * empty "## [Unreleased]". --release refuses while changelog.md has uncommitted changes.
 * --release builds nothing. It takes the newest version in the release folder, checks it
 * with tools/release/verify.php (the check the "Publish release" workflow makes), and runs
 * `gh release create v<version>` with the five release files, the version's changelog.md
 * section as notes, and the tag on HEAD. HEAD must be pushed and carry that SMLISER_VER.
 * When GitHub already has the release it does nothing. Publishing the release starts the
 * workflow, which sends it to the live server; pre-releases (1.2.0-rc.1, or --prerelease)
 * are not sent.
 *
 * --publish does both in one go: it checks that the release can be published
 * (gh signed in, no such release yet, a clean checkout in step with its upstream),
 * builds for production and signs, commits the dated changelog as
 * "Release <version>" and pushes it, then runs --release.
 *
 * Options:
 *   --link              Link the application to this checkout instead of copying it, for
 *                       development. Cannot be combined with --production, --sign-key,
 *                       --allow-unsigned, --no-minify, --npm or --node.
 *   --out=<dir>         Output directory. Default: <repo>/dist/<name>, or <repo>/dist/dev
 *                       with --link.
 *   --composer=<path>   Composer binary. Default: composer
 *   --npm=<path>        npm binary, used once to install esbuild. Default: npm
 *   --node=<path>       Node.js binary, used to run esbuild. Default: node
 *   --no-minify         Skip writing minified *.min.js / *.min.css assets.
 *   --production        Build with the production update server URL.
 *   --sign-key=<path>   Ed25519 key that signs the .sha256 checksums. Default: the path in
 *                       SMLISER_SIGNING_KEY. Required: the build stops unless its public
 *                       key is listed in ReleaseSignature::PUBLIC_KEYS, so every release
 *                       can verify the next one.
 *   --allow-unsigned    Build without a signing key, for local testing only. PUBLIC_KEYS
 *                       must still be filled in; installations refuse the build.
 *   --legacy-package    Also write the <name>-<version>-standalone.* update package, the only
 *                       one installations of 0.4.9 and older can update from. For updating
 *                       such a test site; not for public releases.
 *   --generate-key=<path>
 *                       Create a signing key (no build). Keep it outside the repository,
 *                       and put the printed public key in ReleaseSignature::PUBLIC_KEYS.
 *   --release           Create the GitHub release for the newest build (see above). Needs the
 *                       GitHub CLI, signed in with `gh auth login`.
 *   --publish           Build for production, commit and push the dated changelog, and
 *                       create the GitHub release (see above). Implies --production.
 *   --gh=<path>         GitHub CLI binary, for --release and --publish. Default: gh
 *   --prerelease        With --release or --publish: mark the release as a pre-release, so it is not
 *                       published to the live server.
 *   --help              Show this help.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Build
 */

declare( strict_types = 1 );

use SmartLicenseServer\Build\BuildConsole;
use SmartLicenseServer\Build\BuildContext;
use SmartLicenseServer\Build\BuildException;
use SmartLicenseServer\Build\Builder;
use SmartLicenseServer\Build\GitHubRelease;
use SmartLicenseServer\Build\Layout;
use SmartLicenseServer\Build\LinkedBuilder;
use SmartLicenseServer\Build\ProjectInfo;
use SmartLicenseServer\Build\ReleaseSigner;

if ( 'cli' !== PHP_SAPI ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

/*
|---------
| Autoload
|---------
*/
spl_autoload_register(
	static function ( string $class ) : void {
		$prefix = 'SmartLicenseServer\\Build\\';

		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';

			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/*
|------------
| Entry point
|------------
*/
$console = new BuildConsole();

try {
	$allowed = [ 'out' => true, 'composer' => true, 'npm' => true, 'node' => true, 'no-minify' => false, 'production' => false, 'help' => false, 'sign-key' => true, 'generate-key' => true, 'allow-unsigned' => false, 'link' => false, 'legacy-package' => false, 'release' => false, 'gh' => true, 'prerelease' => false, 'publish' => false ];
	$options = [];

	foreach ( array_slice( $argv, 1 ) as $arg ) {
		if ( ! str_starts_with( $arg, '--' ) ) {
			// Builds had a target name before; "standalone" was the only one left.
			if ( 'standalone' === $arg ) {
				$console->warn( 'Build targets are gone: "standalone" is ignored. Run the script without it.' );
				continue;
			}

			throw new BuildException( "Unexpected argument \"{$arg}\". The build takes options only; see --help." );
		}

		[ $key, $value ] = array_pad( explode( '=', substr( $arg, 2 ), 2 ), 2, null );

		if ( ! array_key_exists( $key, $allowed ) ) {
			throw new BuildException( "Unknown option --{$key}." );
		}

		if ( $allowed[ $key ] && ( null === $value || '' === $value ) ) {
			throw new BuildException( "Option --{$key} requires a value (--{$key}=<value>)." );
		}

		$options[ $key ] = $allowed[ $key ] ? $value : true;
	}

	if ( isset( $options['generate-key'] ) ) {
		$public = ReleaseSigner::generate_key( (string) $options['generate-key'] );

		$console->success( sprintf( 'Signing key written to %s. Keep it secret and out of the repository.', $options['generate-key'] ) );
		$console->write( 'Public key, for ReleaseSignature::PUBLIC_KEYS:' );
		$console->write( $public );
		exit( 0 );
	}

	if ( isset( $options['help'] ) ) {
		preg_match( '#/\*\*(.*?)\*/#s', (string) file_get_contents( __FILE__ ), $match );
		$console->write( trim( preg_replace( '/^\s*\* ?/m', '', $match[1] ?? '' ) ) );
		exit( 0 );
	}

	$repo_root = dirname( __DIR__, 2 );
	$project   = ProjectInfo::from_repo( $repo_root );
	$linked    = isset( $options['link'] );
	$out_dir   = (string) ( $options['out'] ?? $repo_root . '/dist/' . ( $linked ? 'dev' : $project->name ) );

	if ( isset( $options['release'] ) ) {
		foreach ( [ 'link', 'production', 'sign-key', 'allow-unsigned', 'no-minify', 'npm', 'node', 'composer', 'legacy-package', 'publish' ] as $build_only ) {
			if ( isset( $options[ $build_only ] ) ) {
				throw new BuildException( "--release builds nothing, so --{$build_only} does not apply. Build first, then run --release on its own." );
			}
		}
	} elseif ( isset( $options['publish'] ) ) {
		foreach ( [ 'link', 'allow-unsigned', 'legacy-package' ] as $not_for_publishing ) {
			if ( isset( $options[ $not_for_publishing ] ) ) {
				throw new BuildException( "--{$not_for_publishing} cannot be combined with --publish: a published release is a signed production build." );
			}
		}

		$options['production'] = true;
	} elseif ( isset( $options['gh'] ) || isset( $options['prerelease'] ) ) {
		throw new BuildException( '--gh and --prerelease only go with --release or --publish.' );
	}

	if ( $linked ) {
		foreach ( [ 'production', 'sign-key', 'allow-unsigned', 'no-minify', 'npm', 'node', 'legacy-package' ] as $release_only ) {
			if ( isset( $options[ $release_only ] ) ) {
				throw new BuildException( "--{$release_only} belongs to a release build and cannot be combined with --link." );
			}
		}
	}

	if ( ! str_starts_with( $out_dir, '/' ) && 1 !== preg_match( '#^[A-Za-z]:[/\\\\]#', $out_dir ) ) {
		$out_dir = getcwd() . '/' . $out_dir;
	}

	$out_dir = rtrim( $out_dir, '/\\' );

	// Resolve "..", so messages and the release directory show a clean path.
	$parent = realpath( dirname( $out_dir ) );

	if ( false !== $parent ) {
		$out_dir = $parent . '/' . basename( $out_dir );
	}

	$github = new GitHubRelease(
		$repo_root,
		dirname( $out_dir ) . '/release',
		$project,
		$console,
		(string) ( $options['gh'] ?? 'gh' ),
		'git',
		isset( $options['prerelease'] )
	);

	if ( isset( $options['release'] ) ) {
		$github->run();
		exit( 0 );
	}

	$context = new BuildContext(
		$repo_root,
		$out_dir,
		dirname( $out_dir ) . '/release',
		$project,
		(string) ( $options['composer'] ?? 'composer' ),
		(string) ( $options['npm'] ?? 'npm' ),
		! isset( $options['no-minify'] ),
		(string) ( $options['node'] ?? 'node' ),
		( $options['sign-key'] ?? getenv( 'SMLISER_SIGNING_KEY' ) ) ?: null,
		isset( $options['allow-unsigned'] ),
		isset( $options['production'] ),
		isset( $options['legacy-package'] )
	);

	$layout = new Layout();

	if ( $linked ) {
		( new LinkedBuilder( $context, $console ) )->run( $layout );
		exit( 0 );
	}

	if ( isset( $options['publish'] ) ) {
		$github->preflight();
		( new Builder( $context, $console ) )->run( $layout );
		$github->commit_release();
		$github->run();
		exit( 0 );
	}

	( new Builder( $context, $console ) )->run( $layout );
	exit( 0 );
} catch ( BuildException $e ) {
	$console->error( $e->getMessage() );
	exit( 1 );
}
