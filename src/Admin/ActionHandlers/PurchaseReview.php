<?php
/**
 * Purchase request review actions class file.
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
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\Monetization\Monetization;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseDeletion;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\PurchaseRequest;
use SmartLicenseServer\Monetization\PurchaseRequestService;
use SmartLicenseServer\Monetization\Providers\AdminPurchaseAttestationInterface;
use SmartLicenseServer\Monetization\Providers\AdminPurchaseVerificationInterface;
use SmartLicenseServer\Monetization\Providers\InlineCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\RecoverableHostedCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\SecurityLogger;
use SmartLicenseServer\Security\SecurityAwareTrait;

/**
 * The actions of the purchase request review page: POST routes answering JSON.
 *
 *   POST <admin>/admin/json/purchase-request-note     Add a note (field "note"; "notify_buyer" to email it).
 *   POST <admin>/admin/json/purchase-request-approve  Issue the license (optional field "message").
 *   POST <admin>/admin/json/purchase-request-provider-confirm  Verify provider payment and issue the license.
 *   POST <admin>/admin/json/purchase-request-provider-attest   Attest to payment and issue the license (field "evidence").
 *   POST <admin>/admin/json/purchase-request-reject   Reject it (field "reason").
 *   POST <admin>/admin/json/purchase-request-status   Change an unfinished provider record's local state.
 *   POST <admin>/admin/json/purchase-request-delete   Delete purchases ("request_id" or "ids[]").
 *
 * Every action takes "request_id" and needs monetization.license.issue:
 * the reviewers of purchase requests are those who may issue licenses. The
 * answer is { success, message, redirect } for page-forms.js; the redirect
 * reloads the review page, or after a delete, goes to the list.
 */
class PurchaseReview {
	use SecurityAwareTrait;

	/**
	 * @param PurchaseRequestService $requests
	 * @param URLManager             $urlmanager
	 * @param Guard                  $guard
	 */
	public function __construct(
		protected PurchaseRequestService $requests,
		protected URLManager $urlmanager,
		Guard $guard,
		protected SecurityLogger $logger
	) {
		$this->guard = $guard;
	}

	/**
	 * Add a note to a request.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_note( Request $request ) : Response {
		return $this->run( $request, function ( PurchaseRequest $purchase, int $reviewer ) use ( $request ) {
			$notify = $request->has( 'notify_buyer' );
			$note   = $this->requests->add_note( $purchase, $reviewer, (string) $request->get( 'note', '' ), $notify );

			return $note instanceof Exception ? $note : ( $notify ? smliser__( 'Note saved and emailed to the buyer.' ) : smliser__( 'Note saved.' ) );
		} );
	}

	/**
	 * Approve a request: issue its license and email it.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_approve( Request $request ) : Response {
		return $this->run( $request, function ( PurchaseRequest $purchase, int $reviewer ) use ( $request ) {
			$license = $this->requests->approve( $purchase, $reviewer, (string) $request->get( 'message', '' ) );

			return $license instanceof Exception
				? $license
				: sprintf( smliser__( 'Approved. License #%d was issued and is being emailed to %s.' ), $license->get_id(), $purchase->get_buyer_email() );
		} );
	}

	/**
	 * Confirm a provider payment after authoritative server-side verification.
	 */
	public function handle_provider_confirm( Request $request ) : Response {
		return $this->run( $request, function ( PurchaseRequest $purchase, int $reviewer ) {
			$verified = $this->verify_provider_payment( $purchase );
			if ( $verified instanceof Exception ) {
				return $verified;
			}
			$license = $this->requests->confirm_provider_purchase( $purchase, $reviewer, $verified );
			return $license instanceof Exception
				? $license
				: sprintf( smliser__( 'Payment verified with the provider. License #%d was issued and is being emailed to %s.' ), $license->get_id(), $purchase->get_buyer_email() );
		} );
	}

