<?php
/**
 * The Repository REST API class.
 * 
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\RESTAPI
 * @since 0.2.0
 */
namespace SmartLicenseServer\RESTAPI\Handlers;

use SmartLicenseServer\Analytics\AppsAnalytics;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\UploadedFile;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\AppRelease;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\HostedApps\HostingController;
use SmartLicenseServer\HostedApps\RepositoryVisibility;
use SmartLicenseServer\HostedApps\Reviews\AppReview;
use SmartLicenseServer\HostedApps\Reviews\AppReviewService;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Security\Context\Guard;

/**
 * Dedicated REST API endpoint for perform CRUD operations on hosted apps. 
 */
class HostedApps extends DataStore {

	public function __construct(
		protected Guard $guard,
		protected HostingController $hosting,
		protected MonetizationRegistry $monetization,
		protected AppsAnalytics $apps_analytics,
		protected RepositoryVisibility $visibility,
		protected HostedAppsRegistry $registry,
		protected AppRelease $releases,
		protected AppReviewService $reviews
	) {}

	/**
	 * Guards the repository route against HTTP `Non-Safe Methods`.
	 *
	 * @param Request $request The current request object.
	 * @return bool
	 */
	public function repository_get_guard( Request $request ) : bool|RequestException {
		if ( $request->is_method( 'GET' ) ) {
			return true;
		}

		// 405 errror.
		return new RequestException( 'method_not_allowed' );
	}

	/**
	 * Guard against GET methods and safely check permissions on HTTP `Non-Safe Methods`.
	 * 
	 * @param Request $request The request object.
	 * @return bool|RequestException
	 */
	public function repository_unsafe_method_guard( Request $request ) : bool|RequestException {
		if ( $request->is_method( 'GET' ) ) {
			// Edge-case 405 error.
			return new RequestException( 'method_not_allowed' );
		}

		$actor = $this->guard->get_principal();

		if ( ! $actor ) {
			// Actor is not authenticated, return 401 response code.
			return new RequestException( 'missing_auth' );
		}

		$content_type = strtolower( $request->contentType() );

		if ( ! \str_contains( $content_type, 'multipart/form-data' ) && ! $request->isDelete() ) {
			return new RequestException( 'requires_multipart_form_data' );
		}

		$has_permission = match( $request->method() ) {
			'POST'         => $actor->can( 'hosted_apps.create' ),
			'DELETE'       => $actor->can( 'hosted_apps.delete' ),
			'PUT', 'PATCH' => $actor->can( 'hosted_apps.update' ),
			default        => false,
		};

		// Allow or deny with 403 response code.
		return $has_permission ?: new RequestException( 'unauthorized_scope' );
	}

