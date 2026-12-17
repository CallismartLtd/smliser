<?php
/**
 * Built-in template slot names and their documentation.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Templates;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class TemplateSlotsTest extends TestCase {

	/**
	 * Templates whose slots do not use before-content / after-content.
	 *
	 * @var array<string, list<string>>
	 */
	private const SPECIAL = [
		'templates/admin/index.php'                             => [
			'admin.index.before-content',
			'admin.index.after-content',
		],
		'templates/admin/header.php'                            => [
			'admin.header.before-top-menu',
			'admin.header.after-top-menu',
		],
		'templates/admin/menu.php'                              => [
			'admin.menu.before-content',
			'admin.menu.after-content',
		],
		'templates/admin/content.php'                           => [
			'admin.content.before-content',
			'admin.content.after-content',
		],
		'templates/admin/footer.php'                            => [
			'admin.footer.before-scripts',
			'admin.footer.after-scripts',
		],
		'themes/default/templates/layout.php'                   => [
			'layout.before-header',
			'layout.after-header',
			'layout.before-content',
			'layout.after-content',
			'layout.before-footer',
			'layout.after-footer',
		],
		'themes/default/templates/frames/client-dashboard.php'  => [
			'frames.client-dashboard.after-menu',
			'frames.client-dashboard.after-topbar',
			'frames.client-dashboard.before-content',
			'frames.client-dashboard.after-content',
		],
		'themes/default/templates/partials/header.php'          => [
			'partials.header.before-content',
			'partials.header.after-content',
		],
		'themes/default/templates/partials/footer.php'          => [
			'partials.footer.before-content',
			'partials.footer.after-content',
		],
	];

	public function test_slot_names_follow_template_paths_and_cover_every_template() : void {
		$root  = dirname( __DIR__, 2 );
		$found = [];

		foreach ( $this->template_files( $root ) as $relative => $path ) {
			$slots = $this->slots_in( $path );

			$expected = self::SPECIAL[ $relative ] ?? [
				$this->template_slug( $relative ) . '.before-content',
				$this->template_slug( $relative ) . '.after-content',
			];

			$expected_sorted = $expected;
			$actual_sorted   = $slots;
			sort( $expected_sorted );
			sort( $actual_sorted );

			$this->assertSame(
				$expected_sorted,
				$actual_sorted,
				sprintf( '%s declares the expected slots.', $relative )
			);

			foreach ( $slots as $slot ) {
				$prefix = $this->template_slug( $relative ) . '.';
				$this->assertStringStartsWith( $prefix, $slot, sprintf( '%s follows the template path.', $slot ) );

				$position = substr( $slot, strlen( $prefix ) );
				$this->assertMatchesRegularExpression( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $position, sprintf( '%s has a kebab-case position.', $slot ) );

				$found[] = $slot;
			}
		}

		$this->assertSame( array_values( array_unique( $found ) ), $found, 'Slot names are unique.' );

		$documented = $this->documented_slots( $root . '/docs/slots.md' );
		$actual     = $found;
		sort( $actual );

		$this->assertSame( $actual, $documented, 'docs/slots.md lists every built-in slot.' );
	}

	/**
	 * @return array<string, string> Relative template path => absolute path.
	 */
	private function template_files( string $root ) : array {
		$files = [];

		foreach ( [ 'templates/admin', 'themes/default/templates' ] as $directory ) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS )
			);

			/** @var SplFileInfo $file */
			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
					continue;
				}

				$relative         = ltrim( substr( $file->getPathname(), strlen( $root ) ), '/' );
				$files[ $relative ] = $file->getPathname();
			}
		}

		ksort( $files );

		return $files;
	}

	/**
	 * @return list<string>
	 */
	private function slots_in( string $path ) : array {
		$source = (string) file_get_contents( $path );
		preg_match_all( "/\\\$this->slot\\(\\s*'([^']+)'/", $source, $matches );

		return $matches[1];
	}

	private function template_slug( string $relative ) : string {
		foreach ( [ 'templates/', 'themes/default/templates/' ] as $prefix ) {
			if ( str_starts_with( $relative, $prefix ) ) {
				return str_replace( '/', '.', substr( $relative, strlen( $prefix ), -strlen( '.php' ) ) );
			}
		}

		$this->fail( 'Unknown template path: ' . $relative );
	}

	/**
	 * @return list<string>
	 */
	private function documented_slots( string $path ) : array {
		$document = (string) file_get_contents( $path );
		$start    = strpos( $document, '## Admin slots' );
		$this->assertNotFalse( $start, 'docs/slots.md has the slot tables.' );

		preg_match_all( '/^\|\s*`([^`]+)`\s*\|/m', substr( $document, (int) $start ), $matches );

		$slots = $matches[1];
		sort( $slots );

		return $slots;
	}
}
