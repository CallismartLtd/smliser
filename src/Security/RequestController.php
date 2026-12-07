<?php
/**
 * Security request controller file.
 * 
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Security\RequestController
 */

namespace SmartLicenseServer\Security;

use InvalidArgumentException;
use SmartLicenseServer\Core\AvatarManager;
use SmartLicenseServer\Core\Collection;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\UploadedFile;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\FileSystem\FileSystemHelper;
use SmartLicenseServer\Security\Actors\ActorInterface;
use SmartLicenseServer\Security\Actors\OrganizationMember;
use SmartLicenseServer\Security\Actors\ServiceAccount;
use SmartLicenseServer\Security\Context\ContextServiceProvider;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\Security\OwnerSubjects\Organization;
use SmartLicenseServer\Security\OwnerSubjects\OwnerSubjectInterface;
use SmartLicenseServer\Utils\SanitizeAwareTrait;

use const PASSWORD_ARGON2ID;

use function is_smliser_error, sprintf, password_hash,
password_verify, in_array, is_string, method_exists, str_replace, ucwords, compact,
class_implements;

/**
 * This controller is used to CRUD requests for security entities.
 */
class RequestController {
	use SanitizeAwareTrait, SecurityAwareTrait;
	public function __construct(
		protected AvatarManager $avatar,
		
		protected AvatarManager $avatar_manager,
		Guard $guard,
	) {
		$this->guard = $guard;
	}

