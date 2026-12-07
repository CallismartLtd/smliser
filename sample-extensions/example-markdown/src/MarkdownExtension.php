<?php
/**
 * Example Markdown entry class file.
 *
 * @package Callismart\ExampleMarkdown
 */

declare( strict_types = 1 );

namespace Callismart\ExampleMarkdown;

use Parsedown;
use Psr\Log\LoggerInterface;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Routing\Router;

/**
 * Adds a public page rendered with a library from the extension's vendor/ folder.
 *
 * composer.json requires two libraries:
 *
 *  - erusev/parsedown, which the app does not ship: the app loads the
 *    extension's own copy.
 *  - psr/log ^3.0, which the app ships: the extension shares the app's copy.
 *
 * The extension never loads vendor/autoload.php; the app loads every class.
 */
final class MarkdownExtension implements ExtensionInterface {

	public function register( Container $container ) : void {}

	public function boot( Container $container ) : void {
		$container->get( Router::class )->get(
			'/example-markdown/hello',
			static fn( Request $request ) : Response => new Response(
				200,
				[ 'Content-Type' => 'text/html; charset=utf-8' ],
				( new Parsedown() )->setSafeMode( true )->text( self::page() )
			)
		);
	}

	/**
	 * The page, in Markdown.
	 *
	 * @return string
	 */
	private static function page() : string {
		$parsedown = ( new \ReflectionClass( Parsedown::class ) )->getFileName();
		$log       = ( new \ReflectionClass( LoggerInterface::class ) )->getFileName();

		return "# Hello from Example Markdown\n\n"
			. "Rendered by **Parsedown**, a library this extension ships.\n\n"
			. "- Parsedown loads from `" . ltrim( (string) strstr( (string) $parsedown, '/vendor/' ), '/' ) . "` (the extension's copy).\n"
			. "- `Psr\\Log\\LoggerInterface` loads from `" . ( str_contains( (string) $log, '/storage/extensions/' ) ? 'the extension' : 'the app' ) . "` (shared).\n";
	}
}
