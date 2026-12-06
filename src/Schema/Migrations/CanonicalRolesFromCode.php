<?php
/**
 * Canonical roles from code migration class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Schema\Migrations
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Migrations;

use Callismart\DBPrism\Migrations\AbstractMigration;
use Callismart\DBPrism\Migrations\Contracts\ReversibleMigrationInterface;
use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Security\Permission\DefaultRoles;

/**
 * Canonical roles take their capabilities from code (DefaultRoles) from now
 * on; only custom roles keep theirs in the database.
 *
 * up():
 *  - removes the stored capabilities of every canonical role (its slug is a
 *    DefaultRoles role, or its row is marked canonical), so a stale copy can
 *    no longer be read anywhere;
 *  - marks DefaultRoles slugs canonical in the roles table;
 *  - adds a roles row for a DefaultRoles role the installation does not
 *    have yet, so it can be assigned.
 *
 * down() puts every removed capability row back exactly as it was and
 * removes the roles rows up() added, unless something was assigned them
 * since. Each change is recorded in MigrationSnapshotStore first, so an
 * interrupted up() resumes safely.
 */
final class CanonicalRolesFromCode extends AbstractMigration implements ReversibleMigrationInterface {

	public static function get_description() : string {
		return smliser__( 'Read the built-in roles\' capabilities from the application instead of the database' );
	}

	public function up() : void {
		$snapshots = new MigrationSnapshotStore( $this->database() );
		$defaults  = DefaultRoles::all();
		$roles     = $this->roles();
		$present   = array_column( $roles, 'slug' );

		// Built-in roles this installation does not have yet.
		foreach ( $defaults as $slug => $definition ) {
			if ( in_array( $slug, $present, true ) ) {
				continue;
			}

			$now = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s' );

			$snapshots->capture( self::class, 'role:' . $slug,
				[ 'kind' => 'role_absent', 'slug' => $slug ],
				[ 'kind' => 'role_added', 'slug' => $slug ]
			);

			if ( ! $this->database()->insert( TableName::ROLES->table(), [
				'slug'         => $slug,
				'label'        => $definition['label'],
				'is_canonical' => 1,
				'created_at'   => $now,
				'updated_at'   => $now,
			] ) ) {
				throw new \RuntimeException( sprintf( 'Could not add the built-in role "%s".', $slug ) );
			}
		}

		foreach ( $roles as $role ) {
			$slug      = (string) $role['slug'];
			$canonical = isset( $defaults[ $slug ] ) || (bool) (int) $role['is_canonical'];

			if ( ! $canonical ) {
				continue;
			}

			if ( isset( $defaults[ $slug ] ) && ! (int) $role['is_canonical'] ) {
				$snapshots->capture( self::class, 'flag:' . $slug,
					[ 'kind' => 'flag', 'role_id' => (int) $role['id'], 'is_canonical' => 0 ],
					[ 'kind' => 'flag', 'role_id' => (int) $role['id'], 'is_canonical' => 1 ]
				);

				$this->update_flag( (int) $role['id'], 1 );
			}

			foreach ( $this->capability_rows( (int) $role['id'] ) as $row ) {
				$snapshots->capture( self::class, 'caps:' . $row['id'],
					[ 'kind' => 'caps', 'id' => (int) $row['id'], 'role_id' => (int) $role['id'], 'slug' => $slug, 'capabilities' => (string) $row['capabilities'] ],
					[ 'kind' => 'caps_removed', 'id' => (int) $row['id'] ]
				);

				if ( false === $this->database()->delete( TableName::ROLE_CAPS->table(), [ 'id' => (int) $row['id'] ] ) ) {
					throw new \RuntimeException( sprintf( 'Could not remove the stored capabilities of the built-in role "%s".', $slug ) );
				}
			}
		}

		$snapshots->complete( self::class );
	}

	public function down() : void {
		$snapshots = new MigrationSnapshotStore( $this->database() );

		foreach ( $snapshots->rows( self::class ) as $snapshot ) {
			$before = $snapshot['before'];

			switch ( $before['kind'] ?? '' ) {
				case 'caps':
					if ( [] !== $this->capability_rows( (int) $before['role_id'] ) ) {
						break;
					}

					if ( ! $this->database()->insert( TableName::ROLE_CAPS->table(), [
						'id'           => (int) $before['id'],
						'role_id'      => (int) $before['role_id'],
						'capabilities' => (string) $before['capabilities'],
					] ) ) {
						throw new \RuntimeException( sprintf( 'Could not restore the capabilities of the role "%s".', (string) ( $before['slug'] ?? $before['role_id'] ) ) );
					}
					break;

				case 'flag':
					$this->update_flag( (int) $before['role_id'], (int) $before['is_canonical'] );
					break;

				case 'role_absent':
					$this->remove_added_role( (string) $before['slug'] );
					break;
			}
		}

		$snapshots->clear( self::class );
	}

	/**
	 * Every stored role.
	 *
	 * @return list<array{id: int|string, slug: string, is_canonical: int|string|bool|null}>
	 */
	private function roles() : array {
		$sql = $this->query()->select( 'id', 'slug', 'is_canonical' )->from( TableName::ROLES->table() );

		return array_values( $this->database()->get_results( $sql->build(), $sql->get_bindings() ) ?: [] );
	}

	/**
	 * The stored capability rows of a role.
	 *
	 * @param int $role_id
	 * @return list<array{id: int|string, capabilities: string|null}>
	 */
	private function capability_rows( int $role_id ) : array {
		$sql = $this->query()->select( 'id', 'capabilities' )->from( TableName::ROLE_CAPS->table() )->where( 'role_id', '=', $role_id );

		return array_values( $this->database()->get_results( $sql->build(), $sql->get_bindings() ) ?: [] );
	}

	/**
	 * @param int $role_id
	 * @param int $flag
	 * @return void
	 */
	private function update_flag( int $role_id, int $flag ) : void {
		if ( false === $this->database()->update( TableName::ROLES->table(), [ 'is_canonical' => $flag ], [ 'id' => $role_id ] ) ) {
			throw new \RuntimeException( sprintf( 'Could not update role %d.', $role_id ) );
		}
	}

	/**
	 * Remove a role up() added, unless it has been assigned since.
	 *
	 * @param string $slug
	 * @return void
	 */
	private function remove_added_role( string $slug ) : void {
		$sql = $this->query()->select( 'id' )->from( TableName::ROLES->table() )->where( 'slug', '=', $slug )->limit( 1 );
		$id  = (int) $this->database()->get_var( $sql->build(), $sql->get_bindings() );

		if ( $id < 1 ) {
			return;
		}

		$used = $this->query()->select( 'id' )->from( TableName::PRINCIPAL_ROLES->table() )->where( 'role_id', '=', $id )->limit( 1 );

		if ( $this->database()->get_var( $used->build(), $used->get_bindings() ) ) {
			return;
		}

		$this->database()->delete( TableName::ROLES->table(), [ 'id' => $id ] );
	}
}
