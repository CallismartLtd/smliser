<?php
/**
 * Keeps the background library's strings in the app catalogs.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Background;

use PHPUnit\Framework\TestCase;

final class BackgroundClientTranslationsTest extends TestCase {

	/**
	 * Literal first arguments of $class::$method( '...' ) calls (or of the
	 * function $method when $class is null) in the given files.
	 *
	 * @param string[]    $files
	 * @param string|null $class
	 * @param string      $method
	 * @return string[]
	 */
	private function literals( array $files, ?string $class, string $method ) : array {
		$found = [];

		foreach ( $files as $file ) {
			$tokens = token_get_all( (string) file_get_contents( $file ) );
			$count  = count( $tokens );

			for ( $i = 0; $i < $count; $i++ ) {
				$token = $tokens[ $i ];

				if ( null === $class ) {
					$match = is_array( $token ) && T_STRING === $token[0] && $method === $token[1];
					$next  = $i + 1;
				} else {
					$match = is_array( $token ) && T_STRING === $token[0] && $class === $token[1]
						&& is_array( $tokens[ $i + 1 ] ?? null ) && T_DOUBLE_COLON === $tokens[ $i + 1 ][0]
						&& is_array( $tokens[ $i + 2 ] ?? null ) && $method === $tokens[ $i + 2 ][1];
					$next  = $i + 3;
				}

				if ( ! $match ) {
					continue;
				}

				while ( isset( $tokens[ $next ] ) && ( '(' === $tokens[ $next ] || ( is_array( $tokens[ $next ] ) && T_WHITESPACE === $tokens[ $next ][0] ) ) ) {
					$next++;
				}

				$argument = $tokens[ $next ] ?? null;
				$this->assertTrue(
					is_array( $argument ) && T_CONSTANT_ENCAPSED_STRING === $argument[0],
					sprintf( '%s:%d translates a non-literal string.', $file, is_array( $token ) ? $token[2] : 0 )
				);

				$found[] = strtr( substr( $argument[1], 1, -1 ), [ '\\\\' => '\\', "\\'" => "'" ] );
			}
		}

		return array_values( array_unique( $found ) );
	}

	public function test_every_library_string_is_listed_for_extraction() : void {
		$root    = dirname( __DIR__, 2 );
		$library = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/vendor/callismart/background/src', \FilesystemIterator::SKIP_DOTS ) );
		$files   = [];

		foreach ( $library as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}

		$used   = $this->literals( $files, 'Translation', '__' );
		$listed = $this->literals( [ $root . '/src/Background/BackgroundClientTranslations.php' ], null, 'smliser__' );

		sort( $used );
		sort( $listed );

		$this->assertNotEmpty( $used );
		$this->assertSame(
			[],
			array_values( array_diff( $used, $listed ) ),
			'Add these to BackgroundClientTranslations::strings() and regenerate languages/.'
		);
		$this->assertSame(
			[],
			array_values( array_diff( $listed, $used ) ),
			'The library no longer uses these: remove them from BackgroundClientTranslations::strings().'
		);
	}
}
