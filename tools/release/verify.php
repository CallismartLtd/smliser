<?php
/**
 * Check a signed release before it is published.
 *
 * Usage:
 *   php tools/release/verify.php <dir> <version>
 *
 * <dir> holds the files `php tools/build/build.php --production` wrote to
 * release/ and that were signed with a release key:
 *   smart-license-server-<version>.zip
 *   smart-license-server-<version>.tar.gz
 *   smart-license-server-<version>-setup.php
 *   smart-license-server-<version>.sha256
 *   smart-license-server-<version>.sha256.sig
 *
 * It checks that every file is there, the signature on the checksums was
 * made with a key in ReleaseSignature::PUBLIC_KEYS, every checksum matches,
 * the version matches SMLISER_VER of this checkout, and the ZIP was built
 * with --production. Exit code 0 when all hold, 1 otherwise.
 *
 * The release workflow runs it on the files attached to a GitHub release,
 * so a missing, unsigned or local build never reaches live sites.
 */

declare( strict_types = 1 );

use SmartLicenseServer\Environments\Application\Release\ReleaseSignature;

if ( 'cli' !== PHP_SAPI ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

const PRODUCTION_HOST = "public const HOST = 'https://smliser.callismart.com.ng';";

$repo = dirname( __DIR__, 2 );

require_once $repo . '/src/Environments/Application/Release/ReleaseSignature.php';

/**
 * Print a failure and stop.
 */
function verify_fail( string $message ) : never {
	fwrite( STDERR, 'error: ' . $message . PHP_EOL );
	exit( 1 );
}

/**
 * Print a passed check.
 */
function verify_ok( string $message ) : void {
	fwrite( STDOUT, '✔ ' . $message . PHP_EOL );
}

[ , $dir, $version ] = $argv + [ '', '', '' ];

if ( '' === $dir || '' === $version ) {
	fwrite( STDERR, "Usage: php tools/release/verify.php <dir> <version>\n" );
	exit( 1 );
}

$dir = rtrim( $dir, '/' );

if ( ! is_dir( $dir ) ) {
	verify_fail( "{$dir} is not a folder." );
}

if ( 1 !== preg_match( '/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version ) ) {
	verify_fail( "\"{$version}\" is not a version like 1.2.3." );
}

// The version of this checkout.
$constants = (string) file_get_contents( $repo . '/src/constants.php' );

if ( 1 !== preg_match( "/define\\(\\s*'SMLISER_VER',\\s*'([^']+)'/", $constants, $match ) ) {
	verify_fail( 'SMLISER_VER was not found in src/constants.php.' );
}

if ( $match[1] !== $version ) {
	verify_fail( "The release is {$version} but this checkout is {$match[1]} (SMLISER_VER)." );
}

verify_ok( "SMLISER_VER is {$version}." );

// Every file.
$base     = 'smart-license-server-' . $version;
$packages = [ $base . '.zip', $base . '.tar.gz', $base . '-setup.php' ];
$sums     = $base . '.sha256';
$sig      = $sums . ReleaseSignature::SUFFIX;

foreach ( [ ...$packages, $sums, $sig ] as $name ) {
	if ( ! is_file( "{$dir}/{$name}" ) ) {
		verify_fail( "{$name} is missing." );
	}
}

verify_ok( 'All release files are present.' );

// The signature on the checksums.
$checksums = (string) file_get_contents( "{$dir}/{$sums}" );
$signer    = ( new ReleaseSignature() )->signer( $checksums, (string) file_get_contents( "{$dir}/{$sig}" ) );

if ( null === $signer ) {
	verify_fail( "{$sig} is not a signature of {$sums} by any key in ReleaseSignature::PUBLIC_KEYS. Sign the build with a release key." );
}

verify_ok( "The checksums are signed with the \"{$signer}\" key." );

// Every package against its checksum, and every package has one.
$listed = [];

foreach ( preg_split( '/\R/', trim( $checksums ) ) ?: [] as $line ) {
	if ( 1 === preg_match( '/^([0-9a-f]{64})\s+\*?(\S+)$/', trim( $line ), $parts ) ) {
		$listed[ $parts[2] ] = $parts[1];
	}
}

foreach ( $packages as $name ) {
	if ( ! isset( $listed[ $name ] ) ) {
		verify_fail( "{$sums} lists no checksum for {$name}." );
	}

	if ( ! hash_equals( $listed[ $name ], (string) hash_file( 'sha256', "{$dir}/{$name}" ) ) ) {
		verify_fail( "{$name} does not match its checksum: it changed after it was signed." );
	}
}

verify_ok( 'Every package matches its signed checksum.' );

// A production build: installations update from the live server.
$zip = new ZipArchive();

if ( true !== $zip->open( "{$dir}/{$base}.zip" ) ) {
	verify_fail( "{$base}.zip could not be opened." );
}

$update_server = null;

for ( $i = 0; $i < $zip->numFiles; $i++ ) {
	$name = (string) $zip->getNameIndex( $i );

	if ( str_ends_with( $name, '/Environments/Application/Update/UpdateServer.php' ) ) {
		$update_server = (string) $zip->getFromIndex( $i );
		break;
	}
}

$zip->close();

if ( null === $update_server ) {
	verify_fail( "{$base}.zip holds no UpdateServer.php." );
}

if ( ! str_contains( $update_server, PRODUCTION_HOST ) ) {
	verify_fail( "{$base}.zip is not a production build: build it with --production." );
}

verify_ok( 'The ZIP is a production build.' );
