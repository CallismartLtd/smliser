<?php
/**
 * The admin repository page handler class.
 * 
 * @author Callistus Nwachukwu
 * @package Smliser\class
 */

namespace SmartLicenseServer\Admin\ContentHandlers;

use SmartLicenseServer\Admin\AppOverview;
use SmartLicenseServer\Admin\Contracts\AdminPageInterface;
use SmartLicenseServer\Analytics\AppsAnalytics;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\AppActivityLog;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\Software;
use SmartLicenseServer\Monetization\Monetization;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Monetization\TierEditor;
use SmartLicenseServer\Templates\TemplateLocator;

use function compact;

/**
 * The Admin repository page handler
 */
class RepositoryPage implements AdminPageInterface {

	public function __construct(
		protected TemplateLocator $locator,
		protected MonetizationRegistry $monetization_registry,
		protected URLManager $urlmanager,
		protected AppsAnalytics $apps_analytics,
		protected AssetsManager $assets_manager,
		protected TierEditor $tier_editor,
		protected SalesUrls $sales_urls
	) {
		$this->register_scripts();
	}

	protected function register_scripts() : void {
		$this->assets_manager->set_script_category( 'admin-repository', AssetsManager::CATEGORY_ADMIN_DASHBOARD );
		$this->assets_manager->set_script_category( 'apps-uploader', AssetsManager::CATEGORY_ADMIN_DASHBOARD );
		$this->assets_manager->set_script_category( 'repository-browser', AssetsManager::CATEGORY_ADMIN_DASHBOARD );
		$this->assets_manager->set_script_category( 'app-health', AssetsManager::CATEGORY_ADMIN_DASHBOARD );
		$this->assets_manager->set_style_category( 'repository-browser', AssetsManager::CATEGORY_ADMIN_DASHBOARD );
	}

	/**
	 * The repository dashboard page
	 * 
	 * @param Request $request
	 */
	public function dashboard( Request $request ) : void {
		$args = [
			'page'  => $request->get( 'paged', 1 ),
			'limit' => $request->get( 'limit', 10 ),
		];

		$type = $request->get( 'type', null );
		if ( $type ) {
			$args['types'] = $type;
		}

		$status     = $request->get( 'status', AbstractHostedApp::STATUS_ACTIVE );
		$has_status = (bool) $request->get( 'status', false );

		if ( $status ) {
			$args['status'] = $status;
		}

		$result = HostedApplicationService::get_apps( $args );

		$apps        = $result['items'];
		$pagination  = $result['pagination'];
		$current_url = smliser_get_current_url()->remove_query_param( 'message', 'tab' );
		$add_url     = $this->urlmanager->admin_repo_url( 'add-new' );

		if ( $current_url->has_query_param( 'type' ) ) {
			$add_url = $add_url->add_query_param( 'type', $current_url->get_query_param( 'type' ) );
		}

		$page_title        = '' === (string) $type ? smliser__( 'Repository' ) : \sprintf( '%s Repository', HostedAppsRegistry::instance()->get_app_type_label( (string) $type ) );
		$app_type_actions = $this->app_type_actions( (string) $type );

		if ( $has_status ) {
			$page_title = sprintf( smliser__( 'Status: %s' ), $status );
		}

		$urlmanager = $this->urlmanager;
		$repo_page  = $this;
		$vars       = compact( 'repo_page', 'urlmanager', 'add_url', 'apps', 'page_title',
			'pagination', 'current_url', 'request', 'type', 'status', 'app_type_actions'
		);
		$this->locator->render( 'admin.contents.repository.index', $vars );

	}

