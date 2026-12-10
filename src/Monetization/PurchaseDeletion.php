<?php
/**
 * Replay guards for permanently deleted provider purchases.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use SmartLicenseServer\Core\DataStore;
use Callismart\DBPrism\Database;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Schema\TableName;

/**
 * Keeps hashed correlation keys and references needed for payment reconciliation.
 * Matching purchase replays are rejected; lifecycle events may update the
 * existing license without recreating the ledger entry.
 */
final class PurchaseDeletion extends DataStore {
	private const EVENT_TYPE = 'deleted_purchase_guard';
	private const RETRY_PROVIDER = 'smliser-retry-guard';
	private const MUTEX_KEY = 'smliser_retry_guard_mutex_v1';
	private const CASE_EVENT = 'retry_guard_case';

	private static function key( string $kind, string $value ) : string {
		return 'smliser_deleted_' . hash( 'sha256', $kind . "\0" . $value );
	}

	/**
	 * Called inside the deletion transaction after the tier lock.
	 *
	 * @param array<string,mixed> $case Non-buyer identifiers needed for reconciliation.
	 */
	public static function record_retry_guard( string $kind, int $tier_id, string $value, array $case = [] ) : void {
		if ( $tier_id <= 0 || '' === $value ) {
			return;
		}

		self::lock_retry_guards();
		$key = self::key( 'retry-' . $kind, $tier_id . ':' . $value );
		$query = static::query()->select( 'id', 'metadata' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', self::RETRY_PROVIDER )->where( 'provider_event_id', '=', $key )
			->where( 'event_type', '=', self::EVENT_TYPE )->limit( 1 )->lock_for_update();
		$row = static::$DB->get_row( $query->build(), $query->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'deletion_guard_read_failed', static::$DB->get_last_error() );
		}

		$old = $row ? json_decode( (string) ( $row['metadata'] ?? '' ), true ) : null;
		$metadata = [
			'revision' => bin2hex( random_bytes( 16 ) ),
			'legacy'   => $row ? self::legacy_guard( $old ) : [] === $case,
			'tier_id'  => $tier_id,
			'kind'     => $kind,
		];
		if ( $row ) {
			if ( false === static::$DB->update( TableName::PURCHASE_EVENTS->table(), [ 'metadata' => json_encode( $metadata, JSON_THROW_ON_ERROR ) ], [ 'id' => (int) $row['id'] ] ) ) {
				throw new DatabaseException( 'deletion_guard_write_failed', static::$DB->get_last_error() );
			}
			$guard_id = (int) $row['id'];
		} else {
			( new PurchaseEvent( 0, self::EVENT_TYPE, '', self::RETRY_PROVIDER, $key, metadata: $metadata ) )->save();
			$row = static::$DB->get_row( $query->build(), $query->get_bindings() );
			if ( ! $row || static::$DB->get_last_error() ) {
				throw new DatabaseException( 'deletion_guard_read_failed', static::$DB->get_last_error() ?: 'Retry guard not found.' );
			}
			$guard_id = (int) $row['id'];
		}

		if ( [] !== $case ) {
			( new PurchaseEvent( 0, self::CASE_EVENT, body: (string) $guard_id, metadata: $case ) )->save();
		}
	}

