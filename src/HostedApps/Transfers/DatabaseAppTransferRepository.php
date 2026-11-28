<?php
/**
 * Database app transfer repository class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Transfers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Transfers;

use Callismart\DBPrism\Database;
use DateTimeImmutable;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\ContextServiceProvider;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\OwnerSubjects\Organization;
use SmartLicenseServer\Security\Permission\Role;

/**
 * App transfers in the app_transfers table (AppTransfersSchema), and the
 * existing models and services for what an accepted offer changes.
 */
final class DatabaseAppTransferRepository implements AppTransferRepository {

	/**
	 * Date format of the table's DATETIME columns (UTC).
	 */
	private const DATE_FORMAT = 'Y-m-d H:i:s';

	/**
	 * @param Database $db
	 */
	public function __construct( private Database $db ) {}

	public function transaction( callable $callback ) : mixed {
		return $this->db->transactional( static fn () : mixed => $callback() );
	}

	/*
	|-----------
	| Transfers
	|-----------
	*/

	public function insert( AppTransfer $transfer ) : ?AppTransfer {
		$data = [
			'app_type'       => $transfer->app_type,
			'app_id'         => $transfer->app_id,
			'pending_app_id' => $transfer->app_id,
			'from_owner_id'  => $transfer->from_owner_id,
			'to_type'        => $transfer->to_type,
			'to_subject_id'  => $transfer->to_subject_id,
			'requested_by'   => $transfer->requested_by,
			'token_hash'     => $transfer->token_hash,
			'status'         => AppTransfer::STATUS_PENDING,
			'created_at'     => $transfer->created_at->format( self::DATE_FORMAT ),
			'expires_at'     => $transfer->expires_at->format( self::DATE_FORMAT ),
		];

		try {
			$id = $this->db->insert( $this->table(), $data );
		} catch ( \Throwable $e ) {
			// The unique pending_app_id refused it: another offer got in first.
			if ( null !== $this->pending_for_app( $transfer->app_id ) ) {
				return null;
			}

			throw $e;
		}

		if ( false === $id || (int) $id < 1 ) {
			if ( null !== $this->pending_for_app( $transfer->app_id ) ) {
				return null;
			}

			throw new DatabaseException( 'insert_failed', (string) $this->db->get_last_error() );
		}

		return $transfer->with_id( (int) $id );
	}

	public function find( int $id ) : ?AppTransfer {
		return $id > 0 ? $this->first( $this->select()->where( 'id', '=', $id ) ) : null;
	}

	public function find_by_token_hash( string $token_hash ) : ?AppTransfer {
		return '' !== $token_hash ? $this->first( $this->select()->where( 'token_hash', '=', $token_hash ) ) : null;
	}

	public function pending_for_app( int $app_id ) : ?AppTransfer {
		return $app_id > 0 ? $this->first( $this->select()->where( 'pending_app_id', '=', $app_id ) ) : null;
	}

	public function pending_to( string $to_type, int $to_subject_id ) : array {
		return $this->all(
			$this->select()
				->where( 'to_type', '=', $to_type )
				->where( 'to_subject_id', '=', $to_subject_id )
				->where( 'status', '=', AppTransfer::STATUS_PENDING )
				->order_by( 'id', 'DESC' )
				->limit( 100 )
		);
	}

	public function pending_from( int $owner_id ) : array {
		return $this->all(
			$this->select()
				->where( 'from_owner_id', '=', $owner_id )
				->where( 'status', '=', AppTransfer::STATUS_PENDING )
				->order_by( 'id', 'DESC' )
				->limit( 100 )
		);
	}

	public function overdue( DateTimeImmutable $now, int $limit ) : array {
		return $this->all(
			$this->select()
				->where( 'status', '=', AppTransfer::STATUS_PENDING )
				->where( 'expires_at', '<=', $now->format( self::DATE_FORMAT ) )
				->order_by( 'expires_at', 'ASC' )
				->limit( max( 1, $limit ) )
		);
	}