	/**
	 * Page to search the entire repository.
	 */
	public function search_page( Request $request ) : void {
		$illigal     = ['app_search', 'tab', 'search_status', 's', 'app_types', 'message', 'type', 'status'];
		$current_url = smliser_get_current_url()->remove_query_param( ...$illigal );
		$add_url     = $current_url
			->add_query_param( 'tab', 'add-new' )
			->remove_query_param( 'status' );
		$post_url  = $current_url->add_query_param( 'tab', 'search' );
		$app_types = HostedApplicationService::get_allowed_app_types();
		$limit     = $request->get( 'limit', 10 );
		$page      = $request->get( 'paged', 1 );
		$app_data  = [
			'items'      => [],
			'pagination' => [
				'page'        => $page,
				'limit'       => $limit,
				'total'       => 0,
				'total_pages' => 0,
			]
		];
		
		if ( $request->has( 'app_search' ) ) {
			$types         = $request->get( 'app_types' );
			$types         = str_contains( $types, '|' ) ? explode( '|', $types ) : (array) $types;
			$search_term   = $request->get( 'app_search', '' );
			$search_status = $request->get( 'search_status', 'active' );
			$post_url      = $post_url->add_query_param( 's', $search_term );

			$app_data = HostedApplicationService::search_apps( [
				'page'   => $page,
				'term'   => $search_term,
				'status' => $search_status,
				'types'  => $types,
				'limit'  => $limit
			] );
		}

		$apps       = $app_data['items'];
		$pagination = $app_data['pagination'];

		$menu_args = [
			'breadcrumbs' => [
				[
					'title' => smliser__( 'Repository' ),
					'label' => smliser__( 'Repository' ),
					'url'   => $this->urlmanager->admin_repo_url()->url()
				],
				[ 'label' => smliser__( 'Search Repository' ) ]
			],
			'actions' => array_merge(
				[
					[
						'title' => smliser__( 'Upload New Application' ),
						'label' => smliser__( 'Upload New' ),
						'url'   => $add_url->url(),
						'icon'  => 'ti ti-upload',
					],
				],
				$this->app_type_actions()
			),
		];
		$urlmanager = $this->urlmanager;
		$repo_page  = $this;
		$vars       = compact( 'repo_page', 'urlmanager', 'add_url', 'apps', 'pagination', 'current_url', 'request', 'menu_args',
			'app_types' );
		$this->locator->render( 'admin.contents.repository.search', $vars );
	}

	/**
	 * The upload page
	 */
	public function upload_page( Request $request ) {
		$type = $request->get( 'type', null );

		if ( $type && ! HostedApplicationService::app_type_is_allowed( $type ) ) {
			echo smliser_not_found_container( smliser__( 'This hosted app type is not registered.' ) );
			return;
		}

		$slug = $type ? 'uploader' : 'upload';

		$type_title = $type ? HostedAppsRegistry::instance()->get_app_type_label( $type ) : '';
		$title      = \sprintf( smliser__( 'Upload New %s' ), $type_title );
		$app_type_options = $this->app_type_options();

		$essential_fields = self::prepare_essential_app_fields( $request );
		$app_action       = [
			'title' => smliser__( 'Repository' ),
			'label' => smliser__( 'Repository' ),
			'url'   => $this->urlmanager->admin_repo_url(),
			'icon'  => 'ti ti-arrow-back'
		];

		$urlmanager = $this->urlmanager;
		$repo_page  = $this;
		$vars       = compact( 'repo_page', 'urlmanager', 'type_title', 'app_action', 'title', 'request', 'essential_fields', 'type', 'app_type_options' );
		$this->locator->render( "admin.contents.repository.{$slug}", $vars );
	}

