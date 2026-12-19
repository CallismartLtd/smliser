<?php
/**
 * License document file names follow the app the license is issued to.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\HostedApps\Software;
use SmartLicenseServer\Monetization\License;

final class LicenseDocumentFilenameTest extends TestCase {

	public function test_an_unissued_license_falls_back_to_the_id_based_name() : void {
		$license = ( new License() )->set_id( 17 );

		$this->assertSame( 'license-document-17.txt', $license->get_document_filename() );
	}

	public function test_an_issued_license_is_named_after_its_app() : void {
		$app     = ( new Software() )->set_id( 5 )->set_name( 'Acme Forms' )->set_slug( 'acme-forms' );
		$license = ( new License() )->set_id( 17 )->set_app( $app );

		$this->assertSame( 'Acme-Forms-license.txt', $license->get_document_filename() );
	}

	public function test_the_app_name_is_sanitized_for_the_file_name() : void {
		$app     = ( new Software() )->set_id( 5 )->set_name( 'Acme / Pro: Edition' )->set_slug( 'acme-pro' );
		$license = ( new License() )->set_id( 17 )->set_app( $app );

		$this->assertSame( 'Acme-Pro-Edition-license.txt', $license->get_document_filename() );
	}

	public function test_an_app_without_a_name_falls_back_to_the_id_based_name() : void {
		$app     = ( new Software() )->set_id( 5 )->set_name( '   ' )->set_slug( 'acme' );
		$license = ( new License() )->set_id( 17 )->set_app( $app );

		$this->assertSame( 'license-document-17.txt', $license->get_document_filename() );
	}
}