	/**
	 * Serialize creation and resolution, including pre-existing anonymous guards.
	 * Must be called inside a transaction.
	 */
	private static function lock_retry_guards() : void {
		$query = static::query()->select( 'id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', self::RETRY_PROVIDER )->where( 'provider_event_id', '=', self::MUTEX_KEY )
			->limit( 1 )->lock_for_update();
		$row = static::$DB->get_row( $query->build(), $query->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'deletion_guard_read_failed', static::$DB->get_last_error() );
		}
		if ( ! $row ) {
			( new PurchaseEvent( 0, 'retry_guard_mutex', '', self::RETRY_PROVIDER, self::MUTEX_KEY ) )->save();
		}
	}

	/**
	 * List one page of retry blocks and their retained reconciliation references.
	 *
	 * @return array{items:list<array<string,mixed>>,has_more:bool}
	 */
	public static function retry_guards( int $page = 1, int $limit = 25 ) : array {
		$page = max( 1, $page );
		$limit = max( 1, min( 100, $limit ) );
		$query = static::query()->select( 'id', 'metadata' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', self::RETRY_PROVIDER )->where( 'event_type', '=', self::EVENT_TYPE )
			->order_by( 'id', 'ASC' )->limit( $limit + 1 )->offset( ( $page - 1 ) * $limit );
		$rows = static::$DB->get_results( $query->build(), $query->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'deletion_guard_read_failed', static::$DB->get_last_error() );
		}
		$more = count( $rows ) > $limit;
		$rows = array_slice( $rows, 0, $limit );
		$cases = [];
		if ( [] !== $rows ) {
			$query = static::query()->select( 'body', 'metadata' )->from( TableName::PURCHASE_EVENTS->table() )
				->where( 'event_type', '=', self::CASE_EVENT )
				->where_in( 'body', array_map( static fn ( array $row ) : string => (string) $row['id'], $rows ) )
				->order_by( 'id', 'ASC' );
			foreach ( static::$DB->get_results( $query->build(), $query->get_bindings() ) as $case ) {
				$cases[ (int) $case['body'] ][] = json_decode( (string) $case['metadata'], true );
			}
			if ( static::$DB->get_last_error() ) {
				throw new DatabaseException( 'deletion_guard_read_failed', static::$DB->get_last_error() );
			}
		}
		$items = [];
		foreach ( $rows as $row ) {
			$metadata = json_decode( (string) ( $row['metadata'] ?? '' ), true );
			$items[] = [
				'id'      => (int) $row['id'],
				'version' => hash( 'sha256', (string) ( $row['metadata'] ?? '' ) ),
				'legacy'  => self::legacy_guard( $metadata ) || ! self::valid_cases( $cases[ (int) $row['id'] ] ?? [], (int) ( $metadata['tier_id'] ?? 0 ) ),
				'tier_id' => (int) ( $metadata['tier_id'] ?? 0 ),
				'kind'    => (string) ( $metadata['kind'] ?? '' ),
				'cases'   => array_map( static fn ( $case ) : array => is_array( $case ) ? $case : [], $cases[ (int) $row['id'] ] ?? [] ),
			];
		}
		return [ 'items' => $items, 'has_more' => $more ];
	}

	/**
	 * Clear exactly the reviewed guard, keeping provider replay guards intact.
	 */
	public static function reconcile_retry_guard( int $id, string $version, int $actor_id, string $evidence, bool $legacy_attested ) : void {
		$transaction_db = null;
		Purchase::transactional( static function ( Database $db ) use ( $id, $version, $actor_id, $evidence, $legacy_attested, &$transaction_db ) : void {
			$transaction_db = $db;
			if ( $db->get_last_error() ) {
				throw new DatabaseException( 'deletion_guard_write_failed', $db->get_last_error() );
			}
			self::lock_retry_guards();
			$query = static::query()->select( 'id', 'provider_event_id', 'metadata' )->from( TableName::PURCHASE_EVENTS->table() )
				->where( 'id', '=', $id )->where( 'provider_id', '=', self::RETRY_PROVIDER )
				->where( 'event_type', '=', self::EVENT_TYPE )->limit( 1 )->lock_for_update();
			$row = $db->get_row( $query->build(), $query->get_bindings() );
			if ( $db->get_last_error() ) {
				throw new DatabaseException( 'deletion_guard_read_failed', $db->get_last_error() );
			}
			if ( ! $row ) {
				throw new Exception( 'retry_guard_not_found', smliser__( 'This retry block no longer exists.' ), [ 'status' => 404 ] );
			}
			if ( ! hash_equals( hash( 'sha256', (string) ( $row['metadata'] ?? '' ) ), $version ) ) {
				throw new Exception( 'retry_guard_changed', smliser__( 'This retry block changed. Reload and verify every listed payment again.' ), [ 'status' => 409 ] );
			}
			$metadata = json_decode( (string) ( $row['metadata'] ?? '' ), true );
			$case_query = static::query()->select( 'metadata' )->from( TableName::PURCHASE_EVENTS->table() )
				->where( 'event_type', '=', self::CASE_EVENT )->where( 'body', '=', (string) $id );
			$case_rows = $db->get_results( $case_query->build(), $case_query->get_bindings() );
			if ( $db->get_last_error() ) {
				throw new DatabaseException( 'deletion_guard_read_failed', $db->get_last_error() );
			}
			$cases = array_map( static fn ( array $case ) => json_decode( (string) $case['metadata'], true ), $case_rows );
			$legacy = self::legacy_guard( $metadata ) || ! self::valid_cases( $cases, (int) ( $metadata['tier_id'] ?? 0 ) );
			if ( $legacy && ! $legacy_attested ) {
				throw new Exception( 'legacy_attestation_required', smliser__( 'Confirm that every potentially related deleted purchase has been reconciled.' ), [ 'status' => 400 ] );
			}
			( new PurchaseEvent( 0, 'retry_guard_cleared', author_id: $actor_id, body: $evidence, metadata: [
				'guard_id' => $id,
				'guard_key' => (string) $row['provider_event_id'],
				'legacy' => $legacy,
				'context' => $metadata,
			] ) )->save();
			$delete = static::query()->delete( TableName::PURCHASE_EVENTS->table() )
				->where( 'id', '=', $id )->where( 'provider_id', '=', self::RETRY_PROVIDER )
				->where( 'event_type', '=', self::EVENT_TYPE );
			if ( 1 !== $db->execute( $delete->build(), $delete->get_bindings() ) ) {
				throw new DatabaseException( 'deletion_guard_write_failed', $db->get_last_error() ?: 'Retry guard was not removed.' );
			}
		} );
		if ( $transaction_db?->get_last_error() ) {
			$error = $transaction_db->get_last_error();
			$transaction_db->rollback();
			throw new DatabaseException( 'deletion_guard_write_failed', $error );
		}
	}

	private static function legacy_guard( mixed $metadata ) : bool {
		return ! is_array( $metadata ) || false !== ( $metadata['legacy'] ?? null )
			|| (int) ( $metadata['tier_id'] ?? 0 ) <= 0
			|| 1 !== preg_match( '/^[a-f0-9]{32}$/', (string) ( $metadata['revision'] ?? '' ) )
			|| ! in_array( $metadata['kind'] ?? '', [ 'user', 'email', 'browser' ], true );
	}

	private static function valid_cases( array $cases, int $tier_id ) : bool {
		if ( [] === $cases ) {
			return false;
		}
		foreach ( $cases as $case ) {
			if ( ! is_array( $case ) || (int) ( $case['purchase_id'] ?? 0 ) <= 0
				|| (int) ( $case['tier_id'] ?? 0 ) !== $tier_id
				|| ! in_array( $case['method'] ?? '', [ 'manual', 'provider' ], true )
				|| ! isset( $case['status'], $case['provider'], $case['checkout'], $case['reference'], $case['payment_reference'], $case['checkout_references'] )
				|| ! is_array( $case['checkout_references'] )
				|| count( $case['checkout_references'] ) !== count( array_filter( $case['checkout_references'], 'is_string' ) ) ) {
				return false;
			}
		}
		return true;
	}

	private static function has_retry_guard( string $kind, int $tier_id, string $value ) : bool {
		if ( $tier_id <= 0 || '' === $value ) {
			return false;
		}

		$query = static::query()->select( 'id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', self::RETRY_PROVIDER )
			->where( 'provider_event_id', '=', self::key( 'retry-' . $kind, $tier_id . ':' . $value ) )
			->where( 'event_type', '=', self::EVENT_TYPE )->limit( 1 );
		$found = static::$DB->get_row( $query->build(), $query->get_bindings() );

		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'deletion_guard_read_failed', static::$DB->get_last_error() );
		}

		return (bool) $found;
	}

	public static function buyer_retry_blocked( int $tier_id, int $user_id, string $verified_email, string $browser_hash ) : bool {
		if ( $user_id > 0 ) {
			return self::has_retry_guard( 'user', $tier_id, (string) $user_id )
				|| ( '' !== $verified_email && self::has_retry_guard( 'email', $tier_id, strtolower( trim( $verified_email ) ) ) );
		}

		return self::has_retry_guard( 'browser', $tier_id, $browser_hash );
	}

	public static function record( string $provider, string $kind, string $value, int $license_id = 0 ) : void {
		if ( '' === $provider || '' === $value ) {
			return;
		}

		$key = self::key( $kind, $value );
		$query = static::query()->select( 'id', 'event_type', 'metadata' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', $provider )->where( 'provider_event_id', '=', $key )->limit( 1 );
		$existing = static::$DB->get_row( $query->build(), $query->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'deletion_guard_read_failed', static::$DB->get_last_error() );
		}
		if ( $existing ) {
			if ( self::EVENT_TYPE === $existing['event_type'] ) {
				$metadata = json_decode( (string) ( $existing['metadata'] ?? '' ), true );
				if ( $license_id > 0 && (int) ( $metadata['license_id'] ?? 0 ) > 0 && (int) $metadata['license_id'] !== $license_id ) {
					throw new DatabaseException( 'deletion_guard_exists', 'A provider reference is already linked to a different license.' );
				}

				return;
			}
			throw new DatabaseException( 'deletion_guard_exists', 'Purchase deletion guard already exists.' );
		}

		( new PurchaseEvent( 0, self::EVENT_TYPE, '', $provider, $key, metadata: $license_id > 0 ? [ 'license_id' => $license_id ] : [] ) )->save();
	}

	/**
	 * Resolve a retained lifecycle alias to the license that owned it before deletion.
	 */
	public static function license_id_for_reference( string $provider, string $reference ) : int {
		if ( '' === $provider || '' === $reference ) {
			return 0;
		}

		$query = static::query()->select( 'metadata' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', $provider )
			->where( 'provider_event_id', '=', self::key( 'reference', $reference ) )
			->where( 'event_type', '=', self::EVENT_TYPE )
			->limit( 1 );
		$metadata = static::$DB->get_var( $query->build(), $query->get_bindings() );

		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'deletion_guard_read_failed', static::$DB->get_last_error() );
		}

		$decoded = is_string( $metadata ) ? json_decode( $metadata, true ) : null;
		$license_id = is_array( $decoded ) ? (int) ( $decoded['license_id'] ?? 0 ) : 0;

		return max( 0, $license_id );
	}

	/**
	 * Fail closed on a previously deleted checkout, sale reference or event ID.
	 */
	public static function matches( string $provider, string $checkout, string $reference = '', string $event_id = '' ) : bool {
		foreach ( [ 'checkout' => $checkout, 'reference' => $reference, 'event' => $event_id ] as $kind => $value ) {
			if ( '' === $value ) {
				continue;
			}

			$query = static::query()->select( 'id' )->from( TableName::PURCHASE_EVENTS->table() )
				->where( 'provider_id', '=', $provider )
				->where( 'provider_event_id', '=', self::key( $kind, $value ) )
				->where( 'event_type', '=', self::EVENT_TYPE )
				->limit( 1 );
			if ( static::$DB->get_row( $query->build(), $query->get_bindings() ) ) {
				return true;
			}
			if ( ! empty( static::$DB->get_last_error() ) ) {
				throw new DatabaseException( 'deletion_guard_read_failed', static::$DB->get_last_error() );
			}
		}

		return false;
	}
}
