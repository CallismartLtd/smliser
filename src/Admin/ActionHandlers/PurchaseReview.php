<?php
/**
 * Purchase review actions class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Admin\ActionHandlers
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Admin\ActionHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\Monetization\Monetization;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Sales\Receipts;
use SmartLicenseServer\Monetization\Sales\SalesService;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\SecurityAwareTrait;
use SmartLicenseServer\Security\SecurityLogger;

/**
 * The actions of the admin purchase page: POST routes answering JSON.
 *
 *   POST <admin>/admin/json/purchase-note            Add a note (field "note"; "notify_buyer" to email it).
 *   POST <admin>/admin/json/purchase-confirm         Confirm the payment and issue the license (field "evidence").
 *   POST <admin>/admin/json/purchase-check           Ask the purchase's provider about the payment.
 *   POST <admin>/admin/json/purchase-reject          Reject an open purchase (field "reason", emailed to the buyer).
 *   POST <admin>/admin/json/purchase-remove-receipt  Delete a decided purchase's receipt file (field "reason").
 *   POST <admin>/admin/json/purchase-delete          Delete purchases ("purchase_id" or "ids[]").
 *
 * Every action takes "purchase_id" and needs monetization.license.issue:
 * the reviewers of purchases are those who may issue licenses. A purchase
 * of an app the reviewer does not own answers 404. The answer is
 * { success, message, redirect } for page-forms.js.
 */
class PurchaseReview {
	use SecurityAwareTrait;

	/**
	 * @param SalesService   $sales
	 * @param Receipts       $receipts
	 * @param URLManager     $urlmanager
	 * @param Guard          $guard
	 * @param SecurityLogger $logger
	 */
	public function __construct(
		protected SalesService $sales,
		protected Receipts $receipts,
		protected URLManager $urlmanager,
		Guard $guard,
		protected SecurityLogger $logger
	) {
		$this->guard = $guard;
	}

