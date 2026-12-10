<?php
/**
 * Sale license email job class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Background\Jobs\Monetization
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Background\Jobs\Monetization;

use Callismart\Background\Jobs\JobHandlerInterface;
use Callismart\Mail\Mailer;
use SmartLicenseServer\Email\Templates\Licenses\LicenseIssuedEmail;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\Sales\LicenseDelivery;

/**
 * Emails a license issued by a confirmed provider sale.
 */
final class SendSaleLicenseEmailJob implements JobHandlerInterface {

	public function __construct(
		private Mailer $mailer,
		private LicenseDelivery $delivery
	) {}

	/**
	 * {@inheritdoc}
	 *
	 * @param array{license_id?: int} $payload
	 */
	public function handle( array $payload = [] ) : mixed {
		$license = License::get_by_id( (int) ( $payload['license_id'] ?? 0 ) );

		if ( null === $license ) {
			return [ 'success' => false, 'message' => smliser__( 'The license does not exist.' ) ];
		}

		$delivery = $this->delivery->prepare( $license );

		if ( $delivery instanceof \SmartLicenseServer\Exceptions\Exception ) {
			return [ 'success' => false, 'message' => $delivery->get_error_message() ];
		}

		$email   = new LicenseIssuedEmail( $license, $license->get_licensee_email(), $delivery );
		$message = $email->to_message();

		if ( null === $message ) {
			return [ 'success' => true, 'skipped' => 'template_disabled' ];
		}

		return $this->mailer->send( $message )->to_array();
	}

	/**
	 * {@inheritdoc}
	 */
	public static function get_job_name() : string {
		return smliser__( 'License Issued' );
	}

	/**
	 * {@inheritdoc}
	 */
	public static function get_job_description() : string {
		return smliser__( 'Asynchronously email the license details to the buyer after a sale.' );
	}
}