	/**
	 * Repository REST API handler.
	 *
	 * Lists active apps opted into the REST repository listing, from every
	 * registered app type (HostedAppsRegistry).
	 * The app_types parameter narrows the types; an unregistered type gets
	 * 400. The status parameter lists apps in another status and is for
	 * system admins only (RepositoryVisibility); anyone else asking for a
	 * status other than active gets 403. System admins may also see apps
	 * opted out of public REST details and listings.
	 *
	 * "fields" (optional) narrows each app to the fields it names, e.g. for
	 * a listing that only draws cards.
	 *
	 * @param Request $request The current request object.
	 * @return Response
	 */
	public function repository_response( Request $request ) : Response {
		$search = $request->get( 'search' );
		$page   = $request->get( 'page' ) ?? 1;
		$limit  = $request->get( 'limit' ) ?? 25;
		$status = (string) ( $request->get( 'status' ) ?: AbstractHostedApp::STATUS_ACTIVE );
		$types  = $this->registry->app_types();

		if ( ! empty( $request->get( 'app_types' ) ) ) {
			$types = [];

			foreach ( (array) $request->get( 'app_types' ) as $type ) {
				if ( ! $this->registry->is_app_type_registered( (string) $type ) ) {
					return Response::error(
						new RequestException(
							'invalid_input',
							sprintf( smliser__( 'Unknown app type "%s". Registered app types: %s.' ), (string) $type, implode( ', ', $this->registry->app_types() ) ),
							[ 'status' => 400 ]
						),
						400
					);
				}

				$types[] = $this->registry->normalize_app_type( (string) $type );
			}

			$types = array_values( array_unique( $types ) );
		}

		if ( ! $this->visibility->can_view_status( $status ) ) {
			return Response::error(
				new RequestException( 'unauthorized_scope', smliser__( 'Only system administrators can list applications that are not active.' ), [ 'status' => 403 ] ),
				403
			);
		}

		$public_in_rest = $this->visibility->sees_every_status() ? null : true;

		$args = $search ? [
			'term'   => $search,
			'page'   => $page,
			'limit'  => $limit,
			'status' => $status,
			'types'  => (array) $types,
			'public_in_rest' => $public_in_rest,
		]: [
			'page'   => $page,
			'limit'  => $limit,
			'status' => $status,
			'types'  => (array) $types,
			'public_in_rest' => $public_in_rest,
		];

		$cache_key = static::make_cache_key( __METHOD__, $args );
		$data      = static::cache_get( $cache_key );

		if ( false === $data ) {
			// Query repository.
			$results = $search ? HostedApplicationService::search_apps( $args ) : HostedApplicationService::get_apps( $args );
			
			// Listings hold apps hydrated from their table row only (no version,
			// readme, icons or manifest), so each is described from the fully
			// loaded app, which HostedApplicationService caches.
			if ( ! empty( $results['items'] ) ) {
				foreach ( $results['items'] as &$app ) {
					$app = ( HostedApplicationService::get_app_by_slug( $app->get_type(), $app->get_slug() ) ?? $app )->get_rest_response();
				}

				unset( $app );
			}

			$data = [
				'success'    => true,
				'apps'       => $results['items'],
				'pagination' => $results['pagination'],
			];

			static::cache_set( $cache_key, $data, static::default_ttl() );
		}

		$fields = static::requested_fields( $request->get( 'fields' ) );

		if ( [] !== $fields ) {
			$data['apps'] = static::only_fields( $data['apps'], $fields );
		}

		return Response::json( $data, 200 );
	}

