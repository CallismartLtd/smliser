<?php
/**
 * Site logo class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Core
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Core;

use SmartLicenseServer\SettingsAPI\Settings;

/**
 * The site logo: the image that stands for this site wherever one is
 * shown outside the site's own pages, such as in an authenticator app
 * beside the site's sign-in codes. Pages and themes can use it too.
 *
 * Stored like every SiteImage (see there). Settings::SITE_LOGO holds the
 * file name; without one the site has no logo, and nothing is made up in
 * its place.
 *
 * PNG and JPEG only: they are the formats authenticator apps and email
 * clients read. SVG is never accepted for a site image.
 */
class SiteLogo extends SiteImage {

	/**
	 * File input name of the upload field on the settings page.
	 */
	public const UPLOAD_FIELD = 'site_logo_file';

	/**
	 * Field name that asks to remove the uploaded logo (value "1").
	 */
	public const REMOVE_FIELD = 'site_logo_remove';

	/**
	 * Largest logo accepted, in bytes.
	 *
	 * @var int
	 */
	public const MAX_BYTES = 1024 * 1024;

	/**
	 * Smallest logo accepted, in pixels per side.
	 *
	 * @var int
	 */
	public const MIN_SIDE = 32;

	/**
	 * Largest logo accepted, in pixels per side.
	 *
	 * @var int
	 */
	public const MAX_SIDE = 2048;

	/**
	 * Logo types accepted: detected MIME type => stored extension.
	 *
	 * @var array<string, string>
	 */
	public const TYPES = [
		'image/png'  => 'png',
		'image/jpeg' => 'jpg',
	];

	public function setting_key() : string {
		return Settings::SITE_LOGO;
	}

	public function upload_field() : string {
		return self::UPLOAD_FIELD;
	}

	public function remove_field() : string {
		return self::REMOVE_FIELD;
	}

	public function types() : array {
		return self::TYPES;
	}

	public function max_bytes() : int {
		return self::MAX_BYTES;
	}

	public function min_side() : int {
		return self::MIN_SIDE;
	}

	public function max_side() : int {
		return self::MAX_SIDE;
	}

	protected function name_prefix() : string {
		return 'logo';
	}

	protected function message( string $key, int|string ...$args ) : string {
		return match ( $key ) {
			'unreadable'  => smliser__( 'The logo could not be read. Please upload it again.' ),
			/* translators: %d: largest file size, in kilobytes. */
			'too_large'   => sprintf( smliser__( 'The logo must be %d KB or smaller.' ), ...$args ),
			/* translators: %s: list of file types, e.g. "PNG, JPEG". */
			'wrong_type'  => sprintf( smliser__( 'The logo must be a %s file.' ), ...$args ),
			'undecodable' => smliser__( 'The logo image could not be read. Please upload a valid PNG or JPEG file.' ),
			/* translators: 1: smallest size, 2: largest size, 3: the image's width, 4: the image's height (all in pixels). */
			'wrong_size'  => sprintf( smliser__( 'The logo must be between %1$d and %2$d pixels per side; this image is %3$d × %4$d pixels.' ), ...$args ),
			default       => smliser__( 'The logo could not be saved. Please try again.' ),
		};
	}

	/**
	 * URL of the logo, or null when the site has none.
	 *
	 * @return URL|null
	 */
	public function url() : ?URL {
		return $this->uploaded_url();
	}
}
