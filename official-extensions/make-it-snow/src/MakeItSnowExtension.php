<?php
/**
 * Make it Snow entry class file.
 *
 * @package Callismart\MakeItSnow
 */

declare( strict_types = 1 );

namespace Callismart\MakeItSnow;

use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;

/**
 * Adds a snow effect to every themed frontend page.
 */
final class MakeItSnowExtension implements ExtensionInterface {

	public function register( Container $container ) : void {}

	public function boot( Container $container ) : void {
		if ( is_cli() ) {
			return;
		}
		
		$assets     = $container->get( AssetsManager::class );
		$urlmanager = $container->get( URLManager::class );

		$assets->register_style(
			'make-it-snow',
			$urlmanager->extensions_url(
				'make-it-snow/snow.css',
				[ 'version' => '1.0.0' ]
			),
			[],
			'1.0.0'
		);
		$assets->register_script(
			'make-it-snow',
			$urlmanager->extensions_url(
				'make-it-snow/snow.js',
				[ 'version' => '1.0.0' ]
			),
			[],
			'1.0.0'
		);
		$assets->enqueue_style( 'make-it-snow' );
		$assets->enqueue_script( 'make-it-snow' );
	}
}
