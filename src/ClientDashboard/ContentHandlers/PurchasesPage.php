<?php
/**
 * My purchases page class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard\ContentHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\ContentHandlers;

use SmartLicenseServer\ClientDashboard\Contracts\PersonalOnlyPageInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Security\Context\Guard;

/**
 * My purchases: the signed-in user's purchases (a personal-only page:
 * hidden while the user acts for an organization, see ClientContext).
 *
 * The user's purchases are those made while signed in, and, once their
 * email address is verified, those made as a guest with it
 * (Purchase::get_for_buyer()). Each shows its status, the reviewer's
 * reason and the notes that were emailed to the buyer, and links to its
 * purchase page, where the buyer pays, sends a receipt or cancels.
 */
final class PurchasesPage implements PersonalOnlyPageInterface {
	use PersonalPageTrait;

	/**
	 * @param Guard                $guard      The signed-in principal.
	 * @param URLManager           $urlmanager URL API.
	 * @param SalesUrls            $sales_urls Purchase pages.
	 * @param MonetizationRegistry $providers  Payment method names.
	 */
	public function __construct( Guard $guard, URLManager $urlmanager, private SalesUrls $sales_urls, private MonetizationRegistry $providers ) {
		$this->guard      = $guard;
		$this->urlmanager = $urlmanager;
	}

	public function get_menu_key() : string {
		return 'purchases';
	}

	public function get_menu_data() : array {
		return [
			'title'      => smliser__( 'My purchases' ),
			'slug'       => 'purchases',
			'handler'    => $this,
			'icon'       => 'ti ti-receipt',
			'visibility' => fn () : bool => $this->is_personal_visible(),
		];
	}

	public function get_submenu() : array {
		return [];
	}

	public function index_page_handler() : callable {
		return [ $this, 'purchases' ];
	}

	/**
	 * The page.
	 *
	 * View data (template client.purchases):
	 *   list<array{id: int, product: string, price: string, method: string, status: string, status_key: string,
	 *       awaits_review: bool, renewal: bool, started: string, reason: string, url: string,
	 *       license_url: string, notes: list<array{date: string, body: string}>}> $purchases
	 *   array{page: int, total_pages: int, total: int, previous_url: string, next_url: string} $pagination
	 *   bool $verified Whether the user's email address is verified (unverified: guest purchases with it are not shown yet).
	 *
	 * @param Request $request
	 * @return View
	 */
	public function purchases( Request $request ) : View {
		$user   = $this->personal_user();
		$result = $user ? Purchase::get_for_buyer( $user, (int) $request->get( 'paged', 1 ), 20 ) : [ 'items' => [], 'pagination' => [ 'page' => 1, 'limit' => 20, 'total' => 0, 'total_pages' => 0 ] ];

		$purchases = array_map(
			function ( Purchase $purchase ) : array {
				$provider = $this->providers->get_provider( $purchase->get_provider_id() );

				return [
					'id'            => (int) $purchase->get_id(),
					'product'       => trim( $purchase->get_app_name() . ' — ' . $purchase->get_tier_name(), ' —' ),
					'price'         => $purchase->get_price() ?: smliser__( 'Free' ),
					'method'        => $provider ? $provider::get_name() : $purchase->get_provider_id(),
					'status'        => Purchase::status_label( $purchase->get_status() ),
					'status_key'    => $purchase->get_status(),
					'awaits_review' => $purchase->awaits_review(),
					'renewal'       => $purchase->get_renews_license_id() > 0,
					'started'       => $this->format_date( $purchase->get_created_at() ),
					'reason'        => Purchase::STATUS_REJECTED === $purchase->get_status() ? $purchase->get_review_note() : '',
					'url'           => $this->sales_urls->purchase_url( $purchase )->url(),
					'license_url'   => Purchase::STATUS_COMPLETED === $purchase->get_status() ? $this->urlmanager->client_dashboard_url( 'licenses' )->url() : '',
					'notes'         => array_values(
						array_map(
							fn ( PurchaseEvent $note ) : array => [ 'date' => $this->format_date( $note->get_created_at() ), 'body' => $note->get_body() ],
							array_filter( PurchaseEvent::get_for_purchase( (int) $purchase->get_id() ), static fn ( PurchaseEvent $event ) : bool => $event->is_sent_to_buyer() && '' !== $event->get_body() )
						)
					),
				];
			},
			$result['items']
		);

		return View::make(
			'client.purchases',
			[
				'purchases'  => $purchases,
				'pagination' => $this->pagination( $result['pagination'], 'purchases' ),
				'verified'   => (bool) $user?->is_email_verified(),
			]
		);
	}
}
