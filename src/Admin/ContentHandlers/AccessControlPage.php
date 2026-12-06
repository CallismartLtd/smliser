<?php
/**
 * Admin bulk message page router class file
 * 
 * @author Callistus Nwachukwu
 * @package Smliser\class
 */

namespace SmartLicenseServer\Admin\ContentHandlers;

use SmartLicenseServer\Admin\Contracts\AdminPageInterface;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\AvatarManager;
use SmartLicenseServer\Core\Collection;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\Security\Actors\ServiceAccount;
use SmartLicenseServer\Security\Context\ContextServiceProvider;
use SmartLicenseServer\Security\OwnerSubjects\Organization;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Templates\TemplateLocator;
use SmartLicenseServer\Utils\Format;

use function array_unshift, sprintf, smliser_json_encode_attr, compact;

/**
 * The admin bulk message page class
 */
class AccessControlPage implements AdminPageInterface {
	public function __construct(
		protected TemplateLocator $locator,
		protected URLManager $urlmanager,
		protected AssetsManager $assets_manager,
		protected AvatarManager $avatar
	) {
		$this->register_assets();
	}

	protected function register_assets() : void {
		$rb_asset = 'role-builder';

		$this->assets_manager->set_script_category( $rb_asset, AssetsManager::CATEGORY_ADMIN_DASHBOARD );
		$this->assets_manager->set_style_category( $rb_asset, AssetsManager::CATEGORY_ADMIN_DASHBOARD );
	}

	/**
	 * Section router.
	 * 
	 * @return bool
	 */
	private function sub_router( Request $request ) : bool {
		$submenu = $request->get( 'tab' ) ?? $request->route_param( 'tab' );
		$section = $request->get( 'section' );

		$routes = [
			'users' => [
				'add-new' => [$this, 'users_form_page'],
				'edit'    => [$this, 'users_form_page'],
			],
			'organizations' => [
				'add-new'        => [$this, 'organizations_form_page'],
				'edit'           => [$this, 'organizations_form_page'],
				'add-new-member' => [$this, 'organizations_members_form_page'],
				'edit-member'    => [$this, 'organizations_members_form_page'],
			],
			'owners' => [
				'add-new' => [$this, 'owners_form_page'],
				'edit'    => [$this, 'owners_form_page'],
			],
			'service-accounts' => [
				'add-new' => [$this, 'service_accounts_form_page'],
				'edit'    => [$this, 'service_accounts_form_page'],
			],
		];

		if ( isset( $routes[ $submenu ][ $section ] ) ) {
			$handler = $routes[ $submenu ][ $section ];
			$handler( $request );
			return true;
		}

		return false;
	}

	/**
	 * Access control page dashbard callback.
	 * 
	 * @param Request $request
	 */
	public function dashboard( Request $request ) {
		$report   = ContextServiceProvider::get_accounts_summary_report();
		$statuses = [];

		foreach ( [ 'users' => User::class, 'service-accounts' => ServiceAccount::class, 'organizations' => Organization::class, 'owners' => Owner::class ] as $tab => $class ) {
			foreach ( $class::get_allowed_statuses() as $status ) {
				$statuses[ $tab ][ $status ] = (int) $class::count_status( $status );
			}
		}

		$keys     = ServiceAccount::count_key_health();
		$recent   = [
			'users'            => User::find_all( '', '', 1, 5 )['items'],
			'service_accounts' => ServiceAccount::find_all( '', '', 1, 5 )['items'],
		];
		$integrity = $report['integrity'] ?? [];
		$usage     = $report['usage']['service_accounts'] ?? [];
		$attention = $this->accounts_attention( $statuses, $keys, $integrity );

		$page_handler   = $this;
		$urlmanager     = $this->urlmanager;
		$avatar_manager = $this->avatar;
		$members        = (int) ( $report['summary']['organization_members'] ?? 0 );
		$vars           = compact( 'request', 'statuses', 'keys', 'recent', 'integrity', 'usage', 'attention',
			'members', 'urlmanager', 'page_handler', 'avatar_manager'
		);

		$this->locator->render( 'admin.contents.accounts.index', $vars );
	}