	/**
	 * Issue a license after the reviewer independently attests to payment.
	 */
	public function handle_provider_attest( Request $request ) : Response {
		return $this->run( $request, function ( PurchaseRequest $purchase, int $reviewer ) use ( $request ) {
			$current = Purchase::get_by_id( $purchase->get_id() );
			if ( null === $current || ! $current->can_confirm_provider_payment() ) {
				return new Exception( 'purchase_not_confirmable', smliser__( 'This provider purchase cannot be confirmed here.' ), [ 'status' => 409 ] );
			}

			$evidence = $request->get( 'evidence' );
			if ( ! is_string( $evidence ) || strlen( trim( $evidence ) ) < 12 || strlen( $evidence ) > 2000 ) {
				return new Exception( 'payment_attestation_required', smliser__( 'Describe how you confirmed this payment (at least 12 characters).' ), [ 'status' => 400, 'field_id' => 'evidence' ] );
			}
			$buyer_email = trim( $current->get_buyer_email() );
			if ( '' === $buyer_email ) {
				$buyer_email = $request->get( 'buyer_email' );
				if ( ! is_string( $buyer_email ) || strlen( $buyer_email ) > 254 || false === filter_var( $buyer_email, FILTER_VALIDATE_EMAIL ) ) {
					return new Exception( 'buyer_email_required', smliser__( 'Enter a valid email address for license delivery.' ), [ 'status' => 400, 'field_id' => 'buyer_email' ] );
				}
				$buyer_email = strtolower( trim( $buyer_email ) );
			}

			try {
				$provider = MonetizationRegistry::instance()->get_provider( $current->get_provider_id() );
				if ( ! $provider instanceof AdminPurchaseAttestationInterface || ! $provider->can_attest_admin_purchase( $current, $buyer_email ) ) {
					return new Exception( 'payment_attestation_unavailable', smliser__( 'This provider checkout cannot be safely matched to later payment events.' ), [ 'status' => 409 ] );
				}
				$sale = $provider->attest_admin_purchase( $current, $buyer_email );
			} catch ( \Throwable $e ) {
				return new Exception( 'payment_attestation_unavailable', smliser__( 'This provider checkout cannot be safely matched to later payment events.' ), [ 'status' => 409 ] );
			}

			if ( $sale instanceof Exception ) {
				return $sale;
			}
			if ( ! $sale instanceof SaleEvent
				|| SaleEvent::PURCHASED !== $sale->type
				|| $sale->provider_id !== $current->get_provider_id()
				|| $sale->checkout_id !== $current->get_checkout_id()
				|| $sale->tier_id !== $current->get_tier_id()
				|| $sale->reference !== $current->get_provider_reference()
				|| 0 !== strcasecmp( $sale->licensee_email, $buyer_email )
				|| '' !== $sale->event_id
				|| null === $sale->amount_minor || $sale->amount_minor <= 0
				|| 1 !== preg_match( '/^[A-Z]{3}$/', $sale->currency ) ) {
				return new Exception( 'payment_attestation_unavailable', smliser__( 'This provider checkout cannot be safely matched to later payment events.' ), [ 'status' => 409 ] );
			}

			$license = $this->requests->attest_provider_purchase( $purchase, $reviewer, $sale, trim( $evidence ) );

			return $license instanceof Exception
				? $license
				: sprintf( smliser__( 'Payment attested by an administrator. License #%d was issued and is being emailed to %s.' ), $license->get_id(), $sale->licensee_email );
		} );
	}

	private function verify_provider_payment( PurchaseRequest $purchase ) : SaleEvent|Exception {
		$current = Purchase::get_by_id( $purchase->get_id() );
		if ( null === $current || ! $current->can_confirm_provider_payment() ) {
			return new Exception( 'purchase_not_confirmable', smliser__( 'This provider purchase cannot be confirmed here.' ), [ 'status' => 409 ] );
		}

		try {
			$provider = MonetizationRegistry::instance()->get_provider( $current->get_provider_id() );
			if ( $provider instanceof AdminPurchaseVerificationInterface ) {
				$result = $provider->verify_admin_purchase( $current );
			} elseif ( $provider instanceof RecoverableHostedCheckoutProviderInterface
				&& ! $provider instanceof InlineCheckoutProviderInterface
				&& '' !== $current->get_provider_reference()
				&& null !== $current->hosted_checkout_expected_payment() ) {
				$result = $provider->verify_hosted_checkout( $current );
			} else {
				return new Exception( 'provider_verification_unavailable', smliser__( 'This provider has no authoritative server-side verification for administrator review. Wait for its verified webhook or reconcile the payment with the provider.' ), [ 'status' => 409 ] );
			}
		} catch ( \Throwable $e ) {
			return new Exception( 'provider_verification_failed', smliser__( 'The provider could not verify one settled payment for this checkout.' ), [ 'status' => 409 ] );
		}

		if ( ! $result instanceof SaleEvent || SaleEvent::PURCHASED !== $result->type
			|| $result->provider_id !== $current->get_provider_id()
			|| $result->checkout_id !== $current->get_checkout_id()
			|| $result->tier_id !== $current->get_tier_id()
			|| null === $result->amount_minor || ! preg_match( '/^[A-Z]{3}$/', $result->currency ) ) {
			return new Exception( 'provider_verification_failed', smliser__( 'The provider could not verify one settled payment for this checkout.' ), [ 'status' => 409 ] );
		}

		return $result;
	}

