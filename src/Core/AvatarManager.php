<?php
/**
 * Avatar manager class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Core;

use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\FileSystem\FileSystemHelper;
use SmartLicenseServer\Security\Owner;
use Throwable;

/**
 * Handles the avatar features.
 *
 * Avatars live in the public uploads directory, one folder per type
 * (SMLISER_UPLOADS_DIR . 'avatars/<users|organizations|service-accounts>/'),
 * named after the subject's unique identifier (get_unique_identifier()).
 * Without a file, the default avatar is used.
 *
 * Two forms of file name exist:
 *   <id>                    Uploaded from the admin dashboard (upload()).
 *   <id>-<hash>.<ext>       Validated and stored by store(): named after its
 *                           contents, so its URL changes whenever the avatar
 *                           does (uploads are served with a long, immutable
 *                           cache lifetime).
 * A subject has at most one of them: storing one deletes the other.
 *
 * store() accepts PNG, JPEG and WebP only, by their detected content, not
 * their name. SVG is not accepted: it can carry scripts, and the uploads
 * directory is served from the site's own origin (see SiteFavicon).
 */
class AvatarManager {

	/**
	 * Field name of the avatar upload.
	 */
	public const UPLOAD_FIELD = 'avatar';

	/**
	 * Largest avatar accepted by store(), in bytes.
	 *
	 * @var int
	 */
	public const MAX_BYTES = 1024 * 1024;

	/**
	 * Smallest avatar accepted by store(), in pixels per side.
	 *
	 * @var int
	 */
	public const MIN_SIDE = 32;

	/**
	 * Largest avatar accepted by store(), in pixels per side.
	 *
	 * @var int
	 */
	public const MAX_SIDE = 2048;

	/**
	 * Avatar types accepted by store(): detected MIME type => stored extension.
	 *
	 * @var array<string, string>
	 */
	public const TYPES = [
		'image/png'  => 'png',
		'image/jpeg' => 'jpg',
		'image/webp' => 'webp',
	];

	/**
	 * Labels of the accepted types, for messages.
	 *
	 * @var string[]
	 */
	public const TYPE_LABELS = [ 'PNG', 'JPEG', 'WebP' ];

	/**
	 * Shape of a subject's unique identifier, as used in file names.
	 */
	private const ID_PATTERN = '/^[A-Za-z0-9_]{1,64}$/';

	/**
	 * Class constructor
	 */
	public function __construct(
		protected FileSystem $file_system,
		protected URLManager $urlmanager
	) {}

	/**
	 * Upload an avatar (admin dashboard), named after the file's new name.
	 *
	 * An avatar stored by store() for the same subject is deleted, so the
	 * upload is the one shown.
	 *
	 * @param UploadedFile $file
	 * @param string $type
	 * @return bool
	 */
	public function upload( UploadedFile $file, string $type ) : bool {
		$filename = (string) $file->get_name( false );
		$dest     = $this->full_path( $type, $filename );
		$tmp      = (string) $file->get_tmp_path();

		$moved = $this->file_system->move( $tmp, $dest, true );

		if ( $moved ) {
			$this->file_system->chmod( $dest, false, true );

			foreach ( $this->versioned_names( $type, $filename ) as $name ) {
				$this->file_system->delete( $this->full_path( $type, $name ) );
			}
		}

		return $moved;

	}

	/**
	 * Rename a subject's avatar, when its unique identifier changes.
	 *
	 * @param string $type
	 * @param string $from  The current unique identifier.
	 * @param string $to    The new unique identifier.
	 *
	 * @return bool
	 */
	public function rename( string $type, string $from, string $to ) : bool {
		$current = $this->stored_name( $type, $from );

		if ( null === $current || 1 !== preg_match( self::ID_PATTERN, $to ) ) {
			return false;
		}

		$new_name = $current === $from ? $to : $to . substr( $current, strlen( $from ) );
		$dest     = $this->full_path( $type, $new_name );

		if ( $this->file_system->rename( $this->full_path( $type, $current ), $dest ) ) {
			$this->file_system->chmod( $dest );

			return true;
		}

		return false;

	}

	/**
	 * Delete an avatar file.
	 *
	 * @param string $type
	 * @param string $filename
	 * @return bool
	 */
	public function delete( string $type, $filename ) : bool {
		$path = $this->full_path( $type, (string) $filename );

		if ( ! $this->file_system->exists( $path ) || $this->file_system->is_dir( $path ) ) {
			return false;
		}

		return $this->file_system->delete( $path );
	}

	/**
	 * The absolute path to the avatar directory.
	 *
	 * The returned directory string contains a trailing slash.
	 *
	 * @return string
	 */
	public function directory() : string {
		return SMLISER_UPLOADS_DIR . 'avatars/';
	}

	/**
	 * Construct full avatar type path.
	 *
	 * @param string $type
	 * @param string $filename
	 *
	 * @return string
	 */
	public function full_path( string $type, string $filename = '' ) : string {
		$type = $this->normalize( $type );

		return FileSystemHelper::join_path( $this->directory(), $type, $filename );
	}

