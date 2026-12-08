<?php
/**
 * Software Hosting Controller class file
 * 
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps
 * @since 0.2.0
 */
namespace SmartLicenseServer\HostedApps;

use SmartLicenseServer\Background\Jobs\Apps\NotifyAppUpdateJob;
use SmartLicenseServer\Background\Jobs\Apps\SendAppOwnershipChangedEmailJob;
use SmartLicenseServer\Background\Jobs\Apps\SendAppPublishedEmailJob;
use SmartLicenseServer\Background\Jobs\Apps\SendAppStatusChangedEmailJob;
use SmartLicenseServer\Background\Jobs\Apps\SendAppUpdatedEmailJob;
use Callismart\Background\Queue\JobQueue;
use Callismart\Background\Queue\QueueAwareTrait;
use Callismart\Cache\Cache;
use Callismart\Cache\CacheGroup;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\Exceptions\StorageException;
use SmartLicenseServer\FileSystem\FileSystemHelper;
use SmartLicenseServer\HostedApps\Storage\AppFile;
use SmartLicenseServer\HostedApps\Storage\AppStorage;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\SecurityAwareTrait;
use SmartLicenseServer\Utils\SanitizeAwareTrait;

/**
 * Software Hosting Controller handles HTTP request and response for hosted applications.
 */
class HostingController {
	use SanitizeAwareTrait, SecurityAwareTrait, QueueAwareTrait;

	/**
	 * The app activity log, created on first use.
	 *
	 * @var AppActivityLog|null
	 */
	protected ?AppActivityLog $activity_log = null;

	public function __construct(
		protected URLManager $urlmanager,
		Guard $guard,
		protected Cache $cache,
		JobQueue $job_queue
		
	) {
		$this->guard     = $guard;
		$this->job_queue = $job_queue;
	}

	/*
	|---------------------------
	| CREATE OPERATION METHODS
	|---------------------------
	*/