	/**
	 * The fields a listing asks for (its "fields" argument).
	 *
	 * @param mixed $fields A list of field names, or a comma-separated string of them.
	 * @return list<string> The field names; empty for every field.
	 */
	public static function requested_fields( mixed $fields ) : array {
		if ( is_string( $fields ) ) {
			$fields = explode( ',', $fields );
		}

		if ( ! is_array( $fields ) ) {
			return [];
		}

		$names = [];

		foreach ( $fields as $field ) {
			$field = is_string( $field ) ? trim( $field ) : '';

			if ( '' !== $field ) {
				$names[] = $field;
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Apps as the REST API describes them, with only some of their fields.
	 *
	 * @param array<int, mixed> $apps   The apps (arrays; anything else is kept as it is).
	 * @param list<string>      $fields The fields to keep; the others, and unknown ones, are left out.
	 * @return array<int, mixed>
	 */
	public static function only_fields( array $apps, array $fields ) : array {
		$keep = array_flip( $fields );

		return array_map(
			static fn( mixed $app ) : mixed => is_array( $app ) ? array_intersect_key( $app, $keep ) : $app,
			$apps
		);
	}

	/**
	 * Responds to HTTP GET request method on the single app route.
	 * This method responds to /repostory/{app-type}/{app-slug}/ 
	 * path of the our REST API namespace 
	 *
	 * An app that is not active or not visible in the public REST API is not
	 * found (404), except for a system admin (RepositoryVisibility).
	 * 
	 * @param Request $request The REST API request object.
	 */
	public function single_app_get( Request $request ) : Response {
		$app_type = (string) $request->getTyped( 'app_type', 'string', '' );
		$app_slug = (string) $request->getTyped( 'app_slug', 'string', '' );

		$cache_key = static::make_cache_key( __METHOD__, [$app_type, $app_slug, $this->visibility->audience()] );

		/** @var \SmartLicenseServer\Exceptions\RequestException|false|array $data */
		$data = static::cache_get( $cache_key );

		if ( false === $data ) {
			$app = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app || ! $this->visibility->can_view_rest_details( $app ) ) {
				$data = new RequestException( 'app_not_found', __( 'The requested app could not be found', 'smliser' ), ['status' => 404] );
			} else {
				$this->apps_analytics->log_client_access(
					$app,
					\sprintf( '%s_info', $app->get_type() ),
					$request->ip(),
					(string) $request->userAgent()
				);

				$data = [
					'success'        => true,
					$app->get_type() => $app->get_rest_response()
				];
			}

			static::cache_set( $cache_key, $data, static::default_ttl() );
			
		}

		if ( $data instanceof RequestException ) {
			return Response::error( $data, 404 );
		}
		
		return Response::json( $data, 200 );
	}

	/**
	 * Responds to HTTP GET request on the app release route:
	 * /repository/{app-type}/{app-slug}/release[?artifact=<name>.zip].
	 *
	 * The update check of every hosted app: the latest version and what to
	 * download, with its integrity (see AppRelease). Not cached, so it never
	 * describes a package or artifact that has since been replaced.
	 *
	 * An app that is not active is not found (404), except for a system
	 * admin (RepositoryVisibility).
	 *
	 * @param Request $request The REST API request object.
	 * @return Response
	 */
	public function release_get( Request $request ) : Response {
		$app_type = (string) $request->getTyped( 'app_type', 'string', '' );
		$app_slug = (string) $request->getTyped( 'app_slug', 'string', '' );
		$artifact = $request->get( 'artifact' );
		$artifact = is_string( $artifact ) && '' !== $artifact ? $artifact : null;
		$app      = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

		if ( ! $app || ! $this->visibility->can_view( $app ) ) {
			return Response::error( new RequestException( 'app_not_found', __( 'The requested app could not be found', 'smliser' ), [ 'status' => 404 ] ), 404 );
		}

		try {
			$release = $this->releases->describe( $app, $artifact );
		} catch ( RequestException $e ) {
			return Response::error( $e, (int) ( ( (array) $e->get_error_data() )['status'] ?? 400 ) );
		}

		$this->apps_analytics->log_client_access(
			$app,
			\sprintf( '%s_release', $app->get_type() ),
			$request->ip(),
			(string) $request->userAgent()
		);

		return Response::json( [ 'success' => true, 'release' => $release ], 200 );
	}

	/**
	 * Responds to HTTP GET on the app reviews route:
	 * /repository/{app-type}/{app-slug}/reviews[?page=&limit=].
	 *
	 * The app's approved reviews, newest first, with its rating figures
	 * (the same rating, ratings and num_ratings the single app response
	 * reports). Reviews waiting for moderation, and rejected ones, are
	 * never listed here.
	 *
	 * An app that is not active or not visible in the public REST API is
	 * not found (404), except for a system admin (RepositoryVisibility).
	 *
	 * @param Request $request The REST API request object.
	 * @return Response
	 */
	public function reviews_response( Request $request ) : Response {
		$app_type = (string) $request->getTyped( 'app_type', 'string', '' );
		$app_slug = (string) $request->getTyped( 'app_slug', 'string', '' );
		$page     = max( 1, (int) $request->get( 'page', 1 ) );
		$limit    = min( 100, max( 1, (int) $request->get( 'limit', AppReviewService::PER_PAGE ) ) );

		$app = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

		if ( ! $app || ! $this->visibility->can_view_rest_details( $app ) ) {
			return Response::error( new RequestException( 'app_not_found', smliser__( 'The requested app could not be found.' ), [ 'status' => 404 ] ), 404 );
		}

		$result = $this->reviews->approved_for_app( $app->get_id(), $page, $limit );

		return Response::json(
			[
				'success'    => true,
				'reviews'    => array_map( [ $this, 'review_to_response' ], $result['items'] ),
				'rating'     => [
					'average'     => (float) $app->get_average_rating(),
					'count'       => $app->get_num_ratings(),
					'breakdown'   => $app->get_ratings(),
				],
				'pagination' => [
					'page'        => $result['page'],
					'total_pages' => $result['total_pages'],
					'total'       => $result['total'],
					'limit'       => $limit,
				],
			],
			200
		);
	}

	/**
	 * One review as the REST API describes it. The reviewer is named by
	 * what was posted with it; a guest's email is never exposed, only its
	 * hash identifies the review.
	 *
	 * @param AppReview $review
	 * @return array<string, mixed>
	 */
	private function review_to_response( AppReview $review ) : array {
		$data = [
			'id'          => $review->id,
			'author_name' => $review->author_name,
			'rating'      => $review->rating,
			'title'       => $review->title,
			'content'     => $review->content,
			'created_at'  => $review->created_at?->format( 'Y-m-d H:i:s' ),
			'updated_at'  => $review->updated_at?->format( 'Y-m-d H:i:s' ),
		];

		if ( $review->has_reply() ) {
			$data['owner_reply'] = [
				'content'    => $review->owner_reply,
				'replied_at' => $review->owner_reply_at?->format( 'Y-m-d H:i:s' ),
			];
		}

		return $data;
	}

	/**
	 * Responds to HTTP POST request on single app route.
	 * 
	 * @param Request $request The request object
	 * @return Response
	 */
	public function create_app( Request $request ) : Response {
		try {
			// A slug in the request (or the route, for PUT) names the app to create.
			$response = $this->hosting->save_app( $request, true );

			if ( $response->ok() ) {
				$resource_location = $request->path();

				$response->set_header( 'Location', $resource_location );
				$response->set_status_code( 201 );

				/** @var HostedAppsInterface $app */
				$app           = $response->get_request()->get( 'smliser_resource' );
				$response_body = $app->get_rest_response();
				
				$response->set_body( $response_body );

				static::cache_invalidate();
			}
			
			return $response;
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}

	}

	/**
	 * Responds to HTTP PATCH and PUT request on single app route.
	 * 
	 * @param Request $request The request object.
	 * @return Response
	 */
	public function update_app( Request $request ) : Response {
		try {
			$app_type = (string) $request->getTyped( 'app_type', 'string', '' );
			$app_slug = (string) $request->getTyped( 'app_slug', 'string', '' );

			$app_exists = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app_exists ) {
				if ( $request->isPut() ) {
					return static::create_app( $request );
				}

				throw new RequestException( 'app_not_found' );
			}

			$request->set( 'app_slug', $app_slug )
				->set( 'app_type', $app_type );

			// An automated publish must not replace a newer package by mistake.
			$incoming = trim( (string) $request->get( 'app_version', '' ) );
			$current  = $app_exists->get_version();
			$force    = in_array( strtolower( trim( (string) $request->get( 'force', '' ) ) ), [ '1', 'true', 'yes' ], true );

			if ( '' !== $incoming && '' !== $current && ! $force && version_compare( $incoming, $current, '<' ) ) {
				throw new RequestException(
					'resource_conflict',
					sprintf(
						/* translators: 1: version sent, 2: current version */
						smliser__( 'Version %1$s is older than the current version %2$s. Send force=true to replace it anyway.' ),
						$incoming,
						$current
					),
					[ 'status' => 409 ]
				);
			}

			$response = $this->hosting->save_app( $request );

			if ( $response->ok() ) {
				$response->remove_header( 'Location' );
				$response->set_status_code( 204 );
				
				$response->set_body( '' );
				static::cache_invalidate();
			}

			return $response;
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Responds to HTTP DELETE request to delete a hosted application.
	 * 
	 * @param Request $request The request object.
	 * @return Response
	 */
	public function delete_app( Request $request ) : Response {
		try {
			$app_type = (string) $request->getTyped( 'app_type', 'string', '' );
			$app_slug = (string) $request->getTyped( 'app_slug', 'string', '' );

			$app_exists = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app_exists ) {
				throw new RequestException( 'app_not_found' );
			}

			$request->set( 'app_slug', $app_slug )
				->set( 'app_type', $app_type )
				->set( 'app_status', AbstractHostedApp::STATUS_TRASH );

			$response = $this->hosting->change_app_status( $request );

			if ( $response->ok() ) {
				$response->set_status_code( 204 )
					->set_body( '' );
				
				static::cache_invalidate();
			}

			return $response;
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Guards asset upload for an application.
	 * 
	 * @param Request $request The request object.
	 * @return RequestException|bool
	 */
	public function assets_management_guard( Request $request ) : RequestException|bool {
		if ( $request->is_method( 'GET' ) ) {
			// Edge-case 405 error.
			return new RequestException( 'method_not_allowed' );
		}

		$actor = $this->guard->get_principal();

		if ( ! $actor ) {
			// Actor is not authenticated, return 401 response code.
			return new RequestException( 'missing_auth' );
		}

		$content_type = strtolower( $request->contentType() );

		if ( ! \str_contains( $content_type, 'multipart/form-data' ) && ! $request->isDelete() ) {
			return new RequestException( 'requires_multipart_form_data' );
		}

		$has_permission = match( $request->method() ) {
			'POST'   => $actor->can( 'hosted_apps.upload_assets' ),
			'DELETE' => $actor->can( 'hosted_apps.delete_assets' ),
			'PUT',   => $actor->can( 'hosted_apps.edit_assets' ),
			default  => false,
		};

		// Allow or deny with 403 response code.
		return $has_permission ?: new RequestException( 'unauthorized_scope' );
	}

	/**
	 * Guard for the artifact routes: an authenticated actor allowed to manage
	 * app files, with a multipart/form-data body (except for DELETE).
	 *
	 * POST needs hosted_apps.upload_assets. PUT needs upload_assets or
	 * edit_assets here; HostingController then requires edit_assets for a
	 * replacement and upload_assets for a new artifact. DELETE needs
	 * hosted_apps.delete_assets. Ownership is checked per app later.
	 *
	 * @param Request $request
	 * @return RequestException|bool
	 */
	public function artifacts_management_guard( Request $request ) : RequestException|bool {
		$actor = $this->guard->get_principal();

		if ( ! $actor ) {
			return new RequestException( 'missing_auth' );
		}

		if ( ! $request->isDelete() && ! \str_contains( strtolower( $request->contentType() ), 'multipart/form-data' ) ) {
			return new RequestException( 'requires_multipart_form_data' );
		}

		$has_permission = match ( $request->method() ) {
			'POST'   => $actor->can( 'hosted_apps.upload_assets' ),
			'PUT'    => $actor->can( 'hosted_apps.upload_assets' ) || $actor->can( 'hosted_apps.edit_assets' ),
			'DELETE' => $actor->can( 'hosted_apps.delete_assets' ),
			default  => false,
		};

		return $has_permission ?: new RequestException( 'unauthorized_scope' );
	}

	/**
	 * Responds to HTTP POST request to upload app assets.
	 * 
	 * @param Request $request The request object.
	 * @return Response
	 */
	public function upload_app_assets( Request $request ) : Response {
		try {
			$app_type = (string) $request->getTyped( 'app_type', 'string', '' );
			$app_slug = (string) $request->getTyped( 'app_slug', 'string', '' );

			$app_exists = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app_exists ) {
				throw new RequestException( 'app_not_found' );
			}

			$response = $this->hosting->app_asset_upload( $request );

			return $response;
		} catch( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Responds to HTTP PUT request to edit an app asset.
	 * 
	 * @param Request $request The request object.
	 * @return Response
	 */
	public function update_app_asset( Request $request ) : Response {
		try {
			$app_type   = (string) $request->getTyped( 'app_type', 'string', '' );
			$app_slug   = (string) $request->getTyped( 'app_slug', 'string', '' );
			$asset_name = $request->get( 'asset_name' );

			$app_exists = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app_exists ) {
				throw new RequestException( 'app_not_found' );
			}

			static::force_single_file_upload( $request, 'asset_file' )
				->set_new_name( $asset_name );

			$response = $this->hosting->app_asset_upload( $request );

			return $response;
		} catch( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * Responds to HTTP DELETE request to delete an app asset.
	 * 
	 * @param Request $request The request object.
	 * @return Response
	 */
	public function delete_app_asset( Request $request ) : Response {
		try {
			$app_type = (string) $request->getTyped( 'app_type', 'string', '' );
			$app_slug = (string) $request->getTyped( 'app_slug', 'string', '' );

			$app_exists = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

			if ( ! $app_exists ) {
				throw new RequestException( 'app_not_found' );
			}

			$response = $this->hosting->app_asset_delete( $request );

			if ( $response->ok() ) {
				$response->set_status_code( 204 );
				$response->set_body( '' );
			}

			return $response;
		} catch( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * POST /repository/{type}/{slug}/artifacts: store a new artifact.
	 *
	 * Stored under canonical_filename, or the uploaded file's name. An
	 * artifact of that name already existing is a 409.
	 *
	 * @param Request $request
	 * @return Response 201 with the stored artifact.
	 */
	public function upload_app_artifact( Request $request ) : Response {
		try {
			$this->artifact_app( $request );

			$file = $this->force_single_file_upload( $request, 'artifact_file' );

			if ( $request->isEmpty( 'canonical_filename' ) ) {
				$request->set( 'canonical_filename', (string) $file->get_client_name() );
			}

			$response = $this->hosting->app_artifact_upload( $request, false );

			if ( $response->ok() ) {
				$response->set_status_code( 201 );
			}

			return $response;
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * PUT /repository/{type}/{slug}/artifacts/{filename}: create or replace.
	 *
	 * With a file: stores it under the name in the route (or
	 * canonical_filename), creating it when missing and replacing it when
	 * present. Sending the file that is already stored changes nothing, so a
	 * retried publish succeeds without the right to replace files. Without a
	 * file: renames the artifact to canonical_filename.
	 *
	 * @param Request $request
	 * @return Response 201 when created, 200 when replaced, renamed or unchanged.
	 */
	public function put_app_artifact( Request $request ) : Response {
		try {
			$app      = $this->artifact_app( $request );
			$filename = (string) $request->get( 'artifact_filename', '' );
			$repo     = HostedApplicationService::get_app_repository_class( $app->get_type() );

			if ( null === $repo ) {
				throw new RequestException( 'internal_server_error', smliser__( 'Unable to resolve repository class.' ) );
			}

			$file    = $request->get_files( 'artifact_file' )?->count() ? $this->force_single_file_upload( $request, 'artifact_file' ) : null;
			$current = $repo->artifact_sha256( $app->get_slug(), $filename );

			if ( $request->isEmpty( 'canonical_filename' ) ) {
				$request->set( 'canonical_filename', $filename );
			}

			$same_name = (string) $request->get( 'canonical_filename' ) === $filename;

			if ( null !== $file && null !== $current && $same_name && hash_file( 'sha256', (string) $file->get_tmp_path() ) === $current ) {
				return Response::json( [ 'success' => true, 'data' => [ 'filename' => $filename, 'unchanged' => true ] ], 200 );
			}

			if ( null === $current ) {
				if ( null === $file ) {
					throw new RequestException( 'resource_not_found', sprintf( smliser__( 'The artifact "%s" does not exist.' ), $filename ), [ 'status' => 404 ] );
				}

				$response = $this->hosting->app_artifact_upload( $request, false );

				if ( $response->ok() ) {
					$response->set_status_code( 201 );
				}

				return $response;
			}

			return $this->hosting->app_artifact_upload( $request, true );
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * DELETE /repository/{type}/{slug}/artifacts/{filename}.
	 *
	 * @param Request $request
	 * @return Response 204 when deleted.
	 */
	public function delete_app_artifact( Request $request ) : Response {
		try {
			$this->artifact_app( $request );

			$response = $this->hosting->app_artifact_delete( $request );

			if ( $response->ok() ) {
				$response->set_status_code( 204 );
				$response->set_body( '' );
			}

			return $response;
		} catch ( RequestException $e ) {
			return Response::error( $e )
				->set_header( 'Content-Type', 'application/json; charset=UTF-8' );
		}
	}

	/**
	 * The app an artifact route names, with its type and slug set for HostingController.
	 *
	 * @param Request $request
	 * @return AbstractHostedApp
	 * @throws RequestException 404 when the app does not exist.
	 */
	private function artifact_app( Request $request ) : AbstractHostedApp {
		$app_type = (string) $request->getTyped( 'app_type', 'string', '' );
		$app_slug = (string) $request->getTyped( 'app_slug', 'string', '' );
		$app      = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

		if ( ! $app ) {
			throw new RequestException( 'app_not_found' );
		}

		$request->set( 'app_type', $app_type )->set( 'app_slug', $app_slug );

		return $app;
	}

	/**
	 * Force single application asset upload.
	 * 
	 * @param Request $request The request object.
	 * @param string $file_key  The file key.
	 * @throws RequestException On success to abort request.
	 * @return UploadedFile
	 */
	private function force_single_file_upload( Request $request, string $file_key ) : UploadedFile {
		$files = $request->get_files( $file_key );
		
		$total     = $files?->count() ?? 0;
		$error_map = match ( true ) {
			$total < 1 => ['required_file', smliser__( 'Please upload {app_type} asset file.' )],
			$total > 1 => ['payload_too_large', smliser__( 'Sorry, a maximum of 1 file is required when updating a {app_type} asset.' )],
			default    => null,
		};

		if ( $error_map ) {
			[$code, $message] = $error_map;

			throw new RequestException( $code, str_replace( '{app_type}', (string) $request->getTyped( 'app_type', 'string', '' ), $message ) );
		}
		
		return $files->get( 0 );
	}
}