	/**
	 * Reject a request with a reason.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_reject( Request $request ) : Response {
		return $this->run( $request, function ( PurchaseRequest $purchase, int $reviewer ) use ( $request ) {
			$result = $this->requests->reject( $purchase, $reviewer, (string) $request->get( 'reason', '' ) );

			return $result instanceof Exception ? $result : sprintf( smliser__( 'Rejected. The reason is being emailed to %s.' ), $purchase->get_buyer_email() );
		} );
	}

	/**
	 * Change only an unfulfilled provider checkout's local state.
	 */
	public function handle_status( Request $request ) : Response {
		return $this->run( $request, function ( PurchaseRequest $purchase, int $reviewer ) use ( $request ) {
			return $this->change_status( $purchase, $reviewer, (string) $request->get( 'status', '' ) );
		} );
	}

	private function change_status( PurchaseRequest $purchase, int $reviewer, string $status ) : string|Exception {
		if ( ! in_array( $status, [ Purchase::STATUS_FAILED, Purchase::STATUS_CANCELLED, Purchase::STATUS_EXPIRED ], true ) ) {
			return new Exception( 'invalid_status', smliser__( 'This status cannot be set manually.' ), [ 'status' => 400 ] );
		}

		try {
			return Purchase::transactional( static function () use ( $purchase, $reviewer, $status ) {
				$current = Purchase::get_by_id_for_update( $purchase->get_id() );

				if ( ! $current ) {
					return new Exception( 'request_not_found', smliser__( 'This purchase request does not exist.' ), [ 'status' => 404 ] );
				}

				if ( 'provider' !== $current->get_purchase_method() || $current->get_license_id() || ! in_array( $current->get_status(), [ Purchase::STATUS_STARTED, Purchase::STATUS_PENDING, Purchase::STATUS_PROCESSING ], true ) ) {
					return new Exception( 'invalid_transition', smliser__( 'This purchase cannot be changed to that status.' ), [ 'status' => 409 ] );
				}

				$current->set_purchase_status( $status )->save();
				PurchaseEvent::record( $current, 'admin_status_changed', $status, author_id: $reviewer );

				return smliser__( 'Purchase status updated.' );
			} );
		} catch ( \Throwable $e ) {
			return new Exception( 'purchase_update_failed', smliser__( 'The purchase status could not be recorded.' ), [ 'status' => 500 ] );
		}
	}

