<?php
/**
 * Notes table schema file.
 *
 * @package Callismart\ExampleNotes
 */

declare( strict_types = 1 );

namespace Callismart\ExampleNotes;

use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use Callismart\DBPrism\Utils\Constraint;
use SmartLicenseServer\Schema\DatabaseSchemaInterface;

/**
 * The extension's own table. The app adds its table prefix to the name.
 */
final class NotesSchema implements DatabaseSchemaInterface {

	public const TABLE = 'example_notes';

	public static function get_label() : string {
		return 'Example notes';
	}

	public static function get_description() : string {
		return 'Notes stored by the Example Notes extension.';
	}

	public static function get_table_name() : string {
		return self::TABLE;
	}

	public static function get_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment()->required(),
			Column::make( 'body' )->type( ColumnType::TEXT )->required(),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
		];
	}

	public static function get_constraints() : array {
		return [
			Constraint::primary( 'example_notes_primary' )->on( 'id' ),
		];
	}
}
