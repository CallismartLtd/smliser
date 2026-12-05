<?php
/**
 * App health class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps;

use SmartLicenseServer\Exceptions\StorageException;
use SmartLicenseServer\FileSystem\Repository;
use SmartLicenseServer\HostedApps\Storage\AppStorage;
use SmartLicenseServer\HostedApps\Storage\AppStorageAdapterInterface;
use ZipArchive;

/**
 * Looks for problems in an app's stored files and reports them.
 *
 * Philosophy: the report only informs. Nothing here blocks an upload or
 * changes a file; the app pages fetch the report and show it, and the
 * owner decides what to fix. Each issue says what is wrong and how to
 * fix it:
 *
 *     [ 'code' => 'attestation_checksum', 'severity' => 'error',
 *       'message' => 'The main package does not match its attestation…' ]
 *
 * Severities: "error" (downloads or updates fail or cannot be trusted),
 * "warning" (something is missing or inconsistent) and "notice" (worth
 * knowing, nothing is broken).
 *
 * Checks: the app's folder; the main package and that it opens as a ZIP;
 * the documents its type requires; the version (set, and the same as in
 * the package); app.json; the hosting attestation (present, naming this
 * app, matching the package's checksum, signed by this installation's
 * key); developer checksums of artifacts (.sha256 sidecars); an icon.
 *
 * Reading the package hashes it, so the report is fetched by the page
 * rather than built with it.
 */
final class AppHealth {

	public const ERROR   = 'error';
	public const WARNING = 'warning';
	public const NOTICE  = 'notice';

	/**
	 * Severities, most serious first.
	 *
	 * @var list<string>
	 */
	public const SEVERITIES = [ self::ERROR, self::WARNING, self::NOTICE ];

	/**
	 * Largest checksums artifact read, in bytes.
	 *
	 * @var int
	 */
	private const MAX_SIDECAR_BYTES = 65536;

	/**
	 * Bytes read from the start of a PHP file to find a plugin header.
	 *
	 * @var int
	 */
	private const HEADER_BYTES = 8192;

	/**
	 * Issues found by the current check().
	 *
	 * @var list<array{code: string, severity: string, message: string}>
	 */
	private array $issues = [];

	/**
	 * Constructor.
	 *
	 * @param HostingAttestation              $attestation This installation's attestation key.
	 * @param AppStorageAdapterInterface|null $storage     The app storage; the site's when null.
	 */
	public function __construct(
		private HostingAttestation $attestation,
		private ?AppStorageAdapterInterface $storage = null
	) {}

	/**
	 * Check an app.
	 *
	 * @param AbstractHostedApp $app        The app.
	 * @param Repository|null   $repository Its type's repository; looked up when null.
	 * @return list<array{code: string, severity: string, message: string}> Most serious first.
	 */
	public function check( AbstractHostedApp $app, ?Repository $repository = null ) : array {
		$this->issues = [];
		$type         = $app->get_type();
		$slug         = $app->get_slug();

		if ( AbstractHostedApp::STATUS_TRASH === $app->get_status() ) {
			$this->add( 'in_trash', self::NOTICE, smliser__( 'The app is in the trash, so its files were not checked. Restore it to check them.' ) );
			return $this->issues;
		}

		$repository ??= HostedAppsRegistry::instance()->get_app_type_directory_class( $type );

		try {
			$exists = '' !== $slug && $this->storage()->has_app( $type, $slug );
		} catch ( StorageException ) {
			$exists = false;
		}

		if ( ! $exists || null === $repository ) {
			$this->add( 'files_missing', self::ERROR, smliser__( 'The app\'s folder is missing from the repository. Upload its package again to restore it.' ) );
			return $this->issues;
		}

		$has_package = $repository->has_package( $slug );

		if ( ! $has_package ) {
			null === $app->get_custom_download_url()
				? $this->add( 'package_missing', self::ERROR, smliser__( 'The main package (the app\'s ZIP file) is missing, so the app cannot be downloaded or updated. Upload it again.' ) )
				: $this->add( 'package_external', self::NOTICE, smliser__( 'No package is stored here: downloads go to the app\'s custom download URL, which is not checked.' ) );
		}

		$package = $has_package ? $repository->inspect_package( $slug, fn( ZipArchive $zip, string $root ) : array => $this->read_package( $app, $repository, $zip, $root ) ) : null;

		if ( $has_package && null === $package ) {
			$this->add( 'package_invalid', self::ERROR, smliser__( 'The main package cannot be opened as a ZIP file. Upload it again.' ) );
		}

		$this->check_version( $app, $package );
		$this->check_documents( $app, $repository, $package );
		$this->check_manifest( $app );

		if ( $has_package ) {
			$this->check_attestation( $app, $repository );
		}

		$this->check_artifacts( $app, $repository );
		$this->check_icon( $app, $repository );

		usort(
			$this->issues,
			static fn( array $a, array $b ) : int => array_search( $a['severity'], self::SEVERITIES, true ) <=> array_search( $b['severity'], self::SEVERITIES, true )
		);

		return $this->issues;
	}

