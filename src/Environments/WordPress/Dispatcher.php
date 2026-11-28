<?php
/**
 * Request dispatcher for WordPress.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer
 */

namespace SmartLicenseServer\Environments\WordPress;

use SmartLicenseServer\Admin\ActionHandlers\AccountManagements;
use SmartLicenseServer\Admin\ActionHandlers\AppManagement;
use SmartLicenseServer\Admin\ActionHandlers\AppMonetization;
use SmartLicenseServer\Admin\ActionHandlers\OtherFormsActions;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Cache\CacheRequestController;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Email\RequestController as EmailRequestController;
use SmartLicenseServer\Environments\Application\Web\HttpDispatcher;
use SmartLicenseServer\Environments\RequestDispatcherInterface;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Exceptions\FileRequestException;
use SmartLicenseServer\FileSystem\DownloadsApi\FileRequest;
use SmartLicenseServer\FileSystem\DownloadsApi\FileRequestController;
use SmartLicenseServer\HostedApps\HostingController;
use SmartLicenseServer\FileSystem\FileSystemHelper;
use SmartLicenseServer\Messaging\MessageController;
use SmartLicenseServer\Monetization\Controller;
use SmartLicenseServer\Monetization\Providers\LocalProvider;
use SmartLicenseServer\Routing\Router as CoreRouter;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\SettingsAPI\SettingsController;

/**
 * Dispatches incoming WordPress requests to the appropriate
 * SmartLicenseServer core controllers.
 *
 * Three entry points:
 *  - dispatch_routes() (parse_request): the paths the standalone app serves
 *    and WordPress does not (client dashboard pages, JSON actions and
 *    downloads, the admin JSON actions, repository pages and assets, file
 *    downloads, uploads, purchase pages) go through the standalone
 *    HttpDispatcher, so they reach the same handlers, middleware and
 *    themes. Its CSRFMiddleware is WPCSRFMiddleware here (WordPress nonces).
 *  - init_request() (admin_init, template_redirect): the WordPress rewrite
 *    routes (RoutesManager), then the legacy `action=` form submissions
 *    of the wp-admin pages (registered_handlers).
 *
 * Controllers are resolved from the container and called on instances.
 */
class Dispatcher implements RequestDispatcherInterface {

	/**
	 * The admin JSON action groups of the standalone-only features
	 * (updates, maintenance, themes, extensions). Not served under WordPress:
	 * WordPress updates the plugin, and the updater would write to its files.
	 */
	private const STANDALONE_ONLY_ADMIN_ACTIONS = [ 'update', 'maintenance', 'themes', 'extensions' ];

	/**
	 * The standalone dispatcher, built on first use.
	 */
	private ?HttpDispatcher $http = null;

	public function __construct(
		protected Request $request,
		protected RoutesManager $routes_manager,
		protected Container $container
	) {}

