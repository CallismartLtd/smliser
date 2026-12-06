<?php
/**
 * Site image class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Core
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Core;

use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\SettingsAPI\Settings;
use Throwable;

/**
 * An image that belongs to the site rather than to an app: the favicon,
 * the logo, and later whatever a page editor needs.
 *
 * Each kind of image is a subclass that names its setting, its file name
 * prefix, the types and sizes it accepts and its messages. The upload,
 * validation and storage rules are the same for all of them:
 *
 *  - an upload is stored in the public uploads directory
 *    (SMLISER_UPLOADS_DIR . 'site/') under "<prefix>-<16 hex>.<ext>",
 *    named after its contents, so its URL changes whenever the image does
 *    (uploads are served with a long, immutable cache lifetime);
 *  - the setting holds that file name; a name of any other shape is
 *    ignored, so a tampered setting can't point elsewhere;
 *  - types are checked by detected content (finfo, then the image
 *    decoder), never by the file name or the type the browser sent;
 *  - SVG is never accepted: it is a document that can carry scripts, and
 *    the uploads directory is served from the site's own origin.
 */
abstract class SiteImage {

	/**
	 * Constructor.
	 *
	 * @param Settings   $settings   Site settings.
	 * @param FileSystem $fs         Filesystem API.
	 * @param URLManager $urlmanager URL API.
	 */
	public function __construct(
		protected Settings $settings,
		protected FileSystem $fs,
		protected URLManager $urlmanager
	) {}

	/*
	|-----------------
	| WHAT EACH IMAGE IS
	|-----------------
	*/

	/**
	 * Settings key holding the stored file name.
	 *
	 * @return string
	 */
	abstract public function setting_key() : string;

	/**
	 * File input name of the upload field.
	 *
	 * @return string
	 */
	abstract public function upload_field() : string;

	/**
	 * Field name that asks to remove the uploaded image (value "1").
	 *
	 * @return string
	 */
	abstract public function remove_field() : string;

	/**
	 * Accepted types: detected MIME type => stored extension.
	 *
	 * @return array<string, string>
	 */
	abstract public function types() : array;

	/**
	 * Largest file accepted, in bytes.
	 *
	 * @return int
	 */
	abstract public function max_bytes() : int;

	/**
	 * Smallest image accepted, in pixels per side.
	 *
	 * @return int
	 */
	abstract public function min_side() : int;

	/**
	 * Largest image accepted, in pixels per side.
	 *
	 * @return int
	 */
	abstract public function max_side() : int;

	/**
	 * Start of the stored file name, e.g. "favicon".
	 *
	 * @return string
	 */
	abstract protected function name_prefix() : string;

	/**
	 * A translated message about this image.
	 *
	 * Keys: unreadable, too_large (KB), wrong_type (type list), undecodable,
	 * wrong_size (min, max, width, height), save_failed.
	 *
	 * @param string     $key  Which message.
	 * @param int|string ...$args Values for its placeholders.
	 * @return string
	 */
	abstract protected function message( string $key, int|string ...$args ) : string;

	/*
	|---------
	| READING
	|---------
	*/

	/**
	 * Absolute path of the directory uploaded images are kept in, with a trailing slash.
	 *
	 * @return string
	 */
	public function directory() : string {
		return SMLISER_UPLOADS_DIR . 'site/';
	}

	/**
	 * Labels of the accepted types, for messages, e.g. [ 'PNG', 'ICO' ].
	 *
	 * @return string[]
	 */
	public function type_labels() : array {
		return array_values( array_unique( array_map( static fn ( string $ext ) : string => 'jpg' === $ext ? 'JPEG' : strtoupper( $ext ), $this->types() ) ) );
	}

	/**
	 * The accept attribute of the file input.
	 *
	 * @return string
	 */
	public function accept() : string {
		$extensions = array_map( static fn ( string $ext ) : string => '.' . $ext, array_values( array_unique( $this->types() ) ) );

		if ( in_array( '.jpg', $extensions, true ) ) {
			$extensions[] = '.jpeg';
		}

		return implode( ',', [ ...$extensions, ...array_keys( $this->types() ) ] );
	}

	/**
	 * File name of the uploaded image, when there is one and its file exists.
	 *
	 * @return string|null
	 */
	public function stored_name() : ?string {
		try {
			$name = $this->settings->get( $this->setting_key(), '' );
		} catch ( Throwable ) {
			return null;
		}

		if ( ! is_string( $name ) || 1 !== preg_match( $this->stored_name_pattern(), $name ) ) {
			return null;
		}

		return $this->fs->is_file( $this->directory() . $name ) ? $name : null;
	}

	/**
	 * Whether an image has been uploaded.
	 *
	 * @return bool
	 */
	public function is_custom() : bool {
		return null !== $this->stored_name();
	}

	/**
	 * URL of the uploaded image, or null when there is none.
	 *
	 * @return URL|null
	 */
	public function uploaded_url() : ?URL {
		$name = $this->stored_name();

		return null === $name ? null : $this->urlmanager->uploads_url( 'site' )->append_path( $name );
	}

