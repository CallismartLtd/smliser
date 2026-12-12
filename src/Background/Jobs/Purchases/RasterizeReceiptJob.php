<?php
/**
 * Rasterize receipt job class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Background\Jobs\Purchases
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Background\Jobs\Purchases;

use Callismart\Background\Jobs\JobHandlerInterface;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Sales\Receipts;

/**
 * Draws the pages of a PDF receipt as images (Receipts::render_receipt_pages()).
 *
 * Queued when a buyer submits a PDF receipt, so the buyer never waits for
 * it. When it fails or cannot run, reviewers see the PDF in the browser's
 * own viewer instead.
 */
class RasterizeReceiptJob implements JobHandlerInterface {

	public function __construct(
		protected Receipts $receipts
	) {}

	/**
	 * {@inheritdoc}
	 *
	 * @param array{purchase_id?: int, request_id?: int} $payload "request_id" is read for jobs queued before 0.6.2.
	 * @return mixed
	 */
	public function handle( array $payload = [] ) : mixed {
		$purchase = Purchase::get_by_id( (int) ( $payload['purchase_id'] ?? $payload['request_id'] ?? 0 ) );

		if ( ! $purchase ) {
			return [ 'success' => false, 'message' => smliser__( 'The purchase does not exist.' ) ];
		}

		$pages = $this->receipts->render_receipt_pages( $purchase );

		if ( $pages instanceof Exception ) {
			return [ 'success' => false, 'message' => $pages->get_error_message() ];
		}

		return [ 'success' => true, 'message' => sprintf( smliser__( '%d page(s) rendered.' ), $pages ) ];
	}

	/**
	 * {@inheritdoc}
	 */
	public static function get_job_name() : string {
		return smliser__( 'Render PDF Receipt' );
	}

	/**
	 * {@inheritdoc}
	 */
	public static function get_job_description() : string {
		return smliser__( 'Render the pages of a PDF payment receipt to images, so reviewers see it the same in every browser.' );
	}
}
