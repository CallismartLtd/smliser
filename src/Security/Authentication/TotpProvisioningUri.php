<?php
/**
 * TOTP provisioning URI class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Security\Authentication
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Security\Authentication;

/**
 * The otpauth:// link an authenticator app reads from the setup QR code.
 *
 * Format: otpauth://totp/<issuer>:<account>?secret=…&issuer=…&algorithm=SHA1&digits=6&period=30,
 * plus image=<URL> when the site has a real image to show. Apps that read
 * "image" (FreeOTP, 2FAS and others) show it beside the codes; without it
 * they pick their own picture from the issuer name.
 */
final class TotpProvisioningUri {

	/**
	 * Build the link.
	 *
	 * @param string      $issuer  Site name shown in the app.
	 * @param string      $account Account name, the user's email.
	 * @param string      $secret  Base32 secret.
	 * @param string|null $image   Absolute http(s) URL of the site's image; anything else is left out.
	 * @return string
	 */
	public static function build( string $issuer, string $account, string $secret, ?string $image = null ) : string {
		$uri = sprintf(
			'otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30',
			rawurlencode( $issuer . ':' . $account ),
			rawurlencode( $secret ),
			rawurlencode( $issuer )
		);

		if ( null !== $image && 1 === preg_match( '#^https?://[^\s/]+/#i', $image ) ) {
			$uri .= '&image=' . rawurlencode( $image );
		}

		return $uri;
	}
}