	/**
	 * Add a note.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_note( Request $request ) : Response {
		return $this->run( $request, function ( Purchase $purchase, int $reviewer ) use ( $request ) {
			$notify = $request->hasValue( 'notify_buyer' );
			$note   = $this->sales->add_note( $purchase, $reviewer, (string) $request->get( 'note', '' ), $notify );

			return $note instanceof Exception ? $note : ( $notify ? smliser__( 'Note saved and emailed to the buyer.' ) : smliser__( 'Note saved.' ) );
		} );
	}

	/**
	 * Confirm a payment the reviewer checked themselves, and issue (or renew) the license.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_confirm( Request $request ) : Response {
		return $this->run( $request, function ( Purchase $purchase, int $reviewer ) use ( $request ) {
			$result = $this->sales->confirm( $purchase, $reviewer, (string) $request->get( 'evidence', '' ) );

			if ( $result instanceof Exception ) {
				return $result;
			}

			return $result->get_renews_license_id() > 0
				/* translators: %d: license ID. */
				? sprintf( smliser__( 'Confirmed. License #%d was renewed.' ), $result->get_renews_license_id() )
				/* translators: 1: license ID, 2: buyer email. */
				: sprintf( smliser__( 'Confirmed. License #%1$d was issued and is being emailed to %2$s.' ), $result->get_license_id(), $result->get_buyer_email() );
		} );
	}

	/**
	 * Ask the provider about the payment, as the buyer's "Check payment" does.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_check( Request $request ) : Response {
		return $this->run( $request, function ( Purchase $purchase ) {
			$result = $this->sales->verify( $purchase );

			return $result instanceof Exception
				? $result
				/* translators: %s: purchase status, such as "Completed". */
				: sprintf( smliser__( 'The provider was asked. The purchase is now: %s.' ), Purchase::status_label( $result->get_status() ) );
		} );
	}

	/**
	 * Reject an open purchase.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_reject( Request $request ) : Response {
		return $this->run( $request, function ( Purchase $purchase, int $reviewer ) use ( $request ) {
			$result = $this->sales->reject( $purchase, $reviewer, (string) $request->get( 'reason', '' ) );

			return $result instanceof Exception ? $result : smliser__( 'Rejected. The buyer was emailed the reason.' );
		} );
	}

	/**
	 * Delete a decided purchase's receipt file.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_remove_receipt( Request $request ) : Response {
		return $this->run( $request, function ( Purchase $purchase ) use ( $request ) {
			$result = $this->receipts->remove_receipt( $purchase, (string) $request->get( 'reason', '' ) );

			return $result instanceof Exception ? $result : smliser__( 'The receipt file was deleted.' );
		} );
	}

	/**
	 * Delete one purchase ("purchase_id") or several ("ids[]"). Any purchase
	 * can be deleted, whatever its status; the license it issued is kept and
	 * keeps working, and no payment is cancelled or refunded.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_delete( Request $request ) : Response {
		try {
			$this->require_admin_area( 'admin.licenses', 'monetization.license.issue' );
		} catch ( RequestException $e ) {
			return Response::error( $e )->set_header( 'Content-Type', 'application/json; charset=utf-8' );
		}

		$ids = $request->get( 'ids', [] );
		$ids = is_array( $ids ) && [] !== $ids ? $ids : [ $request->get( 'purchase_id', 0 ) ];
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ) : bool => $id > 0 ) ) );

		$deleted  = 0;
		$errors   = [];
		$failed   = false;
		$reviewer = (int) $this->guard->get_principal()?->get_actor()->get_id();

		foreach ( $ids as $id ) {
			$purchase = $this->find( $id );

			if ( null === $purchase ) {
				$errors[] = sprintf( '#%d: %s', $id, smliser__( 'This purchase does not exist.' ) );
				continue;
			}

			$result = $this->sales->delete( $purchase );

			if ( $result instanceof Exception ) {
				$failed   = $failed || (int) ( $result->get_error_data()['status'] ?? 500 ) >= 500;
				$errors[] = sprintf( '#%d: %s', $id, $result->get_error_message() );
				continue;
			}

			$deleted++;
			$this->logger->info( 'purchase_deleted', 'Purchase record deleted.', [
				'purchase_id' => $id,
				'actor_id'    => $reviewer,
				'provider'    => $purchase->get_provider_id(),
				'status'      => $purchase->get_status(),
			] );
		}

		if ( 0 === $deleted ) {
			return $this->failure( new Exception( 'purchase_not_deleted', [] !== $errors ? implode( ' ', $errors ) : smliser__( 'Choose the purchases to delete.' ), [ 'status' => $failed ? 500 : ( [] === $ids ? 400 : 409 ) ] ) );
		}

		/* translators: %d: number of purchases. */
		$message = sprintf( smliser_n( 'Deleted %d purchase.', 'Deleted %d purchases.', $deleted ), $deleted );

		if ( [] !== $errors ) {
			/* translators: 1: "Deleted 2 purchases.", 2: the purchases kept and why. */
			$message = sprintf( smliser__( '%1$s Not deleted: %2$s' ), $message, implode( ' ', $errors ) );
		}

		$status = (string) $request->get( 'status', '' );

		return Response::json( [
			'success'  => true,
			'message'  => $message,
			'redirect' => $this->urlmanager->admin_license_page_url( 'purchases', in_array( $status, Purchase::get_statuses(), true ) ? [ 'status' => $status ] : [] )->url(),
		] );
	}

	/**
	 * Check the reviewer, find the purchase, run the action and answer.
	 *
	 * @param Request                                       $request
	 * @param callable( Purchase, int ): (string|Exception) $action Returns the success message, or the failure.
	 * @return Response
	 */
	protected function run( Request $request, callable $action ) : Response {
		try {
			$this->require_admin_area( 'admin.licenses', 'monetization.license.issue' );
		} catch ( RequestException $e ) {
			return Response::error( $e )->set_header( 'Content-Type', 'application/json; charset=utf-8' );
		}

		$purchase = $this->find( (int) $request->get( 'purchase_id', 0 ) );

		if ( null === $purchase ) {
			return $this->failure( new Exception( 'purchase_not_found', smliser__( 'This purchase does not exist.' ), [ 'status' => 404 ] ) );
		}

		$result = $action( $purchase, (int) $this->guard->get_principal()?->get_actor()->get_id() );

		if ( $result instanceof Exception ) {
			return $this->failure( $result );
		}

		return Response::json( [
			'success'  => true,
			'message'  => $result,
			'redirect' => $this->urlmanager->admin_license_page_url( 'purchase', [ 'id' => $purchase->get_id() ] )->url(),
		] );
	}

	/**
	 * A purchase the reviewer may see: one of their apps' (fail closed).
	 *
	 * @param int $id
	 * @return Purchase|null
	 */
	protected function find( int $id ) : ?Purchase {
		$purchase = $id > 0 ? Purchase::get_by_id( $id ) : null;

		if ( null === $purchase || $this->guard->get_principal()?->acts_for_every_owner() ) {
			return $purchase;
		}

		$tier = $purchase->get_tier();
		$app  = $tier ? Monetization::get_by_id( $tier->get_monetization_id() )?->get_app() : null;

		try {
			$this->check_record_app_ownership( $app );
		} catch ( RequestException $e ) {
			return null;
		}

		return $purchase;
	}

	/**
	 * A failure as JSON.
	 *
	 * @param Exception $e With a "status" and, when it applies, a "field_id".
	 * @return Response
	 */
	protected function failure( Exception $e ) : Response {
		$data = $e->get_error_data();
		$data = is_array( $data ) ? $data : [];

		return Response::json(
			array_filter(
				[
					'success'  => false,
					'code'     => $e->get_error_code(),
					'message'  => $e->get_error_message(),
					'field_id' => $data['field_id'] ?? null,
				],
				static fn ( $value ) : bool => null !== $value
			),
			(int) ( $data['status'] ?? 400 )
		);
	}
}