	/**
	 * The edit page
	 */
	public function edit_page( Request $request ) {
		$registry = HostedAppsRegistry::instance();
		$id       = $request->get( 'app_id' );
		$type     = $registry->normalize_app_type( $request->getTyped( 'type', 'string', '' ) );
	
		if ( ! HostedApplicationService::app_type_is_allowed( $type ) ) {
			echo smliser_not_found_container(
				sprintf(
					'This application type "%s" is not supportd! <a href="%s">Go Back</a>',
					escHtml( $type ),
					escUrl( $this->urlmanager->admin_repo_url()->url() )
				)
			);
			return;
		}

		$app = HostedApplicationService::get_app_by_id( $type, $id );
		
		if ( ! $app ) {
			echo smliser_not_found_container(
				sprintf(
					'Invalid or deleted application! <a href="%s">Go Back</a>',
					escUrl( $this->urlmanager->admin_repo_url()->url() )
				)
			);
			return;
		}

		$app_action = [
			'title' => smliser__( 'View App' ),
			'label' => smliser__( 'View App' ),
			'url'   => smliser_get_current_url()->add_query_params(
				[
					'app_id' => $app->get_id(),
					'type'   => $app->get_type(),
					'tab'    => 'view'
				]
			),
			'icon' => 'ti ti-eye'
		];
		$essential_fields = self::prepare_essential_app_fields( $request, $app );
		$type_title       = HostedAppsRegistry::instance()->get_app_type_label( $type );
		
		$urlmanager        = $this->urlmanager;
		$repo_page         = $this;
		$uploader_template = (string) $this->locator->resolve( 'admin.contents.repository.uploader' );
		$vars              = compact( 'repo_page', 'urlmanager', 'type_title', 'app_action', 'request', 'essential_fields', 'type', 'app', 'uploader_template' );

		$this->render_app_template( 'edit', $type, $app, $vars );
	}

	/**
	 * The edit page
	 */
	public function edit_app_artifacts( Request $request ) {
		$registry = HostedAppsRegistry::instance();
		$id       = $request->getTyped( 'app_id', 'int', 0 );
		$type     = $registry->normalize_app_type( $request->getTyped( 'type', 'string', '' ) );
	
		if ( ! HostedApplicationService::app_type_is_allowed( $type ) ) {
			echo smliser_not_found_container(
				sprintf(
					'This application type "%s" is not supportd! <a href="%s">Go Back</a>',
					escHtml( $type ),
					escUrl( $this->urlmanager->admin_repo_url()->url() )
				)
			);
			return;
		}

		$app = HostedApplicationService::get_app_by_id( $type, $id );
		
		if ( ! $app ) {
			echo smliser_not_found_container(
				sprintf(
					'Invalid or deleted application! <a href="%s">Go Back</a>',
					escUrl( $this->urlmanager->admin_repo_url()->url() )
				)
			);
			return;
		}

		$app_action = [
			'title' => smliser__( 'View App' ),
			'label' => smliser__( 'View App' ),
			'url'   => smliser_get_current_url()->add_query_params(
				[
					'app_id' => $app->get_id(),
					'type'   => $app->get_type(),
					'tab'    => 'view'
				]
			),
			'icon' => 'ti ti-eye'
		];

		$type_title = HostedAppsRegistry::instance()->get_app_type_label( $type );
		$repo_class = $registry->get_app_type_directory_class( $type );
		$app_files  = $repo_class->get_artifacts( $app->get_slug() );
		
		$urlmanager = $this->urlmanager;
		$repo_page  = $this;
		$vars       = compact( 'repo_page', 'urlmanager', 'type_title', 'app_action', 'request', 'type', 'app', 'app_files' );
		$this->locator->render( "admin.contents.repository.edit-artifacts", $vars );
	}

