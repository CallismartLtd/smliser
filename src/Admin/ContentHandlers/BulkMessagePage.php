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
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Messaging\BulkMessageService;
use SmartLicenseServer\Templates\TemplateLocator;

use function compact;

/**
 * The admin bulk message page class
 */
class BulkMessagePage implements AdminPageInterface {
	
	public function __construct(
		protected TemplateLocator $locator,
		protected URLManager $urlmanager,
		protected AssetsManager $assets_manager
	) {
		$this->register_assets();
	}

	protected function register_assets() : void {
		$editor_handle = 'rich-text-editor';

		if ( $this->assets_manager->has_script( $editor_handle ) ) {
			// $editor_script = $this->assets_manager->get_script( $editor_handle );
			// $this->assets_manager->unregister_script( $editor_handle );

			// $this->assets_manager->register_script(
			// 	'rich-text-editor',
			// 	$editor_script['url'],
			// 	$editor_script['dependencies'],
			// 	$editor_script['version'],
			// 	$editor_script['footer'],
			// 	AssetsManager::CATEGORY_ADMIN_DASHBOARD
			// );

			$this->assets_manager->set_script_category( 'rich-text-editor', AssetsManager::CATEGORY_ADMIN_DASHBOARD );
			$this->assets_manager->set_style_category( 'rich-text-editor', AssetsManager::CATEGORY_ADMIN_DASHBOARD );
		}
	}

	/**
	 * Bulk messages page dashbard.
	 * 
	 * @param Request $request
	 */
	public function dashboard( Request $request ) : void {
		$msg_data    = BulkMessageService::raw()->get_all();
		$messages    = $msg_data['items'] ?? [];
		$pagination  = $msg_data['pagination'] ?? [];
		$current_url = smliser_get_current_url();
		$menu_args   = static::get_menu_args( $request );
		$urlmanager  = $this->urlmanager;
		$vars        = compact( 'urlmanager', 'messages', 'current_url', 'menu_args', 'pagination', 'request' );
		$this->locator->render( 'admin.contents.broadcasts.index', $vars );
	}

	/**
	 * Compose message page.
	 * 
	 * @param Request $request
	 */
	public function message_editor( Request $request ) : void {
		$message_id = $request->get( 'msg_id' );
		$menu_args  = static::get_menu_args( $request );
		$message    = BulkMessageService::raw()->get_message( $message_id );
		$urlmanager = $this->urlmanager;
		$vars       = compact( 'menu_args', 'request', 'message', 'urlmanager' );
		
		$this->locator->render( 'admin.contents.broadcasts.compose', $vars );
	}

	/**
	 * Search messages page.
	 * 
	 * @param Request $request
	 */
	public function search_page( Request $request ) : void {
		$current_url = smliser_get_current_url();
		$menu_args   = static::get_menu_args( $request );
		$search      = $request->get( 'msg_search' );
		$page        = $request->get( 'paged', 1 );
		$limit       = $request->get( 'limit', 10 );
		$msg_data    = BulkMessageService::raw()->search( \compact( 'page', 'search', 'limit' ) );
		$messages    = $msg_data['items'] ?? [];
		$pagination  = $msg_data['pagination'] ?? [];

		$urlmanager = $this->urlmanager;

		$vars = compact( 'urlmanager', 'current_url', 'menu_args', 'search', 'messages', 'pagination', 'request' );

		$this->locator->render( 'admin.contents.broadcasts.search', $vars );
	   
	}

	/**
	 * Get page menu args
	 * 
	 * @param Request $request
	 * @return array
	 */
	protected function get_menu_args( Request $request ) : array {
		$tab   = $request->get( 'tab' ) ?? $request->route_param( 'tab' );
		$title = match( $tab ) {
			'edit'        => smliser__( 'Edit Bulk Message' ),
			'compose-new' => smliser__( 'Compose Bulk Message' ),
			'search'      => smliser__( 'Search Bulk Messages' ),
			default       => smliser__( 'Bulk Messages' )
		};
		
		return [
			'breadcrumbs' => [
				[
					'label' => smliser__( 'Bulk Messages' ),
					'url'   => $this->urlmanager->admin_broadcasts_page_url(),
					'icon'  => 'ti ti-home-filled'
				],

				[
					'label' => $title
				]
			],
			'actions' => [
				[
					'title'  => smliser__( 'Compose new message' ),
					'label'  => smliser__( 'Compose New' ),
					'url'    => $this->urlmanager->admin_broadcasts_page_url( 'compose-new' ),
					'icon'   => 'ti ti-plus',
					'active' => 'compose-new' === $tab
				]
			]
		];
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
				'title'      => smliser__( 'Compose New' ),
				'slug'       => 'compose-new',
				'callback'   => [ $this, 'message_editor'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Search Messages' ),
				'slug'       => 'search',
				'callback'   => [$this, 'search_page'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Edit Message' ),
				'slug'       => 'edit',
				'callback'   => [$this, 'message_editor'],
				'visibility' => false,
			],
		];
	}
	
	public function get_menu_key() : string {
		return 'broadcasts';
	}

	public function get_menu_data() : array {
		return [
			'title'      => smliser__( 'Broadcasts' ),
			'index_title' => smliser__( 'All messages' ),
			'slug'       => 'broadcasts',
			'handler'    => $this,
			'icon'       => 'ti ti-message-code',
			'visibility' => true
		];
	}
}