	/**
	 * Map of registered request triggers (the `action` parameter) to the method handling it.
	 *
	 * @var array<string, string> $registered_handlers
	 */
	public static array $registered_handlers = [
		'smliser_admin_download'                     => 'handle_admin_download_request',
		'smliser_download_image'                     => 'handle_proxy_image_request',
		'smliser_save_app'                           => 'handle_save_app_request',
		'smliser_save_wpplugin'                      => 'handle_save_app_request',
		'smliser_save_wptheme'                       => 'handle_save_app_request',
		'smliser_save_software'                      => 'handle_save_app_request',
		'smliser_save_license'                       => 'handle_save_license_request',
		'smliser_remove_licensed_domain'             => 'handle_licensed_domain_removal_request',
		'smliser_app_asset_upload'                   => 'handle_app_asset_upload_request',
		'smliser_app_asset_delete'                   => 'handle_app_asset_delete_request',
		'smliser_app_artifact_upload'                => 'handle_app_artifact_upload_request',
		'smliser_delete_artifact'                    => 'handle_app_artifact_delete_request',
		'smliser_save_monetization_tier'             => 'handle_monetization_tier_form_request',
		'smliser_bulk_action'                        => 'handle_bulk_action_request',
		'smliser_all_actions'                        => 'handle_bulk_action_request',
		'smliser_generate_download_token'            => 'handle_download_token_generation_request',
		'smliser_app_status_action'                  => 'handle_app_status_action_request',
		'smliser_save_monetization_provider_options' => 'handle_save_provider_options_request',
		'smliser_upgrade'                            => 'handle_database_migration_request',
		'smliser_publish_bulk_message'               => 'handle_bulk_message_publish_request',
		'smliser_delete_monetization_tier'           => 'handle_monetization_tier_deletion_request',
		'smliser_toggle_monetization'                => 'handle_toggle_monetization_request',
		'smliser_access_control_save'                => 'handle_access_control_save_request',
		'smliser_access_control_delete'              => 'handle_access_control_delete_request',
		'smliser_delete_org_member'                  => 'handle_smliser_delete_org_member_request',
		'smliser_admin_security_entity_search'       => 'handle_admin_security_entity_search_request',
		'smliser_save_default_email_settings'        => 'handle_default_email_settings_request',
		'smliser_send_test_email'                    => 'handle_email_test_request',
		'smliser_save_email_provider_settings'       => 'handle_save_email_provider_request',
		'smliser_save_system_options'                => 'handle_save_system_settings_request',
		'smliser_save_route_options'                 => 'handle_save_routes_settings_request',
		'smliser_toggle_email_template'              => 'handle_save_email_template_toggle_request',
		'smliser_preview_email_template'             => 'handle_preview_email_template_request',
		'smliser_save_email_template'                => 'handle_save_email_template_request',
		'smliser_reset_email_template'               => 'handle_reset_email_template_request',
		'smliser_delete_license'                     => 'handle_license_delete_request',

		'smliser_save_cache_adapter_settings'  => 'handle_save_cache_adapter_settings_request',
		'smliser_test_cache_adapter_settings'  => 'handle_test_cache_adapter_settings_request',
		'smliser_cache_get_stats'              => 'handle_get_cache_stats_request',
		'smliser_cache_clear_all'              => 'handle_clear_all_cache_request',
		'smliser_cache_flush_expired'          => 'handle_flush_expired_cache_request',
		'smliser_reset_cache_adapter_settings' => 'handle_reset_cache_adapter_settings_request',
	];

	/*
	|-----------------------------------------
	| Routes shared with the standalone app
	|-----------------------------------------
	*/

	/**
	 * Serve the paths the standalone app routes and WordPress does not.
	 *
	 * Hooked to parse_request, so it runs before WordPress queries posts or
	 * redirects canonical URLs. Paths outside served_prefixes() are left to
	 * WordPress.
	 *
	 * @param mixed $wp The WP instance (unused).
	 * @return void
	 */
	public function dispatch_routes( mixed $wp = null ) : void {
		$path = $this->app_path();

		if ( ! $this->is_served( $path ) ) {
			return;
		}

		$admin_json = $this->admin_json_prefix();

		// The admin JSON root with a legacy `action=` (the database upgrade button).
		if ( $path === $admin_json && $this->has_legacy_action() ) {
			$this->dispatch_legacy_action();
			return;
		}

		foreach ( self::STANDALONE_ONLY_ADMIN_ACTIONS as $group ) {
			if ( $this->path_in( $path, $admin_json . '/' . $group ) ) {
				$this->finish( Response::json(
					[
						'success' => false,
						'data'    => [ 'message' => smliser__( 'The requested resource could not be found.' ) ],
					],
					404
				) );
			}
		}

		$this->refresh_script_token();

		$this->finish( $this->http()->dispatch( $this->request ) );
	}

	/**
	 * The standalone dispatcher, with the standalone app's routes.
	 *
	 * @return HttpDispatcher
	 */
	protected function http() : HttpDispatcher {
		return $this->http ??= ( new HttpDispatcher( new CoreRouter(), $this->container ) )->registerCoreRoutes();
	}

	/**
	 * The URL prefixes served through the standalone dispatcher.
	 *
	 * @return string[]
	 */
	protected function served_prefixes() : array {
		$urlmanager = $this->urlmanager();

		return array_values( array_filter( array_map(
			static fn( string $prefix ) : string => trim( $prefix, '/' ),
			[
				$urlmanager->client_dashboard_url_prefix(),
				$this->admin_json_prefix(),
				$urlmanager->repository_url_prefix(),
				$urlmanager->downloads_url_prefix(),
				$urlmanager->admin_downloads_url_prefix(),
				$urlmanager->uploads_url_prefix(),
				LocalProvider::PURCHASE_PATH,
			]
		) ) );
	}