	/**
	 * MIME type of the uploaded image, or null when there is none.
	 *
	 * @return string|null
	 */
	public function uploaded_mime_type() : ?string {
		$name = $this->stored_name();

		if ( null === $name ) {
			return null;
		}

		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$mime = array_search( $ext, $this->types(), true );

		return false === $mime ? null : (string) $mime;
	}

	/*
	|---------
	| WRITING
	|---------
	*/

	/**
	 * Why an uploaded image is not accepted, or null when it is.
	 *
	 * The upload must have succeeded, be at most max_bytes(), be one of
	 * types() by its detected content, decode as that same type, and
	 * measure between min_side() and max_side() pixels per side.
	 *
	 * @param UploadedFile $file The upload.
	 * @return RequestException|null
	 */
	public function validate( UploadedFile $file ) : ?RequestException {
		$field = $this->upload_field();

		if ( ! $file->exists() || ! $file->is_upload_successful() ) {
			return new RequestException( 'invalid_param', $file->get_error_message(), [ 'status' => 400, 'field_id' => $field ] );
		}

		if ( ! $file->is_uploaded_file() ) {
			return new RequestException( 'invalid_param', $this->message( 'unreadable' ), [ 'status' => 400, 'field_id' => $field ] );
		}

		// Measured on disk: the size in the upload entry is reported by the client.
		$size = (int) $this->fs->filesize( (string) $file->get_tmp_path() );

		if ( $size < 1 || $size > $this->max_bytes() ) {
			return new RequestException( 'invalid_param', $this->message( 'too_large', intdiv( $this->max_bytes(), 1024 ) ), [ 'status' => 413, 'field_id' => $field ] );
		}

		$types = $this->types();
		$mime  = (string) $file->get_detected_mime();

		if ( ! isset( $types[ $mime ] ) ) {
			return new RequestException( 'invalid_param', $this->message( 'wrong_type', implode( ', ', $this->type_labels() ) ), [ 'status' => 415, 'field_id' => $field ] );
		}

		$info = @getimagesize( (string) $file->get_tmp_path() );

		if ( false === $info || ( $types[ $info['mime'] ] ?? null ) !== $types[ $mime ] ) {
			return new RequestException( 'invalid_param', $this->message( 'undecodable' ), [ 'status' => 422, 'field_id' => $field ] );
		}

		[ $width, $height ] = $info;

		if ( $width < $this->min_side() || $height < $this->min_side() || $width > $this->max_side() || $height > $this->max_side() ) {
			return new RequestException(
				'invalid_param',
				$this->message( 'wrong_size', $this->min_side(), $this->max_side(), $width, $height ),
				[ 'status' => 422, 'field_id' => $field ]
			);
		}

		return null;
	}

	/**
	 * Validate and store an uploaded image, and use it from now on.
	 *
	 * The image replaced, if any, is deleted.
	 *
	 * @param UploadedFile $file The upload.
	 * @return string The stored file name.
	 * @throws RequestException When the image is not accepted or cannot be saved.
	 */
	public function store( UploadedFile $file ) : string {
		$problem = $this->validate( $file );

		if ( null !== $problem ) {
			throw $problem;
		}

		$previous = $this->stored_name();

		// Named after its contents: a new image gets a new URL, past the browser cache.
		$name = $this->name_prefix() . '-' . substr( (string) $file->checksum( 'sha256' ), 0, 16 );

		try {
			$stored = basename( $file->move( $this->directory(), $name, true ) );
		} catch ( Throwable ) {
			throw new RequestException( 'server_error', $this->message( 'save_failed' ) );
		}

		// The same image uploaded again: same name, already in use.
		if ( $previous === $stored ) {
			return $stored;
		}

		if ( 1 !== preg_match( $this->stored_name_pattern(), $stored ) || ! $this->settings->set( $this->setting_key(), $stored ) ) {
			$this->fs->delete( $this->directory() . $stored );
			throw new RequestException( 'server_error', $this->message( 'save_failed' ) );
		}

		if ( null !== $previous ) {
			$this->fs->delete( $this->directory() . $previous );
		}

		return $stored;
	}

	/**
	 * Stop using the uploaded image and delete it.
	 *
	 * @return void
	 */
	public function remove() : void {
		$previous = $this->stored_name();

		$this->settings->delete( $this->setting_key() );

		if ( null !== $previous ) {
			$this->fs->delete( $this->directory() . $previous );
		}
	}

	/**
	 * Shape of a stored file name: "<prefix>-<16 hex>.<an accepted extension>".
	 *
	 * @return string
	 */
	protected function stored_name_pattern() : string {
		$extensions = array_map( static fn ( string $ext ) : string => preg_quote( $ext, '/' ), array_values( array_unique( $this->types() ) ) );

		return '/^' . preg_quote( $this->name_prefix(), '/' ) . '-[a-f0-9]{16}\.(?:' . implode( '|', $extensions ) . ')$/';
	}
}