	/**
	 * Get the avatar URL: the subject's avatar, else the default one.
	 *
	 * @param string $filename The subject's unique identifier.
	 * @param string $type     The subject's type.
	 * @return URL
	 */
	public function url( string $filename, string $type ) : URL {
		$type = $this->normalize( $type );
		$name = $this->stored_name( $type, $filename );

		if ( null === $name ) {
			return $this->default_url();
		}

		return $this->urlmanager->uploads_url( 'avatars' )
			->append_path( $type )
			->append_path( $name );
	}

	/**
	 * URL of the default avatar.
	 *
	 * @return URL
	 */
	public function default_url() : URL {
		return $this->urlmanager->assets_url( smliser_get_placeholder_icon( 'avatar' ) );
	}

	/**
	 * Whether a subject has an avatar of its own (rather than the default one).
	 *
	 * @param string $type
	 * @param string $id   The subject's unique identifier.
	 * @return bool
	 */
	public function is_custom( string $type, string $id ) : bool {
		return null !== $this->stored_name( $type, $id );
	}

	/**
	 * File name of a subject's avatar, when it has one.
	 *
	 * @param string $type
	 * @param string $id   The subject's unique identifier.
	 * @return string|null
	 */
	public function stored_name( string $type, string $id ) : ?string {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			return null;
		}

		$versioned = $this->versioned_names( $type, $id );

		if ( [] !== $versioned ) {
			return $versioned[ count( $versioned ) - 1 ];
		}

