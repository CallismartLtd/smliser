<?php
/**
 * WordPress script manager.
 * Handles enqueueing, registration, and localization.
 * 
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\WordPress
 */

namespace SmartLicenseServer\Environments\WordPress;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Security\Permission\Capability;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\Assets\CSS;
use SmartLicenseServer\Assets\JS;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\I18n\I18n;
use SmartLicenseServer\Utils\Format;

use function wp_register_script, wp_register_style, is_admin, wp_enqueue_script, wp_enqueue_style, wp_localize_script;

final class ScriptManager {

	public function __construct(
		protected Request $request,
		protected URLManager $urlmanager,
		protected CSS $css,
		protected JS $js,
		protected AssetsManager $assets
	) {}

	/**
	 * Whether the current page is one of this plugin's wp-admin pages.
	 */
	private function is_dashboard_page() : bool {
		return is_admin() && str_starts_with( (string) $this->request->get( 'page', '' ), 'smliser-' );
	}

	/**
	 * The admin dashboard assets the standalone shell prints on every page
	 * (CATEGORY_ADMIN_DASHBOARD, page assets included), without the shell's
	 * own chrome, which wp-admin replaces.
	 *
	 * @param string $type 'scripts' or 'styles'.
	 * @return string[]
	 */
	private function dashboard_handles( string $type ) : array {
		$chrome  = [ 'theme', 'admin-dashboard-scripts', 'admin-styles' ];
		$handles = 'scripts' === $type
			? array_keys( $this->assets->get_scripts_by_category( AssetsManager::CATEGORY_ADMIN_DASHBOARD ) )
			: array_keys( $this->assets->get_styles_by_category( AssetsManager::CATEGORY_ADMIN_DASHBOARD ) );

		return array_values( array_diff( $handles, $chrome ) );
	}

	/**
	 * Get script suffix depending on debug.
	 */
	private function script_suffix() : string {
		if ( defined( 'SCRIPT_DEBUG' ) && \SCRIPT_DEBUG ) {
			return '';
		}

		return AssetsManager::script_suffix();
	}

	/**
	 * Registers CSS files.
	 */
	public function register_styles() : void {
		foreach ( $this->css->all( $this->script_suffix() ) as $handle => $style ) {
			wp_register_style( $handle, $style['url'], $style['dependencies'], $style['version'], $style['media-type'] );
		}
	}

	/**
	 * Registers JS files.
	 */
	public function register_scripts() : void {
		foreach ( $this->js->all( $this->script_suffix() ) as $handle => $script ) {
			wp_register_script( $handle, $script['url'], $script['dependencies'], $script['version'], $script['footer'] );
		}
	}

	/**
	 * Enqueue scripts (WordPress specific).
	 */
	public function enqueue_scripts() {
		wp_enqueue_script( 'datetime-picker' );
		wp_enqueue_script( 'select2' );
		wp_enqueue_script( 'core-admin' );

		if ( is_admin() ) {
			wp_enqueue_script( 'modal' );
		}

		$enqueue_chart = is_admin() && in_array( $this->request->get( 'page' ), ['smliser-overview', 'smliser-repository'] );
		if ( $enqueue_chart ) {
			wp_enqueue_script( 'chart' );
		}

		if ( 'smliser-repository' === $this->request->get( 'page' ) ) {
			wp_enqueue_media();
			wp_enqueue_script( 'apps-uploader' );
			wp_enqueue_script( 'json-editor' );
			wp_enqueue_script( 'admin-repository' );
		}

		if ( 'smliser-accounts' === $this->request->get( 'page' ) ) {
			wp_enqueue_script( 'role-builder' );
		}

		if ( 'smliser-settings' === $this->request->get( 'page' ) ) {
			wp_enqueue_script( 'cache-stats' );
		}

		if ( $this->is_dashboard_page() ) {
			foreach ( $this->dashboard_handles( 'scripts' ) as $handle ) {
				wp_enqueue_script( $handle );
			}
		}

		// Localize main script.
		wp_localize_script( 'core-admin', 'smliser_var', $this->allVars() );

		wp_localize_script( 'i18n', 'smliser_i18n', I18n::script_data() );
	}

	/**
	 * Enqueue CSS (WordPress specific)
	 */
	public function enqueue_styles() {
		wp_enqueue_style( 'datetime-picker' );
		wp_enqueue_style( 'select2' );
		wp_enqueue_style( 'core-admin' );
		wp_enqueue_style( 'form-styles' );
		wp_enqueue_style( 'modal' );

		if ( 'smliser-repository' === $this->request->get( 'page' ) ) {
			wp_enqueue_style( 'apps-uploader' );
			wp_enqueue_style( 'json-editor' );
		}

		if ( is_admin() ) {
			wp_enqueue_style( 'tabler-icons' );
		}

		if ( 'smliser-accounts' === $this->request->get( 'page' ) ) {
			wp_enqueue_style( 'role-builder' );
		}

		if ( 'smliser-settings' === $this->request->get( 'page' ) ) {
			wp_enqueue_style( 'cache-stats' );
		}

		if ( 'smliser-broadcasts' === $this->request->get( 'page' ) ) {
			wp_enqueue_script( 'tinymce' );
		}

		if ( $this->is_dashboard_page() ) {
			foreach ( $this->dashboard_handles( 'styles' ) as $handle ) {
				wp_enqueue_style( $handle );
			}
		}
	}

	/**
	 * App configuration data used to build JS object `smliser_var`
	 */
	private function allVars() : array {
		return [
			// The admin JSON actions (HttpDispatcher's admin group, served by Dispatcher::dispatch_routes()).
			'ajaxURL'        => $this->urlmanager->admin_url( 'admin/json' )->url(),
			'csrf_token'     => WPCSRFMiddleware::token(),
			'csrf_header'    => \SmartLicenseServer\Security\CSRF\CSRF::HEADER,
			'csrf_field'     => \SmartLicenseServer\Security\CSRF\CSRF::FIELD,
			'spinner_gif'    => \admin_url( 'images/spinner.gif' ),
			'spinner_gif_2x' => \admin_url( 'images/spinner-2x.gif' ),
			'app_search_api' => URL::from( \rest_url( 'smliser/v1/repository' ) )->url(),
			'default_roles'  => [
				'roles'        => Role::all( true ),
				'capabilities' => Capability::get_caps()
			],
			'uploads' => [
				'max_upload_size'          => smliser_max_upload_size(),
				'max_upload_size_readable' => Format::bytes( smliser_max_upload_size() )
			]
		];
	}
}