	/**
	 * The storage the app's files are kept in.
	 *
	 * @return AppStorageAdapterInterface
	 */
	private function storage() : AppStorageAdapterInterface {
		return $this->storage ??= AppStorage::instance();
	}

	/**
	 * Record an issue.
	 *
	 * @param string $code
	 * @param string $severity
	 * @param string $message
	 * @return void
	 */
	private function add( string $code, string $severity, string $message ) : void {
		$this->issues[] = [ 'code' => $code, 'severity' => $severity, 'message' => $message ];
	}

	/*
	|-----------
	| Package
	|-----------
	*/

	/**
	 * What the checks need from inside the package.
	 *
	 * @param AbstractHostedApp $app
	 * @param Repository        $repository
	 * @param ZipArchive        $zip
	 * @param string            $root
	 * @return array{documents: array<string, bool>, versions: array<string, string>}
	 *         Which required documents it carries, and the versions it states, keyed by where they are stated.
	 */
	private function read_package( AbstractHostedApp $app, Repository $repository, ZipArchive $zip, string $root ) : array {
		$documents = [];

		foreach ( $repository->required_documents() as $name ) {
			$documents[ $name ] = null !== $repository::package_entry( $zip, $root, $name );
		}

		$versions = [];

		if ( $app instanceof WPPlugin ) {
			$readme = $repository::package_entry( $zip, $root, 'readme.txt' );
			$tag    = null === $readme ? '' : self::header_value( $readme, 'Stable tag' );

			if ( '' !== $tag ) {
				$versions['readme.txt'] = $tag;
			}

			$main = self::plugin_main_file( $zip, $root );

			if ( null !== $main && '' !== self::header_value( $main['header'], 'Version' ) ) {
				$versions[ $main['name'] ] = self::header_value( $main['header'], 'Version' );
			}
		} elseif ( $app instanceof WPTheme ) {
			$style   = $repository::package_entry( $zip, $root, 'style.css' );
			$version = null === $style ? '' : self::header_value( $style, 'Version' );

			if ( '' !== $version ) {
				$versions['style.css'] = $version;
			}
		} else {
			$json     = $repository::package_entry( $zip, $root, 'app.json' );
			$manifest = null === $json ? null : json_decode( $json, true );

			if ( is_array( $manifest ) && is_scalar( $manifest['version'] ?? null ) && '' !== trim( (string) $manifest['version'] ) ) {
				$versions['app.json'] = trim( (string) $manifest['version'] );
			}
		}

		return [ 'documents' => $documents, 'versions' => $versions ];
	}

	/**
	 * The plugin's main file: a PHP file in the top folder with a "Plugin Name" header.
	 *
	 * @param ZipArchive $zip
	 * @param string     $root
	 * @return array{name: string, header: string}|null
	 */
	private static function plugin_main_file( ZipArchive $zip, string $root ) : ?array {
		$prefix = '' === $root ? '' : strtolower( $root ) . '/';

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name     = (string) $zip->getNameIndex( $i );
			$relative = substr( $name, strlen( $prefix ) );

			if ( ! str_starts_with( strtolower( $name ), $prefix ) || str_contains( $relative, '/' ) || ! str_ends_with( strtolower( $relative ), '.php' ) ) {
				continue;
			}

			$stream = $zip->getStream( $name );

			if ( false === $stream ) {
				continue;
			}

			$header = (string) fread( $stream, self::HEADER_BYTES );
			fclose( $stream );

			if ( '' !== self::header_value( $header, 'Plugin Name' ) ) {
				return [ 'name' => $relative, 'header' => $header ];
			}
		}