		return $this->file_system->is_file( $this->full_path( $type, $id ) ) ? $id : null;
	}

	/**
	 * Why an uploaded avatar is not accepted by store(), or null when it is.
	 *
	 * The upload must have succeeded, be at most MAX_BYTES, be a PNG, JPEG
	 * or WebP by its detected content (not the file name or the type the
	 * browser sent), decode as that same type, and measure between MIN_SIDE
	 * and MAX_SIDE pixels per side.
	 *
	 * @param UploadedFile $file The upload.
	 * @return RequestException|null
	 */
	public function validate( UploadedFile $file ) : ?RequestException {
		$field = [ 'field_id' => self::UPLOAD_FIELD ];

		if ( ! $file->exists() || ! $file->is_upload_successful() ) {
			return new RequestException( 'invalid_param', $file->get_error_message(), [ 'status' => 400 ] + $field );
		}

		if ( ! $file->is_uploaded_file() ) {
			return new RequestException( 'invalid_param', smliser__( 'The image could not be read. Please upload it again.' ), [ 'status' => 400 ] + $field );
		}

		$tmp = (string) $file->get_tmp_path();

		// Measured on disk: the size in the upload entry is reported by the client.
		$size = (int) $this->file_system->filesize( $tmp );

		if ( $size < 1 || $size > self::MAX_BYTES ) {
			return new RequestException(
				'invalid_param',
				/* translators: %d: largest file size, in kilobytes. */
				sprintf( smliser__( 'The avatar must be %d KB or smaller.' ), self::MAX_BYTES / 1024 ),
				[ 'status' => 413 ] + $field
			);
		}

		$mime = (string) $file->get_detected_mime();

		if ( ! isset( self::TYPES[ $mime ] ) ) {
			return new RequestException(
				'invalid_param',
				/* translators: %s: list of file types, e.g. "PNG, JPEG, WebP". */
				sprintf( smliser__( 'The avatar must be a %s file.' ), implode( ', ', self::TYPE_LABELS ) ),
				[ 'status' => 415 ] + $field
			);
		}

		$info = @getimagesize( $tmp );

		if ( false === $info || ( self::TYPES[ $info['mime'] ] ?? null ) !== self::TYPES[ $mime ] ) {
			return $this->unreadable();
		}

		[ $width, $height ] = $info;

		if ( $width < self::MIN_SIDE || $height < self::MIN_SIDE || $width > self::MAX_SIDE || $height > self::MAX_SIDE ) {
			return new RequestException(
				'invalid_param',
				/* translators: 1: smallest size, 2: largest size, 3: the image's width, 4: the image's height (all in pixels). */
				sprintf( smliser__( 'The avatar must be between %1$d and %2$d pixels per side; this image is %3$d × %4$d pixels.' ), self::MIN_SIDE, self::MAX_SIDE, $width, $height ),
				[ 'status' => 422 ] + $field
			);
		}

		// Decoded only once the dimensions are known to be reasonable.
		if ( ! $this->decodes( $tmp, $mime ) ) {
			return $this->unreadable();
		}

		return null;
	}

	/**
	 * Validate and store an uploaded avatar for a subject, and use it from now on.
	 *
	 * The avatar replaced, if any, is deleted.
	 *
	 * @param UploadedFile $file The upload.
	 * @param string       $type The subject's type.
	 * @param string       $id   The subject's unique identifier.
	 * @return string The stored file name.
	 * @throws RequestException When the avatar is not accepted or cannot be saved.
	 */
	public function store( UploadedFile $file, string $type, string $id ) : string {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			throw new RequestException( 'server_error', smliser__( 'The avatar could not be saved. Please try again.' ), [ 'status' => 500 ] );
		}

		$problem = $this->validate( $file );

		if ( null !== $problem ) {
			throw $problem;
		}

		// Named after its contents: a new avatar gets a new URL, past the browser cache.
		$name = $id . '-' . substr( (string) $file->checksum( 'sha256' ), 0, 16 );

		try {
			$stored = basename( $file->move( $this->full_path( $type ), $name, true ) );
		} catch ( Throwable ) {
			throw new RequestException( 'server_error', smliser__( 'The avatar could not be saved. Please try again.' ), [ 'status' => 500 ] );
		}

		if ( ! in_array( $stored, $this->versioned_names( $type, $id ), true ) ) {
			$this->file_system->delete( $this->full_path( $type, $stored ) );
			throw new RequestException( 'server_error', smliser__( 'The avatar could not be saved. Please try again.' ), [ 'status' => 500 ] );
		}

		$this->remove( $type, $id, $stored );

		return $stored;
	}

	/**
	 * Delete a subject's avatar; the default avatar applies again.
	 *
	 * @param string $type
	 * @param string $id   The subject's unique identifier.
	 * @param string $keep A stored file name to keep (the one just stored).
	 * @return bool Whether there was an avatar to delete.
	 */
	public function remove( string $type, string $id, string $keep = '' ) : bool {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			return false;
		}

		$names   = $this->versioned_names( $type, $id );
		$names[] = $id;
		$removed = false;

		foreach ( $names as $name ) {
			if ( $name !== $keep && $this->delete( $type, $name ) ) {
				$removed = true;
			}
		}

		return $removed;
	}

	/**
	 * Normalizes an avatar type.
	 *
	 * @param string $type
	 * @return string
	 */
	public function normalize( string $type ) : string {
		$type = strtolower( str_replace( [' ', '_'], '-', $type ) );
		return match( $type ) {
			Owner::TYPE_INDIVIDUAL, 'user'      => 'users',
			Owner::TYPE_ORGANIZATION            => 'organizations',
			'service-account', 'serviceaccount' => 'service-accounts',
			default                             => $type
		};
	}

	/**
	 * The files store() keeps for a subject (<id>-<hash>.<ext>), oldest first.
	 *
	 * @param string $type
	 * @param string $id
	 * @return list<string>
	 */
	private function versioned_names( string $type, string $id ) : array {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			return [];
		}

		$entries = $this->file_system->list_dir( $this->full_path( $type ) );
		$pattern = '/^' . preg_quote( $id, '/' ) . '-[a-f0-9]{16}\.(?:' . implode( '|', array_unique( self::TYPES ) ) . ')$/';
		$found   = [];

		foreach ( is_array( $entries ) ? $entries : [] as $entry ) {
			$name = basename( (string) ( $entry['path'] ?? '' ) );

			if ( ! empty( $entry['is_file'] ) && 1 === preg_match( $pattern, $name ) ) {
				$found[ $name ] = (int) ( $entry['mtime'] ?? 0 );
			}
		}

		asort( $found );

		return array_map( 'strval', array_keys( $found ) );
	}

	/**
	 * Whether the image decodes in full, when GD can decode its type.
	 *
	 * getimagesize() reads the header only; this catches a file whose
	 * pixel data is damaged or cut off.
	 *
	 * @param string $path
	 * @param string $mime
	 * @return bool
	 */
	private function decodes( string $path, string $mime ) : bool {
		$decoder = match ( $mime ) {
			'image/png'  => 'imagecreatefrompng',
			'image/jpeg' => 'imagecreatefromjpeg',
			'image/webp' => 'imagecreatefromwebp',
			default      => null,
		};

		if ( null === $decoder || ! function_exists( $decoder ) ) {
			return true;
		}

		// GD fills in what a cut-off file lacks, and only warns (JPEG: only when
		// told not to ignore it): a warning counts as a failure.
		$warned   = false;
		$previous = ini_set( 'gd.jpeg_ignore_warning', '0' );

		set_error_handler(
			static function () use ( &$warned ) : bool {
				$warned = true;
				return true;
			}
		);

		try {
			$image = $decoder( $path );
		} catch ( Throwable ) {
			$image = false;
		} finally {
			restore_error_handler();

			if ( false !== $previous ) {
				ini_set( 'gd.jpeg_ignore_warning', (string) $previous );
			}
		}

		return false !== $image && ! $warned;
	}

	/**
	 * The answer for an image that does not decode.
	 *
	 * @return RequestException
	 */
	private function unreadable() : RequestException {
		return new RequestException(
			'invalid_param',
			smliser__( 'The avatar image could not be read. Please upload a valid PNG, JPEG or WebP file.' ),
			[ 'status' => 422, 'field_id' => self::UPLOAD_FIELD ]
		);
	}
}
