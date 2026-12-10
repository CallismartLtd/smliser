<?php
/**
 * Purchase request approved email template.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Purchases;

use Callismart\Mail\EmailMessage;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\PurchaseRequest;

/**
 * Sent to a buyer when their purchase request is approved: the license.
 *
 * Carries the license key, service ID and terms, download links, the
 * reviewer's message when there is one, and a sign-up link for a guest.
 * The license document is attached, and a small locally stored app archive
 * is attached when it fits within the mail attachment limit.
 *
 * Tokens, besides PurchaseRequestEmail's:
 *   {{license_key}}      The license key.
 *   {{start_date}}       When the license starts.
 *   {{end_date}}         When it ends; "Never (lifetime)" for a lifetime license.
 *   {{activation_limit}} Sites it can be activated on; "Unlimited" when unlimited.
 *   {{message}}          The reviewer's message; may be empty.
 *   {{signup_url}}       The sign-up link; empty when the buyer already has an account.
 */
class PurchaseRequestApprovedEmail extends PurchaseRequestEmail {

	/**
	 * @param PurchaseRequest $request    The approved purchase request.
	 * @param string          $to         Recipient email address.
	 * @param string          $product    What was bought.
	 * @param License         $license    The license issued.
	 * @param string          $signup_url Sign-up link for a guest buyer; empty when they have an account.
	 * @param array<string, mixed> $delivery Temporary links and attachments.
	 */
	public function __construct(
		PurchaseRequest $request,
		string $to,
		string $product,
		private readonly License $license,
		private readonly string $signup_url = '',
		private readonly array $delivery = []
	) {
		parent::__construct( $request, $to, $product );
	}

	public static function template_key() : string {
		return 'purchase_request_approved';
	}

	protected function subject() : string {
		return sprintf( smliser__( 'Your license for %s' ), $this->product );
	}

	protected function preheader() : string {
		return smliser__( 'Your payment is confirmed. Your license key and its terms are inside.' );
	}

	protected function request_variables() : array {
		$sites = $this->license->get_max_allowed_domains();

		return [
			'{{license_key}}'      => $this->license->get_license_key(),
			'{{service_id}}'       => $this->license->get_service_id(),
			'{{start_date}}'       => \smliser_format_datetime( $this->license->get_start_date(), null, 'N/A' ),
			'{{end_date}}'         => \smliser_format_datetime( $this->license->get_end_date(), null, 'Never (lifetime)' ),
			'{{activation_limit}}' => -1 === (int) $sites ? 'Unlimited' : (string) $sites,
			'{{message}}'          => $this->request->get_review_note(),
			'{{signup_url}}'       => $this->signup_url,
			'{{license_document_url}}' => (string) ( $this->delivery['license_document_url'] ?? '' ),
			'{{app_download_url}}' => (string) ( $this->delivery['app_download_url'] ?? '' ),
		];
	}

	/**
	 * The message, with the license document attached.
	 *
	 * @return EmailMessage|null Null when the template is disabled.
	 */
	public function to_message() : ?EmailMessage {
		$message = parent::to_message();

		$attachments = $this->delivery['attachments'] ?? [
			[
				'type'     => 'base64',
				'content'  => base64_encode( $this->license->to_document() ),
				'filename' => sprintf( 'license-document-%d.txt', $this->license->get_id() ),
				'mime'     => 'text/plain',
			],
		];

		$message?->set( 'attachments', $attachments );

		return $message;
	}

	public function label() : string {
		return smliser__( 'Purchase Request Approved' );
	}

	public function description() : string {
		return smliser__( 'Sent to a buyer when their purchase request is approved: the license key and terms, with the license document attached.' );
	}

	public static function preview() : static {
		$license = License::from_array(
			[
				'id'                  => 77,
				'licensee_fullname'   => 'Jane Doe',
				'license_key'         => 'SMLISER-XXXX-XXXX-XXXX',
				'start_date'          => gmdate( 'Y-m-d' ),
				'end_date'            => gmdate( 'Y-m-d', strtotime( '+1 year' ) ),
				'max_allowed_domains' => 2,
			]
		);

		return new static(
			static::preview_request( [ 'status' => 'approved', 'review_note' => smliser__( 'Thanks for your purchase!' ), 'license_id' => 77 ] ),
			'jane@example.com',
			smliser__( 'Demo Plugin — Yearly' ),
			$license,
			'https://example.com/auth/signup?email=jane%40example.com'
		);
	}

	public function get_blocks() : array {
		return [
			[
				'id'        => 'greeting',
				'type'      => 'greeting',
				'content'   => smliser__( 'Hi {{buyer_name}},' ),
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'        => 'intro',
				'type'      => 'text',
				'content'   => smliser__( 'Your payment for {{product}} is confirmed. Here is your license; the license document is attached. Please keep them safe.' ),
				'editable'  => true,
				'removable' => false,
			],
			static::message_block( 'message', '{{message}}', '' !== $this->request->get_review_note() ),
			[
				'id'        => 'details',
				'type'      => 'detail_card',
				'rows'      => [
					[ 'label' => smliser__( 'License Key' ), 'value' => '{{license_key}}' ],
					[ 'label' => smliser__( 'Service ID' ), 'value' => '{{service_id}}' ],
					[ 'label' => smliser__( 'Start Date' ), 'value' => '{{start_date}}' ],
					[ 'label' => smliser__( 'Expiry Date' ), 'value' => '{{end_date}}' ],
					[ 'label' => smliser__( 'Activation Limit' ), 'value' => '{{activation_limit}} site(s)' ],
				],
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'        => 'license_document_download',
				'type'      => 'button',
				'label'     => smliser__( 'Download license document' ),
				'url'       => '{{license_document_url}}',
				'editable'  => true,
				'removable' => true,
				'visible'   => '' !== (string) ( $this->delivery['license_document_url'] ?? '' ),
			],
			[
				'id'        => 'app_download',
				'type'      => 'button',
				'label'     => smliser__( 'Download app' ),
				'url'       => '{{app_download_url}}',
				'editable'  => true,
				'removable' => true,
				'visible'   => '' !== (string) ( $this->delivery['app_download_url'] ?? '' ),
			],
			[
				'id'        => 'download_expiry',
				'type'      => 'text',
				'content'   => smliser__( 'Download links expire after 7 days.' ),
				'editable'  => true,
				'removable' => true,
				'visible'   => '' !== (string) ( $this->delivery['license_document_url'] ?? '' )
					|| '' !== (string) ( $this->delivery['app_download_url'] ?? '' ),
			],
			[
				'id'        => 'signup_intro',
				'type'      => 'text',
				'content'   => smliser__( 'Create an account to find this license in your dashboard. Verify this email address after signing up.' ),
				'editable'  => true,
				'removable' => true,
				'visible'   => '' !== $this->signup_url,
			],
			[
				'id'        => 'signup',
				'type'      => 'button',
				'label'     => smliser__( 'Create my account' ),
				'url'       => '{{signup_url}}',
				'editable'  => true,
				'removable' => true,
				'visible'   => '' !== $this->signup_url,
			],
			[
				'id'        => 'closing',
				'type'      => 'closing',
				'content'   => smliser__( 'If you have a question about your license, contact us at {{support_email}} and mention request #{{request_id}}.' ),
				'editable'  => true,
				'removable' => false,
			],
		];
	}
}