	public function handle_bulk( Request $request ) : Response {
		$action = (string) $request->get( 'bulk_action', '' );
		if ( 'delete' === $action ) {
			return $this->handle_delete( $request );
		}
		try {
			$this->require_admin_area( 'admin.licenses', 'monetization.license.issue' );
		} catch ( RequestException $e ) {
			return Response::error( $e )->set_header( 'Content-Type', 'application/json; charset=utf-8' );
		}
		if ( ! in_array( $action, [ Purchase::STATUS_FAILED, Purchase::STATUS_CANCELLED, Purchase::STATUS_EXPIRED ], true ) ) {
			return $this->failure( new Exception( 'invalid_status', smliser__( 'This status cannot be set manually.' ), [ 'status' => 400 ] ) );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $request->get( 'ids', [] ) ), static fn ( int $id ) : bool => $id > 0 ) ) );
		if ( [] === $ids ) {
			return $this->failure( new Exception( 'no_selection', smliser__( 'Select the purchases to update.' ), [ 'status' => 400 ] ) );
		}
		$reviewer = (int) $this->guard->get_principal()?->get_actor()->get_id();
		$errors = [];
		$updated = 0;
		$has_conflict = false;
		foreach ( $ids as $id ) {
			$purchase = PurchaseRequest::get_by_id( $id );
			try {
				if ( ! $purchase ) {
					throw new RequestException( 'not_found' );
				}
				$this->check_purchase_ownership( $purchase );
			} catch ( RequestException $e ) {
				$errors[] = sprintf( '#%d: %s', $id, smliser__( 'This purchase request does not exist.' ) );
				continue;
			}
			$result = $this->change_status( $purchase, $reviewer, $action );
			if ( $result instanceof Exception ) {
				$has_conflict = true;
				$errors[] = sprintf( '#%d: %s', $id, $result->get_error_message() );
			} else {
				++$updated;
			}
		}
		if ( [] !== $errors ) {
			/* translators: %1$d: number updated; %2$s: errors for purchases not updated. */
			return $this->failure( new Exception( 'purchase_update_failed', sprintf( smliser__( 'Updated %1$d purchases. Not updated: %2$s' ), $updated, implode( ' ', $errors ) ), [ 'status' => 0 === $updated && ! $has_conflict ? 404 : 409 ] ) );
		}
		return Response::json( [
			'success' => true,
			'message' => smliser__( 'Purchase status updated.' ),
			'redirect' => $this->urlmanager->admin_license_page_url( 'purchase-requests' )->url(),
		] );
	}

	/**
	 * Release one reviewed retry guard without changing a payment or license.
	 */
	public function handle_retry_reconcile( Request $request ) : Response {
		try {
			$this->require_admin_area( 'admin.licenses', 'monetization.license.issue' );
			if ( ! $this->guard->get_principal()?->acts_for_every_owner() ) {
				throw new RequestException( 'unauthorized_scope' );
			}
		} catch ( RequestException $e ) {
			return Response::error( $e )->set_header( 'Content-Type', 'application/json; charset=utf-8' );
		}

		$id = filter_var( $request->get( 'guard_id' ), FILTER_VALIDATE_INT );
		$version = $request->get( 'version' );
		$evidence = $request->get( 'evidence' );
		if ( ! is_int( $id ) || $id <= 0 || ! is_string( $version ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $version )
			|| ! is_string( $evidence ) || strlen( trim( $evidence ) ) < 12 || strlen( $evidence ) > 2000
			|| 'yes' !== $request->get( 'attest' ) ) {
			return $this->failure( new Exception( 'retry_attestation_required', smliser__( 'Confirm reconciliation and provide the verification evidence.' ), [ 'status' => 400 ] ) );
		}

		$actor = (int) $this->guard->get_principal()?->get_actor()->get_id();
		try {
			PurchaseDeletion::reconcile_retry_guard( $id, $version, $actor, trim( $evidence ), 'yes' === $request->get( 'legacy_attest' ) );
		} catch ( DatabaseException $e ) {
			return $this->failure( new Exception( 'retry_guard_update_failed', smliser__( 'The retry block could not be cleared.' ), [ 'status' => 500 ] ) );
		} catch ( Exception $e ) {
			return $this->failure( $e );
		} catch ( \Throwable $e ) {
			return $this->failure( new Exception( 'retry_guard_update_failed', smliser__( 'The retry block could not be cleared.' ), [ 'status' => 500 ] ) );
		}

		try {
			$this->logger->warning( 'purchase_retry_guard_cleared', 'Purchase retry block cleared after operator reconciliation.', [
				'guard_id' => $id,
				'actor_id' => $actor,
			] );
		} catch ( \Throwable $e ) {
			// The transactional purchase event is the authoritative audit record.
		}
		return Response::json( [
			'success' => true,
			'message' => smliser__( 'Retry block cleared. No payment or license was changed.' ),
			'redirect' => $this->urlmanager->admin_license_page_url( 'purchase-requests', [ 'retry_blocks' => 1 ] )->url(),
		], 200 );
	}

	/**
	 * Delete one request ("request_id") or several ("ids[]").
	 *
	 * Deleting removes the records, notes and receipt files; a license
	 * issued from a request is kept (PurchaseRequestService::delete()).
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

		$ids = array_values( array_unique( array_filter( array_map( 'intval', array_merge(
			(array) $request->get( 'ids', [] ),
			[ $request->get( 'request_id', 0 ) ]
		) ) ) ) );

		if ( [] === $ids ) {
			return $this->failure( new Exception( 'no_selection', smliser__( 'Select the purchase requests to delete.' ), [ 'status' => 400 ] ) );
		}

		$deleted = 0;
		$errors  = [];
		$failed  = false;
		$reviewer = (int) $this->guard->get_principal()?->get_actor()->get_id();

		foreach ( $ids as $id ) {
			$purchase = PurchaseRequest::get_by_id( $id );

			if ( ! $purchase ) {
				$errors[] = sprintf( '#%d: %s', $id, smliser__( 'This purchase request does not exist.' ) );
				continue;
			}

			try {
				$this->check_purchase_ownership( $purchase );
			} catch ( RequestException $e ) {
				$errors[] = sprintf( '#%d: %s', $id, smliser__( 'This purchase request does not exist.' ) );
				continue;
			}

			$result = $this->requests->delete( $purchase );

			if ( $result instanceof Exception ) {
				$failed = true;
				$errors[] = sprintf( '#%d: %s', $id, $result->get_error_message() );
				continue;
			}

			$deleted++;
			$this->logger->info( 'purchase_deleted', 'Purchase record deleted.', [
				'purchase_id' => $id,
				'actor_id'    => $reviewer,
				'method'      => $purchase->get_purchase_method(),
				'status'      => $purchase->get_status(),
				'license_id'  => $purchase->get_license_id(),
			] );
		}

		if ( 0 === $deleted && [] !== $errors ) {
			return $this->failure( new Exception( 'request_not_deleted', implode( ' ', $errors ), [ 'status' => $failed ? 500 : 404 ] ) );
		}

		$method = (string) $request->get( 'method', '' );
		$args   = in_array( $method, [ 'manual', 'provider', 'all' ], true ) ? [ 'method' => $method ] : [];
		$plural = 1 === $deleted ? 'purchase request' : 'purchase requests';

		return Response::json(
			[
				'success'  => true,
				'message'  => [] === $errors
					? sprintf( smliser__( 'Deleted %d %s.' ), $deleted, $plural )
					: sprintf( smliser__( 'Deleted %d %s. Not deleted: %s' ), $deleted, $plural, implode( ' ', $errors ) ),
				'redirect' => $this->urlmanager->admin_license_page_url( 'purchase-requests', $args )->url(),
			],
			200
		);
	}

	/**
	 * Check the reviewer, find the request, run the action and answer.
	 *
	 * @param Request                                        $request
	 * @param callable( PurchaseRequest, int ): (string|Exception) $action Returns the success message, or the failure.
	 * @return Response
	 */
	protected function run( Request $request, callable $action ) : Response {
		try {
			$this->require_admin_area( 'admin.licenses', 'monetization.license.issue' );
		} catch ( RequestException $e ) {
			return Response::error( $e )->set_header( 'Content-Type', 'application/json; charset=utf-8' );
		}

		$purchase = PurchaseRequest::get_by_id( (int) $request->get( 'request_id', 0 ) );

		if ( ! $purchase ) {
			return $this->failure( new Exception( 'request_not_found', smliser__( 'This purchase request does not exist.' ), [ 'status' => 404 ] ) );
		}

		try {
			$this->check_purchase_ownership( $purchase );
		} catch ( RequestException $e ) {
			return $this->failure( new Exception( 'request_not_found', smliser__( 'This purchase request does not exist.' ), [ 'status' => 404 ] ) );
		}

		$result = $action( $purchase, (int) $this->guard->get_principal()?->get_actor()->get_id() );

		if ( $result instanceof Exception ) {
			return $this->failure( $result );
		}

		return Response::json(
			[
				'success'  => true,
				'message'  => $result,
				'redirect' => $this->urlmanager->admin_license_page_url( 'purchase-request', [ 'id' => $purchase->get_id() ] )->url(),
			],
			200
		);
	}

	private function check_purchase_ownership( PurchaseRequest $purchase ) : void {
		if ( $this->guard->get_principal()?->acts_for_every_owner() ) {
			return;
		}

		$tier = $purchase->get_tier();
		$app = $tier ? Monetization::get_by_id( $tier->get_monetization_id() )?->get_app() : null;
		$this->check_record_app_ownership( $app );
	}

	/**
	 * A failure as JSON.
	 *
	 * @param Exception $e With a "status" and, when it applies, a "field_id".
	 * @return Response
	 */
	protected function failure( Exception $e ) : Response {
		$data = $e->get_error_data();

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
