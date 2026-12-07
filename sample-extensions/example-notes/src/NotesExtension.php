<?php
/**
 * Example Notes entry class file.
 *
 * @package Callismart\ExampleNotes
 */

declare( strict_types = 1 );

namespace Callismart\ExampleNotes;

use Callismart\DBPrism\Database;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionActivationInterface;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionDeactivationInterface;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionUninstallInterface;
use SmartLicenseServer\Routing\Router;
use SmartLicenseServer\Schema\SchemaInstaller;
use SmartLicenseServer\Schema\SchemaRegistry;

/**
 * Owns a table: registers its schema, creates the table when enabled and
 * drops it when removed. Every query goes through the query builder.
 */
final class NotesExtension implements ExtensionInterface, ExtensionActivationInterface, ExtensionDeactivationInterface, ExtensionUninstallInterface {

	public function register( Container $container ) : void {
		SchemaRegistry::instance()->add( NotesSchema::class );
	}

	public function boot( Container $container ) : void {
		$container->get( Router::class )->get(
			'/example-notes',
			static fn( Request $request ) : Response => Response::json( [ 'notes' => self::notes( $container->get( Database::class ) ) ] )
		);
	}

	public function before_activation( Container $container ) : void {
		if ( ! $container->get( Database::class )->is_connected() ) {
			throw new \RuntimeException( 'Example Notes needs a database connection.' );
		}
	}

	public function after_activation( Container $container ) : void {
		$db = $container->get( Database::class );

		$container->get( SchemaInstaller::class )->create( NotesSchema::class );

		if ( [] === self::notes( $db ) ) {
			$db->insert( self::table(), [
				'body'       => 'Example Notes is enabled.',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			] );
		}
	}

	public function after_deactivation( Container $container ) : void {
		/*
		 * Stop what the extension started (scheduled jobs, cached data). This
		 * one starts nothing. Keep the notes: it may be enabled again; they
		 * are deleted by uninstall().
		 */
	}

	public function uninstall( Container $container ) : void {
		$container->get( SchemaInstaller::class )->drop( NotesSchema::class );
	}

	/**
	 * The latest notes.
	 *
	 * @param Database $db
	 * @return array<int, array<string, mixed>>
	 */
	private static function notes( Database $db ) : array {
		$query = \smliserQueryBuilder( $db->get_driver() )
			->select( 'id', 'body', 'created_at' )
			->from( self::table() )
			->order_by( 'id', 'DESC' )
			->limit( 20 );

		return $db->get_results( $query->build(), $query->get_bindings() ) ?: [];
	}

	/**
	 * The table's real (prefixed) name.
	 *
	 * @return string
	 */
	private static function table() : string {
		return SchemaRegistry::instance()->table_name( NotesSchema::TABLE );
	}
}
