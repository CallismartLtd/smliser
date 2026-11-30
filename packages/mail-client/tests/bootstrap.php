<?php
/**
 * PHPUnit bootstrap.
 *
 * Uses the library's own vendor/ when installed standalone, or the host
 * project's vendor/ while the library still lives in a monorepo.
 */

declare( strict_types = 1 );

$autoloaders = [
	dirname( __DIR__ ) . '/vendor/autoload.php',
	dirname( __DIR__, 3 ) . '/vendor/autoload.php',
];

foreach ( $autoloaders as $autoloader ) {
	if ( is_file( $autoloader ) ) {
		require_once $autoloader;
		break;
	}
}

// The host project's autoloader may not map the test namespace.
spl_autoload_register( static function ( string $class ) : void {
	$prefix = 'Callismart\\MailClient\\Tests\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );

// Same for the library itself when the host has not installed it yet.
spl_autoload_register( static function ( string $class ) : void {
	$prefix = 'Callismart\\MailClient\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );
