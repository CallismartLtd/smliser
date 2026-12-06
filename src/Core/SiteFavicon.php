<?php
/**
 * Site favicon class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Core
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Core;

use SmartLicenseServer\SettingsAPI\Settings;

/**
 * The site favicon: the icon of the admin dashboard, the client dashboard
 * and the public theme pages.
 *
 * Stored like every SiteImage (see there). Settings::SITE_FAVICON holds the
 * file name; without one, the default icon is used.
 *
 * Only PNG and ICO files are accepted: they cover every browser, and SVG is
 * never accepted for a site image.
 */
class SiteFavicon extends SiteImage {

	/**
	 * File input name of the upload field on the settings page.
	 */
	public const UPLOAD_FIELD = 'site_favicon_file';

	/**
	 * Field name that asks to remove the uploaded icon (value "1").
	 */
	public const REMOVE_FIELD = 'site_favicon_remove';

	/**
	 * Largest icon accepted, in bytes.
	 *
	 * @var int
	 */
	public const MAX_BYTES = 512 * 1024;

	/**
	 * Smallest icon accepted, in pixels per side.
	 *
	 * @var int
	 */
	public const MIN_SIDE = 16;

	/**
	 * Largest icon accepted, in pixels per side.
	 *
	 * @var int
	 */
	public const MAX_SIDE = 512;

	/**
	 * Icon types accepted: detected MIME type => stored extension.
	 *
	 * @var array<string, string>
	 */
	public const TYPES = [
		'image/png'                => 'png',
		'image/vnd.microsoft.icon' => 'ico',
		'image/x-icon'             => 'ico',
	];

	/**
	 * Labels of the accepted types, for messages.
	 *
	 * @var string[]
	 */
	public const TYPE_LABELS = [ 'PNG', 'ICO' ];

	/**
	 * The icon used when none is uploaded (path inside the assets directory).
	 */
	public const DEFAULT_ICON = 'images/smliser-icon.svg';

	public function setting_key() : string {
		return Settings::SITE_FAVICON;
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
		return 'favicon';
	}

	protected function message( string $key, int|string ...$args ) : string {
		return match ( $key ) {
			'unreadable'  => smliser__( 'The favicon could not be read. Please upload it again.' ),
			/* translators: %d: largest file size, in kilobytes. */
			'too_large'   => sprintf( smliser__( 'The favicon must be %d KB or smaller.' ), ...$args ),
			/* translators: %s: list of file types, e.g. "PNG, ICO". */
			'wrong_type'  => sprintf( smliser__( 'The favicon must be a %s file.' ), ...$args ),
			'undecodable' => smliser__( 'The favicon image could not be read. Please upload a valid PNG or ICO file.' ),
			/* translators: 1: smallest size, 2: largest size, 3: the image's width, 4: the image's height (all in pixels). */
			'wrong_size'  => sprintf( smliser__( 'The favicon must be between %1$d and %2$d pixels per side; this image is %3$d × %4$d pixels.' ), ...$args ),
			default       => smliser__( 'The favicon could not be saved. Please try again.' ),
		};
	}

	/**
	 * URL of the icon in use: the uploaded one, else the default one.
	 *
	 * @return URL
	 */
	public function url() : URL {
		return $this->uploaded_url() ?? $this->default_url();
	}

	/**
	 * URL of the default icon.
	 *
	 * @return URL
	 */
	public function default_url() : URL {
		return $this->urlmanager->assets_url( self::DEFAULT_ICON );
	}

	/**
	 * MIME type of the icon in use, for the type attribute of the link.
	 *
	 * @return string
	 */
	public function mime_type() : string {
		return match ( $this->uploaded_mime_type() ) {
			'image/png'                                 => 'image/png',
			'image/x-icon', 'image/vnd.microsoft.icon' => 'image/x-icon',
			default                                     => 'image/svg+xml',
		};
	}

	/**
	 * The <link rel="icon"> tag for a page's <head>.
	 *
	 * @return string
	 */
	public function link_tag() : string {
		return sprintf(
			'<link rel="icon" href="%1$s" type="%2$s">' . "\n",
			\escUrl( $this->url()->url() ),
			\escAttr( $this->mime_type() )
		);
	}
}