	public function resolve( AppTransfer $transfer, string $status, int $by, DateTimeImmutable $at ) : ?AppTransfer {
		if ( AppTransfer::STATUS_PENDING === $status || ! in_array( $status, AppTransfer::STATUSES, true ) ) {
			return null;
		}

		$affected = $this->db->update(
			$this->table(),
			[
				'status'         => $status,
				'pending_app_id' => null,
				'resolved_by'    => $by > 0 ? $by : null,
				'resolved_at'    => $at->format( self::DATE_FORMAT ),
			],
			[ 'id' => $transfer->id, 'status' => AppTransfer::STATUS_PENDING ]
		);

		if ( false === $affected ) {
			throw new DatabaseException( 'update_failed', (string) $this->db->get_last_error() );
		}

		return 1 === (int) $affected ? $transfer->with_outcome( $status, $by, $at ) : null;
	}

	/*
	|----------------------------------------
	| Apps, owners and roles the offers touch
	|----------------------------------------
	*/

	public function app( string $type, int $id ) : ?AbstractHostedApp {
		$app = $id > 0 ? HostedApplicationService::get_app_by_id( $type, $id ) : null;

		return $app instanceof AbstractHostedApp && $app->exists() ? $app : null;
	}

	/**
	 * {@inheritdoc}
	 *
	 * HostingController::save_app() changes an owner the same way: the
	 * app's owner_id, then a save. Everything else of the app (its files,
	 * monetization, pricing and licenses) is keyed by the app, so it goes
	 * with it and licenses already issued stay valid.
	 */
	public function move_app( AbstractHostedApp $app, int $owner_id ) : void {
		$app->set_owner_id( $owner_id );

		$result = $app->save();

		if ( $result instanceof Exception ) {
			throw $result;
		}

		if ( true !== $result ) {
			throw new DatabaseException( 'save_failed', smliser__( 'The app could not be saved.' ) );
		}
	}

	public function owner( int $id ) : ?Owner {
		$owner = $id > 0 ? Owner::get_by_id( $id ) : null;

		return $owner && $owner->exists() ? $owner : null;
	}

	public function ensure_owner( string $to_type, int $to_subject_id ) : Owner {
		$subject = match ( $to_type ) {
			Owner::TYPE_INDIVIDUAL   => User::get_by_id( $to_subject_id ),
			Owner::TYPE_ORGANIZATION => Organization::get_by_id( $to_subject_id ),
			default                  => null,
		};

		if ( null === $subject ) {
			throw new DatabaseException( 'recipient_missing', smliser__( 'The recipient of this transfer no longer exists.' ) );
		}

		return ContextServiceProvider::ensure_owner( $subject );
	}

	public function user( int $id ) : ?User {
		return $id > 0 ? User::get_by_id( $id ) : null;
	}

	public function user_by_email( string $email ) : ?User {
		return '' !== $email ? User::get_by_email( $email ) : null;
	}

	public function organization( int $id ) : ?Organization {
		return $id > 0 ? Organization::get_by_id( $id ) : null;
	}

	public function organization_by_slug( string $slug ) : ?Organization {
		return '' !== $slug ? Organization::get_by_slug( $slug ) : null;
	}

	public function personal_role( User $user ) : ?Role {
		return ContextServiceProvider::get_principal_role( $user );
	}

	public function set_personal_role( User $user, string $role_slug ) : void {
		$role = Role::get_by_slug( $role_slug );

		if ( ! $role || ! $role->exists() ) {
			throw new DatabaseException( 'role_missing', sprintf( 'The role "%s" does not exist.', $role_slug ) );
		}

		ContextServiceProvider::save_actor_role( $user, $role );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * @return string
	 */
	private function table() : string {
		return TableName::APP_TRANSFERS->table();
	}

	/**
	 * @return mixed A selection of the table
	 */
	private function select() : mixed {
		return \smliserQueryBuilder( $this->db->get_driver() )->select()->from( $this->table() );
	}

	/**
	 * @param mixed $query A selection.
	 * @return AppTransfer|null
	 */
	private function first( mixed $query ) : ?AppTransfer {
		$query->limit( 1 );
		$row = $this->db->get_row( $query->build(), $query->get_bindings() );

		return is_array( $row ) ? AppTransfer::from_row( $row ) : null;
	}

	/**
	 * @param mixed $query A selection.
	 * @return list<AppTransfer>
	 */
	private function all( mixed $query ) : array {
		$rows = $this->db->get_results( $query->build(), $query->get_bindings() );

		return array_values( array_map( [ AppTransfer::class, 'from_row' ], is_array( $rows ) ? $rows : [] ) );
	}
}
