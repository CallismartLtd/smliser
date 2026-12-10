<?php
/**
 * Create the unified purchase ledger.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Migrations;

use Callismart\DBPrism\Inspection\Inspector;
use Callismart\DBPrism\Migrations\AbstractMigration;
use Callismart\DBPrism\Migrations\Contracts\ReversibleMigrationInterface;
use SmartLicenseServer\Schema\Definitions\PurchaseRequestNotesSchema;
use SmartLicenseServer\Schema\Definitions\PurchaseRequestsSchema;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;
use RuntimeException;

/**
 * Copy manual purchase requests and provider-issued licenses to the ledger.
 *
 * Legacy tables are retained only until their rows and notes have been
 * copied; down() reconstructs them from the ledger without deleting sales.
 */
final class CreatePurchaseLedger extends AbstractMigration implements ReversibleMigrationInterface {

	public static function get_description() : string {
		return smliser__( 'Create a shared ledger for provider and manual purchases' );
	}

	public function up() : void {
		$inspector = new Inspector( $this->database() );

		foreach ( [ TableName::PURCHASES, TableName::PURCHASE_EVENTS ] as $table_name ) {
			$table = SchemaRegistry::instance()->get_table( $table_name );

			if ( null === $table ) {
				throw new RuntimeException( sprintf( 'The purchase ledger schema "%s" is not registered.', $table_name->value ) );
			}

			if ( ! $inspector->table_exists( $table->get_name() ) ) {
				$this->table( $table->get_name() )->create( static function ( $create ) use ( $table ) : void {
					$create->add_columns( $table->get_columns() )->add_constraints( $table->get_constraints() );
				} );
			}
		}

		$this->copy_manual_requests();
		$this->copy_manual_notes();
		$this->copy_issued_provider_licenses();

		foreach ( [ TableName::PURCHASE_REQUEST_NOTES, TableName::PURCHASE_REQUESTS ] as $legacy_table ) {
			$name = $legacy_table->table();

			if ( $inspector->table_exists( $name ) ) {
				$this->table( $name )->drop();
			}
		}
	}

	/**
	 * Rebuild the legacy tables for a downgraded application. Keep the ledger
	 * itself so provider-only records cannot be lost by a rollback.
	 */
	public function down() : void {
		$inspector = new Inspector( $this->database() );

		$this->ensure_legacy_table( PurchaseRequestsSchema::class, TableName::PURCHASE_REQUESTS );
		$this->ensure_legacy_table( PurchaseRequestNotesSchema::class, TableName::PURCHASE_REQUEST_NOTES );

		if ( ! $inspector->table_exists( TableName::PURCHASES->table() ) ) {
			return;
		}

		$this->restore_manual_requests();
		$this->restore_manual_notes();
	}

