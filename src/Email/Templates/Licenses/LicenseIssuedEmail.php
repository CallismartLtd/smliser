<?php
/**
 * License issued email template.
 *
 * Sent when a new license is created and assigned to a licensee.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 * @since 0.2.0
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Licenses;

use Callismart\Mail\EmailMessage;
use SmartLicenseServer\Email\Templates\EmailTemplate;
use SmartLicenseServer\Monetization\License;

class LicenseIssuedEmail extends EmailTemplate {

	/**
	 * @param License $license   The issued license.
	 * @param string  $to Recipient email address.
	 * @param array<string, mixed> $delivery Temporary links and attachments.
	 */
	public function __construct(
		private readonly License $license,
		private readonly string  $to,
		private readonly array $delivery = []
	) {}

	static public function template_key() : string {
		return 'license_issued';
	}

	protected function subject() : string {
		return smliser__( 'Your License Key is Ready' );
	}

	protected function recipient() : string {
		return $this->to;
	}

	protected function preheader() : string {
		return smliser__( 'Your license key has been issued. Find your key and activation details inside.' );
	}

	protected function variables() : array {
		return array_merge( parent::variables(), [
			'{{licensee_name}}'    => $this->license->get_licensee_fullname(),
			'{{license_key}}'      => $this->license->get_license_key(),
			'{{service_id}}'       => $this->license->get_service_id(),
			'{{start_date}}'       => \smliser_format_datetime( $this->license->get_start_date(), null, 'N/A' ),
			// A lifetime license has no end date.
			'{{end_date}}'         => \smliser_format_datetime( $this->license->get_end_date(), null, 'Never (lifetime)' ),
			'{{activation_limit}}' => (string) $this->license->get_max_allowed_domains(),
			'{{license_document_url}}' => (string) ( $this->delivery['license_document_url'] ?? '' ),
			'{{app_download_url}}' => (string) ( $this->delivery['app_download_url'] ?? '' ),
			'{{account_signup_url}}' => (string) ( $this->delivery['account_signup_url'] ?? '' ),
		] );
	}

	protected function body() : string {
		$vars = $this->variables();

		$licensee_name    = \escHtml( $vars['{{licensee_name}}'] );
		$license_key      = \escHtml( $vars['{{license_key}}'] );
		$service_id       = \escHtml( $vars['{{service_id}}'] );
		$start_date       = \escHtml( $vars['{{start_date}}'] );
		$end_date         = \escHtml( $vars['{{end_date}}'] );
		$activation_limit = \escHtml( $vars['{{activation_limit}}'] );
		$support          = \escHtml( $vars['{{support_email}}'] );
		$license_url      = \escUrl( $vars['{{license_document_url}}'] );
		$app_url          = \escUrl( $vars['{{app_download_url}}'] );
		$signup_url       = \escUrl( $vars['{{account_signup_url}}'] );
		$delivery_links   = '';

		if ( '' !== $license_url ) {
			$delivery_links .= sprintf( '<p><a href="%s">%s</a></p>', $license_url, smliser_esc_html__( 'Download license document' ) );
		}

		if ( '' !== $app_url ) {
			$delivery_links .= sprintf( '<p><a href="%s">%s</a></p>', $app_url, smliser_esc_html__( 'Download app' ) );
		}

		if ( '' !== $signup_url ) {
			$delivery_links .= sprintf( '<p>%s</p>', smliser_esc_html__( 'Create an account to find this license in your dashboard. Verify this email address after signing up.' ) );
			$delivery_links .= sprintf( '<p><a href="%s">%s</a></p>', $signup_url, smliser_esc_html__( 'Create my account' ) );
		}

		if ( '' !== $license_url || '' !== $app_url ) {
			$delivery_links .= sprintf( '<p>%s</p>', smliser_esc_html__( 'Download links expire after 7 days.' ) );
		}

		$i18n = [
			/* translators: %s: licensee name */
			sprintf( smliser_esc_html__( 'Hi %s,' ), $licensee_name ),
			smliser_esc_html__( 'Your license has been successfully issued. Below are your license details. Please keep this information safe.' ),
			smliser_esc_html__( 'License Key' ),
			smliser_esc_html__( 'Service ID' ),
			smliser_esc_html__( 'Start Date' ),
			smliser_esc_html__( 'Expiry Date' ),
			smliser_esc_html__( 'Activation Limit' ),
			/* translators: %s: activation limit */
			sprintf( smliser_esc_html__( '%s site(s)' ), $activation_limit ),
			/* translators: %s: support (formatted) */
			sprintf( smliser_esc_html__( 'If you did not request this license or believe this was issued in error, please contact us immediately at %s.' ), '<a href="mailto:' . $support . '" style="color:#6366f1;text-decoration:none;">' . $support . '</a>' ),
		];

		return <<<HTML
        <p style="margin:0 0 24px;font-size:16px;font-weight:600;color:#1a1a2e;">
            {$i18n[0]}
        </p>

        <p style="margin:0 0 16px;font-size:15px;color:#334155;line-height:1.6;">
            {$i18n[1]}
        </p>

        <!-- License details card -->
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
               style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;
                      margin:0 0 24px;">
            <tr>
                <td style="padding:24px;">

                    <p style="margin:0 0 4px;font-size:11px;font-weight:700;
                               text-transform:uppercase;letter-spacing:0.08em;color:#94a3b8;">
                        {$i18n[2]}
                    </p>
                    <p style="margin:0 0 20px;font-size:18px;font-weight:700;
                               color:#1a1a2e;font-family:monospace;letter-spacing:0.05em;">
                        {$license_key}
                    </p>

                    <p style="margin:0 0 4px;font-size:11px;font-weight:700;
                               text-transform:uppercase;letter-spacing:0.08em;color:#94a3b8;">
                        {$i18n[3]}
                    </p>
                    <p style="margin:0 0 20px;font-size:14px;color:#334155;font-weight:600;font-family:monospace;">
                        {$service_id}
                    </p>

                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                        <tr>
                            <td width="50%" style="padding:0 16px 0 0;vertical-align:top;">
                                <p style="margin:0 0 4px;font-size:11px;font-weight:700;
                                           text-transform:uppercase;letter-spacing:0.08em;color:#94a3b8;">
                                    {$i18n[4]}
                                </p>
                                <p style="margin:0;font-size:14px;color:#334155;font-weight:600;">
                                    {$start_date}
                                </p>
                            </td>
                            <td width="50%" style="vertical-align:top;">
                                <p style="margin:0 0 4px;font-size:11px;font-weight:700;
                                           text-transform:uppercase;letter-spacing:0.08em;color:#94a3b8;">
                                    {$i18n[5]}
                                </p>
                                <p style="margin:0;font-size:14px;color:#334155;font-weight:600;">
                                    {$end_date}
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="2" style="padding-top:16px;vertical-align:top;">
                                <p style="margin:0 0 4px;font-size:11px;font-weight:700;
                                           text-transform:uppercase;letter-spacing:0.08em;color:#94a3b8;">
                                    {$i18n[6]}
                                </p>
                                <p style="margin:0;font-size:14px;color:#334155;font-weight:600;">
                                    {$i18n[7]}
                                </p>
                            </td>
                        </tr>
                    </table>

                </td>
            </tr>
        </table>

        {$delivery_links}

        <p style="margin:0 0 16px;font-size:14px;color:#64748b;line-height:1.6;">
            {$i18n[8]}
        </p>
        HTML;
	}

	public function to_message() : ?EmailMessage {
		$message = parent::to_message();

		if ( null === $message ) {
			return null;
		}

		$attachments = $this->delivery['attachments'] ?? [
			[
				'type'     => 'base64',
				'content'  => base64_encode( $this->license->to_document() ),
				'filename' => sprintf( 'license-document-%d.txt', $this->license->get_id() ),
				'mime'     => 'text/plain',
			],
		];

		return $message->set( 'attachments', $attachments );
	}

	public function label() : string {
		return smliser__( 'License Issued' );
	}
	
	public function description() : string {
		return smliser__( 'Sent when a new license is created and assigned to a licensee.' );
	}

	public static function preview() : static {
		$license = License::from_array( [
			'licensee_fullname'   => 'Jane Doe',
			'license_key'         => 'SMLISER-XXXX-XXXX-XXXX',
			'start_date'          => gmdate( 'Y-m-d' ),
			'end_date'            => gmdate( 'Y-m-d', strtotime( '+1 year' ) ),
			'max_allowed_domains' => 3,
		] );

		return new static( $license, 'preview@example.com' );
	}

	public function get_blocks() : array {
		return [
			[
				'id'        => 'greeting',
				'type'      => 'greeting',
				'content'   => smliser__( 'Hi {{licensee_name}},' ),
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'        => 'intro',
				'type'      => 'text',
				'content'   => smliser__( 'Your license has been successfully issued. Below are your license details. Please keep this information safe.' ),
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'   => 'details',
				'type' => 'detail_card',
				'rows' => [
					[ 'label' => smliser__( 'License Key' ),       'value' => '{{license_key}}' ],
					[ 'label' => smliser__( 'Service ID' ),        'value' => '{{service_id}}' ],
					[ 'label' => smliser__( 'Start Date' ),        'value' => '{{start_date}}' ],
					[ 'label' => smliser__( 'Expiry Date' ),       'value' => '{{end_date}}' ],
					[ 'label' => smliser__( 'Activation Limit' ),  'value' => '{{activation_limit}} site(s)' ],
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
				'id'        => 'account_signup',
				'type'      => 'button',
				'label'     => smliser__( 'Create my account' ),
				'url'       => '{{account_signup_url}}',
				'editable'  => true,
				'removable' => true,
				'visible'   => '' !== (string) ( $this->delivery['account_signup_url'] ?? '' ),
			],
			[
				'id'        => 'closing',
				'type'      => 'closing',
				'content'   => smliser__( 'If you did not request this license or believe this was issued in error, please contact us immediately at {{support_email}}.' ),
				'editable'  => true,
				'removable' => false,
			],
		];
	}

}
