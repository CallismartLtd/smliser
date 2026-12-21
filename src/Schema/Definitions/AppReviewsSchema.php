<?php
/**
 * App reviews schema.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Schema\Definitions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Definitions;

use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use Callismart\DBPrism\Utils\Constraint;
use SmartLicenseServer\Schema\DatabaseSchemaInterface;
use SmartLicenseServer\Schema\TableName;

/**
 * Ratings and reviews of hosted apps (HostedApps\Reviews).
 *
 * One row is one reviewer's review of one app: a 1-5 rating with an
 * optional title and body, and the app owner's optional official reply.
 * A reviewer has at most one review per app: signed-in reviewers are
 * identified by user_id, guests by the HMAC-SHA256 of their email
 * (author_email_hash, keyed with the app's secret); the email itself is
 * never stored. Only approved reviews count towards an app's rating
 * figures, which are kept in the app's meta (see AppReviewService).
 *
 * status is one of "approved", "pending" (waiting for moderation) or
 * "rejected"; pending and rejected reviews are visible to the app's owner
 * and to administrators only.
 */
final class AppReviewsSchema implements DatabaseSchemaInterface {

	public static function get_label() : string {
		return smliser__( 'App Reviews' );
	}

	public static function get_description() : string {
		return smliser__( 'Stores ratings and reviews of hosted apps, and the owners\' replies to them.' );
	}

	public static function get_table_name() : string {
		return TableName::APP_REVIEWS->value;
	}

	public static function get_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment(),
			Column::make( 'app_type' )->type( ColumnType::VARCHAR )->size( 50 )->required(),
			Column::make( 'app_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'user_id' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'author_name' )->type( ColumnType::VARCHAR )->size( 100 )->required(),
			Column::make( 'author_email_hash' )->type( ColumnType::CHAR )->size( 64 ),
			Column::make( 'rating' )->type( ColumnType::SMALL_INT )->unsigned()->required(),
			Column::make( 'title' )->type( ColumnType::VARCHAR )->size( 200 )->default( '' ),
			Column::make( 'content' )->type( ColumnType::TEXT ),
			Column::make( 'status' )->type( ColumnType::VARCHAR )->size( 20 )->default( 'approved' )->required(),
			Column::make( 'owner_reply' )->type( ColumnType::TEXT ),
			Column::make( 'owner_reply_at' )->type( ColumnType::DATETIME ),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
			Column::make( 'updated_at' )->type( ColumnType::DATETIME ),
		];
	}

	public static function get_constraints() : array {
		return [
			Constraint::primary( 'smliser_app_reviews_primary' )->on( 'id' ),
			// One review per signed-in reviewer per app; NULL user IDs (guests)
			// never collide, so guests are held to one review per email hash.
			Constraint::unique( 'smliser_app_reviews_user' )->on( 'app_id', 'user_id' ),
			Constraint::unique( 'smliser_app_reviews_email' )->on( 'app_id', 'author_email_hash' ),
			Constraint::index( 'smliser_app_reviews_app' )->on( 'app_id', 'status', 'created_at' ),
			Constraint::index( 'smliser_app_reviews_type' )->on( 'app_type', 'app_id' ),
		];
	}
}