	/**
	 * View hosted application page
	 */
	public function view_page( Request $request ) {
		$id   = $request->get( 'app_id' );
		$type = $request->get( 'type' );
		
		if ( ! HostedApplicationService::app_type_is_allowed( $type ) ) {
			echo smliser_not_found_container(
				sprintf(
					'This application type "%s" is not supportd! <a href="%s">Go Back</a>',
					escHtml( $type ), escUrl( $this->urlmanager->admin_repo_url()->url() )
				)
			);
			return;
		}

		$app = HostedApplicationService::get_app_by_id( $type, $id );

		if ( ! $app ) {
			echo smliser_not_found_container(
				sprintf(
					'This "%s" does not exist! <a href="%s">Go Back</a>',
					escHtml( $type ),
					escUrl( $this->urlmanager->admin_repo_url()->url() )
				)
			);
			return;
		}

		$registry   = HostedAppsRegistry::instance();
		$type_label = $registry->get_app_type_label( $app->get_type() );
		$overview   = ( new AppOverview( $this->apps_analytics ) )->for_app( $app, $registry->get_app_type_directory_class( $app->get_type() ) );
		$app_query  = [ 'app_id' => $app->get_id(), 'type' => $app->get_type() ];

		$links = [
			'repository'   => $this->urlmanager->app_repository_url( $app->get_type(), $app->get_slug() )->url(),
			'download'     => $this->urlmanager->admin_app_downloads_url( $app->get_type(), $app->get_id() )->url(),
			'edit'         => $this->urlmanager->admin_repo_url( 'edit', $app_query )->url(),
			'artifacts'    => $this->urlmanager->admin_repo_url( 'edit-artifacts', $app_query )->url(),
			'files'        => $this->urlmanager->admin_repo_url( 'files', [ 'type' => $app->get_type(), 'slug' => $app->get_slug() ] )->url(),
			'monetization' => $this->urlmanager->admin_repo_url( 'monetization', $app_query )->url(),
			'health'       => $this->urlmanager->admin_url( 'admin/json' )->append_path( 'app-health' )
				->add_query_params( [ 'app_type' => $app->get_type(), 'app_id' => $app->get_id() ] )->url(),
		];

		$status_action = null;

		if ( $app->can_be_restored() ) {
			$status_action = [
				'label' => smliser__( 'Restore' ),
				'icon'  => 'ti ti-arrow-back-up',
				'class' => 'smliser-btn smliser-btn-secondary smliser-app-restore-button',
				'args'  => [ 'slug' => $app->get_slug(), 'type' => $app->get_type(), 'status' => AbstractHostedApp::STATUS_ACTIVE ],
			];
		} elseif ( $app->can_be_trashed() ) {
			$status_action = [
				'label' => smliser__( 'Move to trash' ),
				'icon'  => 'ti ti-trash',
				'class' => 'smliser-btn smliser-btn-ghost smliser-app-overview_trash smliser-app-delete-button',
				'args'  => [ 'slug' => $app->get_slug(), 'type' => $app->get_type(), 'status' => AbstractHostedApp::STATUS_TRASH ],
			];
		}

		$chart = [
			'downloads'     => [
				'timeline' => [
					'days'   => $overview['traffic']['timeline']['days'],
					'values' => $overview['traffic']['timeline']['downloads'],
				],
			],
			'client_access' => [
				'timeline' => [
					'days'   => $overview['traffic']['timeline']['days'],
					'values' => $overview['traffic']['timeline']['access'],
				],
			],
		];

		$urlmanager   = $this->urlmanager;
		$repo_page    = $this;
		$package_size = $overview['artifacts']['package']['size'] ?? $this->package_size( $app );
		$activity     = ( new AppActivityLog() )->entries( $app, 50 );
		$vars         = compact( 'repo_page', 'urlmanager', 'app', 'request', 'type_label', 'overview', 'links', 'status_action', 'chart', 'package_size', 'activity' );

		$this->render_app_template( 'view', $type, $app, $vars );
	}

