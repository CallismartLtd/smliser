<?php
/**
 * Purchase email job class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Background\Jobs\Purchases
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Background\Jobs\Purchases;

use Callismart\Background\Jobs\JobHandlerInterface;
use Callismart\Mail\Mailer;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Email\Templates\EmailTemplate;
use SmartLicenseServer\Email\Templates\Purchases\AdminPurchaseRequestEmail;
use SmartLicenseServer\Email\Templates\Purchases\PurchaseRequestMessageEmail;
use SmartLicenseServer\Email\Templates\Purchases\PurchaseRequestReceivedEmail;
use SmartLicenseServer\Email\Templates\Purchases\PurchaseRequestRejectedEmail;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * Sends the emails of a purchase reviewed by a person.
 *
 * One job per email; the payload names the purchase ("purchase_id") and
 * the event:
 *
 *   received  To the buyer: their receipt arrived and awaits review.
 *   admin     To the admin email address: a purchase to review.
 *   note      To the buyer: a reviewer's note (payload "note_id").
 *   rejected  To the buyer: the reason.
 *
 * The license itself is emailed when it is issued (SendSaleLicenseEmailJob).
 * The email is built from the purchase as it is when the job runs.
 */
class PurchaseEmailJob implements JobHandlerInterface {

	public const EVENT_RECEIVED = 'received';
	public const EVENT_ADMIN    = 'admin';
	public const EVENT_NOTE     = 'note';
	public const EVENT_REJECTED = 'rejected';

	public function __construct(
		protected Mailer $mailer,
		protected Settings $settings,
		protected URLManager $urlmanager
	) {}

	/**
	 * @param array{purchase_id?: int, request_id?: int, event?: string, note_id?: int} $payload
	 *        "request_id" is read for jobs queued before 0.6.2.
	 */
	public function handle( array $payload = [] ) : mixed {
		$purchase = Purchase::get_by_id( (int) ( $payload['purchase_id'] ?? $payload['request_id'] ?? 0 ) );

		if ( ! $purchase ) {
			return [ 'success' => false, 'message' => smliser__( 'The purchase does not exist.' ) ];
		}

		$email = $this->build( $purchase, (string) ( $payload['event'] ?? '' ), (int) ( $payload['note_id'] ?? 0 ) );

		if ( ! $email instanceof EmailTemplate ) {
			return [ 'success' => false, 'message' => $email ];
		}

		$message = $email->to_message();

		if ( null === $message ) {
			return [ 'success' => false, 'message' => sprintf( smliser__( 'The "%s" email template is disabled.' ), $email->label() ) ];
		}

		return $this->mailer->send( $message )->to_array();
	}

	/**
	 * @return EmailTemplate|string The email, or why there is none.
	 */
	protected function build( Purchase $purchase, string $event, int $note_id ) : EmailTemplate|string {
		$buyer   = $purchase->get_buyer_email();
		$product = static::product_name( $purchase );

		switch ( $event ) {
			case self::EVENT_RECEIVED:
				return new PurchaseRequestReceivedEmail( $purchase, $buyer, $product );

			case self::EVENT_ADMIN:
				$admin = (string) $this->settings->get( Settings::ADMIN_EMAIL, '' );

				if ( '' === $admin ) {
					return 'No admin email address is set.';
				}

				$review_url = $this->urlmanager->admin_license_page_url( 'purchase', [ 'id' => $purchase->get_id() ] )->url();

				return new AdminPurchaseRequestEmail( $purchase, $admin, $product, $review_url );

			case self::EVENT_NOTE:
				$note = PurchaseEvent::get_by_id( $note_id );

				if ( ! $note || $note->get_purchase_id() !== $purchase->get_id() || ! $note->is_sent_to_buyer() ) {
					return 'The note does not exist or is not for the buyer.';
				}

				return new PurchaseRequestMessageEmail( $purchase, $buyer, $product, $note->get_body() );

			case self::EVENT_REJECTED:
				if ( Purchase::STATUS_REJECTED !== $purchase->get_status() ) {
					return 'The purchase is not rejected.';
				}

				return new PurchaseRequestRejectedEmail( $purchase, $buyer, $product );
		}

		return sprintf( smliser__( 'Unknown purchase email "%s".' ), $event );
	}

	/**
	 * What a purchase bought, as people read it: "<app> — <tier>".
	 *
	 * @param Purchase $purchase
	 * @return string
	 */
	public static function product_name( Purchase $purchase ) : string {
		return sprintf(
			'%s — %s',
			$purchase->get_app_name() ?: smliser__( 'Unknown app' ),
			$purchase->get_tier_name() ?: sprintf( /* translators: %d: pricing tier ID. */ smliser__( 'Deleted tier #%d' ), $purchase->get_tier_id() )
		);
	}

	public static function get_job_name() : string {
		return smliser__( 'Send Purchase Email' );
	}

	public static function get_job_description() : string {
		return smliser__( 'Asynchronously send an email about a purchase under review: receipt received, admin notice, note or rejection.' );
	}
}