	private function copy_manual_requests() : void {
		$db        = $this->database();
		$old_table = TableName::PURCHASE_REQUESTS->table();
		$purchase  = TableName::PURCHASES->table();

		if ( ! ( new Inspector( $db ) )->table_exists( $old_table ) ) {
			return;
		}

		$sql = sprintf(
			'SELECT r.*, t.name AS tier_name, m.app_id, a.name AS app_name FROM %s r LEFT JOIN %s t ON t.id = r.tier_id LEFT JOIN %s m ON m.id = t.monetization_id LEFT JOIN %s a ON a.id = m.app_id',
			$old_table,
			TableName::PRICING_TIERS->table(),
			TableName::MONETIZATION->table(),
			TableName::APPS->table()
		);

		foreach ( $this->read_rows_or_fail( $sql ) as $row ) {
			$existing = $db->get_row( "SELECT id FROM {$purchase} WHERE legacy_request_id = ? LIMIT 1", [ (int) $row['id'] ] );
			$data = [
				'legacy_request_id' => (int) $row['id'],
				'purchase_method'   => 'manual',
				'provider_id'       => 'local',
				'tier_id'           => (int) $row['tier_id'],
				'app_id'            => isset( $row['app_id'] ) ? (int) $row['app_id'] : null,
				'app_name'          => (string) ( $row['app_name'] ?? '' ),
				'tier_name'         => (string) ( $row['tier_name'] ?? '' ),
				'price'             => (string) ( $row['price'] ?? '' ),
				'buyer_name'        => (string) ( $row['buyer_name'] ?? '' ),
				'buyer_email'       => (string) ( $row['buyer_email'] ?? '' ),
				'user_id'           => (int) ( $row['user_id'] ?? 0 ) ?: null,
				'create_account'    => (int) ( $row['create_account'] ?? 0 ),
				'status'            => (string) ( $row['status'] ?? 'pending' ),
				'payment_reference' => (string) ( $row['payment_reference'] ?? '' ),
				'note'              => (string) ( $row['note'] ?? '' ),
				'receipt_file'      => (string) ( $row['receipt_file'] ?? '' ),
				'receipt_name'      => (string) ( $row['receipt_name'] ?? '' ),
				'receipt_mime'      => (string) ( $row['receipt_mime'] ?? '' ),
				'ip_address'        => (string) ( $row['ip_address'] ?? '' ),
				'review_note'       => (string) ( $row['review_note'] ?? '' ),
				'reviewed_by'       => (int) ( $row['reviewed_by'] ?? 0 ) ?: null,
				'reviewed_at'       => $row['reviewed_at'] ?? null,
				'license_id'        => (int) ( $row['license_id'] ?? 0 ) ?: null,
				'created_at'        => (string) $row['created_at'],
				'updated_at'        => (string) $row['updated_at'],
			];

			if ( $existing ) {
				if ( false === $db->update( $purchase, $data, [ 'id' => (int) $existing['id'] ] ) ) {
					throw new RuntimeException( 'Could not update a migrated purchase request: ' . $db->get_last_error() );
				}
			} else {
				if ( ! $db->get_row( "SELECT id FROM {$purchase} WHERE id = ? LIMIT 1", [ (int) $row['id'] ] ) ) {
					$data['id'] = (int) $row['id'];
				}
				$this->insert_or_fail( $purchase, $data );
			}
		}
	}

	private function copy_manual_notes() : void {
		$db        = $this->database();
		$old_table = TableName::PURCHASE_REQUEST_NOTES->table();
		$events    = TableName::PURCHASE_EVENTS->table();
		$purchases = TableName::PURCHASES->table();

		if ( ! ( new Inspector( $db ) )->table_exists( $old_table ) ) {
			return;
		}

		foreach ( $this->read_rows_or_fail( "SELECT * FROM {$old_table}" ) as $row ) {
			if ( $db->get_row( "SELECT id FROM {$events} WHERE legacy_note_id = ? LIMIT 1", [ (int) $row['id'] ] ) ) {
				continue;
			}

			$purchase = $db->get_row( "SELECT id FROM {$purchases} WHERE legacy_request_id = ? LIMIT 1", [ (int) $row['request_id'] ] );
			if ( ! $purchase ) {
				throw new RuntimeException( 'Could not map a legacy purchase note to its request.' );
			}

			$data = [
				'legacy_note_id' => (int) $row['id'],
				'purchase_id'    => (int) $purchase['id'],
				'event_type'     => 'review_note',
				'author_id'      => (int) ( $row['author_id'] ?? 0 ) ?: null,
				'body'           => (string) ( $row['body'] ?? '' ),
				'sent_to_buyer'  => (int) ( $row['sent_to_buyer'] ?? 0 ),
				'created_at'     => (string) $row['created_at'],
			];
			if ( ! $db->get_row( "SELECT id FROM {$events} WHERE id = ? LIMIT 1", [ (int) $row['id'] ] ) ) {
				$data['id'] = (int) $row['id'];
			}
			$this->insert_or_fail( $events, $data );
		}
	}