	/**
	 * What on the accounts overview needs an admin: each item says what is
	 * wrong and links to the accounts concerned.
	 *
	 * @param array<string, array<string, int>> $statuses Accounts per list tab and status.
	 * @param array{no_key: int, never_used: int, stale: int} $keys
	 * @param array<string, int|bool> $integrity Orphan counts from the accounts summary report.
	 * @return list<array{tone: string, icon: string, text: string, action: string, url: string}>
	 */
	public function accounts_attention( array $statuses, array $keys, array $integrity ) : array {
		$items = [];
		$url   = fn ( string $tab, array $query = [] ) : string => $this->urlmanager->admin_accounts_page_url( $tab, $query )->url();

		if ( $keys['no_key'] > 0 ) {
			$items[] = [
				'tone'   => 'warning',
				'icon'   => 'ti ti-key-off',
				/* translators: %s: number of service accounts. */
				'text'   => sprintf( smliser_n( '%s service account has no API key and cannot sign in.', '%s service accounts have no API key and cannot sign in.', $keys['no_key'] ), Format::number( $keys['no_key'] ) ),
				'action' => smliser__( 'Issue keys' ),
				'url'    => $url( 'service-accounts', [ 'key' => ServiceAccount::KEY_FILTER_NONE ] ),
			];
		}

		if ( $keys['stale'] > 0 ) {
			$items[] = [
				'tone'   => 'warning',
				'icon'   => 'ti ti-clock-pause',
				/* translators: 1: number of service accounts, 2: number of days. */
				'text'   => sprintf( smliser_n( '%1$s service account key was not used for %2$d days. Revoke it if it is no longer needed.', '%1$s service account keys were not used for %2$d days. Revoke them if they are no longer needed.', $keys['stale'] ), Format::number( $keys['stale'] ), ServiceAccount::STALE_DAYS ),
				'action' => smliser__( 'Review keys' ),
				'url'    => $url( 'service-accounts', [ 'key' => ServiceAccount::KEY_FILTER_STALE ] ),
			];
		}

		if ( $keys['never_used'] > 0 ) {
			$items[] = [
				'tone'   => 'accent',
				'icon'   => 'ti ti-key',
				/* translators: %s: number of service accounts. */
				'text'   => sprintf( smliser_n( '%s service account key has never been used.', '%s service account keys have never been used.', $keys['never_used'] ), Format::number( $keys['never_used'] ) ),
				'action' => smliser__( 'Review keys' ),
				'url'    => $url( 'service-accounts', [ 'key' => ServiceAccount::KEY_FILTER_UNUSED ] ),
			];
		}

		$blocked = [
			/* translators: %s: number of users. */
			'users'            => fn ( int $n ) : string => sprintf( smliser_n( '%s user is suspended or disabled and cannot sign in.', '%s users are suspended or disabled and cannot sign in.', $n ), Format::number( $n ) ),
			/* translators: %s: number of service accounts. */
			'service-accounts' => fn ( int $n ) : string => sprintf( smliser_n( '%s service account is suspended or disabled.', '%s service accounts are suspended or disabled.', $n ), Format::number( $n ) ),
			/* translators: %s: number of organizations. */
			'organizations'    => fn ( int $n ) : string => sprintf( smliser_n( '%s organization is suspended or disabled.', '%s organizations are suspended or disabled.', $n ), Format::number( $n ) ),
		];

		foreach ( $blocked as $tab => $text ) {
			foreach ( [ User::STATUS_SUSPENDED, User::STATUS_DISABLED ] as $status ) {
				$count = $statuses[ $tab ][ $status ] ?? 0;

				if ( 0 === $count ) {
					continue;
				}

				$items[] = [
					'tone'   => 'accent',
					'icon'   => 'ti ti-lock',
					'text'   => $text( ( $statuses[ $tab ][ User::STATUS_SUSPENDED ] ?? 0 ) + ( $statuses[ $tab ][ User::STATUS_DISABLED ] ?? 0 ) ),
					'action' => smliser__( 'Review' ),
					'url'    => $url( $tab, [ 'status' => $status ] ),
				];

				break;
			}
		}

		$orphans = [
			'orphaned_service_accounts' => [
				'service-accounts',
				/* translators: %s: number of service accounts. */
				fn ( int $n ) : string => sprintf( smliser_n( '%s service account belongs to an owner that no longer exists.', '%s service accounts belong to owners that no longer exist.', $n ), Format::number( $n ) ),
			],
			'orphaned_owners' => [
				'owners',
				/* translators: %s: number of resource owners. */
				fn ( int $n ) : string => sprintf( smliser_n( '%s resource owner points to a deleted user or organization.', '%s resource owners point to deleted users or organizations.', $n ), Format::number( $n ) ),
			],
			'orphaned_members' => [
				'organizations',
				/* translators: %s: number of memberships. */
				fn ( int $n ) : string => sprintf( smliser_n( '%s organization membership points to a deleted user.', '%s organization memberships point to deleted users.', $n ), Format::number( $n ) ),
			],
		];

		foreach ( $orphans as $field => [ $tab, $text ] ) {
			$count = (int) ( $integrity[ $field ] ?? 0 );

			if ( $count > 0 ) {
				$items[] = [
					'tone'   => 'danger',
					'icon'   => 'ti ti-unlink',
					'text'   => $text( $count ),
					'action' => smliser__( 'Fix' ),
					'url'    => $url( $tab ),
				];
			}
		}

		return $items;
	}