	/**
	 * Responds to requests to create or update an application.
	 *
	 * Creating needs hosted_apps.create, updating hosted_apps.update.
	 *
	 * @param Request $request
	 * @param bool    $create_missing Create the app when the slug given names none (the REST
	 *                                API's create and upsert); otherwise a slug must name an app.
	 */
	public function save_app( Request $request, bool $create_missing = false ) {
		try {
			static::check_permissions( 'hosted_apps.create', 'hosted_apps.update' );

			$app_type = $request->get( 'app_type', null );

			if ( ! $app_type ) {
				throw new RequestException( 'invalid_parameter_type', smliser__( 'The app_type parameter is required.' ) , [ 'status' => 400 ] );
			}

			$registry = HostedAppsRegistry::instance();

			if ( ! $registry->is_app_type_registered( $app_type ) ) {
				throw new RequestException( 'invalid_input', sprintf( smliser__( 'The app type "%s" is not supported' ), $app_type ) , [ 'status' => 400 ] );
			}
			
			$app_id    = (int) $request->getTyped( 'app_id', 'int', 0 );
			$app_slug  = (string) $request->getTyped( 'app_slug', 'string', '' );
			$app_class = $registry->get_app_type_class( $app_type );

			$init_method = $app_id ? 'get_app_by_id' : 'get_app_by_slug';
			$arg         = $app_id ? $app_id : $app_slug;

			if ( ! $app_class || ! class_exists( $app_class ) ) {
				throw new RequestException( 'invalid_input', sprintf( smliser__( 'App class for type "%s" not found.' ), $app_type ) , [ 'status' => 400 ] );
			}
			
			if ( $arg ) {
				$app = HostedApplicationService::$init_method( $app_type, $arg );

				if ( null === $app && $create_missing && ! $app_id ) {
					$app = new $app_class;
				}
			} else {
				$app = new $app_class;
			}

			if ( ! $app instanceof AbstractHostedApp ) {
				throw new RequestException( 'invalid_input', smliser__( 'Sorry there is no app matching the provided slug or ID.' ) , [ 'status' => 404 ] );
			}

			// The main package is always the latest release: its version only
			// changes together with a new package (checked before saving).
			$version_before = $app->exists() ? $app->get_version() : '';

			// The entry check allows either; each case needs its own.
			static::check_permissions( $app->exists() ? 'hosted_apps.update' : 'hosted_apps.create' );

			static::check_app_ownership( $app );

			$name = $request->get( 'app_name', null );
			
			if ( ! $app->exists() && empty( $name ) ) {
				throw new RequestException( 'invalid_input', smliser__( 'Application name is required.' ) , [ 'status' => 400 ] );
			}

			$author = $request->get( 'app_author', null );

			if ( ! $app->exists() && empty( $author ) ) {
				throw new RequestException( 'invalid_input', smliser__( 'Application author name is required.' ) , [ 'status' => 400 ] );
			}

			$app_zip_file = $request->get_file( 'app_zip_file' );
			$author_url   = $request->get( 'app_author_url', '' );
			$version      = $request->get( 'app_version', '' );

			if ( ! $app->get_slug() && ! $request->isEmpty( 'app_slug' ) ) {
				$app->set_slug( $request->get( 'app_slug' ) );
			}

			$app->set_name( $name ?: $app->get_name() );
			$app->set_author( $author ?: $app->get_author() );
			$app->set_author_profile( $author_url ?: $app->get_author_profile() );
			$app->set_version( $version ?: $app->get_version() );
			$app->set_file( $app_zip_file ?? '' );

			/*
			|------------------------------------------
			| Capture pre-save state for job dispatching
			|------------------------------------------
			*/
			$is_new       = ! $app->exists();
			$zip_uploaded = $app_zip_file instanceof \SmartLicenseServer\Core\UploadedFile
							   && $app_zip_file->is_upload_successful();
			$old_owner_id = $app->get_owner_id();
			// Who acts for every owner (the system administrator, a platform role
			// with admin.all_owners) may choose the app's owner.
			$is_admin     = $this->guard->get_principal()?->acts_for_every_owner() ?? false;

			// A version not read from the package is given when the app is
			// published: without it the app would have no version, and the
			// edit page could not give it one without a new package.
			if ( $is_new && ! $app::version_from_package() && '' === trim( $app->get_version() ) ) {
				throw new RequestException(
					'invalid_input',
					smliser__( 'Enter the version of the package you are uploading.' ),
					[ 'status' => 400 ]
				);
			}

			// Only a system administrator chooses an app's owner. Anyone else
			// creates apps for the owner they act for, whatever the request says.
			if ( $app->exists() ) {

				$update_method = "update_{$app_type}";

				// Built-in types may provide specialized update rules. New registered
				// types inherit the common manifest and URL fields by default.
				$updated = method_exists( static::class, $update_method )
					? self::$update_method( $app, $request )
					: $this->update_generic( $app, $request );

				if ( is_smliser_error( $updated ) ) {
					throw $updated;
				}

				if ( $is_admin && $request->hasValue( 'app_owner_id' ) ) {
					$app->set_owner_id( $request->get( 'app_owner_id' ) );
				}

			} elseif ( $is_admin && $request->hasValue( 'app_owner_id' ) ) {
				$app->set_owner_id( $request->get( 'app_owner_id' ) );
			} else {
				$app->set_owner_id( $this->guard->get_principal()?->get_owner()?->get_id() ?? 0 );
			}

			$this->apply_listing_visibility( $app, $request );

			$new_owner_id  = $app->get_owner_id();
			$owner_changed = ! $is_new && $new_owner_id !== $old_owner_id;

			// An app saved without a version (before one was required) may be
			// given one once, without a new package.
			if ( ! $is_new && ! $zip_uploaded && '' !== $version_before && $app->get_version() !== $version_before ) {
				throw new RequestException(
					'package_required',
					sprintf(
						smliser__( 'The version of "%s" changes only with a new package. Upload the ZIP of version %s to change it from %s.' ),
						$app->get_name(),
						$app->get_version(),
						$version_before
					),
					[ 'status' => 400 ]
				);
			}

			$result = $app->save();

			if ( is_smliser_error( $result ) ) {
				throw new RequestException(
					$result->get_error_code() ?: 'save_failed', $result->get_error_message(),
					$result->get_error_data()
				);
			}

			if ( $is_new ) {
				$this->log_activity( $app, AppActivityLog::APP_CREATED, [ 'version' => $app->get_version() ], $request );
			} elseif ( $zip_uploaded ) {
				$this->log_activity( $app, AppActivityLog::PACKAGE_UPDATED, [ 'from' => $version_before, 'to' => $app->get_version() ], $request );
			} else {
				$this->log_activity( $app, AppActivityLog::DETAILS_UPDATED, [], $request );
			}

			if ( $owner_changed ) {
				$this->log_activity( $app, AppActivityLog::OWNER_CHANGED, [ 'from' => $old_owner_id, 'to' => $new_owner_id ], $request );
			}

			if ( ! $request->isEmpty( 'app_status' ) && AbstractHostedApp::STATUS_TRASH !== $request->get( 'app_status' ) ) {
				static::change_app_status( $request, $app );
			}

			/*
			|------------------------------------------
			| Dispatch background jobs
			|------------------------------------------
			*/
			$job_payload = [
				'app_type' => $app->get_type(),
				'app_slug' => $app->get_slug(),
			];

			if ( $is_new ) {
				// New app published.
				$this->dispatch_job( SendAppPublishedEmailJob::class, $job_payload );

			} else {
				// Existing app zip updated — notify owner and licensees.
				if ( $zip_uploaded ) {
					$this->dispatch_job( SendAppUpdatedEmailJob::class, $job_payload );
					$this->dispatch_job( NotifyAppUpdateJob::class, $job_payload );
				}

				// Ownership transferred.
				if ( $owner_changed ) {
					$this->dispatch_job( SendAppOwnershipChangedEmailJob::class, array_merge( $job_payload, [
						'previous_owner_id' => $old_owner_id,
						'new_owner_id'      => $new_owner_id,
					] ) );
				}
			}

			$this->cache->group( CacheGroup::DATA )->invalidate();

			$data = [
				'success' => true,
				'data'    => [
					'message'      => sprintf( '%s saved', HostedAppsRegistry::instance()->get_app_type_label( $app_type ) ),
					'redirect_url' => $this->urlmanager->admin_repo_url( 'edit', [ 'type' => $app_type, 'app_id' => $app->get_id() ]
					)
				]];

			$request->set( 'smliser_resource', $app );

			return Response::json( $data, 200 )
				->set_request( $request )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Apply the common update fields used by hosted app types without a
	 * specialized update_<type>() method.
	 *
	 * @param AbstractHostedApp $app Hosted app.
	 * @param Request           $request Request.
	 * @return true|RequestException
	 */
	protected function update_generic( AbstractHostedApp &$app, Request $request ) : true|RequestException {
		$uploaded_json = $request->get_file( 'app_json_file' );

		if ( $uploaded_json && $uploaded_json->is_upload_successful() ) {
			$manifest = static::extract_app_json_content( $request );
			if ( $manifest instanceof RequestException ) {
				return $manifest;
			}
			$app->set_manifest( $manifest );
		}

		$app->set_download_url( $request->getTyped( 'app_download_url', 'string', '' ) );
		$app->update_meta( 'support_url', $request->get( 'app_support_url', '' ) );
		$app->update_meta( 'homepage_url', $request->get( 'app_homepage_url', '' ) );
		$app->update_meta( 'documentation_url', $request->get( 'app_documentation_url', '' ) );

		return true;
	}

	/**
	 * Apply optional public listing settings from a create or update request.
	 *
	 * Missing values preserve the app's current settings; supplied values
	 * must be valid boolean forms.
	 *
	 * @param AbstractHostedApp $app
	 * @param Request           $request
	 * @return void
	 * @throws RequestException When a setting is not a valid boolean.
	 */
	private function apply_listing_visibility( AbstractHostedApp $app, Request $request ) : void {
		foreach (
			[
				'app_listed_on_repository' => 'set_listed_on_repository',
				'app_public_in_rest'       => 'set_public_in_rest',
			] as $parameter => $setter
		) {
			$value = $request->get( $parameter, null, false );

			if ( null === $value ) {
				continue;
			}

			$visible = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );

			if ( null === $visible ) {
				throw new RequestException(
					'invalid_input',
					smliser__( 'Repository listing settings must be yes or no.' ),
					[ 'status' => 400 ]
				);
			}

			$app->{$setter}( $visible );
		}
	}

	/**
	 * Update a WordPress plugin (update_{$app_type}, see save_app()).
	 * 
	 * @param WPPlugin $plugin The plugin ID.
	 * @param Request $request The request object.
	 * @return true|RequestException
	 */
	protected function update_wpplugin( WPPlugin &$plugin, Request $request ) {
		$manifest = $request->get_file( 'app_json_file' );

		if ( $manifest && $manifest->is_upload_successful() ) {
			$plugin_manifest = static::extract_app_json_content( $request );

			if ( $plugin_manifest instanceof RequestException ) {
				return $plugin_manifest;
			}

			$plugin->set_manifest( $plugin_manifest );
		}

		$plugin->set_download_url( $request->getTyped( 'app_download_url', 'string', '' ) );
		$plugin->update_meta( 'support_url', $request->get( 'app_support_url' ) );
		$plugin->update_meta( 'homepage_url', $request->get( 'app_homepage_url', null ) );

		return true;
	}

	/**
	 * Update a WordPress theme (update_{$app_type}, see save_app()).
	 * 
	 * @param WPTheme $theme
	 * @param Request $request
	 * @return true|RequestException
	 */
	protected function update_wptheme( WPTheme &$theme, Request $request ) {
		$manifest = $request->get_file( 'app_json_file' );

		if ( $manifest && $manifest->is_upload_successful() ) {
			$theme_manifest = static::extract_app_json_content( $request );

			if ( $theme_manifest instanceof RequestException ) {
				return $theme_manifest;
			}

			$theme->set_manifest( $theme_manifest );
		}

		$theme->set_download_url( $request->getTyped( 'app_download_url', 'string', '' ) );
		$theme->update_meta( 'support_url', $request->get( 'app_support_url' ) );
		$theme->update_meta( 'homepage_url', $request->get( 'app_homepage_url', '' ) );
		$theme->update_meta( 'preview_url', $request->get( 'app_preview_url', '' ) );
		$theme->update_meta( 'external_repository_url', $request->get( 'app_external_repository_url', '' ) );

		return true;
	}

	/**
	 * Update software
	 *
	 * @param Software $software
	 * @param Request  $request
	 * @return true|Exception
	 */
	protected function update_software( Software &$software, $request ) {

		// Manifest is optional on update — if no app.json is provided the existing
		// manifest is preserved. Allows CLI callers to update without re-uploading.
		$uploaded_json = $request->get_file( 'app_json_file' );

		if ( $uploaded_json && $uploaded_json->is_upload_successful() ) {
			$manifest = static::extract_app_json_content( $request );

			if ( $manifest instanceof RequestException ) {
				return $manifest;
			}

			$software->set_manifest( $manifest );
		}
		$software->set_download_url( $request->getTyped( 'app_download_url', 'string', '' ) );
		$software->update_meta( 'support_url', $request->get( 'app_support_url' ) );
		$software->update_meta( 'homepage_url', $request->get( 'app_homepage_url', null ) );
		$software->update_meta( 'documentation_url', $request->get( 'app_documentation_url', null ) );
		return true;
	}

	/**
	 * Helper method to extract the app.json file contents from the request.
	 * 
	 * @param Request $request The request object.
	 * @return RequestException|array
	 */
	private function extract_app_json_content( Request $request ) : RequestException|array {
		$uploaded_json = $request->get_file( 'app_json_file' );

		if ( ! $uploaded_json || ! $uploaded_json->is_upload_successful() ) {
			return new RequestException(
				'missing_file',
				smliser__( 'Please upload app.json file using "app_json_file" key in your file parameter.' )
			);
		}

		if ( ! $uploaded_json->is_uploaded_file() ) {
			return new RequestException(
				'missing_file',
				smliser__( 'app.json files must be correctly uploaded.' )
			);
		}

		if ( 'json' !== $uploaded_json->get_canonical_extension() ) {
			return new RequestException(
				'missing_file',
				smliser__( 'app.json files must be a json file.' )
			);
		}

		$contents = $uploaded_json->get_contents();

		if ( false === $contents ) {
			return new RequestException( 'file_read_error', smliser__( 'Unable to read uploaded app.json file.' ) );
		}

		$manifest = json_decode( $contents, true );

		if ( ! is_array( $manifest ) ) {
			return new RequestException( 'invalid_app_json', smliser__( 'Invalid app.json file. JSON could not be parsed.' ) );
		}

		return (array) static::sanitize_deep( $manifest );
	}

	/**
	 * Handles an application's asset upload using a standardized Request object.
	 *
	 * @param Request $request The standardized request object.
	 * @return Response
	 */
	public function app_asset_upload( Request $request ) {
		try {
			static::check_permissions( 'hosted_apps.upload_assets', 'hosted_apps.edit_assets' );

			$app_type   = $request->get( 'app_type' );
			$app_slug   = $request->get( 'app_slug' );
			$asset_type = $request->get( 'asset_type' );

			$missing = [];
			foreach ( \compact( 'app_slug', 'app_type', 'asset_type' ) as $key => $value ) {
				if ( empty( $value ) ) {
					$missing[] = $key;
				}
			}

			if ( ! empty( $missing ) ) {
				throw new RequestException(
					'required_param',
					sprintf( smliser__( 'Missing required parameters: %s' ), implode( ', ', $missing ) )
				);
			}

			unset( $missing );
			
			if ( ! HostedApplicationService::app_type_is_allowed( $app_type ) ) {
				throw new RequestException( 'invalid_input', sprintf( smliser__( 'The app type "%s" is not supported.' ), $app_type ) );
			}

			$app = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app ) {
				throw new RequestException( 'app_not_found' );
			}

			static::check_app_ownership( $app );

			$asset_file = $request->get_files( 'asset_file' );
			
			if ( ! $asset_file || ! ( $asset_file->count() > 0 ) ) {
				throw new RequestException( 'invalid_input', smliser__( 'Upload at least one asset using "asset_file" or "asset_file[]" key in your file parameter name.' ) );
			}

			$repo_class = HostedApplicationService::get_app_repository_class( $app_type );
			
			if ( ! $repo_class ) {
				throw new RequestException( 'internal_server_error', smliser__( 'Unable to resolve repository class.' ) );
			}
			
			if ( $request->isPost() ) {
				$result = $repo_class->safe_assets_upload( $app_slug, $asset_file, $asset_type );
			} else {
				static::check_permissions( 'hosted_apps.edit_assets' );

				$file     = $asset_file->get( 0 );
				$new_name = $request->get( 'asset_name' );

				if ( $new_name ) {
					$file->set_new_name( $new_name );
				}
				$result = $repo_class->put_app_asset( $app_slug, $asset_file->get( 0 ), $asset_type );

				if ( is_smliser_error( $result ) ) {
					throw new RequestException(
						$result->get_error_code() ?: 'asset_upload_failed',
						$result->get_error_message(),
					);
				}
			}

			foreach ( $request->isPost() ? (array) ( $result['uploaded'] ?? [] ) : [ $result ] as $stored ) {
				$this->log_activity( $app, AppActivityLog::ASSET_UPLOADED, [ 'name' => (string) ( $stored['asset_name'] ?? '' ), 'type' => $asset_type ], $request );
			}

			$this->cache->group( CacheGroup::DATA )->invalidate();
			
			return Response::json(
				[ 'success' => true, 'result' => $result ],
				200
			);

		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Handles an application's asset deletion using a standardized Request object.
	 *
	 * @param Request $request The standardized request object.
	 * @return Response
	 */
	public function app_asset_delete( Request $request ) {
		try {
			static::check_permissions( 'hosted_apps.delete_assets' );

			$app_type   = $request->get( 'app_type' );
			$app_slug   = $request->get( 'app_slug' );
			$asset_name = $request->get( 'asset_name' );

			$missing = [];
			foreach ( \compact( 'app_slug', 'app_type' ) as $key => $value ) {
				if ( empty( $value ) ) {
					$missing[] = $key;
				}
			}

			if ( ! empty( $missing ) ) {
				throw new RequestException(
					'required_param',
					sprintf( smliser__( 'Missing required parameters: %s' ), implode( ', ', $missing ) ),
					['status' => 400]
				);
			}

			unset( $missing );

			if ( ! HostedApplicationService::app_type_is_allowed( $app_type ) ) {
				throw new RequestException( 'invalid_input', sprintf( smliser__( 'The app type "%s" is not supported' ), $app_type ), ['status' => 400] );
			}

			$app = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app ) {
				throw new RequestException( 'app_not_found' );
			}

			static::check_app_ownership( $app );

			$repo_class = HostedApplicationService::get_app_repository_class( $app_type );
			
			if ( ! $repo_class ) {
				throw new RequestException( 'internal_server_error', smliser__( 'Unable to resolve repository class.' ), ['status' => 500] );
			}

			$result = $repo_class->delete_asset( $app_slug, $asset_name );

			if ( is_smliser_error( $result ) ) {
				throw new RequestException(
					$result->get_error_code() ?: 'asset_deletion_failed',
					$result->get_error_message(),
					$result->get_error_data()
				);
			}

			$this->log_activity( $app, AppActivityLog::ASSET_DELETED, [ 'name' => (string) $asset_name ], $request );

			$this->cache->group( CacheGroup::DATA )->invalidate();

			return Response::json(
				[ 'success' => true, 'data' => [ 'message' => smliser__( 'Asset deleted successfully.' ) ] ],
				200
			);

		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Handles application artifact upload.
	 * 
	 * @param Request   $request The request object.
	 * @param bool|null $replace Whether the upload replaces an existing artifact; null infers it from the method (PUT/PATCH replace).
	 * @return Response
	 */
	public function app_artifact_upload( Request $request, ?bool $replace = null ) : Response {
		try {
			// Replacing an existing artifact (edit) or storing a new one. The
			// admin forms say which by their method; the REST API says it.
			$is_edit = $replace ?? ( $request->isPut() || $request->isPatch() );
			
			if ( $is_edit ) {
				static::check_permissions( 'hosted_apps.edit_assets' );
			} else {
				static::check_permissions( 'hosted_apps.upload_assets' );
			}

			$app_type = (string) $request->get( 'app_type', '' );
			$app_slug = (string) $request->get( 'app_slug', '' );
			$app      = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app ) {
				throw new RequestException( 'resource_not_found', sprintf( smliser__( 'The %s with slug %s was not found.' ), $app_type, $app_slug ), [ 'status' => 404 ] );
			}

			static::check_app_ownership( $app );

			$registry   = HostedAppsRegistry::instance();
			$repo_class = $registry->get_app_type_directory_class( $app_type );

			if ( ! $repo_class ) {
				throw new RequestException( 'internal_server_error', smliser__( 'Unable to resolve repository class.' ), [ 'status' => 500 ] );
			}

			$current_filename = (string) $request->get( 'artifact_filename', '' );

			if ( $is_edit && '' === $current_filename ) {
				throw new RequestException(
					'required_param',
					smliser__( 'The artifact filename is required.' )
				);
			}
			
			$canonical_filename = (string) $request->get( 'canonical_filename', '' );

			if ( ! $canonical_filename ) {
				throw new RequestException( 'required_param', smliser__( 'The canonical filename for this artifact is required.' ) );
			}

			// Redundant is better.
			$contains_dir_seps = str_contains( $canonical_filename, DIRECTORY_SEPARATOR )
				|| str_contains( $canonical_filename, '/' ) || str_contains( $canonical_filename, '\\' );

			if ( $contains_dir_seps ) {
				throw new RequestException( 'invalid_input', smliser__( 'The artifact name must not contain directory separators.' ) );
			}

			unset( $contains_dir_seps );

			$artifact_file      = $request->get_file( 'artifact_file' );
			$canonical_filename = FileSystemHelper::sanitize_filename( $canonical_filename );

			if ( '' === $canonical_filename ) {
				throw new RequestException(
					'invalid_input',
					smliser__( 'The artifact filename is invalid.' )
				);
			}

			if ( null === $artifact_file ) {

				if ( ! $is_edit ) {
					throw new RequestException( 'required_param', smliser__( 'Please upload the artifact file using "artifact_file" as file parameter key.' ) );
				}

				$response_data = $repo_class->rename_artifact( $app->get_slug(), $current_filename, $canonical_filename );

			} else {
				$artifact_file->set_new_name( $canonical_filename );
				
				$response_data = $repo_class->upload_artifact( [
					'app_slug'     => $app->get_slug(),
					'file'         => $artifact_file,
					'new_filename' => $canonical_filename,
					'filename'     => $current_filename,
					'overwrite'    => $is_edit
				] );
			}

			if ( $response_data instanceof Exception ) {
				throw new RequestException(
					$response_data->get_error_code(),
					$response_data->get_error_message(),
					$response_data->get_error_data()
				);
			}

			$stored_name = (string) ( $response_data['filename'] ?? $canonical_filename );

			if ( null === $artifact_file ) {
				$this->log_activity( $app, AppActivityLog::ARTIFACT_RENAMED, [ 'from' => $current_filename, 'to' => $stored_name ], $request );
			} else {
				$this->log_activity( $app, $is_edit ? AppActivityLog::ARTIFACT_REPLACED : AppActivityLog::ARTIFACT_UPLOADED, [ 'name' => $stored_name ], $request );
			}

			$response_data['download_url'] = $this->urlmanager->app_artifact_download_url(
				$app->get_type(),
				$app->get_slug(),
				$response_data['filename']
			);
			$response = ['success' => true, 'data' => $response_data ];

			return Response::json( $response, 200 );
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Handles application artifact deletion.
	 *
	 * @param Request $request The request object.
	 * @return Response
	 */
	public function app_artifact_delete( Request $request ) : Response {
		try {
			static::check_permissions( 'hosted_apps.delete_assets', 'hosted_apps.edit_assets' );

			$app_type          = (string) $request->get( 'app_type', '' );
			$app_slug          = (string) $request->get( 'app_slug', '' );
			$artifact_filename = (string) $request->get( 'artifact_filename', '' );

			$app = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app ) {
				throw new RequestException(
					'resource_not_found',
					sprintf(
						smliser__( 'The %s with slug "%s" was not found.' ),
						$app_type,
						$app_slug
					),
					[ 'status' => 404 ]
				);
			}

			static::check_app_ownership( $app );

			if ( '' === $artifact_filename ) {
				throw new RequestException(
					'required_param',
					smliser__( 'The artifact filename is required.' )
				);
			}

			if (
				str_contains( $artifact_filename, '/' ) ||
				str_contains( $artifact_filename, '\\' )
			) {
				throw new RequestException(
					'invalid_input',
					smliser__( 'The artifact filename must not contain directory separators.' )
				);
			}

			$registry   = HostedAppsRegistry::instance();
			$repo_class = $registry->get_app_type_directory_class( $app_type );

			if ( ! $repo_class ) {
				throw new RequestException(
					'internal_server_error',
					smliser__( 'Unable to resolve repository class.' ),
					[ 'status' => 500 ]
				);
			}

			$response = $repo_class->delete_artifact( $app->get_slug(), $artifact_filename );

			if ( $response instanceof Exception ) {
				throw new RequestException(
					$response->get_error_code(),
					$response->get_error_message(),
					$response->get_error_data()
				);
			}

			$this->log_activity( $app, AppActivityLog::ARTIFACT_DELETED, [ 'name' => $artifact_filename ], $request );

			$response_data = [
				'success' => true,
				'message' => smliser__( 'Deleted successfully' ),
				'data'    => [
					'filename' => $artifact_filename,
					'deleted'  => true,
				],
			];

			return Response::json( $response_data, 200 );
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Perform a status change on a hosted app.
	 *
	 * @param Request $request The request object.
	 * @param AbstractHostedApp|null $app
	 * @return Response
	 */
	public function change_app_status( Request $request, ?AbstractHostedApp $app = null ) : Response {
		try {
			static::check_permissions( 'hosted_apps.change_status' );

			$app_slug = $request->get( 'app_slug' );
			$app_type = $request->get( 'app_type' );
			$app      = $app ?? HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app ) {
				throw new RequestException( 'resource_not_found', sprintf( smliser__( 'The %s with slug %s was not found' ), $app_type, $app_slug ), [ 'status' => 404 ] );
			}

			static::check_app_ownership( $app );

			$status         = $request->get( 'app_status' );
			$known_statuses = array_keys( $app->get_statuses() );

			if ( ! in_array( $status, $known_statuses, true ) ) {
				throw new RequestException( 'invalid_input', sprintf( smliser__( 'The status "%s" is not valid for the %s with slug "%s"' ), $status, $app_type, $app_slug ), [ 'status' => 400 ] );
			}

			$old_status = $app->get_status();

			if ( $old_status === $status ) {
				throw new RequestException( 'precondition_failed', sprintf( smliser__( 'Status is already "%s".' ), $status ) );
			}

			// A suspension is the platform's decision: only a system administrator
			// suspends an app, and while it lasts its owner cannot change its status.
			$suspension = AbstractHostedApp::STATUS_SUSPENDED;

			if ( ( $suspension === $status || $suspension === $old_status ) && ! $this->guard->get_principal()?->acts_for_every_owner() ) {
				throw new RequestException(
					'unauthorized_scope',
					$suspension === $old_status
						? sprintf( smliser__( 'This %s is suspended. Only a system administrator can lift the suspension.' ), HostedAppsRegistry::instance()->get_app_type_label( $app->get_type() ) )
						: smliser__( 'Only a system administrator can suspend an app.' ),
					[ 'status' => 403 ]
				);
			}

			$from_trash = AbstractHostedApp::STATUS_TRASH === $old_status;
			$to_trash   = AbstractHostedApp::STATUS_TRASH === $status;
			$repo_class = null;

			// Moving into or out of the trash also moves the app's files.
			// Checked and done before the status is saved, and undone if
			// saving fails, so the status and the files always agree.
			if ( $from_trash || $to_trash ) {
				static::check_permissions( 'hosted_apps.delete' );

				// A trashed app's files, its log among them, are out of reach:
				// the move into the trash is recorded while they are not yet.
				if ( $to_trash ) {
					$this->log_activity( $app, AppActivityLog::STATUS_CHANGED, [ 'from' => $old_status, 'to' => $status ], $request );
				}

				$repo_class = HostedApplicationService::get_app_repository_class( $app_type );

				if ( ! $repo_class ) {
					throw new RequestException( 'internal_server_error', smliser__( 'Unable to resolve repository class.' ) );
				}

				$moved = $to_trash
					? $repo_class->trash( $app->get_slug() )
					: $repo_class->restore_from_trash( $app->get_slug() );

				// Not found: the app has no files to move.
				if ( $moved instanceof Exception && StorageException::NOT_FOUND !== $moved->get_error_code() ) {
					throw new RequestException(
						'status_change_failed',
						sprintf( smliser__( 'Failed to %s the files of the %s "%s": %s' ), $to_trash ? 'trash' : 'restore', $app_type, $app_slug, $moved->get_error_message() ),
						[ 'status' => StorageException::ALREADY_EXISTS === $moved->get_error_code() ? 409 : 500 ]
					);
				}
			}

			$app->set_status( $status );
			$saved = $app->save();

			if ( $saved instanceof Exception ) {
				if ( $repo_class ) {
					$to_trash
						? $repo_class->restore_from_trash( $app->get_slug() )
						: $repo_class->trash( $app->get_slug() );
				}

				throw new RequestException( 'status_change_failed', sprintf( smliser__( 'Failed to change status for the %s from %s to %s, error: %s' ), $app_type, $old_status, $status, $saved->get_error_message() ), [ 'status' => 500 ] );
			}

			if ( ! $to_trash ) {
				$this->log_activity( $app, AppActivityLog::STATUS_CHANGED, [ 'from' => $old_status, 'to' => $status ], $request );
			}

			// Dispatch status change notification — skip trash transitions
			// since CleanTrashedAppsJob handles permanent deletion silently.
			if ( AbstractHostedApp::STATUS_TRASH !== $status ) {
				$this->dispatch_job( SendAppStatusChangedEmailJob::class, [
					'app_type'   => $app->get_type(),
					'app_slug'   => $app->get_slug(),
					'old_status' => $old_status,
					'new_status' => $status,
					'reason'     => $request->get( 'status_change_reason', '' ),
				] );
			}

			$this->cache->group( CacheGroup::DATA )->invalidate();

			$data = [
				'message'      => sprintf( smliser__( '%s status changed from %s to %s' ), HostedAppsRegistry::instance()->get_app_type_label( $app_type ), $old_status, $status ),
				'redirect_url' => $this->urlmanager->admin_repo_url( 'view', [ 'type' => $app->get_type(), 'app_id' => $app->get_id() ] )
			];

			return Response::json( [ 'success' => true, 'data' => $data ], 200 );

		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Delete an app in the trash for good, without waiting for
	 * CleanTrashedAppsJob. See HostedApplicationService::purge_trashed_app().
	 *
	 * Request params: app_type, app_slug.
	 *
	 * @param Request $request
	 * @return Response JSON: { success, data: { message } }.
	 */
	public function delete_app( Request $request ) : Response {
		try {
			$this->check_permissions( 'hosted_apps.delete' );

			$app_type = (string) $request->get( 'app_type', '' );
			$app_slug = (string) $request->get( 'app_slug', '' );
			$app      = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app ) {
				throw new RequestException( 'resource_not_found', smliser__( 'This app does not exist.' ), [ 'status' => 404 ] );
			}

			$this->check_app_ownership( $app );

			$name   = $app->get_name();
			$result = HostedApplicationService::purge_trashed_app( $app->get_type(), $app->get_slug() );

			if ( $result instanceof Exception ) {
				$data = $result->get_error_data();

				throw new RequestException( $result->get_error_code(), $result->get_error_message(), [ 'status' => (int) ( is_array( $data ) ? ( $data['status'] ?? 500 ) : 500 ) ] );
			}

			$this->cache->group( CacheGroup::DATA )->invalidate();

			return Response::json( [ 'success' => true, 'data' => [ 'message' => sprintf( smliser__( '%s is deleted for good.' ), $name ) ] ], 200 );

		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Give a hosted app a new slug.
	 *
	 * System administrators only: renaming is rare, and done on request of
	 * the app's author. See HostedApplicationService::rename_app_slug() for
	 * what a rename changes and what makes a slug available.
	 *
	 * Request params: app_type, app_slug (the current slug), new_slug.
	 *
	 * @param Request $request
	 * @return Response JSON: the new slug and the app's admin URL.
	 */
	public function rename_app_slug( Request $request ) : Response {
		try {
			static::is_system_admin();

			$app_type = (string) $request->get( 'app_type', '' );
			$app_slug = (string) $request->get( 'app_slug', '' );
			$new_slug = trim( (string) $request->get( 'new_slug', '' ) );

			if ( '' === $new_slug ) {
				throw new RequestException( 'invalid_input', smliser__( 'The new slug is required.' ), [ 'status' => 400 ] );
			}

			$app = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app ) {
				throw new RequestException( 'resource_not_found', sprintf( smliser__( 'The %s with slug %s was not found' ), $app_type, $app_slug ), [ 'status' => 404 ] );
			}

			static::check_app_ownership( $app );

			$renamed = HostedApplicationService::rename_app_slug( $app, $new_slug );

			if ( $renamed instanceof Exception ) {
				throw new RequestException( $renamed->get_error_code(), $renamed->get_error_message(), [ 'status' => $renamed->get_error_data()['status'] ?? 500 ] );
			}

			$this->log_activity( $app, AppActivityLog::SLUG_RENAMED, [ 'from' => $app_slug, 'to' => $new_slug ], $request );

			$this->cache->group( CacheGroup::DATA )->invalidate();

			$data = [
				'message'      => sprintf( smliser__( '%s renamed from "%s" to "%s".' ), HostedAppsRegistry::instance()->get_app_type_label( $app->get_type() ), $app_slug, $new_slug ),
				'slug'         => $new_slug,
				'redirect_url' => $this->urlmanager->admin_repo_url( 'view', [ 'type' => $app->get_type(), 'app_id' => $app->get_id() ] )
			];

			return Response::json( [ 'success' => true, 'data' => $data ], 200 );

		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * The health report of an app: problems found in its stored files.
	 *
	 * Read only; see AppHealth for what is checked. Request params:
	 * app_type, app_id.
	 *
	 * @param Request   $request
	 * @param AppHealth $health
	 * @return Response JSON: { success, data: { issues: list<{code, severity, message}>, counts: {error, warning, notice} } }.
	 */
	public function app_health( Request $request, AppHealth $health ) : Response {
		try {
			static::check_permissions( 'hosted_apps.update' );

			$app = HostedApplicationService::get_app_by_id( (string) $request->get( 'app_type', '' ), (int) $request->get( 'app_id', 0 ) );

			if ( ! $app instanceof AbstractHostedApp ) {
				throw new RequestException( 'resource_not_found', smliser__( 'This app does not exist.' ), [ 'status' => 404 ] );
			}

			static::check_app_ownership( $app );

			return Response::json( [ 'success' => true, 'data' => self::health_report( $health->check( $app ) ) ], 200 );
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * A health report as the app pages read it.
	 *
	 * @param list<array{code: string, severity: string, message: string}> $issues From AppHealth::check().
	 * @return array{issues: list<array{code: string, severity: string, message: string}>, counts: array<string, int>}
	 */
	public static function health_report( array $issues ) : array {
		$counts = array_fill_keys( AppHealth::SEVERITIES, 0 );

		foreach ( $issues as $issue ) {
			$counts[ $issue['severity'] ] = ( $counts[ $issue['severity'] ] ?? 0 ) + 1;
		}

		return [ 'issues' => $issues, 'counts' => $counts ];
	}

	/**
	 * Record a change in the app's activity log.
	 *
	 * @param HostedAppsInterface  $app
	 * @param string               $action  One of the AppActivityLog action constants.
	 * @param array<string, mixed> $details
	 * @param Request              $request
	 * @return void
	 */
	protected function log_activity( HostedAppsInterface $app, string $action, array $details, Request $request ) : void {
		$this->activity_log ??= new AppActivityLog();
		$this->activity_log->record( $app, $action, $details, $this->guard->get_principal(), $request );
	}

	/**
	 * List what app storage holds, for the repository browser.
	 *
	 * Request params, both optional: app_type, then app_slug. With neither,
	 * the app types are listed; with app_type, that type's apps; with both,
	 * every file of the app, each with the actions the current user may
	 * take on it and, when it can be served, the URL that serves it.
	 *
	 * Actions are decided here, from the user's capabilities, so the
	 * browser only shows what will be allowed:
	 *  - per file: view, download, replace, rename, delete; an asset also
	 *    carries its asset_type (null when it is not one the app type
	 *    stores, and then it cannot be replaced);
	 *  - per app (app_actions): upload_asset, upload_artifact, rename_app.
	 *
	 * @param Request $request
	 * @return Response JSON: level ("root", "type" or "app"), app_type,
	 *                  app_slug, entries, and for an app also app (its
	 *                  record, or null when storage holds files without
	 *                  one), app_actions and asset_types.
	 */
	public function browse_repository( Request $request ) : Response {
		try {
			static::check_permissions( 'hosted_apps.access_files' );

			$app_type = (string) $request->get( 'app_type', '' );
			$app_slug = (string) $request->get( 'app_slug', '' );

			if ( '' !== $app_type ) {
				$app_type = HostedAppsRegistry::instance()->normalize_app_type( $app_type );
			}

			$app = null;

			if ( '' !== $app_slug ) {
				$app = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

				// Fails closed: storage left without an app record is a system administrator's only.
				static::check_record_app_ownership( $app );
			}

			try {
				$entries = AppStorage::instance()->browse( $app_type, $app_slug );
			} catch ( StorageException $e ) {
				throw new RequestException( $e->get_error_code(), $e->get_error_message(), [ 'status' => $e->get_error_data()['status'] ?? 500 ] );
			}

			$data = [
				'level'    => '' === $app_type ? 'root' : ( '' === $app_slug ? 'type' : 'app' ),
				'app_type' => $app_type,
				'app_slug' => $app_slug,
				'entries'  => $entries,
			];

			if ( 'app' === $data['level'] ) {
				$repo_class = HostedApplicationService::get_app_repository_class( $app_type );

				foreach ( $data['entries'] as &$entry ) {
					$entry['actions']    = $this->browser_file_actions( $entry['kind'] );
					$entry['asset_type'] = AppFile::ASSET === $entry['kind'] && $repo_class ? $repo_class->asset_type_of( $entry['name'] ) : null;

					// Replacing goes through the asset type's validation.
					if ( AppFile::ASSET === $entry['kind'] && null === $entry['asset_type'] ) {
						$entry['actions'] = array_values( array_diff( $entry['actions'], [ 'replace' ] ) );
					}

					$entry['file_url'] = null === $entry['kind'] ? null : $this->urlmanager->admin_url( 'admin/json' )
						->append_path( 'repository-browser/file' )
						->add_query_params( [
							'app_type' => $app_type,
							'app_slug' => $app_slug,
							'kind'     => $entry['kind'],
							'name'     => in_array( $entry['kind'], AppFile::NAMED_KINDS, true ) ? $entry['name'] : '',
						] )
						->url();
				}
				unset( $entry );

				$data['app']         = $app ? [
					'id'       => $app->get_id(),
					'name'     => $app->get_name(),
					'slug'     => $app->get_slug(),
					'type'     => $app->get_type(),
					'status'   => $app->get_status(),
					'view_url' => $this->urlmanager->admin_repo_url( 'view', [ 'type' => $app->get_type(), 'app_id' => $app->get_id() ] )->url(),
				] : null;
				$data['asset_types'] = $repo_class ? $repo_class->asset_types() : [];
				$data['app_actions'] = $app ? $this->browser_app_actions( $data['asset_types'] ) : [];
			}

			return Response::json( [ 'success' => true, 'data' => $data ], 200 );

		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Get the actions the current user may take on a file in the browser.
	 *
	 * The capabilities match the endpoints that carry the actions out.
	 *
	 * @param string|null $kind The file's AppFile kind; null for a file that
	 *                          is not one of the app's files.
	 * @return list<string>
	 */
	protected function browser_file_actions( ?string $kind ) : array {
		$principal = $this->guard->get_principal();
		$can       = static fn( string $cap ) : bool => (bool) $principal?->can( $cap );

		$actions = match ( $kind ) {
			AppFile::PACKAGE                     => [ 'download' => true ],
			AppFile::MANIFEST, AppFile::DOCUMENT,
			AppFile::ATTESTATION                 => [ 'view' => true ],
			AppFile::ASSET                       => [
				'view'    => true,
				'replace' => $can( 'hosted_apps.edit_assets' ),
				'delete'  => $can( 'hosted_apps.delete_assets' ),
			],
			AppFile::ARTIFACT                    => [
				'download' => true,
				'replace'  => $can( 'hosted_apps.edit_assets' ),
				'rename'   => $can( 'hosted_apps.edit_assets' ),
				'delete'   => $can( 'hosted_apps.delete_assets' ) || $can( 'hosted_apps.edit_assets' ),
			],
			default                              => [],
		};

		return array_keys( array_filter( $actions ) );
	}

	/**
	 * Get the actions the current user may take on an app in the browser.
	 *
	 * @param array<string, string> $asset_types The app type's asset types.
	 * @return list<string>
	 */
	protected function browser_app_actions( array $asset_types ) : array {
		$principal = $this->guard->get_principal();
		$can       = static fn( string $cap ) : bool => (bool) $principal?->can( $cap );

		return array_keys( array_filter( [
			'upload_asset'    => [] !== $asset_types && ( $can( 'hosted_apps.upload_assets' ) || $can( 'hosted_apps.edit_assets' ) ),
			'upload_artifact' => $can( 'hosted_apps.upload_assets' ),
			'rename_app'      => (bool) $principal?->is( 'system_admin' ),
		] ) );
	}

	/**
	 * Perform bulk action on hosted apps
	 * 
	 * @param Request $request The request object.
	 * @return Response
	 */
	public function app_bulk_action( Request $request ) : Response {
		try {
			// change_app_status() checks each app's capability and ownership.
			$this->require_admin_area( 'admin.repository', 'hosted_apps.change_status' );

			$app_ids  = $request->get( 'ids', [] );
			$action   = $request->get( 'bulk_action' );
			$affected = 0;

			foreach( (array) $app_ids as $data ) {
				$type = $data['app_type'] ?? '';
				$slug = $data['app_slug'] ?? '';

				if ( empty( $type ) || empty( $slug ) ) {
					continue;
				}

				$app = HostedApplicationService::get_app_by_slug( $type, $slug );

				if ( ! $app ) {
					continue;
				}

				$new_request = new Request( [
					'app_type'   => $type,
					'app_slug'   => $slug,
					'app_status' => $action,
				] );

				$new_request->set_headers( $request->get_headers() );

				$response = static::change_app_status( $new_request, $app );

				$response->ok() && $affected++;
			}

			$url = $this->urlmanager->admin_repo_url( 'admin' )
				->add_query_param( 'message', \sprintf( '%s affected!', $affected ) );

			$response = ( new Response( 200, [], '' ) )
				->set_request( $request )
				->set_header( 'Location', $url->url() );

			$this->cache->group( CacheGroup::DATA )->invalidate();
			return $response;

		} catch ( Exception $e ) {
			$url = $this->urlmanager->admin_repo_url( 'admin' )
				->add_query_param( 'message', \sprintf( 'Error: %s', $e->get_error_message() ) );

			return ( new Response() )
				->set_header( 'Location', $url->url() );
		}
	}
}