	/**
	 * Whether a path is served through the standalone dispatcher.
	 *
	 * @param string $path Path relative to the site root, without slashes around it.
	 * @return bool
	 */
	protected function is_served( string $path ) : bool {
		foreach ( $this->served_prefixes() as $prefix ) {
			if ( $this->path_in( $path, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The admin JSON actions' path: <admin prefix>/admin/json.
	 *
	 * @return string
	 */
	protected function admin_json_prefix() : string {
		return trim( $this->urlmanager()->admin_url_prefix(), '/' ) . '/admin/json';
	}

	/**
	 * The request path relative to the site's home URL, without slashes around it.
	 *
	 * @return string
	 */
	protected function app_path() : string {
		$path = '/' . trim( $this->request->path(), '/' );
		$base = rtrim( (string) $this->urlmanager()->url()->get_path(), '/' );

		if ( '' !== $base && ( $path === $base || str_starts_with( $path, $base . '/' ) ) ) {
			$path = substr( $path, strlen( $base ) );
		}

		return trim( $path, '/' );
	}

	/**
	 * Whether a path is a prefix or below it.
	 *
	 * @param string $path
	 * @param string $prefix
	 * @return bool
	 */
	private function path_in( string $path, string $prefix ) : bool {
		$prefix = trim( $prefix, '/' );

		return '' !== $prefix && ( $path === $prefix || str_starts_with( $path, $prefix . '/' ) );
	}

	/**
	 * Print the CSRF token for this WordPress user on the themed pages.
	 *
	 * AssetsManager builds smliser_var before WordPress knows the user, so
	 * the token (a WordPress nonce, see WPCSRFMiddleware) is set here.
	 *
	 * @return void
	 */
	protected function refresh_script_token() : void {
		$assets = $this->container->get( AssetsManager::class );
		$vars   = $assets->get_js_constant( 'smliser_var' ) ?? [];

		$assets->unregister_js_constant( 'smliser_var' );
		$assets->register_js_constant( 'smliser_var', array_merge( $vars, [ 'csrf_token' => WPCSRFMiddleware::token() ] ) );
	}

	/**
	 * Send a response and end the request.
	 *
	 * @param Response $response
	 * @return never
	 */
	protected function finish( Response $response ) : never {
		$response->send();
		$response->stop();
	}

	protected function urlmanager() : URLManager {
		return $this->container->get( URLManager::class );
	}

	/*
	|------------------------------------------------------
	| WordPress rewrite routes and legacy form submissions
	|------------------------------------------------------
	*/

	/**
	 * Handle incoming requests for this application.
	 *
	 * If a request matches any of this application action or registered rewrite rules,
	 * we pass such request to Smart License Server, prempt futher WordPress execution and
	 * terminate the request.
	 */
	public function init_request() : void {

		$found_page = $this->routes_manager->get_router()->match( $this->app_path() );

		if ( $found_page && null !== $found_page['handler'] ) {
			$this->request->set_params( $found_page['params'] );
			$handler = $found_page['handler'];

			// [ Dispatcher::class, 'method' ] routes run on this instance.
			if ( is_array( $handler ) && is_string( $handler[0] ) && is_a( $handler[0], self::class, true ) ) {
				$handler = [ $this, $handler[1] ];
			}

			$this->finish( $handler( $this->request ) );
		}

		if ( $this->has_legacy_action() ) {
			$this->dispatch_legacy_action();
		}
	}

	/**
	 * Whether the request names a registered legacy `action`.
	 *
	 * @return bool
	 */
	protected function has_legacy_action() : bool {
		$trigger = $this->request->get( 'action' );

		return is_string( $trigger ) && isset( static::$registered_handlers[ $trigger ] );
	}

	/**
	 * Run the handler of the request's legacy `action` and end the request.
	 *
	 * @return void
	 */
	protected function dispatch_legacy_action() : void {
		$method = static::$registered_handlers[ (string) $this->request->get( 'action' ) ];

		$this->finish( $this->{$method}( $this->request ) );
	}

	/*
	|----------------------------
	| Security guard helpers
	|----------------------------
	*/

	/**
	 * Verify WordPress nonce from the request.
	 *
	 * Checks the X-CSRF-Token header scripts send (smliser_var.csrf_token),
	 * the `security` param (AJAX convention), the `_wpnonce` param (form
	 * convention), then the X-WP-Nonce header.
	 *
	 * @param  Request $request
	 * @param  string  $action   Expected nonce action.
	 * @return bool
	 */
	protected function verify_nonce( Request $request, string $action = WPCSRFMiddleware::NONCE_ACTION ) : bool {
		$candidates = [
			$request->get_header( 'X-CSRF-Token' ),
			$request->get( 'security', null, false ),
			$request->get( 'smliser_nonce', null, false ),
			$request->get( '_wpnonce', null, false ),
			$request->get( '_token', null, false ),
			$request->get_header( 'X-WP-Nonce' ),
		];

		foreach ( $candidates as $nonce ) {
			if ( is_string( $nonce ) && '' !== $nonce && false !== wp_verify_nonce( $nonce, $action ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Verify the current user has the required capability.
	 *
	 * @param  string $capability
	 * @return bool
	 */
	protected function verify_capability( string $capability ) : bool {
		if ( 'super_admin' === $capability ) {
			return is_super_admin();
		}

		return current_user_can( $capability );
	}

	/**
	 * Guard a request with nonce + capability check.
	 *
	 * Sends a JSON 401 and stops execution if either check fails.
	 *
	 * @param  Request $request
	 * @param  string  $capability   WordPress capability or 'super_admin'.
	 * @param  string  $nonce_action Nonce action string.
	 * @return void
	 */
	protected function guard(
		Request $request,
		string $capability = 'manage_options',
		string $nonce_action = WPCSRFMiddleware::NONCE_ACTION
	) : void {
		if ( ! $this->verify_nonce( $request, $nonce_action ) ) {
			smliser_send_json_error( [ 'message' => __( 'Security check failed.', 'smliser' ) ], 401 );
		}

		if ( ! $this->verify_capability( $capability ) ) {
			smliser_send_json_error( [ 'message' => __( 'You do not have the required permission to perform this action.', 'smliser' ) ], 401 );
		}
	}

	/**
	 * Resolve a service from the container.
	 *
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T
	 */
	protected function service( string $class ) : object {
		return $this->container->get( $class );
	}

	/*
	|----------------------------
	| Concrete implementations
	|----------------------------
	*/

	public function handle_public_package_download_request( Request $request ) : Response {
		$app_type = $request->get( 'download_type' );

		if ( ! $request->hasValue( 'app_slug_filename' ) ) {
			smliser_abort_request(
				sprintf(
					smliser__( '%s file not found.' ),
					$app_type
				),
				smliser__( 'File Not Found' ),
				[ 'response' => 404 ]
			);
		}

		$app_slug_filename = FileSystemHelper::sanitize_filename( $request->get( 'app_slug_filename', '', false ) );

		$ext = FileSystemHelper::get_extension( $app_slug_filename );

		if ( '' !== $ext && 'zip' !== $ext ) {
			smliser_abort_request(
				sprintf(
					smliser__( '%s file extension must be ".zip".' ),
					$app_type
				),
				smliser__( 'Bad Request' ),
				[ 'response' => 400 ]
			);
		}

		$app_slug = FileSystemHelper::remove_extension( $app_slug_filename );

		$file_request = new FileRequest( [
			'app_type'       => $app_type,
			'app_slug'       => $app_slug,
			'download_token' => $request->get( 'download_token' ),
			'authorization'  => $request->get_header( 'Authorization' ),
		], $request->get_headers(), $request->method(), $request->uri() );

		$response = $this->service( FileRequestController::class )->get_application_zip_file( $file_request );

		if ( $response->ok() && ! $response->is_valid_zip_file() ) {
			$response->set_exception( new FileRequestException( 'file_corrupted' ) );
		}

		return $response;
	}

	public function handle_public_artifact_download_request( Request $request ) : Response {

		$file_request = new FileRequest(
			$request->get_params(),
			$request->get_headers(),
			$request->method(),
			$request->uri()
		);

		$file_request->set( 'artifact_filename', $request->get( 'filename' ) );

		$file_request->remove( 'filename' );

		return $this->service( FileRequestController::class )->get_application_artifact_file( $file_request );
	}

	public function handle_admin_download_request( Request $request ) : Response {
		$download_token = (string) $request->get( 'download_token', '', false );

		if ( ! wp_verify_nonce( $download_token, 'smliser_download_token' ) ) {
			smliser_abort_request(
				__( 'Expired download link, please refresh current page.', 'smliser' ),
				smliser__( 'Expired Link' ),
				[ 'response' => 400 ]
			);
		}

		if ( ! current_user_can( 'install_plugins' ) ) {
			smliser_abort_request(
				__( 'You are not authorized to perform this action.', 'smliser' ),
				smliser__( 'Unauthorized Download' ),
				[ 'response' => 403 ]
			);
		}

		$type = $request->get( 'type' );
		$id   = $request->get( 'id' );

		if ( empty( $type ) ) {
			smliser_abort_request(
				__( 'Please specify the download type.', 'smliser' ),
				smliser__( 'Download Type Missing' ),
				[ 'response' => 400 ]
			);
		}

		$file_request = new FileRequest( [
			'app_type'   => $type,
			'app_id'     => $id,
			'license_id' => $id,
		], $request->get_headers(), $request->method(), $request->uri() );

		$controller = $this->service( FileRequestController::class );

		return 'license_document' === $type
			? $controller->get_admin_license_document( $file_request )
			: $controller->get_admin_application_zip_file( $file_request );
	}

	public function handle_license_document_download_request( Request $request ) : Response {
		$file_request = new FileRequest(
			$request->get_params(),
			$request->get_headers(),
			$request->method(),
			$request->uri()
		);

		return $this->service( FileRequestController::class )->get_license_document( $file_request );
	}

	public function handle_app_asset_request( Request $request ) : Response {
		$file_request = new FileRequest( [
			'app_type'   => $request->get( 'app_type' ),
			'app_slug'   => $request->get( 'app_slug' ),
			'asset_name' => $request->get( 'asset_name' ),
		], $request->get_headers(), $request->method(), $request->uri() );

		return $this->service( FileRequestController::class )->get_app_static_asset( $file_request );
	}

	public function handle_uploads_dir_request( Request $request ) : Response {
		$path = smliser_sanitize_path( (string) $request->get( 'smliser_upload_path', '' ) );

		if ( $path instanceof Exception ) {
			smliser_abort_request(
				__( 'Please provide a valid file path', 'smliser' ),
				smliser__( 'Bad Request' ),
				[ 'response' => 400 ]
			);
		}

		$file_request = new FileRequest( [
			'file_path' => $path,
		], $request->get_headers(), $request->method(), $request->uri() );

		return $this->service( FileRequestController::class )->get_uploads_dir_asset( $file_request );
	}

	public function handle_proxy_image_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		$image_url = $request->get( 'image_url' )
			?: smliser_abort_request( smliser__( 'Image URL is required' ) );

		$file_request = new FileRequest( [
			'asset_url'  => $image_url,
			'asset_name' => $request->get( 'asset_name', '' ),
		], $request->get_headers(), $request->method(), $request->uri() );

		return $this->service( FileRequestController::class )->get_proxy_asset( $file_request );
	}

	public function handle_save_app_request( Request $request ) : Response {
		$this->guard( $request, 'install_plugins' );

		return $this->service( AppManagement::class )->handle_save_app_request( $request );
	}

	public function handle_app_asset_upload_request( Request $request ) : Response {
		$this->guard( $request, 'install_plugins' );

		return $this->service( AppManagement::class )->handle_app_asset_upload_request( $request );
	}

	public function handle_app_asset_delete_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( AppManagement::class )->handle_app_asset_delete_request( $request );
	}

	public function handle_app_artifact_upload_request( Request $request ) : Response {
		$this->guard( $request, 'install_plugins' );

		return $this->service( AppManagement::class )->handle_app_artifact_upload_request( $request );
	}

	public function handle_app_artifact_delete_request( Request $request ) : Response {
		$this->guard( $request, 'install_plugins' );

		return $this->service( AppManagement::class )->handle_app_artifact_delete_request( $request );
	}

	public function handle_save_license_request( Request $request ) : Response {
		$this->guard( $request, 'install_plugins' );

		return $this->service( AppMonetization::class )->handle_save_license_request( $request );
	}

	public function handle_bulk_action_request( Request $request ) : Response {
		$table_nonce_verified = wp_verify_nonce( (string) $request->get( 'smliser_table_nonce', '', false ), 'smliser_table_nonce' );

		if ( ! $table_nonce_verified && ! $this->verify_nonce( $request ) ) {
			smliser_send_json_error( [ 'message' => __( 'Security check failed.', 'smliser' ) ], 401 );
		}

		if ( ! $this->verify_capability( 'manage_options' ) ) {
			smliser_send_json_error( [ 'message' => __( 'You do not have the required permission to perform this action.', 'smliser' ) ], 401 );
		}

		$context = $request->get( 'context' )
			?? smliser_abort_request( smliser__( 'Bulk action context is required' ), smliser__( 'Context Required' ), [ 'status_code' => 400 ] );

		$handler = $this->resolve_bulk_action_controller( $context );

		if ( 'repository' === $context ) {
			$app_ids = $this->normalize_app_ids_form_input( (array) $request->get( 'ids', [] ) );

			$request->set( 'ids', $app_ids );
		}

		return $handler( $request );
	}

	public function handle_monetization_tier_form_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( AppMonetization::class )->handle_monetization_tier_form_request( $request );
	}

	public function handle_save_routes_settings_request( Request $request ) : Response {
		$this->guard( $request, 'super_admin' );

		$response = $this->service( SettingsController::class )->save_routing_settings( $request );

		if ( $response->ok() ) {
			\flush_rewrite_rules();
		}

		return $response;
	}

	public function handle_save_email_template_toggle_request( Request $request ) : Response {
		$this->guard( $request, 'super_admin' );

		return $this->service( SettingsController::class )->toggle_email_template( $request );
	}

	public function handle_download_token_generation_request( Request $request ) : Response {
		$this->guard( $request, 'install_plugins' );

		return $this->service( AppMonetization::class )->handle_download_token_generation_request( $request );
	}

	public function handle_app_status_action_request( Request $request ) : Response {
		$this->guard( $request, 'install_plugins' );

		return $this->service( AppManagement::class )->handle_app_status_action_request( $request );
	}

	public function handle_database_migration_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		$settings     = $this->service( Settings::class );
		$repo_version = (string) $settings->get( 'smliser_repo_version', '' );

		if ( '' !== $repo_version && version_compare( $repo_version, SMLISER_VER, '>=' ) ) {
			smliser_send_json_error( [ 'message' => smliser__( 'No upgrade needed' ) ] );
		}

		$installer = $this->service( Installer::class );
		$result    = $installer->install();

		if ( true === $result ) {
			$result = $installer->db_migrate();
		}

		if ( $result instanceof Exception ) {
			smliser_send_json_error( [ 'message' => $result->get_error_message() ], 500 );
		}

		$settings->set( 'smliser_repo_version', SMLISER_VER );

		return Response::json( [
			'success' => true,
			'data'    => [
				'message' => sprintf(
					/* translators: 1: previous version, 2: new version */
					smliser__( 'The repository has been migrated from version "%s" to version "%s".' ),
					$repo_version,
					SMLISER_VER
				),
			],
		] );
	}

	public function handle_save_provider_options_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( AppMonetization::class )->handle_save_provider_options_request( $request );
	}

	public function handle_toggle_monetization_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( AppMonetization::class )->handle_toggle_monetization_request( $request );
	}

	public function handle_monetization_tier_deletion_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( AppMonetization::class )->handle_monetization_tier_deletion_request( $request );
	}

	public function handle_licensed_domain_removal_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( AppMonetization::class )->handle_licensed_domain_removal_request( $request );
	}