	/**
	 * Render the edit or view page of an app with its type's template.
	 *
	 * In order: a template named after the type (edit-<type>.php, from the
	 * core or a theme), the template file the type registered (see
	 * HostedAppsRegistry::get_app_type_template()), then for the edit page
	 * the Software template when the app's class extends Software, else the
	 * generic one, and for the view page the shared view.php. Custom types
	 * built on Software (most are) so get its icon, cover and screenshot
	 * uploaders.
	 *
	 * A registered edit template sets $title, $other_fields and $assets and
	 * includes $uploader_template, as edit-software.php does.
	 *
	 * @param string             $kind "edit" or "view".
	 * @param string             $type App type.
	 * @param HostedAppsInterface  $app  The app.
	 * @param array<string, mixed> $vars Template variables.
	 * @return void
	 */
	private function render_app_template( string $kind, string $type, HostedAppsInterface $app, array $vars ) : void {
		$own = "admin.contents.repository.{$kind}-{$type}";

		if ( $this->locator->exists( $own ) ) {
			$this->locator->render( $own, $vars );
			return;
		}

		$registered = HostedAppsRegistry::instance()->get_app_type_template( $type, $kind );

		if ( null !== $registered ) {
			$this->locator->render_file( $registered, $vars );
			return;
		}

		// Every type shares the view page: it shows the app's figures, not how it looks.
		if ( 'view' === $kind ) {
			$this->locator->render( 'admin.contents.repository.view', $vars );
			return;
		}

		$this->locator->render(
			$app instanceof Software ? "admin.contents.repository.{$kind}-software" : "admin.contents.repository.{$kind}-generic",
			$vars
		);
	}

	/**
	 * The app storage page: what app storage holds, by type and app.
	 *
	 * The page is a shell; the browser script loads each level from
	 * admin/json/repository-browser. Query params type and slug open it at
	 * a type or an app.
	 *
	 * @param Request $request
	 */
	public function files_page( Request $request ) : void {
		$type = HostedAppsRegistry::instance()->normalize_app_type( (string) $request->get( 'type', '' ) );
		$slug = '' === $type ? '' : (string) $request->get( 'slug', '' );

		$menu_args = [
			'breadcrumbs' => [
				[
					'label' => smliser__( 'Repository' ),
					'url'   => $this->urlmanager->admin_repo_url()->url(),
					'icon'  => 'ti ti-home-filled'
				],
				[
					'label' => smliser__( 'App Storage' )
				]
			],
			'actions' => [
				[
					'title' => smliser__( 'Upload New Application' ),
					'label' => smliser__( 'Upload New' ),
					'url'   => $this->urlmanager->admin_repo_url( 'add-new' )->url(),
					'icon'  => 'ti ti-upload',
				],
			]
		];

		$this->locator->render( 'admin.contents.repository.browser', compact( 'menu_args', 'type', 'slug', 'request' ) );
	}

	/**
	 * An app's monetization: whether it is for sale, its pricing tiers, the
	 * payment settings given once for the app, and the tier editor dialog
	 * (?tier_id= opens a tier in it). See Monetization\TierEditor.
	 *
	 * @param Request $request
	 */
	public function monetization_page( Request $request ) {
		$url      = $this->urlmanager->admin_repo_url()->url();
		$id       = (int) $request->query( 'app_id' );
		$app_type = (string) $request->query( 'type' );

		$monetization = Monetization::get_by_app( $app_type, $id );

		if ( empty( $monetization ) ) {
			$monetization = new Monetization();
			$monetization->set_app_id( $id )
				->set_app_type( $app_type );
		}

		$urlmanager   = $this->urlmanager;
		$repo_page    = $this;
		$app          = $monetization->get_app();
		$choices      = $app ? $this->tier_editor->offer_choices( $app ) : [];
		$app_settings = $app ? $this->tier_editor->app_settings_choices( $app ) : [];
		$tiers        = [];

		foreach ( $monetization->get_tiers() as $tier ) {
			$tiers[] = $this->tier_editor->tier_summary( $tier, $choices, $this->sales_urls->checkout_url( $tier )->url() ) + [
				'monetization_id' => (int) $tier->get_monetization_id(),
			];
		}

		// ?tier_id= opens that tier in the editor (links from elsewhere).
		$edit_tier    = (int) $request->query( 'tier_id' );
		$edit_tier    = $edit_tier > 0 && null !== $monetization->get_tier( $edit_tier ) ? $edit_tier : 0;
		$form         = $this->tier_editor->form_values( null );
		$term_units   = \SmartLicenseServer\Monetization\PricingTier::term_unit_labels();
		$accounts_url = $this->urlmanager->admin_accounts_page_url( 'service-accounts' )->url();

		$vars = compact( 'repo_page', 'urlmanager', 'request', 'monetization', 'app', 'url', 'tiers', 'choices', 'app_settings', 'form', 'edit_tier', 'term_units', 'accounts_url' );
		$this->locator->render( 'admin.contents.repository.monetization', $vars );
	}

