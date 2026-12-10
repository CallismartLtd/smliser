<?php
/**
 * License-issued email delivery contract tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Email;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Email\Templates\Licenses\LicenseIssuedEmail;
use SmartLicenseServer\Monetization\License;

final class LicenseIssuedEmailTest extends TestCase {

	public function test_email_includes_license_service_id_and_delivery_actions() : void {
		$license = ( new License() )
			->set_id( 17 )
			->set_licensee_fullname( 'Ada Buyer' )
			->set_licensee_email( 'buyer@example.test' )
			->set_license_key( 'LICENSE-KEY' )
			->set_service_id( 'svc_123' )
			->set_start_date( gmdate( 'Y-m-d' ) )
			->set_max_allowed_domains( 2 );
		$email = new LicenseIssuedEmail(
			$license,
			'buyer@example.test',
			[
				'license_document_url' => 'https://example.test/license.txt',
				'app_download_url'     => 'https://example.test/premium.zip',
				'account_signup_url'   => 'https://example.test/signup',
			]
		);

		$blocks         = $email->get_blocks();
		$detail_blocks  = array_values( array_filter( $blocks, static fn ( array $block ) : bool => 'details' === $block['id'] ) );
		$details        = $detail_blocks[0];
		$actions = array_column( $blocks, 'url', 'id' );

		$this->assertContains( [ 'label' => smliser__( 'Service ID' ), 'value' => '{{service_id}}' ], $details['rows'] );
		$this->assertSame( '{{license_document_url}}', $actions['license_document_download'] );
		$this->assertSame( '{{app_download_url}}', $actions['app_download'] );
		$this->assertSame( '{{account_signup_url}}', $actions['account_signup'] );
	}
}
