<?php
declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Security;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Security\Authentication\TotpProvisioningUri;

/**
 * The otpauth:// link of the authenticator setup QR code.
 */
final class TotpProvisioningUriTest extends TestCase {

	public function test_without_an_image() : void {
		$this->assertSame(
			'otpauth://totp/Smart%20License%20Server%3Aada%40example.test?secret=ABC234&issuer=Smart%20License%20Server&algorithm=SHA1&digits=6&period=30',
			TotpProvisioningUri::build( 'Smart License Server', 'ada@example.test', 'ABC234' )
		);
	}

	public function test_adds_the_site_image() : void {
		$uri = TotpProvisioningUri::build( 'SLS', 'ada@example.test', 'ABC234', 'https://example.test/uploads/site/logo-0123456789abcdef.png' );

		$this->assertStringEndsWith( '&image=' . rawurlencode( 'https://example.test/uploads/site/logo-0123456789abcdef.png' ), $uri );
		parse_str( (string) parse_url( $uri, PHP_URL_QUERY ), $query );
		$this->assertSame( 'https://example.test/uploads/site/logo-0123456789abcdef.png', $query['image'] );
	}

	public function test_leaves_out_an_image_that_is_not_an_absolute_web_url() : void {
		foreach ( [ '', '/uploads/logo.png', 'data:image/png;base64,AAAA', 'javascript:alert(1)', 'https://' ] as $image ) {
			$this->assertStringNotContainsString( 'image=', TotpProvisioningUri::build( 'SLS', 'a@b.test', 'ABC', $image ), $image );
		}
	}
}