	/**
	 * Build links for all registered app types.
	 *
	 * @param string|null $active_type Type whose repository is currently open.
	 * @return array<int, array<string, mixed>>
	 */
	private function app_type_actions( ?string $active_type = null ) : array {
		$registry = HostedAppsRegistry::instance();
		$actions  = [];

		foreach ( $registry->app_types() as $type ) {
			$data   = $registry->get_app_type_data( $type ) ?? [];
			$plural = $registry->get_app_type_label( $type, true );
			$actions[] = [
				'title'  => sprintf( '%s Repository', $plural ),
				'label'  => $plural,
				'url'    => $this->urlmanager->admin_repo_url( '', [ 'type' => $type ] )->url(),
				'icon'   => $data['icon'] ?? 'ti ti-package',
				'active' => $type === $active_type,
			];
		}

		return $actions;
	}

	/**
	 * Build upload cards for every registered app type.
	 *
	 * @return array<int, array{type: string, label: string, description: string, icon: string, url: string}>
	 */
	private function app_type_options() : array {
		$registry = HostedAppsRegistry::instance();
		$options  = [];

		foreach ( $registry->app_types() as $type ) {
			$data = $registry->get_app_type_data( $type ) ?? [];
			$label = $registry->get_app_type_label( $type );
			$options[] = [
				'type'        => $type,
				'label'       => $label,
				// translators: %s: app type in the plural, e.g. "Desktop Apps".
				'description' => $registry->get_app_type_description( $type ) ?? sprintf( smliser__( 'Upload and manage %s.' ), $registry->get_app_type_label( $type, true ) ),
				'icon'        => $data['icon'] ?? 'ti ti-package',
				'url'         => $this->urlmanager->admin_repo_url( 'add-new', [ 'type' => $type ] )->url(),
			];
		}

		return $options;
	}