	/**
	 * Users submenu page callback.
	 * 
	 * @param Request $request
	 */
	public function users_page( Request $request ) : void {
		if ( $this->sub_router( $request ) ) {
			return;
		}

		$this->render_list( $request, 'user' );
	}

	/**
	 * The user account creation and edit page callback.
	 * 
	 * @param Request $request
	 */
	public function users_form_page( $request ) {
		$user_id = $request->get( 'id' );
		$user    = User::get_by_id( (int) $user_id );

		$title          = $user ? smliser__( 'Edit user' ) : smliser__( 'Add user' );
		$_user_statuses = User::get_allowed_statuses();
		$_status_titles = array_map( 'ucwords', array_values( $_user_statuses ) );
		$_status_keys   = array_values( $_user_statuses );
		$_statuses      = array_combine( $_status_keys, $_status_titles );
		$new_pwd        = \smliser_generate_password();

		$form_fields = [
			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'id',
					'value' => $user ? $user->get_id() : 0,
				]
			],

			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'entity',
					'value' => 'user',
				]
			],
			[
				'label' => __( 'Full Name', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'display_name',
					'value' => $user ? $user->get_display_name() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
						'placeholder'  => smliser__( 'Enter full name' ),
						'style'        => 'width: unset'
					]
				]
			],

			[
				'label' => __( 'Email', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'email',
					'value' => $user ? $user->get_email() : '',
					'attr'  => [
						'autocomplete' => \microtime( true ),
						'spellcheck'   => 'off',
						'required'     => true,
						'placeholder'  => smliser__( 'Enter email address' )
					]
				]
			],
	 
			[
				'label' => __( 'Password', 'smliser' ),
				'input' => [
					'type'  => 'password',
					'name'  => 'password_1',
					'value' => $user ? '' : $new_pwd,
					'attr'  => [
						'autocomplete' => 'new-password',
						'spellcheck'   => 'off',
						'required'     => true,
						'placeholder'  => smliser__( 'Enter password' ),
						'disabled'     => true
					]
				]
			],
	 
			[
				'label' => __( 'Confirm Password', 'smliser' ),
				'input' => [
					'type'  => 'password',
					'name'  => 'password_2',
					'value' => $user ? '' : $new_pwd,
					'attr'  => [
						'autocomplete' => 'confirm-password',
						'spellcheck'   => 'off',
						'required'     => true,
						'placeholder'  => smliser__( 'Confirm passowrd' ),
						'disabled'     => true
					]
				]
			],
	 
			[
				'label' => __( 'Generate Password', 'smliser' ),
				'input' => [
					'type'  => 'button',
					'name'  => 'smliser-generate-password',
					'value' => 'Generate Password',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'class'        => 'button',
						'data-fields'  => smliser_json_encode_attr( [ 'password_1', 'password_2'] )
					]
				]
			],
	 
			[
				'label' => __( 'Status', 'smliser' ),
				'input' => [
					'type'  => 'select',
					'name'  => 'status',
					'value' => $user ? $user->get_status() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true
					],
					'options' => $_statuses
				]
			],
	 
		];
		
		if ( $user ) {
			$avatar_url = $this->avatar->url( $user->get_unique_identifier(), $user->get_type() );
		} else {
			$avatar_url = $this->default_avatar_url();
		}

		$avatar_name = $user ? smliser__( 'View image' ) : $avatar_url->basename();
		
		// Notice we are not passing the `OwnerSubjectInterface` parameter,
		// An individual user extends the `OwnerSubjectInterface`, the context service
		// provider will resolve to using the user properties to build its role object.
		$role_obj = $user ? ContextServiceProvider::get_principal_role( $user ) : null;

		if ( $role_obj ) {
			$collection = Collection::make( $role_obj->to_array() );
			$role       = $collection->toArray();

		} else {
			$role = null;
		}

		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$back_url     = $urlmanager->admin_accounts_page_url( 'service-accounts' );
		$vars         = compact( 'request', 'form_fields', 'avatar_name',
			'avatar_url', 'role', 'title', 'page_handler', 'urlmanager', 'back_url'
		);

		$this->locator->render( 'admin.contents.accounts.access-control-form', $vars );
	}

	/**
	 * Organizations submenu page callback.
	 * 
	 * @param Request $request
	 */
	public function organizations_page( Request $request ) {
		if ( $this->sub_router( $request ) ) {
			return;
		}

		$this->render_list( $request, 'organization' );
	}

	/**
	 * The organization creation and edit page.
	 * 
	 * @param Request $request
	 */
	private function organizations_form_page( Request $request ) {

		$org_id       = (int) $request->get( 'id', 0 );
		$organization = Organization::get_by_id( $org_id );

		$title = $organization ? smliser__( 'Edit organization' ) : smliser__( 'Add organization' );

		$_org_statuses  = Organization::get_allowed_statuses();
		$_status_titles = array_map( 'ucwords', array_values( $_org_statuses ) );
		$_status_keys   = array_values( $_org_statuses );
		$_statuses      = array_combine( $_status_keys, $_status_titles );

		$form_fields = [
			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'id',
					'value' => $organization ? $organization->get_id() : 0,
				]
			],

			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'entity',
					'value' => 'organization',
				]
			],
			[
				'label' => __( 'Organization Name', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'display_name',
					'value' => $organization ? $organization->get_display_name() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
						'placeholder'  => smliser__( 'Enter full name' ),
						'style'        => 'width: unset',
						// Accessibility
						'aria-required' => 'true',
						'aria-label'    => __( 'Organization Name', 'smliser' ),
					]
				]
			],

			[
				'label' => __( 'Organization Slug', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'org_slug',
					'value' => $organization ? $organization->get_slug() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'placeholder'  => smliser__( 'Enter organization slug' ),
						// Accessibility
						'aria-label' => __( 'Organization Slug', 'smliser' ),
					]
				]
			],

			[
				'label' => __( 'Status', 'smliser' ),
				'input' => [
					'type'  => 'select',
					'name'  => 'status',
					'value' => $organization ? $organization->get_status() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
						// Accessibility
						'aria-required' => 'true',
						'aria-label'    => __( 'Select Organization Status', 'smliser' ),
					],
					'options' => $_statuses
				]
			],
		];

		if ( $organization ) {
			$avatar_url = $this->avatar->url( $organization->get_unique_identifier(), $organization->get_type() );
		} else {
			$avatar_url = $this->default_avatar_url();
		}

		$avatar_name    = $organization ? smliser__( 'View image' ) : $avatar_url->basename();
		$page_handler   = $this;
		$urlmanager     = $this->urlmanager;
		$avatar_manager = $this->avatar;
		$back_url       = $urlmanager->admin_accounts_page_url( 'organizations' );
		$vars           = compact( 'request', 'form_fields', 'avatar_name', 'avatar_url',
			'title', 'organization', 'urlmanager', 'page_handler', 'avatar_manager', 'back_url'
		);

		$this->locator->render( 'admin.contents.accounts.access-control-form', $vars );
	}

	/**
	 * The organization member creation and edit page.
	 * 
	 * @param Request $request
	 */
	private function organizations_members_form_page( Request $request ) {

		$org_id       = $request->get( 'org_id' );
		$organization = Organization::get_by_id( (int) $org_id );
		$id           = (int) $request->get( 'id' );
		$member       = $organization?->get_members()->get( $id );
		$org_name     = $organization?->get_display_name();

		$title = $member
			/* translators: %s: organization name. */
			? sprintf( smliser__( 'Edit member of %s' ), $org_name )
			/* translators: %s: organization name. */
			: sprintf( smliser__( 'Add member to %s' ), $org_name );

		$_org_statuses   = Organization::get_allowed_statuses();
		$_status_titles  = array_map( 'ucwords', array_values( $_org_statuses ) );
		$_status_keys    = array_values( $_org_statuses );
		$_statuses       = array_combine( $_status_keys, $_status_titles );
		$selected_member = $member ? [
			sprintf( '%s:%s', $member->get_type(), $member->get_member_id() ) => $member->get_display_name()
		] : [];

		$role = $member ? $member->get_role()?->to_array() : null;

		$form_fields = [
			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'organization_id',
					'value' => $org_id,
				]
			],
			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'id',
					'value' => $id,
				]
			],

			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'entity',
					'value' => 'organization_member',
				]
			],

			[
				'label' => __( 'Organization Name', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'org_name',
					'value' => $org_name,
					'attr'  => [
						'readonly' => true,
						// Accessibility
						'aria-readonly' => 'true',
						'aria-label'    => __( 'Organization Name', 'smliser' ),
					]
				]
			],

			[
				'label' => __( 'Organization Slug', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'org_slug',
					'value' => $organization?->get_slug(),
					'attr'  => [
						'readonly' => true,
						// Accessibility
						'aria-readonly' => 'true',
						'aria-label'    => __( 'Organization Slug', 'smliser' ),
					]
				]
			],

			[
				'label' => __( 'Member', 'smliser' ),
				'input' => [
					'type'  => 'select',
					'name'  => 'member_id',
					'value' => $member?->get_member_id(),
					'attr'  => [
						'readonly' => true,
						// Accessibility
						'aria-readonly' => 'true',
						'aria-label'    => __( 'Member Name', 'smliser' ),
					],
					'options' => $selected_member,
				]
			],

			[
				'label' => __( 'Status', 'smliser' ),
				'input' => [
					'type'  => 'select',
					'name'  => 'status',
					'value' => $member?->get_status(),
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
						// Accessibility
						'aria-required' => 'true',
						'aria-label'    => __( 'Member Status', 'smliser' ),
					],
					'options' => $_statuses
				]
			],
		];

		if ( $member ) {
			$avatar_url = $this->avatar->url( $member->get_unique_identifier(), $member->get_type() );
		} else {
			$avatar_url = $this->default_avatar_url();
		}

		$avatar_name  = $member ? smliser__( 'View image' ) : $avatar_url->basename();
		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$back_url     = $urlmanager->admin_accounts_page_url( 'organizations', [
			'section' => 'edit',
			'id'      => smliser_get_current_url()->get_query_param( 'org_id', 0 )
		] );

		// Only the roles a member can hold inside an organization (DefaultRoles::ORGANIZATION_ROLES).
		$allowed_roles = DefaultRoles::ORGANIZATION_ROLES;

		$vars = compact( 'request', 'form_fields', 'avatar_name', 'avatar_url',
			'title', 'organization', 'role', 'urlmanager', 'page_handler', 'back_url', 'allowed_roles'
		);

		$this->locator->render( 'admin.contents.accounts.access-control-form', $vars );
	}

	/**
	 * Resource owners.
	 * 
	 * @param Request $request
	 */
	public function owners_page( Request $request ) {
		if ( $this->sub_router( $request ) ) {
			return;
		}

		$this->render_list( $request, 'owner' );
	}

	/**
	 * The owners creation and edit page.
	 * 
	 * @param Request $request
	 */
	private function owners_form_page( Request $request ) {
		$owner_id = $request->get( 'id' );
		$owner    = Owner::get_by_id( (int) $owner_id );

		$title           = $owner ? smliser__( 'Edit owner' ) : smliser__( 'Add owner' );
		$_owner_statuses = Owner::get_allowed_statuses();
		$_status_titles  = array_map( 'ucwords', array_values( $_owner_statuses ) );
		$_status_keys    = $_owner_statuses;
		$_statuses       = array_combine( $_status_keys, $_status_titles );

		$_owner_types_keys   = Owner::get_allowed_owner_types();
		$_owner_types_titles = array_map( 'ucwords', $_owner_types_keys );
		$_owner_types        = array_combine( $_owner_types_keys, $_owner_types_titles );
		$subject_option      = [];

		if ( $owner ) {
			$_owner_type   = $owner->get_type();
			$subject_id    = $owner->get_subject_id();
			$_entity_class = ContextServiceProvider::get_entity_classname( $_owner_type );
			$subject       = $_entity_class ? $_entity_class::get_by_id( $subject_id ) : '';

			$pr_name = $subject ? $subject->get_display_name() : smliser__( '[Deleted entity]' );

			$subject_option = [$subject_id => $pr_name];
			
			unset( $_owner_type, $entity_class, $_entity_class, $subject, $pr_name );

		}

		$form_fields = [
			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'id',
					'value' => $owner ? $owner->get_id() : 0,
				]
			],

			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'entity',
					'value' => 'owner',
				]
			],

			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'role_id',
					'value' => isset( $role_id ) ? $role_id : 0,
				]
			],
			[
				'label' => __( 'Owner Name', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'name',
					'value' => $owner ? $owner->get_name() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
						'placeholder'  => smliser__( 'Enter owner name' )
					]
				]
			],
			[
				'label' => __( 'Owner Subject', 'smliser' ),
				'input' => [
					'type'  => 'select',
					'name'  => 'subject_id',
					'value' => $owner ? $owner->get_subject_id() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
					],
					'options' => $subject_option
				]
			],
			[
				'label' => __( 'Owner Type', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'owner_type',
					'value' => $owner ? $owner->get_type() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
						'readonly'     => true,
					],
				]
			],
	 
			[
				'label' => __( 'Status', 'smliser' ),
				'input' => [
					'type'  => 'select',
					'name'  => 'status',
					'value' => $owner ? $owner->get_status() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true
					],
					'options' => $_statuses
				]
			],
	 
		];

		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$back_url     = $urlmanager->admin_accounts_page_url( 'owners' );
		$vars         = compact( 'request', 'form_fields', 'title', 'page_handler', 'urlmanager', 'back_url' );

		$this->locator->render( 'admin.contents.accounts.access-control-form', $vars );
	}

	/**
	 * Service accounts submenu page callback.
	 * 
	 * @param Request $request
	 */
	public function service_accounts_page( Request $request ) {
		if ( $this->sub_router( $request ) ) {
			return;
		}

		$this->render_list( $request, 'service_account' );
	}

	/**
	 * The service account creation and edit page callback.
	 * 
	 * @param Request $request
	 */
	private function service_accounts_form_page( Request $request ) {
		$user_id = $request->get( 'id' );
		$sa_acc  = ServiceAccount::get_by_id( (int) $user_id );

		$title = $sa_acc ? smliser__( 'Edit service account' ) : smliser__( 'Add service account' );

		$_sa_statuses   = ServiceAccount::get_allowed_statuses();
		$_status_titles = array_map( 'ucwords', array_values( $_sa_statuses ) );
		$_status_keys   = array_values( $_sa_statuses );
		$_statuses      = array_combine( $_status_keys, $_status_titles );
		$owner_option   = [];
		$role           = null;

		if ( $sa_acc ) {
			$owner    = $sa_acc->get_owner();
			$subject  = $owner ? ContextServiceProvider::get_owner_subject( $owner ) : null;
			$role_obj = ContextServiceProvider::get_principal_role( $sa_acc, $subject );

			if ( $role_obj ) {
				$collection = Collection::make( $role_obj->to_array() );

				$role = $collection->toArray();

				unset( $collection );
			}

			$owner_name   = $owner ? $owner->get_name() : smliser__( '[Deleted Owner]' );
			$owner_id     = $owner ? $owner->get_id() : 0;
			$owner_option = [$owner_id => $owner_name];
			
			unset( $entity_class, $owner_name );

		}

		$form_fields = [
			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'id',
					'value' => $sa_acc ? $sa_acc->get_id() : 0,
				]
			],
			[
				'label' => '',
				'input' => [
					'type'  => 'hidden',
					'name'  => 'entity',
					'value' => 'service_account',
				]
			],

			[
				'label' => __( 'Account Name', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'display_name',
					'value' => $sa_acc ? $sa_acc->get_display_name() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
						'placeholder'  => smliser__( 'Enter rest api credential name' ),
						'style'        => 'width: unset'
					]
				]
			],

			[
				'label' => __( 'Owner', 'smliser' ),
				'input' => [
					'type'  => 'select',
					'name'  => 'owner_id',
					'value' => $sa_acc ? $sa_acc->get_owner_id() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
					],
					'options' => $owner_option
				]
			],

			[
				'label' => __( 'Owner Type', 'smliser' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'owner_type',
					'value' => isset( $owner ) ? $owner->get_type() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true,
						'readonly'     => true,
					],
				]
			],

			[
				'label' => __( 'Status', 'smliser' ),
				'input' => [
					'type'  => 'select',
					'name'  => 'status',
					'value' => $sa_acc ? $sa_acc->get_status() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true
					],
					'options' => $_statuses
				]
			],

			[
				'label' => __( 'Description', 'smliser' ),
				'input' => [
					'type'  => 'textarea',
					'name'  => 'description',
					'value' => $sa_acc ? $sa_acc->get_description() : '',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'placeholder'  => smliser__( 'Enter description' )
					]
				]
			],
	 
		];

		if ( $sa_acc ) {
			$avatar_url = $this->avatar->url( $sa_acc->get_unique_identifier(), $sa_acc->get_type() );
		} else {
			$avatar_url = $this->default_avatar_url();
		}

		$avatar_name  = $sa_acc ? smliser__( 'View image' ) : $avatar_url->basename();
		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$back_url     = $urlmanager->admin_accounts_page_url( 'service-accounts' );
		$app_scope    = $sa_acc ? $this->service_account_app_scope( $sa_acc ) : null;
		$api_key      = $sa_acc ? [
			'id'         => $sa_acc->get_id(),
			'name'       => $sa_acc->get_display_name(),
			'identifier' => $sa_acc->get_identifier(),
			'has_key'    => $sa_acc->has_api_key(),
			'last_used'  => $sa_acc->get_last_used_at(),
		] : null;
		$vars         = compact( 'request', 'form_fields', 'avatar_name', 'avatar_url', 'role',
			'title', 'urlmanager', 'page_handler', 'back_url', 'app_scope', 'api_key'
		);

		$this->locator->render( 'admin.contents.accounts.access-control-form', $vars );
	}

	/**
	 * The apps a service account's key may be limited to: its owner's apps.
	 *
	 * @param ServiceAccount $sa_acc
	 * @return array{apps: list<array{id: int, name: string, type: string, slug: string, status: string}>, selected: int[]}
	 */
	private function service_account_app_scope( ServiceAccount $sa_acc ) : array {
		$apps = [];

		foreach ( HostedApplicationService::get_apps_for_owner( $sa_acc->get_owner_id(), [ 'status' => '', 'limit' => 1000 ] )['items'] ?? [] as $app ) {
			$apps[] = [
				'id'     => $app->get_id(),
				'name'   => $app->get_name(),
				'type'   => HostedAppsRegistry::instance()->get_app_type_label( $app->get_type() ),
				'slug'   => $app->get_slug(),
				'status' => $app->get_status(),
			];
		}

		usort( $apps, static fn( array $a, array $b ) : int => strnatcasecmp( $a['name'], $b['name'] ) );

		return [ 'apps' => $apps, 'selected' => $sa_acc->get_app_ids() ];
	}

	/**
	 * Accounts per list page.
	 */
	public const LIST_LIMITS = [ 10, 25, 50, 100 ];

	/**
	 * Render a list of users, organizations, owners or service accounts,
	 * searched, filtered by status and paged.
	 *
	 * @param Request $request
	 * @param string  $kind One of user, organization, owner, service_account.
	 */
	private function render_list( Request $request, string $kind ) : void {
		$class = match ( $kind ) {
			'user'            => User::class,
			'organization'    => Organization::class,
			'owner'           => Owner::class,
			'service_account' => ServiceAccount::class,
		};

		$statuses = $class::get_allowed_statuses();
		$status   = (string) $request->get( 'status', '' );
		$status   = in_array( $status, $statuses, true ) ? $status : '';
		$search   = trim( (string) $request->get( 'search', '' ) );
		$search   = mb_substr( $search, 0, 200 );
		$limit    = (int) $request->get( 'limit', 25 );
		$limit    = in_array( $limit, self::LIST_LIMITS, true ) ? $limit : 25;
		$page     = max( 1, (int) $request->get( 'paged', 1 ) );
		$key      = '';

		if ( 'service_account' === $kind ) {
			$key    = (string) $request->get( 'key', '' );
			$key    = in_array( $key, [ ServiceAccount::KEY_FILTER_NONE, ServiceAccount::KEY_FILTER_UNUSED, ServiceAccount::KEY_FILTER_STALE ], true ) ? $key : '';
			$result = ServiceAccount::find_all( $search, $status, $page, $limit, $key );
		} else {
			$result = $class::find_all( $search, $status, $page, $limit );
		}

		$status_counts = [];

		foreach ( $statuses as $value ) {
			$status_counts[ $value ] = (int) $class::count_status( $value );
		}

		$tab            = match ( $kind ) {
			'user'            => 'users',
			'organization'    => 'organizations',
			'owner'           => 'owners',
			'service_account' => 'service-accounts',
		};
		$base_url       = $this->urlmanager->admin_accounts_page_url( $tab );
		$filters        = compact( 'search', 'status', 'limit', 'key' );
		$page_handler   = $this;
		$avatar_manager = $this->avatar;
		$urlmanager     = $this->urlmanager;
		$vars           = compact( 'request', 'kind', 'result', 'filters', 'status_counts', 'base_url',
			'page_handler', 'avatar_manager', 'urlmanager'
		);

		$this->locator->render( 'admin.contents.accounts.principals', $vars );
	}

	/**
	 * Print admin header.
	 * 
	 * @param Request $request
	 */
	public function print_header( Request $request ) {
		$tab   = $request->get( 'tab' ) ?? $request->route_param( 'tab' );
		$title = match( $tab ) {
			'users'            => smliser__( 'Users' ),
			'organizations'    => smliser__( 'Organizations' ),
			'owners'           => smliser__( 'Resource Owners' ),
			'service-accounts' => smliser__( 'Service Accounts' ),
			default            => smliser__( 'Accounts Overview' )

		};

		$args = [
			'breadcrumbs' => [
				[
					'label' => $title,
				],
			],
			'actions' => [
				[
					'title'  => smliser__( 'Users' ),
					'label'  => smliser__( 'Users' ),
					'url'    => $this->urlmanager->admin_accounts_page_url( 'users' ),
					'icon'   => 'ti ti-user',
					'active' => 'users' === $tab
				],

				[
					'title'  => smliser__( 'REST API Service Accounts' ),
					'label'  => smliser__( 'Service Accounts' ),
					'url'    => $this->urlmanager->admin_accounts_page_url( 'service-accounts' ),
					'icon'   => 'ti ti-robot',
					'active' => 'service-accounts' === $tab
				],

				[
					'title'  => smliser__( 'Resource Owners' ),
					'label'  => smliser__( 'Owners' ),
					'url'    => $this->urlmanager->admin_accounts_page_url( 'owners' ),
					'icon'   => 'ti ti-source-code',
					'active' => 'owners' === $tab
				],

				[
					'title'  => smliser__( 'Organizations' ),
					'label'  => smliser__( 'Organizations' ),
					'url'    => $this->urlmanager->admin_accounts_page_url( 'organizations' ),
					'icon'   => 'ti ti-users-group',
					'active' => 'organizations' === $tab
				],
			]
		];

		if ( $tab ) {
			$home = [
				'label' => smliser__( 'Accounts Overview' ),
				'url'   => $this->urlmanager->admin_accounts_page_url(),
				'icon'  => 'ti ti-home'
			];
			
			array_unshift( $args['breadcrumbs'], $home );
		}

		smliser_print_admin_content_header( $args );
	}

	/**
	 * Get default avatar url.
	 * 
	 * @return URL
	 */
	protected function default_avatar_url() : URL {
		return $this->urlmanager->assets_url( \smliser_get_placeholder_icon( 'avatar' ) );
	}

	/*
	|---------------------------
	| INTERFACE IMPLEMENTATION
	|---------------------------
	*/

	public function index_page_handler() : callable {
		return [$this, 'dashboard'];
	}

	/**
	 * @inheritdoc
	 */
	public function get_submenu() : array {
		return [
			[
				'title'      => smliser__( 'Users' ),
				'slug'       => 'users',
				'callback'   => [$this, 'users_page'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Service Accounts' ),
				'slug'       => 'service-accounts',
				'callback'   => [$this, 'service_accounts_page'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Resource Owners' ),
				'slug'       => 'owners',
				'callback'   => [$this, 'owners_page'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Organizations' ),
				'slug'       => 'organizations',
				'callback'   => [$this, 'organizations_page'],
				'visibility' => true,
			],
			
		];
	}
	
	public function get_menu_key() : string {
		return 'accounts';
	}

	public function get_menu_data() : array {
		return [
			'title'      => smliser__( 'Accounts' ),
			'index_title' => smliser__( 'Accounts overview' ),
			'slug'       => 'accounts',
			'handler'    => $this,
			'icon'       => 'ti ti-cloud-lock',
			'visibility' => true
		];
	}
}