	private function copy_issued_provider_licenses() : void {
		$db       = $this->database();
		$purchase = TableName::PURCHASES->table();

		$sql = sprintf(
			'SELECT l.*, t.name AS tier_name, m.app_id, a.name AS app_name FROM %s l LEFT JOIN %s t ON t.id = l.tier_id LEFT JOIN %s m ON m.id = t.monetization_id LEFT JOIN %s a ON a.id = m.app_id WHERE l.provider_id IS NOT NULL AND l.provider_id != \'\' AND l.provider_id != \'local\'',
			TableName::LICENSES->table(),
			TableName::PRICING_TIERS->table(),
			TableName::MONETIZATION->table(),
			TableName::APPS->table()
		);

		foreach ( $this->read_rows_or_fail( $sql ) as $row ) {
			if ( $db->get_row( "SELECT id FROM {$purchase} WHERE license_id = ? LIMIT 1", [ (int) $row['id'] ] ) ) {
				continue;
			}

			$this->insert_or_fail( $purchase, [
				'purchase_method' => 'provider',
				'provider_id'     => (string) $row['provider_id'],
				'provider_reference' => '' !== (string) ( $row['external_ref'] ?? '' ) ? (string) $row['external_ref'] : null,
				'tier_id'         => (int) ( $row['tier_id'] ?? 0 ),
				'app_id'          => isset( $row['app_id'] ) ? (int) $row['app_id'] : null,
				'app_name'        => (string) ( $row['app_name'] ?? '' ),
				'tier_name'       => (string) ( $row['tier_name'] ?? '' ),
				'buyer_name'      => (string) ( $row['licensee_fullname'] ?? '' ),
				'buyer_email'     => (string) ( $row['licensee_email'] ?? '' ),
				'user_id'         => (int) ( $row['user_id'] ?? 0 ) ?: null,
				'status'          => 'fulfilled',
				'license_id'      => (int) $row['id'],
				'created_at'      => (string) ( $row['created_at'] ?? gmdate( 'Y-m-d H:i:s' ) ),
				'updated_at'      => (string) ( $row['updated_at'] ?? gmdate( 'Y-m-d H:i:s' ) ),
			] );
		}
	}

	private function restore_manual_requests() : void {
		$db       = $this->database();
		$purchase = TableName::PURCHASES->table();
		$legacy   = TableName::PURCHASE_REQUESTS->table();

		foreach ( $this->read_rows_or_fail( "SELECT * FROM {$purchase} WHERE purchase_method = 'manual'" ) as $row ) {
			$data = [
				'tier_id'           => (int) $row['tier_id'],
				'price'             => (string) $row['price'],
				'buyer_name'        => (string) $row['buyer_name'],
				'buyer_email'       => (string) $row['buyer_email'],
				'user_id'           => $row['user_id'] ?? null,
				'create_account'    => (int) $row['create_account'],
				'payment_reference' => (string) $row['payment_reference'],
				'note'              => (string) $row['note'],
				'receipt_file'      => (string) $row['receipt_file'],
				'receipt_name'      => (string) $row['receipt_name'],
				'receipt_mime'      => (string) $row['receipt_mime'],
				'ip_address'        => (string) $row['ip_address'],
				'status'            => (string) $row['status'],
				'review_note'       => (string) $row['review_note'],
				'reviewed_by'       => $row['reviewed_by'] ?? null,
				'reviewed_at'       => $row['reviewed_at'] ?? null,
				'license_id'        => $row['license_id'] ?? null,
				'created_at'        => (string) $row['created_at'],
				'updated_at'        => (string) $row['updated_at'],
			];
			$legacy_id = (int) ( $row['legacy_request_id'] ?? 0 );

			if ( $legacy_id > 0 && $db->get_row( "SELECT id FROM {$legacy} WHERE id = ? LIMIT 1", [ $legacy_id ] ) ) {
				if ( false === $db->update( $legacy, $data, [ 'id' => $legacy_id ] ) ) {
					throw new RuntimeException( 'Could not restore a legacy manual purchase request: ' . $db->get_last_error() );
				}
				continue;
			}

			$data['id'] = $legacy_id ?: (int) $row['id'];
			if ( false === $db->insert( $legacy, $data ) ) {
				throw new RuntimeException( 'Could not restore a manual purchase request: ' . $db->get_last_error() );
			}

			if ( false === $db->update( $purchase, [ 'legacy_request_id' => $data['id'] ], [ 'id' => (int) $row['id'] ] ) ) {
				throw new RuntimeException( 'Could not map a restored purchase request: ' . $db->get_last_error() );
			}
		}
	}