	public function handle_bulk_message_publish_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		$response = $this->service( OtherFormsActions::class )->handle_bulk_message_publish_request( $request );

		if ( $response->ok() && $response->is_json_response() ) {
			$body                         = (array) $response->get_body();
			$body['data']['redirect_url'] = $this->urlmanager()
				->admin_broadcasts_page_url( 'edit', [ 'msg_id' => $request->get( 'message_id' ) ] )
				->url();

			$response->set_body( $body );
		}

		return $response;
	}

	public function handle_access_control_save_request( Request $request ) : Response {
		$this->guard( $request, 'super_admin' );

		return $this->service( AccountManagements::class )->handle_access_control_save_request( $request );
	}

	public function handle_access_control_delete_request( Request $request ) : Response {
		$this->guard( $request, 'super_admin' );

		return $this->service( AccountManagements::class )->handle_access_control_delete_request( $request );
	}

	public function handle_admin_security_entity_search_request( Request $request ) : Response {
		$this->guard( $request, 'super_admin' );

		return $this->service( AccountManagements::class )->handle_admin_security_entity_search_request( $request );
	}

	public function handle_smliser_delete_org_member_request( Request $request ) : Response {
		$this->guard( $request, 'super_admin' );

		return $this->service( AccountManagements::class )->handle_delete_org_memeber_request( $request );
	}

	public function handle_default_email_settings_request( Request $request ) : Response {
		$this->guard( $request, 'super_admin' );

		return $this->service( EmailRequestController::class )->save_default_email_options( $request );
	}

	public function handle_email_test_request( Request $request ) : Response {
		$this->guard( $request, 'super_admin' );

		return $this->service( EmailRequestController::class )->send_test_email( $request );
	}

	public function handle_save_email_provider_request( Request $request ) : Response {
		$this->guard( $request, 'super_admin' );

		return $this->service( EmailRequestController::class )->save_provider_settings( $request );
	}

	public function handle_save_system_settings_request( Request $request ) : Response {
		$this->guard( $request );

		return $this->service( SettingsController::class )->save_general_settings( $request );
	}

	public function handle_preview_email_template_request( Request $request ) : Response {
		$this->guard( $request );

		return $this->service( SettingsController::class )->preview_email_template( $request );
	}

	public function handle_save_email_template_request( Request $request ) : Response {
		$this->guard( $request );

		return $this->service( SettingsController::class )->save_email_template( $request );
	}

	public function handle_reset_email_template_request( Request $request ) : Response {
		$this->guard( $request );

		return $this->service( SettingsController::class )->reset_email_template( $request );
	}

	public function handle_license_delete_request( Request $request ) : Response {
		if ( ! $this->verify_nonce( $request, 'smliser_delete_license_nonce' ) ) {
			$this->guard( $request, 'manage_options' );
		} elseif ( ! $this->verify_capability( 'manage_options' ) ) {
			smliser_send_json_error( [ 'message' => __( 'You do not have the required permission to perform this action.', 'smliser' ) ], 401 );
		}

		return $this->service( AppMonetization::class )->handle_license_delete_request( $request );
	}

	public function handle_save_cache_adapter_settings_request( Request $request ) : Response {
		$this->guard( $request );

		return $this->service( CacheRequestController::class )->save_adapter_settings( $request );
	}

	public function handle_test_cache_adapter_settings_request( Request $request ) : Response {
		$this->guard( $request );

		return $this->service( CacheRequestController::class )->test_cache_adapter_settings( $request );
	}

	public function handle_get_cache_stats_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( CacheRequestController::class )->get_cache_stats( $request );
	}

	public function handle_clear_all_cache_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( CacheRequestController::class )->clear_all_cache( $request );
	}

	public function handle_flush_expired_cache_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( CacheRequestController::class )->flush_expired_cache();
	}

	public function handle_reset_cache_adapter_settings_request( Request $request ) : Response {
		$this->guard( $request, 'manage_options' );

		return $this->service( CacheRequestController::class )->reset_cache_adapter_settings( $request );
	}

	/**
	 * Render the client dashboard the way the standalone app does
	 * (ClientDashboard\Page\Dispatcher, ClientDashboardRegistry, the theme).
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function render_client_dashboard( Request $request ) : Response {
		$this->refresh_script_token();

		return $this->http()->dispatch( $request );
	}

	/*
	|----------------
	| UTILITY METHODS
	|----------------
	*/

	/**
	 * Normalize app_type:app-slug form input to associative array.
	 *
	 * @param  array $app_ids
	 * @return array
	 */
	protected function normalize_app_ids_form_input( array $app_ids ) : array {
		$normalized = [];

		foreach ( $app_ids as $item ) {
			[ $type, $slug ] = array_pad( explode( ':', (string) $item, 2 ), 2, '' );

			if ( ! empty( $type ) && ! empty( $slug ) ) {
				$normalized[] = [ 'app_type' => $type, 'app_slug' => $slug ];
			}
		}

		return $normalized;
	}

	/**
	 * Resolve the bulk action controller for the given context.
	 *
	 * @param  string $context
	 * @return callable
	 */
	protected function resolve_bulk_action_controller( $context ) : callable {
		switch ( (string) $context ) {
			case 'license':
				return [ $this->service( Controller::class ), 'license_bulk_action' ];
			case 'repository':
				return [ $this->service( HostingController::class ), 'app_bulk_action' ];
			case 'bulk-message':
				return [ $this->service( MessageController::class ), 'bulk_message_action' ];
			default:
				return function() use ( $context ) {
					smliser_abort_request( sprintf( smliser__( 'Bulk action cannot be handled for "%s"' ), $context ) );
				};
		}
	}
}
