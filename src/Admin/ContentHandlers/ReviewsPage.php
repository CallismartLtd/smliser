<?php
/**
 * Admin reviews page handler class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Admin\ContentHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Admin\ContentHandlers;

use SmartLicenseServer\Admin\Contracts\AdminPageInterface;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\HostedApps\Reviews\AppReviewService;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Templates\TemplateLocator;

use function compact;

/**
 * The admin reviews page: every app's reviews, filtered, paged and moderated.
 *
 * Opening the page needs the admin Repository area (AdminAreas); the
 * moderation buttons only show to roles that may also change reviews
 * (hosted_apps.manage_reviews), and the action checks it again.
 */
class ReviewsPage implements AdminPageInterface {

	/**
	 * @param TemplateLocator   $locator
	 * @param URLManager        $urlmanager
	 * @param AssetsManager     $assets_manager
	 * @param Guard             $guard
	 * @param AppReviewService  $reviews
	 */
	public function __construct(
		protected TemplateLocator $locator,
		protected URLManager $urlmanager,
		protected AssetsManager $assets_manager,
		protected Guard $guard,
		protected AppReviewService $reviews
	) {
		// The moderation forms post through page-forms.js.
		$this->assets_manager->set_script_category( View::FORMS_SCRIPT, AssetsManager::CATEGORY_ADMIN_DASHBOARD );
	}

	/**
	 * The reviews list page.
	 *
	 * @param Request $request
	 * @return void
	 */
	public function dashboard( Request $request ) : void {
		$filters      = AppReviewService::admin_filters( (array) $request->query() );
		$result       = $this->reviews->admin_query( $filters );
		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$base_url     = $this->urlmanager->admin_reviews_page_url();
		$return_url   = smliser_get_current_url()->url();
		$can_moderate = $this->can_moderate();
		$actions      = [
			// Review moderation (ReviewModeration), by the review's own ID.
			'approve' => $this->urlmanager->admin_url( 'admin/json/review-approve' )->url(),
			'reject'  => $this->urlmanager->admin_url( 'admin/json/review-reject' )->url(),
			'delete'  => $this->urlmanager->admin_url( 'admin/json/review-delete' )->url(),
			// Bulk moderation of the selected reviews.
			'bulk'    => $this->urlmanager->admin_url( 'admin/json/review-bulk' )->url(),
		];
		$vars         = compact( 'filters', 'result', 'request', 'urlmanager', 'page_handler', 'base_url', 'return_url', 'can_moderate', 'actions' );

		$this->locator->render( 'admin.contents.reviews.index', $vars );
	}

	/**
	 * Page header arguments.
	 *
	 * @param Request $request
	 * @return array
	 */
	public function get_menu_args( Request $request ) : array {
		return [
			'breadcrumbs' => [
				[
					'label' => smliser__( 'Reviews' ),
					'url'   => $this->urlmanager->admin_reviews_page_url(),
					'icon'  => 'ti ti-star',
				],
				[
					'label' => smliser__( 'All reviews' ),
				],
			],
			'actions' => [],
		];
	}

	/*
	|------------------------------------
	| INTERFACE IMPLEMENTATION
	|------------------------------------
	*/

	public function index_page_handler() : callable {
		return [ $this, 'dashboard' ];
	}

	public function get_menu_key() : string {
		return 'reviews';
	}

	public function get_menu_data() : array {
		return [
			'title'       => smliser__( 'Reviews' ),
			'index_title' => smliser__( 'All reviews' ),
			'slug'        => 'reviews',
			'handler'     => $this,
			'icon'        => 'ti ti-star',
			'visibility'  => true,
		];
	}

	public function get_submenu() : array {
		return [];
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Whether the signed-in principal may approve, reject or delete reviews.
	 *
	 * Mirrors ReviewModeration's check so the controls only show when the
	 * action will allow them; the action still checks on its own.
	 *
	 * @return bool
	 */
	protected function can_moderate() : bool {
		$principal = $this->guard->get_principal();

		if ( null === $principal ) {
			return false;
		}

		if ( $principal->is( 'system_admin' ) ) {
			return true;
		}

		return $principal->can( 'admin.access' ) && $principal->can( 'admin.repository' ) && $principal->can( 'hosted_apps.manage_reviews' );
	}
}