	/**
	 * Process request to create or update a security entity.
	 * 
	 * @param Request $request The request object.
	 * @return Response The response object.
	 */
	public function save_entity( Request $request ) : Response {
		try {

			$entity = $request->get( 'entity' );

			if ( ! $entity ) {
				throw new RequestException( 'required_param', smliser__( 'Please provide the security entity.' ) );
			}

			$class = ContextServiceProvider::get_entity_classname( $entity );

			if ( ! $class ) {
				throw new RequestException( 'required_param', smliser__( 'This provided security entity is not supported.' ), ['status' => 400] );
			}

			$id         = (int) $request->get( 'id', 0 );
			$ent_object = $id > 0 ? $class::get_by_id( $id ) : null;

			if ( ! $ent_object ) {
				$ent_object = new $class;
			}

			$self_method = "save_{$entity}";

			if ( ! method_exists( __CLASS__, $self_method ) ) {
				throw new RequestException( 'internal_server_error', sprintf( smliser__( 'Internal save method for "%s" does not exist.' ), $entity ), ['status' => 500] );
			}

			$result = self::$self_method( $ent_object, $request );

			if ( is_smliser_error( $result ) ) {
				throw $result;
			}

			$data = [
				'success' => true,
				'data'    => [
					'message'   => sprintf( smliser__( '%s saved successfully.' ), ucwords( str_replace( '_', ' ', $entity ) ) ),
					'entity_id' => $ent_object->get_id(),
					'entity'    => $entity
				]
			];

			if ( 'service_account' === $entity ) {
				$new_api_keys = $request->get( 'new_api_keys', null );

				if ( $new_api_keys ) {
					$data['data']['api_keys'] = $new_api_keys;
				}
			}

			return Response::json( $data );

		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Process result to delete a security entity.
	 * 
	 * @param Request $request
	 * @return Response
	 */
	public function delete_entity( Request $request ) : Response {
		try {
			$this->require_admin_area( 'admin.accounts' );

			$entity = $request->get( 'entity_type' );

			if ( ! $entity ) {
				throw new RequestException( 'required_param', smliser__( 'Please provide the security entity.' ), ['status' => 400] );
			}

			$class = ContextServiceProvider::get_entity_classname( $entity );

			if ( ! $class ) {
				throw new RequestException( 'invalid_param', smliser__( 'The provided security entity is not supported.' ), ['status' => 400] );
			}

			$permission_domain = match( strtolower( $entity ) ) {
				Owner::TYPE_INDIVIDUAL, 'user'      => 'user',
				Owner::TYPE_ORGANIZATION            => 'organization',
				'serviceaccount', 'service_account' => 'service_account',
				'owner'                             => 'owner',
				default                             => null
			};

			if ( ! $permission_domain ) {
				throw new RequestException( 'invalid_param', smliser__( 'Invalid or unsupported permission domain.' ), ['status' => 400] );
			}

			$cap = sprintf( 'security.%s.delete', $permission_domain );
			$this->check_permissions( $cap );

			$id          = (int) $request->get( 'id' );
			$ent_object  = $class::get_by_id( $id );
			$entity_name = ucwords( str_replace( '_', ' ', $permission_domain ) );

			if ( ! $ent_object ) {
				throw new RequestException( 'not_found', sprintf( smliser__( '%s does not exist in the database.' ), $entity_name ), ['status' => 404] );
			}

			$actor = $this->guard->principal()->get_actor();

			if ( $ent_object instanceof ActorInterface ) {
				$this->assert_may_manage( $ent_object );
			}

			if ( $ent_object instanceof User ) {
				// Not yourself, and never the last active system administrator.
				ContextServiceProvider::assert_can_delete_user( $ent_object, $actor );
			} elseif ( $ent_object->get_id() === $actor->get_id() && get_class( $ent_object ) === get_class( $actor ) ) {
				// A service account cannot delete itself either.
				throw new RequestException( 'precondition_failed', smliser__( 'You cannot delete your own active identity.' ), [ 'status' => 409 ] );
			}

			// Execution
			ContextServiceProvider::delete_entity( $ent_object );

			return Response::json( [
				'success' => true,
				'data'    => [
					'message'   => sprintf( smliser__( '%s deleted successfully.' ), $entity_name ),
					'entity_id' => $ent_object->get_id(),
					'entity'    => $entity
				]
			] );
		} catch ( Exception $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Regenerate or revoke a service account's API key.
	 *
	 * Request: `id` (service account ID) and `key_action` (`regenerate` or `revoke`).
	 * A regenerated key is returned once, in `data.api_keys`.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function service_account_api_key( Request $request ) : Response {
		try {
			$this->require_admin_area( 'admin.accounts', 'security.service_account.update' );

			$action = (string) $request->get( 'key_action', '' );

			if ( ! in_array( $action, [ 'regenerate', 'revoke' ], true ) ) {
				throw new RequestException( 'invalid_param', smliser__( 'Choose whether to regenerate or revoke the API key.' ), [ 'status' => 400 ] );
			}

			$sa_acc = ServiceAccount::get_by_id( $this->sanitize_int( $request->get( 'id', 0 ) ) );

			if ( null === $sa_acc ) {
				throw new RequestException( 'not_found', smliser__( 'Service account not found.' ), [ 'status' => 404 ] );
			}

			if ( 'revoke' === $action ) {
				$sa_acc->revoke_api_key();

				return Response::json( [
					'success' => true,
					'data'    => [
						'message'   => smliser__( 'The API key was revoked. Apps that use it can no longer sign in.' ),
						'entity_id' => $sa_acc->get_id(),
					],
				] );
			}

			return Response::json( [
				'success' => true,
				'data'    => [
					'message'   => smliser__( 'A new API key was generated. The old key no longer works.' ),
					'entity_id' => $sa_acc->get_id(),
					'api_keys'  => $sa_acc->regenerate_api_key(),
				],
			] );
		} catch ( Exception $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Save the user object.
	 * 
	 * @param User $user The user object.
	 * @param Request $request The request object.
	 * @return bool|RequestException
	 */
	protected function save_user( User $user, Request $request ) : bool|RequestException {
		try {
			$email = $request->get( 'email' );

			if ( empty( $email ) || ! is_email( $email ) ) {
				throw new RequestException( 'required_param', smliser__( 'Please provide a valid email address.' ), ['status' => 400] );
			}

			if ( ! $user->exists() && User::email_exists( $email ) ) {

				throw new RequestException( 'email_exists' );

			} elseif ( $user->exists() && $user->get_email() !== $email ) {

				$email_owner = User::get_by_email( $email );

				if ( $email_owner && $user->get_id() !== $email_owner->get_id() ) {
					throw new RequestException( 'email_exists' );
				}

			}

			if ( ! $user->exists() ) {
				$this->check_permissions( 'security.user.create' );
			} else {
				$this->check_permissions( 'security.user.update' );
				$this->assert_may_manage( $user );
			}

			// Before anything is saved, so a refused role leaves no account behind.
			$this->assert_may_grant_requested( $request );

			$display_name = $request->get( 'display_name' );
			$status       = $request->get( 'status' );

			if ( ! in_array( $status, User::get_allowed_statuses(), true ) ) {
				throw new RequestException( 'invalid_user_status', smliser__( 'The status provided is not allowed.' ), ['status' => 400] );
			}

			// Before anything is written: the edit must not lock administrators out.
			$role_slug = (string) $request->get( 'role_slug', '' );

			ContextServiceProvider::assert_can_change_user_access(
				$user,
				$this->guard->get_principal()?->get_actor(),
				'' !== $role_slug ? $role_slug : (string) ContextServiceProvider::get_principal_role( $user )?->get_slug(),
				(string) $status
			);
			
			// Empty, or absent when the form leaves them out: the password is not changed.
			$password_1 = (string) $request->get( 'password_1', '' );
			$password_2 = (string) $request->get( 'password_2', '' );

			if ( $password_1 !== $password_2 ) {
				throw new RequestException( 'password_mismatch', smliser__( 'Password mismatch, please check and try again.' ), ['status' => 400] );
			}

			if ( strlen( $password_1 ) > 128 ) {
				throw new RequestException( 'password_too_long', smliser__( 'Password exceeds maximum length.' ), ['status' => 400] );
			}

			if ( ! $user->exists() && ( empty( $password_1 ) || empty( $password_2 ) ) ) {

				throw new RequestException( 'required_param', smliser__( 'Please provide new user passwords.' ), ['status' => 400] );

			}

			if ( ! empty( $password_1 ) ) {
				$password_hash = password_hash( $password_1, PASSWORD_ARGON2ID );

				if ( $user->exists() && password_verify( $password_1, $user->get_password_hash() ) ) {
					throw new RequestException( 'same_password', smliser__( 'Cannot reuse old password, please use new ones.' ), ['status' => 409] );
				}

				$user->set_password_hash( $password_hash );
			}

			$uid = $user->exists() ? $user->get_unique_identifier() :  null;

			$user->set_email( $email )
				->set_display_name( $display_name )
				->set_status( $status );
			
			// Checked before anything is saved, so a refused image changes nothing.
			$avatar_file = $this->submitted_avatar( $request );

			if ( ! $user->save() ) {
				throw new RequestException( 'database_error', smliser__( 'Unable to save user' ), ['status' => 500] );
			}
			
			// User email change affects their hashed avatar.
			if ( $uid && $uid !== $user->get_unique_identifier() ) {

				$this->avatar->rename( $user->get_type(), $uid, $user->get_unique_identifier() );
			}

			if ( null !== $avatar_file ) {
				$this->avatar->store( $avatar_file, $user->get_type(), $user->get_unique_identifier() );
			}

			self::save_role( $user, $request );

			return true;
		} catch ( InvalidArgumentException $e ) {

			return new RequestException(
				'invalid_argument',
				$e->getMessage(),
				[ 'status' => 400 ]
			);

		} catch ( RequestException $e ) {

			return $e;

		} catch ( Exception $e ) {
			$data = $e->get_error_data();

			return new RequestException(
				$e->get_error_code(),
				$e->get_error_message(),
				[ 'status' => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500 ]
			);
		}
	}

	/**
	 * Save service account object.
	 * 
	 * @param ServiceAccount $sa_acc The service account object.
	 * @param Request $request The request object.
	 * @return bool|RequestException
	 */
	protected function save_service_account( ServiceAccount $sa_acc, Request $request ) : bool|RequestException {
		try {
			$display_name = $request->get( 'display_name' );

			if ( empty( $display_name ) || ! is_string( $display_name ) ) {
				throw new RequestException( 'required_param', smliser__( 'Please provide a valid service account display name.' ), ['status' => 400] );
			}

			$status = $request->get( 'status' );

			if ( ! in_array( $status, ServiceAccount::get_allowed_statuses(), true ) ) {
				throw new RequestException( 'invalid_service_account_status', smliser__( 'The status provided is not allowed.' ), ['status' => 400] );
			}

			$owner_id = $this->sanitize_int( $request->get( 'owner_id', 0 ) );
			$owner    = Owner::get_by_id( $owner_id );
			
			if ( ! $owner || ! $owner->exists() ) {
				throw new RequestException( 'owner_not_found', smliser__( 'The resource owner for this service account was not found.' ), ['status' => 400] );
			}

			$subject = ContextServiceProvider::get_owner_subject( $owner );

			if ( $request->isEmpty( 'role_slug' ) ) {
				throw new RequestException( 'required_param', smliser__( 'Please select a role for this service account' ), [ 'status' => 400 ] );
			}

			if ( $sa_acc->exists() ) {
				$this->assert_may_manage( $sa_acc );
			}

			// Before anything is saved, so a refused role leaves no account behind.
			$this->assert_may_grant_requested( $request );

			$uid = $sa_acc->exists() ? $sa_acc->get_unique_identifier() : null;

			$description = $request->get( 'description', '' );
			$sa_acc->set_display_name( $display_name )
				->set_status( $status )
				->set_owner_id( $owner->get_id() )
				->set_description( $description );
			
			$account_exists = $sa_acc->exists();

			if ( $account_exists ) {
				$this->check_permissions( 'security.service_account.update' );
			} else {
				$this->check_permissions( 'security.service_account.create' );
			}

			// Checked before anything is saved, so a refused image changes nothing.
			$avatar_file = $this->submitted_avatar( $request );
			$app_ids     = $request->hasValue( 'app_scope_submitted' ) ? $this->submitted_app_scope( $request, $owner ) : null;

			if ( ! $sa_acc->save() ) {
				throw new RequestException( 'database_error', smliser__( 'Unable to save service account' ), ['status' => 500] );
			}

			if ( null !== $app_ids && $app_ids !== $sa_acc->get_app_ids() && ! $sa_acc->set_app_ids( $app_ids )->save_app_ids() ) {
				throw new RequestException( 'database_error', smliser__( 'Unable to save the apps of the service account.' ), [ 'status' => 500 ] );
			}

			// Unique ID change affects their hashed avatar.
			if ( $uid && $uid !== $sa_acc->get_unique_identifier() ) {

				$this->avatar->rename( $sa_acc->get_type(), $uid, $sa_acc->get_unique_identifier() );
			}

			if ( null !== $avatar_file ) {
				$this->avatar->store( $avatar_file, $sa_acc->get_type(), $sa_acc->get_unique_identifier() );
			}

			$request->set( 'subject', $subject );

			if ( ! $account_exists ) {
				$request->set( 'new_api_keys', $sa_acc->get_new_api_key_data() );
			}

			self::save_role( $sa_acc, $request );
			
			return true;
		} catch ( InvalidArgumentException $e ) {

			return new RequestException(
				'invalid_argument',
				$e->getMessage(),
				[ 'status' => 400 ]
			);

		} catch ( RequestException $e ) {

			return $e;

		} catch ( Exception $e ) {

			return new RequestException(
				$e->get_error_code(),
				$e->get_error_message(),
				[ 'status' => 500 ]
			);
		}
	}

	/**
	 * The app IDs a service account form limits the key to.
	 *
	 * Every ID must name an app of the account's owner.
	 *
	 * @param Request $request
	 * @param Owner   $owner The service account's owner.
	 * @return int[] Sorted app IDs; empty for no limit.
	 * @throws RequestException 400 for an app the owner does not hold.
	 */
	protected function submitted_app_scope( Request $request, Owner $owner ) : array {
		$submitted = $request->get( 'app_ids', [] );
		$submitted = is_array( $submitted ) ? $submitted : [ $submitted ];
		$owned     = [];

		foreach ( HostedApplicationService::get_apps_for_owner( $owner->get_id(), [ 'status' => '', 'limit' => 1000 ] )['items'] ?? [] as $app ) {
			$owned[ $app->get_id() ] = true;
		}

		$app_ids = [];

		foreach ( $submitted as $app_id ) {
			$app_id = $this->sanitize_int( $app_id );

			if ( ! isset( $owned[ $app_id ] ) ) {
				throw new RequestException( 'invalid_input', smliser__( 'A service account can only be limited to apps of its owner.' ), [ 'status' => 400 ] );
			}

			$app_ids[ $app_id ] = $app_id;
		}

		$app_ids = array_values( $app_ids );
		sort( $app_ids );

		return $app_ids;
	}

	/**
	 * Save organization object.
	 * 
	 * @param Organization $organization The organization object.
	 * @param Request $request The request object.
	 * @return bool|RequestException
	 */
	protected function save_organization( Organization $organization, Request $request ) : bool|RequestException {
		try {
			$display_name = $request->get( 'display_name' );

			if ( empty( $display_name ) || ! is_string( $display_name ) ) {
				throw new RequestException( 'required_param', smliser__( 'Please provide a valid organization name.' ), ['status' => 400] );
			}

			$status = $request->get( 'status' );

			if ( ! in_array( $status, Organization::get_allowed_statuses(), true ) ) {
				throw new RequestException( 'invalid_organization_status', smliser__( 'The status provided is not allowed.' ), ['status' => 400] );
			}

			$uid = $organization ? $organization->get_unique_identifier() : null;

			if ( ! $organization->exists() ) {
				$this->check_permissions( 'security.organization.create' );
				if ( $request->isEmpty( 'slug' ) ) {
					$request->set( 'slug', strtolower( str_replace( [' ', '-'], ['_', '_'], $display_name ) ) );
				}

				$organization->set_slug( $request->get( 'slug' ) );
			} else {
				$this->check_permissions( 'security.organization.update' );
			}

			$organization->set_display_name( $display_name )->set_status( $status );
			
			// Checked before anything is saved, so a refused image changes nothing.
			$avatar_file = $this->submitted_avatar( $request );

			if ( ! $organization->save() ) {
				throw new RequestException( 'database_error', smliser__( 'Unable to save organization' ), ['status' => 500] );
			}

			// Slug change affects their hashed avatar.
			if ( $uid && $uid !== $organization->get_unique_identifier() ) {

				$this->avatar->rename( $organization->get_type(), $uid, $organization->get_unique_identifier() );
			}

			if ( null !== $avatar_file ) {
				$this->avatar->store( $avatar_file, $organization->get_type(), $organization->get_unique_identifier() );
			}

			return true;
		} catch ( InvalidArgumentException $e ) {

			return new RequestException(
				'invalid_argument',
				$e->getMessage(),
				[ 'status' => 400 ]
			);

		} catch ( RequestException $e ) {

			return $e;

		} catch ( Exception $e ) {

			return new RequestException(
				$e->get_error_code(),
				$e->get_error_message(),
				[ 'status' => 500 ]
			);
		}
	}

	/**
	 * The avatar uploaded with an entity form, validated, or null when none
	 * was chosen.
	 *
	 * @param Request $request
	 * @return UploadedFile|null
	 * @throws RequestException When an avatar was sent but is not acceptable.
	 */
	private function submitted_avatar( Request $request ) : ?UploadedFile {
		$file = $request->get_file( AvatarManager::UPLOAD_FIELD );

		if ( null === $file || ! $file->exists() || \UPLOAD_ERR_NO_FILE === $file->get_error_code() ) {
			return null;
		}

		$problem = $this->avatar->validate( $file );

		if ( null !== $problem ) {
			throw $problem;
		}

		return $file;
	}

	/**
	 * Save organization member
	 * 
	 * @param Request $request
	 */
	public function save_organization_member( Request $request ) : Response {
		try {
			$role_slug = (string) $request->get( 'role_slug' );
			$role      = Role::get_by_slug( $role_slug );

			if ( ! $role ) {
				throw new RequestException( 'bad_request', smliser__( 'Member must have a valid role.' ), ['status' => 400] );
			}

			$status = (string) $request->get( 'status' );

			if ( ! $status || ! in_array( $status, OrganizationMember::get_allowed_statuses(), true ) ) {
				throw new RequestException(
					'bad_request',
					sprintf( smliser__( 'The member status must be one of %s' ), \implode( ',', OrganizationMember::get_allowed_statuses() ) ),
					['status' => 400]
				);
			}

			$org_id       = $this->sanitize_int( $request->get( 'organization_id' ) );
			$organization = Organization::get_by_id( $org_id );

			if ( ! $organization ) {
				throw new RequestException( 'bad_request', smliser__( 'The member must belong to an existing organization.' ), ['status' => 400] );
			}

			$member_id = $this->sanitize_int( $request->get( 'member_id' ) );
			
			$user = User::get_by_id( $member_id );

			if ( ! $user ) {
				throw new RequestException( 'bad_request', smliser__( 'The member subject must be an existing user.' ), ['status' => 400] );
			}
		   
			$id = $this->sanitize_int( $request->get( 'id' ) );
			
			$member = $organization->get_members()->get( $id );

			if ( ! $member ) {
				$this->check_permissions( 'security.organization.add_members' );
				
				$member = OrganizationMember::from_array(
					[
						'id'        => 0,
						'member_id' => $user->get_id(),
						'status'    => $status
					]
				);

				$member->set_role( $role );

				$organization->get_members()->add( $member );
			} else {
				$this->check_permissions( 'security.organization.update_members' );
				$member->set_status( $status );
			}

			ContextServiceProvider::save_organization_member( $member, $organization, $role );

			return Response::json( [
				'success' => true,
				'data'    => [
					'message' => smliser__( 'Member saved successfully.' ),
					'member'  => [
						'id'           => $member->get_id(),
						'display_name' => $member->get_display_name(),
						'status'       => $member->get_status(),
						'type'         => $member->get_type(),
						'created_at'   => \smliser_format_datetime( $member->get_created_at() ?? time() ),
						'updated_at'   => \smliser_format_datetime( $member->get_updated_at() ?? time() ),
					],
					'entity' => Owner::TYPE_ORGANIZATION
				]
			] );

		} catch ( InvalidArgumentException $e ) {
			$error = new RequestException(
				'invalid_argument',
				$e->getMessage(),
				[ 'status' => 400 ]
			);

		} catch ( RequestException $e ) {
			// Before Exception, which it extends: keeps its own status (e.g. 400).
			$error = $e;

		} catch ( Exception $e ) {

			$error = new RequestException(
				$e->get_error_code(),
				$e->get_error_message(),
				[ 'status' => 500 ]
			);
		}

		return Response::error( $error )
			->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
	}

	/**
	 * Save the owner object.
	 *
	 * @param Owner   $owner   The Owner object.
	 * @param Request $request The request object.
	 * @return bool|RequestException
	 */
	protected function save_owner( Owner $owner, Request $request ) : bool|RequestException {

		$subject_id = $this->sanitize_int( $request->get( 'subject_id' ) );

		// Subject ID must exist.
		if ( empty( $subject_id ) ) {
			return new RequestException(
				'required_param',
				smliser__( 'Please provide a valid subject_id.' ),
				[ 'status' => 400 ]
			);
		}

		$owner_type          = $request->get( 'owner_type' );
		$is_valid_owner_type = in_array( $owner_type, Owner::get_allowed_owner_types(), true );

		// Owner type must be valid.
		if ( empty( $owner_type ) || ! is_string( $owner_type ) || ! $is_valid_owner_type ) {
			return new RequestException(
				'required_param',
				smliser__( 'Please provide a valid resource owner type.' ),
				[ 'status' => 400 ]
			);
		}

		$subject_class = ContextServiceProvider::get_entity_classname( $owner_type );
		/** @var OwnerSubjectInterface|null $principal */
		$subject = $subject_class ? $subject_class::get_by_id( $subject_id ) : null;

		// Owner subject entity must be valid and exists.
		if ( ! $subject || ! in_array( OwnerSubjectInterface::class, (array) class_implements( $subject ), true ) ) {
			return new RequestException( 'resource_owner_not_found' );
		}

		$owner_name = $request->get( 'name' );

		if ( empty( $owner_name ) || ! is_string( $owner_name ) ) {
			return new RequestException(
				'required_param',
				smliser__( 'Please provide a valid resource owner name.' ),
				[ 'status' => 400 ]
			);
		}

		$status = $request->get( 'status' );

		if ( ! in_array( $status, Owner::get_allowed_statuses(), true ) ) {
			return new RequestException(
				'required_param',
				smliser__( 'The status provided is not allowed.' ),
				[ 'status' => 400 ]
			);
		}
		
		try {

			// Owner
			$owner->set_name( $owner_name )
				->set_subject_id( $subject_id )
				->set_status( $status )
				->set_type( $owner_type );

			if ( $owner->exists() ) {
				$this->check_permissions( 'security.owner.update' );
			} else {
				$this->check_permissions( 'security.owner.create' );
			}

			if ( ! $owner->save() ) {
				throw new RequestException(
					'owner_save_error',
					smliser__( 'Unable to save resource owner.' ),
					[ 'status' => 500 ]
				);
			}

			return true;

		} catch ( InvalidArgumentException $e ) {

			return new RequestException(
				'invalid_argument',
				$e->getMessage(),
				[ 'status' => 400 ]
			);

		} catch ( RequestException $e ) {

			return $e;

		} catch ( Exception $e ) {

			return new RequestException(
				$e->get_error_code(),
				$e->get_error_message(),
				[ 'status' => 500 ]
			);
		}
	}

	/**
	 * Save role to the database
	 *
	 * A new slug creates the role; an existing custom role takes the posted
	 * label and capabilities, for every actor that has it. A canonical role
	 * (DefaultRoles) is locked: it is only assigned, never changed, whatever
	 * is posted, as the role builder shows it.
	 *
	 * @param Request $request The request object.
	 * @param ActorInterface $actor The either User or ServiceAccount instance.
	 * @throws Exception
	 */
	protected function save_role( ActorInterface $actor, Request $request ) {
		$caps       = (array) $request->get( 'capabilities', [] );
		$role_slug  = $request->get( 'role_slug' );
		$role_label = $request->get( 'role_label' );
		$role       = Role::get_by_slug( $role_slug );

		/** @var OwnerSubjectInterface|null $subject */
		$subject = $request->get( 'subject', null );

		if ( ! $role ) {
			$this->check_permissions( 'security.role.create' );
			$role = ( new Role() )
				->set_slug( $role_slug );

		} else {
			$this->check_permissions( 'security.role.update' );
		}

		$this->assert_may_grant( $role, $caps );

		if ( ! $role->get_is_canonical() ) {
			$role->set_label( $role_label )
				->set_capabilities( $caps );

			if ( ! $role->save() ) {
				throw new RequestException(
					'role_save_error',
					smliser__( 'Unable to save role to the database.' ),
					[ 'status' => 500 ]
				);
			}
		} elseif ( ! $role->exists() ) {
			// A built-in role this installation has no row for yet: add the row,
			// never capabilities (they come from DefaultRoles).
			$role->set_label( DefaultRoles::exists( $role->get_slug() ) ? DefaultRoles::get( $role->get_slug() )['label'] : $role->get_slug() );

			if ( ! $role->save() ) {
				throw new RequestException(
					'role_save_error',
					smliser__( 'Unable to save role to the database.' ),
					[ 'status' => 500 ]
				);
			}
		}
		
		// Context binding.
		ContextServiceProvider::save_actor_role( $actor, $role, $subject );
	}

	/**
	 * Refuse to give platform administration rights unless the system administrator does.
	 *
	 * Platform administration is the system_admin role and every capability
	 * of the "admin" domain (DefaultRoles::PLATFORM_ROLES hold them). A
	 * security administrator manages accounts and roles, but cannot make
	 * anyone, themselves included, a platform administrator: not by
	 * assigning such a role, and not by building a custom role with such
	 * capabilities.
	 *
	 * @param Role     $role The role being assigned or saved.
	 * @param string[] $caps The capabilities posted for a custom role.
	 * @throws RequestException 403 when someone else tries.
	 */
	private function assert_may_grant( Role $role, array $caps ) : void {
		if ( $this->guard->get_principal()?->is( 'system_admin' ) ) {
			return;
		}

		$granted = $role->get_is_canonical() ? $role->get_capabilities() : array_map( 'strval', $caps );
		$platform = 'system_admin' === $role->get_slug()
			|| [] !== array_filter( $granted, static fn ( string $cap ) : bool => Principal::is_platform_capability( $cap ) );

		if ( $platform ) {
			throw new RequestException(
				'unauthorized_scope',
				smliser__( 'Only a system administrator can give platform administration rights.' ),
				[ 'status' => 403 ]
			);
		}
	}

	/**
	 * assert_may_grant() for the role a request asks to assign (role_slug,
	 * and capabilities for a new custom role).
	 *
	 * @param Request $request
	 * @throws RequestException 403 when the role gives platform administration rights.
	 */
	private function assert_may_grant_requested( Request $request ) : void {
		$slug = (string) $request->get( 'role_slug', '' );

		if ( '' === $slug ) {
			return;
		}

		$role = Role::get_by_slug( $slug ) ?? ( new Role() )->set_slug( $slug );

		$this->assert_may_grant( $role, (array) $request->get( 'capabilities', [] ) );
	}

	/**
	 * Refuse to change or delete a platform administrator unless the system administrator does.
	 *
	 * An account whose role holds platform administration rights (see
	 * assert_may_grant()) is the system administrator's to manage, so a
	 * security administrator cannot suspend, edit or delete one.
	 *
	 * @param ActorInterface $account The account being changed or deleted.
	 * @throws RequestException 403 when someone else tries.
	 */
	private function assert_may_manage( ActorInterface $account ) : void {
		if ( $this->guard->get_principal()?->is( 'system_admin' ) ) {
			return;
		}

		$role = ContextServiceProvider::get_principal_role( $account );

		if ( null === $role ) {
			return;
		}

		$platform = 'system_admin' === $role->get_slug()
			|| [] !== array_filter( $role->get_capabilities(), static fn ( string $cap ) : bool => Principal::is_platform_capability( $cap ) );

		if ( $platform ) {
			throw new RequestException(
				'unauthorized_scope',
				smliser__( 'Only a system administrator can change or delete a platform administrator.' ),
				[ 'status' => 403 ]
			);
		}
	}

	/**
	 * Search for users and organizations.
	 * 
	 * @param Request $request The request object.
	 * @return Response The response object.
	 */
	public function search_users_orgs( Request $request ) : Response {
		try {
			$this->require_admin_area( 'admin.accounts', 'security.user.view', 'security.organization.view', 'security.user.update', 'security.organization.update' );

			$search_term = $request->get( 'search' );

			if ( empty( $search_term ) ) {
				throw new RequestException( 'required_param', smliser__( 'Missing parameter "search".' ) );
			}

			$types  = (array) $request->get( 'types', Owner::get_allowed_owner_types() );
			$status = (string) $request->get( 'status', 'active' );

			$args = compact( 'search_term', 'types', 'status' );

			$results = ContextServiceProvider::search( $args );

			foreach( $results['items'] as $i => $item ) {
				$ent                  = $item->to_array();
				$ent['avatar']        = $this->avatar_manager->url( $item->get_unique_identifier(), $item->get_type() );
				$results['items'][$i] = $ent;

			}

			return Response::json( [
				'success'    => true,
				'items'      => $results['items'],
				'pagination' => $results['pagination'],
			] );

		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
		
	}

	/**
	 * Search for resource owners.
	 * 
	 * @param Request $request The request object.
	 * @return Response The response object.
	 */
	public function search_resource_owners( Request $request ) : Response {
		try {
			$this->require_admin_area( 'admin.accounts', 'security.owner.view', 'security.owner.update' );

			$search_term = $request->get( 'search' );

			if ( empty( $search_term ) ) {
				throw new RequestException( 'required_param', smliser__( 'Missing parameter "search".' ) );
			}

			$status = (string) $request->get( 'status', '' );

			$args = compact( 'search_term', 'status' );

			$results = ContextServiceProvider::search_owners( $args );
			$data    = Collection::make( $results['items'] )->map( 'smliser_value_to_array' );

			return Response::json( [
				'success'    => true,
				'items'      => $data->toArray(),
				'pagination' => $results['pagination'],
			] );

		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Delete/remove a member from an organization.
	 * 
	 * @param Request $request The request object.
	 * @return Response
	 */
	public function delete_org_member( Request $request ) : Response {
		try {
			$this->check_permissions( 'security.organization.remove_members' );

			$org_id    = $this->sanitize_int( $request->get( 'organization_id' ) );
			$member_id = $this->sanitize_int( $request->get( 'member_id' ) );

			$organization = Organization::get_by_id( $org_id );

			if ( ! $organization ) {
				throw new RequestException( 'error', smliser__( 'The provided organization does not exist.' ), ['status' => 400] );
			}

			if ( ! $organization->is_member( $member_id ) ) {
				throw new RequestException( 'error', smliser__( 'The provided member does not belong to this organization, try refreshing the current page.' ), ['status' => 400] );
			}

			$member = $organization->get_members()->get( $member_id );
			ContextServiceProvider::delete_organization_member( $member, $organization );

			return Response::json( [
				'success' => true,
				'data'    => [
					'message' => sprintf( smliser__( '%s has been successfully removed from %s.' ), $member->get_display_name(), $organization->get_display_name() )
				]
			] );
		} catch ( Exception $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}
}