	private function restore_manual_notes() : void {
		$db     = $this->database();
		$events = TableName::PURCHASE_EVENTS->table();
		$legacy = TableName::PURCHASE_REQUEST_NOTES->table();

		$purchases = TableName::PURCHASES->table();
		foreach ( $this->read_rows_or_fail( "SELECT e.*, p.legacy_request_id FROM {$events} e INNER JOIN {$purchases} p ON p.id = e.purchase_id WHERE e.event_type = 'review_note' AND p.purchase_method = 'manual'" ) as $row ) {
			$data = [
				'request_id'    => (int) $row['legacy_request_id'],
				'author_id'     => $row['author_id'] ?? null,
				'body'          => (string) ( $row['body'] ?? '' ),
				'sent_to_buyer' => (int) ( $row['sent_to_buyer'] ?? 0 ),
				'created_at'    => (string) $row['created_at'],
			];
			$legacy_id = (int) ( $row['legacy_note_id'] ?? 0 );

			if ( $legacy_id > 0 && $db->get_row( "SELECT id FROM {$legacy} WHERE id = ? LIMIT 1", [ $legacy_id ] ) ) {
				if ( false === $db->update( $legacy, $data, [ 'id' => $legacy_id ] ) ) {
					throw new RuntimeException( 'Could not restore a legacy purchase note: ' . $db->get_last_error() );
				}
				continue;
			}

			$preferred_id = $legacy_id ?: (int) $row['id'];
			if ( ! $db->get_row( "SELECT id FROM {$legacy} WHERE id = ? LIMIT 1", [ $preferred_id ] ) ) {
				$data['id'] = $preferred_id;
			}
			$inserted = $db->insert( $legacy, $data );
			if ( false === $inserted ) {
				throw new RuntimeException( 'Could not restore a purchase note: ' . $db->get_last_error() );
			}

			if ( false === $db->update( $events, [ 'legacy_note_id' => (int) $inserted ], [ 'id' => (int) $row['id'] ] ) ) {
				throw new RuntimeException( 'Could not map a restored purchase note: ' . $db->get_last_error() );
			}
		}
	}

	/**
	 * Create a legacy table if a fresh installation is being downgraded.
	 *
	 * @param class-string<\SmartLicenseServer\Schema\DatabaseSchemaInterface> $schema
	 */
	private function ensure_legacy_table( string $schema, TableName $table_name ) : void {
		$table = $table_name->table();

		if ( ( new Inspector( $this->database() ) )->table_exists( $table ) ) {
			return;
		}

		$this->table( $table )->create( static function ( $create ) use ( $schema ) : void {
			$create->add_columns( $schema::get_columns() )->add_constraints( $schema::get_constraints() );
		} );
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function insert_or_fail( string $table, array $data ) : void {
		if ( false === $this->database()->insert( $table, $data ) ) {
			throw new RuntimeException( sprintf( 'Could not migrate purchase data into %s: %s', $table, $this->database()->get_last_error() ) );
		}
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private function read_rows_or_fail( string $sql ) : array {
		$db   = $this->database();
		$rows = $db->get_results( $sql, [] );

		if ( $db->get_last_error() ) {
			throw new RuntimeException( 'Could not read purchase migration data: ' . $db->get_last_error() );
		}

		return $rows;
	}
}