		return null;
	}

	/**
	 * A "Name: value" header of a readme, stylesheet or PHP file.
	 *
	 * @param string $contents
	 * @param string $name
	 * @return string The value; "" when it is not there.
	 */
	private static function header_value( string $contents, string $name ) : string {
		$pattern = '/^[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':[ \t]*(.+?)[ \t]*(?:\*\/)?[ \t]*$/mi';

		return 1 === preg_match( $pattern, $contents, $match ) ? trim( $match[1] ) : '';
	}

	/*
	|----------
	| Checks
	|----------
	*/

	/**
	 * The version is set and agrees with the package.
	 *
	 * @param AbstractHostedApp $app
	 * @param array|null        $package From read_package().
	 * @return void
	 */
	private function check_version( AbstractHostedApp $app, ?array $package ) : void {
		$version = trim( $app->get_version() );

		if ( '' === $version ) {
			$this->add(
				'version_missing',
				self::WARNING,
				$app::version_from_package()
					? smliser__( 'The app has no version: its package does not state one. Upload a package that does.' )
					: smliser__( 'The app has no version. Set it in the app.json editor; it can be set once without a new package.' )
			);
		}

		foreach ( $package['versions'] ?? [] as $where => $stated ) {
			if ( '' !== $version && $stated !== $version ) {
				$this->add(
					'version_mismatch',
					self::WARNING,
					/* translators: 1: file name in the package, e.g. readme.txt, 2: version stated there, 3: the app's version */
					sprintf( smliser__( 'The package\'s %1$s says version %2$s, but the app is published as version %3$s. Update clients compare against %3$s.' ), $where, $stated, $version )
				);
			}
		}
	}

	/**
	 * The documents the app type requires are stored or in the package.
	 *
	 * @param AbstractHostedApp $app
	 * @param Repository        $repository
	 * @param array|null        $package From read_package().
	 * @return void
	 */
	private function check_documents( AbstractHostedApp $app, Repository $repository, ?array $package ) : void {
		foreach ( $repository->required_documents() as $name ) {
			try {
				$stored = null !== $this->storage()->get_document( $app->get_type(), $app->get_slug(), $name );
			} catch ( StorageException ) {
				$stored = false;
			}

			if ( ! $stored && true !== ( $package['documents'][ $name ] ?? false ) ) {
				/* translators: %s: file name, e.g. readme.txt */
				$this->add( 'document_missing', self::WARNING, sprintf( smliser__( 'The required file %s is missing, so the app\'s details cannot be read from it. Upload a package that contains it.' ), $name ) );
			}
		}
	}

	/**
	 * The app has a readable app.json.
	 *
	 * @param AbstractHostedApp $app
	 * @return void
	 */
	private function check_manifest( AbstractHostedApp $app ) : void {
		try {
			$manifest = $this->storage()->get_manifest( $app->get_type(), $app->get_slug() );
		} catch ( StorageException ) {
			$manifest = null;
		}

		if ( null === $manifest ) {
			$this->add( 'manifest_missing', self::WARNING, smliser__( 'The app.json file is missing or is not valid JSON. Save the app once to rebuild it.' ) );
		}
	}

	/**
	 * The main package is attested, for this app, and unchanged since.
	 *
	 * @param AbstractHostedApp $app
	 * @param Repository        $repository
	 * @return void
	 */
	private function check_attestation( AbstractHostedApp $app, Repository $repository ) : void {
		$type     = $app->get_type();
		$slug     = $app->get_slug();
		$required = HostedAppsRegistry::instance()->requires_attestation( $type );

		try {
			$attestation = $this->storage()->get_attestation( $type, $slug );
		} catch ( StorageException ) {
			$attestation = null;
		}

		if ( null === $attestation ) {
			match ( true ) {
				$this->attestation->configured() => $this->add(
					'attestation_missing',
					$required ? self::ERROR : self::WARNING,
					smliser__( 'The main package has no attestation (signed checksums), so clients cannot verify it. Upload the package again to sign it.' )
				),
				HostingAttestation::KEY_INVALID === $this->attestation->key_status() => $this->add(
					'signing_key_invalid',
					self::ERROR,
					smliser__( 'The signing key (SMLISER_ATTESTATION_SIGNING_KEY) is not a valid Ed25519 secret key, so packages are not signed. Fix it in .env.' )
				),
				default => $this->add(
					'unsigned',
					$required ? self::ERROR : self::NOTICE,
					smliser__( 'Packages are served unsigned: this installation has no signing key (SMLISER_ATTESTATION_SIGNING_KEY).' )
				),
			};

			return;
		}

		$identity = HostingAttestation::identity( $attestation['checksums'] );

		if ( null === $identity || $identity['type'] !== $type || $identity['slug'] !== $slug || $identity['artifact'] !== $slug . '.zip' ) {
			$this->add( 'attestation_identity', self::ERROR, smliser__( 'The attestation names another app or file, so clients refuse the package. Upload the package again to sign it.' ) );
			return;
		}

		$sha256 = $repository->package_sha256( $slug );

		if ( null !== $sha256 && HostingAttestation::checksums( $type, $slug, $sha256 ) !== $attestation['checksums'] ) {
			$this->add( 'attestation_checksum', self::ERROR, smliser__( 'The main package does not match its attestation: it changed after it was signed, so clients refuse it. Upload the package again.' ) );
			return;
		}

		$public_key = $this->attestation->public_key();

		if ( null === $public_key ) {
			return;
		}

		$signature = base64_decode( $attestation['signature'], true );
		$valid     = false !== $signature
			&& SODIUM_CRYPTO_SIGN_BYTES === strlen( $signature )
			&& sodium_crypto_sign_verify_detached( $signature, $attestation['checksums'], (string) base64_decode( $public_key, true ) );

		if ( ! $valid ) {
			$this->add( 'attestation_signature', self::WARNING, smliser__( 'The attestation was not signed with this installation\'s current key (was the key changed?). Clients that pin the current key refuse it. Upload the package again to sign it.' ) );
		}
	}

	/**
	 * Developer checksums (<name>.sha256 artifacts) match the artifacts they list.
	 *
	 * @param AbstractHostedApp $app
	 * @param Repository        $repository
	 * @return void
	 */
	private function check_artifacts( AbstractHostedApp $app, Repository $repository ) : void {
		try {
			$artifacts = array_column( $this->storage()->list_artifacts( $app->get_type(), $app->get_slug() ), 'size', 'name' );
		} catch ( StorageException ) {
			return;
		}

		foreach ( $artifacts as $name => $size ) {
			$name = (string) $name;

			if ( str_ends_with( $name, '.sha256.sig' ) && ! isset( $artifacts[ substr( $name, 0, -4 ) ] ) ) {
				/* translators: 1: signature file name, 2: checksums file name */
				$this->add( 'artifact_signature_orphan', self::WARNING, sprintf( smliser__( 'The signature %1$s has no checksums file %2$s to sign. Upload it, or delete the signature.' ), $name, substr( $name, 0, -4 ) ) );
				continue;
			}

			if ( ! str_ends_with( $name, '.sha256' ) || (int) $size > self::MAX_SIDECAR_BYTES ) {
				continue;
			}

			foreach ( $this->checksum_lines( $app, $name ) as $listed => $expected ) {
				if ( ! isset( $artifacts[ $listed ] ) ) {
					/* translators: 1: checksums file name, 2: artifact name */
					$this->add( 'artifact_checksum_orphan', self::WARNING, sprintf( smliser__( '%1$s lists %2$s, which is not an artifact of this app.' ), $name, $listed ) );
					continue;
				}

				$actual = $repository->artifact_sha256( $app->get_slug(), $listed );

				if ( null !== $actual && $actual !== $expected ) {
					/* translators: 1: artifact name, 2: checksums file name */
					$this->add( 'artifact_checksum', self::ERROR, sprintf( smliser__( 'The artifact %1$s does not match its checksum in %2$s, so verifying clients refuse it. Upload the right file or new checksums.' ), $listed, $name ) );
				}
			}
		}
	}

	/**
	 * The entries of a sha256sum-style checksums artifact.
	 *
	 * @param AbstractHostedApp $app
	 * @param string            $name The checksums artifact.
	 * @return array<string, string> Lowercase SHA-256 keyed by file name.
	 */
	private function checksum_lines( AbstractHostedApp $app, string $name ) : array {
		try {
			$stream = $this->storage()->read_stream( Storage\AppFile::artifact( $app->get_type(), $app->get_slug(), $name ), 0, self::MAX_SIDECAR_BYTES );
		} catch ( StorageException ) {
			return [];
		}

		$contents = (string) stream_get_contents( $stream );

		if ( is_resource( $stream ) ) {
			fclose( $stream );
		}

		$lines = [];

		foreach ( preg_split( '/\R/', $contents ) ?: [] as $line ) {
			if ( 1 === preg_match( '/^([a-f0-9]{64})\s+\*?(\S.*)$/i', trim( $line ), $match ) ) {
				$lines[ basename( trim( $match[2] ) ) ] = strtolower( $match[1] );
			}
		}

		return $lines;
	}

	/**
	 * The app has an icon, when its type has icons.
	 *
	 * @param AbstractHostedApp $app
	 * @param Repository        $repository
	 * @return void
	 */
	private function check_icon( AbstractHostedApp $app, Repository $repository ) : void {
		if ( ! isset( $repository->asset_types()['icon'] ) ) {
			return;
		}

		try {
			$assets = $this->storage()->list_assets( $app->get_type(), $app->get_slug() );
		} catch ( StorageException ) {
			return;
		}

		foreach ( $assets as $asset ) {
			if ( 'icon' === $repository->asset_type_of( (string) ( $asset['name'] ?? '' ) ) ) {
				return;
			}
		}

		$this->add( 'icon_missing', self::NOTICE, smliser__( 'The app has no icon; the repository and update screens show a placeholder. Upload one under Images.' ) );
	}
}