	/**
	 * Prepare essential application fields
	 * 
	 * @param Request $request
	 * @param AbstractHostedApp|null $app
	 */
	private function prepare_essential_app_fields( Request $request, ?AbstractHostedApp $app = null, ) {
		$type              = $request->getTyped( 'type', 'string', '' );
		$manifest_filename = match( $type ) {
			'wpplugin' => 'readme.txt',
			'wptheme'  => 'style.css',
			default    => 'app.json'
		};

		$owner_option = [];

		if ( $app && $owner = $app->get_owner() ) {
			$owner_option = [
				sprintf( '%s:%s', $owner->get_type(), $owner->get_id() ) => $owner->get_name()
				
			];
		}

		$fields = [
			[
				'label' => __( 'Name', 'smliser' ),
				'help'  => smliser__( 'The name of the application' ),
				'input' => [
					'type'  => 'text',
					'name'  => 'app_name',
					'value' => $app ? $app->get_name() : '',
					'class' => 'app-uploader-form-row',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'required'     => true
					]
				]
			],
			[
				'label' => __( 'Version', 'smliser' ),
				'help'  => \sprintf( smliser__( 'Use %s file to edit %s version' ), $manifest_filename, $type ),
				'input' => [
					'type'  => 'text',
					'name'  => 'app_version',
					'value' => $app ? $app->get_version() : '',
					'class' => 'app-uploader-form-row',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
						'readonly'     => true,
					]
				]
			],
			[
				'label' => __( 'Author Name', 'smliser' ),
				'help'  => sprintf( smliser__( 'Enter the name of the %s author.' ), $type ),
				'input' => [
					'type'  => 'text',
					'name'  => 'app_author',
					'value' => $app ? $app->get_author() : '',
					'class' => 'app-uploader-form-row',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off'
					]
				]
			],
			[
				'label' => __( 'Author Profile URL', 'smliser' ),
				'help'  => sprintf( smliser__( 'Enter the URL of the %s author profile.' ), $type ),
				'input' => [
					'type'  => 'text',
					'name'  => 'app_author_url',
					'value' => $app ? $app->get_author_profile() : '',
					'class' => 'app-uploader-form-row',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off'
					]
				]
			],
			[
				'label' => __( 'Owner', 'smliser' ),
				'help'  => sprintf( 'Select the owner of the %1$s. The owner is the user or organization that hosts and maintains the %1$s in this repository.', HostedAppsRegistry::instance()->get_app_type_label( $type ) ),
				'input' => [
					'type'  => 'select',
					'name'  => 'app_owner_id',
					'value' => key( $owner_option ),
					'class' => 'app-uploader-form-row',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off'
					],
					'options' => $owner_option
				],
			],
			[
				'label' => __( 'Status', 'smliser' ),
				'help'  => sprintf( smliser__( 'Enter the %s status' ), $type ),
				'input' => [
					'type'  => 'select',
					'name'  => 'app_status',
					'value' => $app ? $app->get_status() : 'active',
					'class' => 'app-uploader-form-row',
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off'
					],
					'options' => array_map( 'ucfirst', AbstractHostedApp::STATUSES )
				]
			],
			[
				'label' => smliser__( 'Show on public repository pages' ),
				'help'  => smliser__( 'Choose whether this app appears on public repository pages.' ),
				'input' => [
					'type'    => 'select',
					'name'    => 'app_listed_on_repository',
					'value'   => $app ? ( $app->is_listed_on_repository() ? '1' : '0' ) : '1',
					'class'   => 'app-uploader-form-row',
					'options' => [
						'1' => smliser__( 'Yes' ),
						'0' => smliser__( 'No' ),
					],
				],
			],
			[
				'label' => smliser__( 'Show in the public REST API' ),
				'help'  => smliser__( 'Control public REST app details and listings; release and update checks remain available.' ),
				'input' => [
					'type'    => 'select',
					'name'    => 'app_public_in_rest',
					'value'   => $app ? ( $app->is_public_in_rest() ? '1' : '0' ) : '1',
					'class'   => 'app-uploader-form-row',
					'options' => [
						'1' => smliser__( 'Yes' ),
						'0' => smliser__( 'No' ),
					],
				],
			],
		];

		if ( null !== $app ) {
			return $fields;
		}

		// Publishing asks only for what a new app needs; the rest is on the
		// edit page. The version is asked for unless the package carries it.
		$app_class    = HostedAppsRegistry::instance()->get_app_type_class( $type );
		$from_package = is_string( $app_class ) && is_a( $app_class, AbstractHostedApp::class, true ) && $app_class::version_from_package();
		$upload       = [];

		foreach ( $fields as $field ) {
			$name = $field['input']['name'];

			if ( 'app_status' === $name || ( 'app_version' === $name && $from_package ) ) {
				continue;
			}

			if ( 'app_version' === $name ) {
				$field['help'] = smliser__( 'The version of the package you are uploading, e.g. 1.0.0. Later versions come with new packages.' );
				unset( $field['input']['attr']['readonly'] );
				$field['input']['attr']['required']    = true;
				$field['input']['attr']['placeholder'] = '1.0.0';
			}

			$upload[] = $field;
		}

		return $upload;
	}

	/**
	 * Get page menu args
	 * 
	 * @param Request $request
	 * @param HostedAppsInterface|null $app
	 * @return array
	 */
	public function get_menu_args( Request $request, ?HostedAppsInterface $app = null ) : array {
		$tab      = $request->get( 'tab' ) ?? $request->route_param( 'tab' );
		$type     = (string) ( $app?->get_type() ?? $request->get( 'type', '' ) );
		$app_type = HostedAppsRegistry::instance()->get_app_type_label( $type );
		$app_name = $app?->get_name() ?? '';

		$title = match( $tab ) {
			'monetization'   => sprintf( '%s Monetization', $app_type ),
			'edit'           => sprintf( smliser__( 'Edit %s: %s' ), $app_type, $app_name ),
			'view'           => $app_name,
			'add-new'        => smliser__( 'Add New' ),
			'edit-artifacts' => sprintf( smliser__( '%s Distributable Artifacts' ), $app_type ),
			default          => ''
		};
		
		return [
			'breadcrumbs' => [
				[
					'label' => smliser__( 'Repository' ),
					'url'   => $this->urlmanager->admin_repo_url()->url(),
					'icon'  => 'ti ti-home-filled'
				],

				[
					'label' => HostedAppsRegistry::instance()->get_app_type_label( $type, true ),
					'url'   => $this->urlmanager->admin_repo_url()->add_query_param( 'type', ( $app?->get_type() ?? $request->get( 'type', '' ) ) ),
					'icon'  => 'ti ti-folder-open'
				],
				[
					'label' => $title
				]
			],
			'actions' => [
				[
					'title' => smliser__( 'Edit App' ),
					'label' => smliser__( 'Edit' ),
					'url'   => $this->urlmanager->admin_repo_url( 'edit',
						[
							'app_id' => $app?->get_id() ?? 0,
							'type'   => $type,
						]
					),
					'icon'   => 'ti ti-edit',
					'active' => 'edit' === $tab
				],

				[
					'title' => smliser__( 'View App' ),
					'label' => smliser__( 'View' ),
					'url'   => $this->urlmanager->admin_repo_url( 'view',
						[
							'app_id' => $app?->get_id() ?? 0,
							'type'   => $type,
						]
					),
					'icon'   => 'ti ti-eye',
					'active' => 'view' === $tab
				],

				[
					'title' => smliser__( 'App monetization' ),
					'label' => smliser__( 'Monetization' ),
					'url'   => $this->urlmanager->admin_repo_url( 'monetization',
						[
							'app_id' => $app?->get_id() ?? 0,
							'type'   => $type,
						]
					),
					'icon'   => 'ti ti-basket-dollar',
					'active' => 'monetization' === $tab
				]
			]
		];
	}

	/**
	 * Get the size of an app's stored package.
	 *
	 * @param HostedAppsInterface $app Hosted app instance.
	 * @return int Size in bytes; 0 when no package is stored.
	 */
	private function package_size( HostedAppsInterface $app ) : int {
		return HostedApplicationService::get_package_size( $app );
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
				'title'      => smliser__( 'Add New' ),
				'slug'       => 'add-new',
				'callback'   => [ $this, 'upload_page'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Search Repository' ),
				'slug'       => 'search',
				'callback'   => [$this, 'search_page'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'App Storage' ),
				'slug'       => 'files',
				'callback'   => [$this, 'files_page'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Edit App' ),
				'slug'       => 'edit',
				'callback'   => [$this, 'edit_page'],
				'visibility' => false,
			],
			[
				'title'      => smliser__( 'View App' ),
				'slug'       => 'view',
				'callback'   => [$this, 'view_page'],
				'visibility' => false,
			],
			[
				'title'      => smliser__( 'Monetize App' ),
				'slug'       => 'monetization',
				'callback'   => [$this, 'monetization_page'],
				'visibility' => false,
			],
			[
				'title'      => smliser__( 'Edit App Artifacts' ),
				'slug'       => 'edit-artifacts',
				'callback'   => [$this, 'edit_app_artifacts'],
				'visibility' => false,
			],
		];
	}
	
	public function get_menu_key() : string {
		return 'repository';
	}

	public function get_menu_data() : array {
		return [
			'title'      => smliser__( 'Repository' ),
			'index_title' => smliser__( 'Hosted apps' ),
			'slug'       => 'repository',
			'handler'    => $this,
			'icon'       => 'ti ti-folder-open',
			'visibility' => true
		];
	}
}
