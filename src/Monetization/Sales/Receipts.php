<?php
/**
 * Receipts class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use SmartLicenseServer\Core\Pdf\PdfRasterizer;
use SmartLicenseServer\Core\UploadedFile;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\FileSystem\FileSystemHelper;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;

/**
 * The receipts buyers upload for manual payments: checking, storing,
 * showing to reviewers (PDF pages drawn as images) and deleting them.
 *
 * Receipts live in the private directory, never under the web root, and
 * are served to reviewers only (FileRequestController).
 */
class Receipts {

	/**
	 * Largest receipt accepted, in bytes.
	 *
	 * @var int
	 */
	public const MAX_RECEIPT_BYTES = 5 * 1024 * 1024;

	/**
	 * Receipt types accepted: detected MIME type => label.
	 *
	 * @var array<string, string>
	 */
	public const RECEIPT_TYPES = [
		'image/jpeg'      => 'JPG',
		'image/png'       => 'PNG',
		'image/webp'      => 'WEBP',
		'application/pdf' => 'PDF',
	];

	/**
	 * Largest image receipt, in pixels per side. Larger images are refused
	 * before a reviewer's browser has to decode them.
	 *
	 * @var int
	 */
	public const MAX_IMAGE_SIDE = 10000;

	/**
	 * Largest image receipt, in pixels (width × height).
	 *
	 * @var int
	 */
	public const MAX_IMAGE_PIXELS = 40000000;

	/**
	 * Most receipts awaiting review one IP address may have. Each carries a receipt
	 * of up to MAX_RECEIPT_BYTES, so this bounds what one source can store.
	 *
	 * @var int
	 */
	public const MAX_PENDING_PER_IP = 5;

	/**
	 * PDF names for active content: scripts, launching programs, embedded
	 * files and forms that run code. A receipt needs none of them.
	 *
	 * @var string[]
	 */
	public const PDF_ACTIVE_CONTENT = [ '/JavaScript', '/JS', '/Launch', '/EmbeddedFile', '/RichMedia', '/XFA' ];

	/**
	 * Most pages of a PDF receipt drawn for reviewers. A receipt is a page or two.
	 *
	 * @var int
	 */
	public const RECEIPT_PAGES = 5;

	/**
	 * Resolution PDF receipts are drawn at, in dots per inch: an A4 page is 1240 × 1754 pixels.
	 *
	 * @var int
	 */
	public const RECEIPT_DPI = 150;

	/**
	 * @param FileSystem    $fs         The filesystem API.
	 * @param PdfRasterizer $rasterizer Draws PDF receipts as page images for reviewers.
	 */
	public function __construct(
		protected FileSystem $fs,
		protected PdfRasterizer $rasterizer
	) {}

	/**
	 * Absolute path of the receipts directory.
	 *
	 * @return string
	 */
	public static function receipts_dir() : string {
		return \SMLISER_PRIVATE_DIR . 'receipts/';
	}

	/**
	 * Store an accepted receipt (check() it first) under a random name.
	 *
	 * @param UploadedFile $receipt
	 * @return array{file: string, name: string, mime: string}|Exception The stored file, relative
	 *                                                                  to receipts_dir(), with its
	 *                                                                  original name and type.
	 */
	public function store( UploadedFile $receipt ) : array|Exception {
		// Read before the move: both come from the temporary file.
		$mime   = (string) $receipt->get_detected_mime();
		$name   = (string) $receipt->get_client_name();
		$subdir = gmdate( 'Y/m' );

		try {
			$stored = $receipt->move( static::receipts_dir() . $subdir, bin2hex( random_bytes( 16 ) ) );
		} catch ( \Throwable $e ) {
			\smliser_log_error( $e );
			return new Exception( 'receipt_not_saved', smliser__( 'Your receipt could not be saved. Please try again.' ), [ 'status' => 500 ] );
		}

		return [ 'file' => $subdir . '/' . basename( $stored ), 'name' => $name, 'mime' => $mime ];
	}

	/**
	 * Delete a stored receipt that no purchase refers to (a submission that failed).
	 *
	 * @param string $file Relative to receipts_dir().
	 * @return void
	 */
	public function discard( string $file ) : void {
		$relative = FileSystemHelper::sanitize_path( $file );

		if ( '' !== $file && ! \is_smliser_error( $relative ) ) {
			$this->delete_receipt_files( FileSystemHelper::join_path( static::receipts_dir(), $relative ) );
		}
	}

	/**
	 * Delete a purchase's receipt file and page images (the purchase is being deleted).
	 *
	 * @param Purchase $purchase
	 * @return void
	 */
	public function delete_for( Purchase $purchase ) : void {
		$path = $this->get_receipt_path( $purchase );

		if ( null !== $path ) {
			$this->delete_receipt_files( $path );
		}
	}

	/**
	 * Absolute path of a purchase's receipt, when the file is there.
	 *
	 * @param Purchase $purchase
	 * @return string|null
	 */
	public function get_receipt_path( Purchase $purchase ) : ?string {
		$relative = FileSystemHelper::sanitize_path( $purchase->get_receipt_file() );

		if ( '' === $purchase->get_receipt_file() || \is_smliser_error( $relative ) ) {
			return null;
		}

		$path = FileSystemHelper::join_path( static::receipts_dir(), $relative );

		return '' !== $path && $this->fs->is_file( $path ) ? $path : null;
	}

	/**
	 * Draw a purchase's PDF receipt as page images for reviewers (PdfRasterizer).
	 *
	 * At most RECEIPT_PAGES pages at RECEIPT_DPI, written next to the receipt
	 * in "<receipt>.pages/", replacing pages drawn before. Run from
	 * RasterizeReceiptJob: drawing can take seconds.
	 *
	 * @param Purchase $purchase
	 * @return int|Exception The number of pages drawn, or why none were.
	 */
	public function render_receipt_pages( Purchase $purchase ) : int|Exception {
		if ( 'application/pdf' !== $purchase->get_receipt_mime() ) {
			return new Exception( 'not_pdf', smliser__( 'The receipt is not a PDF.' ) );
		}

		$path = $this->get_receipt_path( $purchase );

		if ( null === $path ) {
			return new Exception( 'receipt_missing', smliser__( 'The receipt file is missing.' ) );
		}

		return $this->rasterizer->rasterize( $path, static::receipt_pages_dir( $path ), self::RECEIPT_PAGES, self::RECEIPT_DPI );
	}

	/**
	 * The page images of a purchase's PDF receipt (render_receipt_pages()).
	 *
	 * @param Purchase $purchase
	 * @return list<string> Absolute paths in page order; empty for an image
	 *                      receipt, or a PDF not drawn (yet, or at all).
	 */
	public function get_receipt_pages( Purchase $purchase ) : array {
		$path = 'application/pdf' === $purchase->get_receipt_mime() ? $this->get_receipt_path( $purchase ) : null;

		return null === $path ? [] : $this->rasterizer->get_pages( static::receipt_pages_dir( $path ), self::RECEIPT_PAGES );
	}

	/**
	 * The directory a PDF receipt's page images are written to.
	 *
	 * @param string $receipt_path Absolute path of the receipt.
	 * @return string
	 */
	protected static function receipt_pages_dir( string $receipt_path ) : string {
		return $receipt_path . '.pages/';
	}

	/**
	 * Delete a decided purchase's receipt file and page images, keeping the purchase.
	 *
	 * Used by receipt retention (CleanPurchaseReceiptsJob). The purchase keeps
	 * the receipt's name and type and gets an internal note saying when and
	 * why the file went. A pending purchase's receipt is never removed: it
	 * is still needed for the decision.
	 *
	 * @param Purchase $purchase A decided purchase.
	 * @param string   $reason    Why, for the note.
	 * @return true|Exception
	 */
	public function remove_receipt( Purchase $purchase, string $reason ) : true|Exception {
		if ( $purchase->is_open() ) {
			return new Exception( 'purchase_open', smliser__( 'The receipt of an open purchase is kept until it is decided.' ), [ 'status' => 409 ] );
		}

		if ( '' === $purchase->get_receipt_file() ) {
			return true;
		}

		$path = $this->get_receipt_path( $purchase );

		// A file already missing is cleared all the same.
		if ( null !== $path && ! $this->delete_receipt_files( $path ) ) {
			return new Exception( 'receipt_not_deleted', smliser__( 'The receipt file could not be deleted.' ), [ 'status' => 500 ] );
		}

		$purchase->clear_receipt_file();

		try {
			$purchase->save();
		} catch ( \Throwable $e ) {
			// The file is gone; clean_orphaned_receipts() never needs it, and the next run clears the record.
			return new Exception( 'purchase_not_saved', smliser__( 'The receipt file was deleted, but the purchase could not be updated.' ), [ 'status' => 500 ] );
		}

		try {
			PurchaseEvent::record( $purchase, PurchaseEvent::NOTE, body: $reason );
		} catch ( \Throwable $e ) {
			// The record already says the file is gone; the note only explains why.
		}

		return true;
	}

	/**
	 * Delete receipt files no purchase refers to, and page images whose receipt is gone.
	 *
	 * These are left when a delete could not remove the files, or a
	 * submission stored a receipt but not its purchase. Only files older than
	 * $min_age_seconds are touched, so a receipt being submitted right now
	 * (stored, its purchase not yet saved) is never taken for one. Empty month
	 * and year directories of past months are removed too.
	 *
	 * @param int $min_age_seconds Files modified more recently are left alone.
	 * @param int $limit           Most receipts removed in one call.
	 * @return array{removed: int, failed: int}
	 */
	public function clean_orphaned_receipts( int $min_age_seconds = 86400, int $limit = 200 ) : array {
		$removed = 0;
		$failed  = 0;
		$root    = static::receipts_dir();
		$cutoff  = time() - max( 0, $min_age_seconds );
		$current = gmdate( 'Y/m' );

		foreach ( $this->list_subdirs( $root, '/^\d{4}$/' ) as $year ) {
			foreach ( $this->list_subdirs( $year['path'], '/^\d{2}$/' ) as $month ) {
				if ( $removed + $failed >= $limit ) {
					break 2;
				}

				$subdir  = basename( $year['path'] ) . '/' . basename( $month['path'] );
				$entries = $this->fs->list_dir( $month['path'] ) ?: [];
				$files   = [];
				$pages   = [];

				foreach ( $entries as $entry ) {
					$name = basename( $entry['path'] );

					if ( $entry['is_file'] && $entry['mtime'] < $cutoff ) {
						$files[ $subdir . '/' . $name ] = $entry['path'];
					} elseif ( $entry['is_dir'] && str_ends_with( $name, '.pages' ) ) {
						$pages[] = $entry['path'];
					}
				}

				$kept = array_flip( Purchase::get_referenced_receipt_files( array_keys( $files ) ) );

				foreach ( $files as $relative => $path ) {
					if ( isset( $kept[ $relative ] ) ) {
						continue;
					}

					if ( $removed + $failed >= $limit ) {
						break;
					}

					$this->delete_receipt_files( $path ) ? $removed++ : $failed++;
				}

				// Page images of a receipt that is gone.
				foreach ( $pages as $dir ) {
					$receipt = substr( rtrim( $dir, '/\\' ), 0, -strlen( '.pages' ) );

					if ( ! $this->fs->is_file( $receipt ) && $this->fs->is_dir( $dir ) ) {
						$this->fs->rmdir( $dir, true );
					}
				}

				if ( $subdir !== $current && [] === ( $this->fs->list_dir( $month['path'] ) ?: [] ) ) {
					$this->fs->rmdir( $month['path'] );
				}
			}

			if ( ! str_starts_with( $current, basename( $year['path'] ) . '/' ) && [] === ( $this->fs->list_dir( $year['path'] ) ?: [] ) ) {
				$this->fs->rmdir( $year['path'] );
			}
		}

		return compact( 'removed', 'failed' );
	}

	/**
	 * Delete a receipt file and its page images.
	 *
	 * @param string $path Absolute path of the receipt.
	 * @return bool Whether the receipt file is gone.
	 */
	protected function delete_receipt_files( string $path ) : bool {
		$pages = static::receipt_pages_dir( $path );

		if ( $this->fs->is_dir( $pages ) ) {
			$this->fs->rmdir( $pages, true );
		}

		return ! $this->fs->is_file( $path ) || $this->fs->delete( $path );
	}

	/**
	 * The subdirectories of a directory whose names match a pattern.
	 *
	 * @param string $dir
	 * @param string $pattern A regular expression for the name.
	 * @return list<array{path: string}>
	 */
	protected function list_subdirs( string $dir, string $pattern ) : array {
		$entries = $this->fs->list_dir( $dir ) ?: [];

		return array_values(
			array_filter(
				$entries,
				static fn ( array $entry ) : bool => $entry['is_dir'] && 1 === preg_match( $pattern, basename( $entry['path'] ) )
			)
		);
	}

	/**
	 * Why an uploaded receipt is not accepted.
	 *
	 * @param UploadedFile|null $receipt
	 * @return Exception|null Null when it is accepted.
	 */
	public function check( ?UploadedFile $receipt ) : ?Exception {
		if ( ! $receipt || ! $receipt->exists() ) {
			return new Exception( 'missing_receipt', smliser__( 'Upload your payment receipt.' ), [ 'status' => 400, 'field_id' => 'receipt' ] );
		}

		if ( ! $receipt->is_upload_successful() ) {
			return new Exception( 'receipt_upload_failed', $receipt->get_error_message(), [ 'status' => 400, 'field_id' => 'receipt' ] );
		}

		if ( (int) $receipt->get_size() > self::MAX_RECEIPT_BYTES ) {
			return new Exception( 'receipt_too_large', sprintf( smliser__( 'The receipt must be %d MB or smaller.' ), self::MAX_RECEIPT_BYTES / 1024 / 1024 ), [ 'status' => 413, 'field_id' => 'receipt' ] );
		}

		$mime = (string) $receipt->get_detected_mime();

		if ( ! isset( self::RECEIPT_TYPES[ $mime ] ) ) {
			return new Exception( 'receipt_type', sprintf( smliser__( 'The receipt must be a %s file.' ), implode( ', ', self::RECEIPT_TYPES ) ), [ 'status' => 415, 'field_id' => 'receipt' ] );
		}

		return 'application/pdf' === $mime
			? $this->check_pdf( (string) $receipt->get_contents() )
			: $this->check_image( (string) $receipt->get_tmp_path(), $mime );
	}

	/**
	 * Why an image receipt is not accepted.
	 *
	 * The image must decode as the type its content claims, and stay within
	 * MAX_IMAGE_SIDE and MAX_IMAGE_PIXELS, so a small file cannot expand
	 * into an image that stalls the reviewer's browser.
	 *
	 * @param string $path Temporary file.
	 * @param string $mime Detected MIME type.
	 * @return Exception|null
	 */
	protected function check_image( string $path, string $mime ) : ?Exception {
		$info = @getimagesize( $path );

		if ( false === $info || $info['mime'] !== $mime ) {
			return new Exception( 'receipt_unreadable', smliser__( 'The receipt image could not be read. Please upload it again or send a PDF.' ), [ 'status' => 422, 'field_id' => 'receipt' ] );
		}

		[ $width, $height ] = $info;

		if ( $width < 1 || $height < 1 || $width > self::MAX_IMAGE_SIDE || $height > self::MAX_IMAGE_SIDE || $width * $height > self::MAX_IMAGE_PIXELS ) {
			return new Exception( 'receipt_dimensions', sprintf( smliser__( 'The receipt image is too large (%d × %d pixels). Please send a smaller image or a PDF.' ), $width, $height ), [ 'status' => 422, 'field_id' => 'receipt' ] );
		}

		return null;
	}

	/**
	 * Why a PDF receipt is not accepted.
	 *
	 * The file must start with a PDF header and end with a PDF trailer, and
	 * name none of PDF_ACTIVE_CONTENT. The scan reads the file as stored, so
	 * it does not see names inside compressed object streams: it refuses the
	 * common cases, it does not prove a PDF harmless. Receipts are viewed in
	 * the browser's own PDF viewer, never as a page of this site.
	 *
	 * @param string $contents The file.
	 * @return Exception|null
	 */
	protected function check_pdf( string $contents ) : ?Exception {
		if ( ! str_starts_with( $contents, '%PDF-' ) || ! str_contains( substr( $contents, -1024 ), '%%EOF' ) ) {
			return new Exception( 'receipt_unreadable', smliser__( 'The receipt PDF is incomplete or damaged. Please upload it again.' ), [ 'status' => 422, 'field_id' => 'receipt' ] );
		}

		// Names may spell characters as #xx ("/J#61vaScript"); read them as written out.
		$names = (string) preg_replace_callback( '/#([0-9A-Fa-f]{2})/', static fn ( array $m ) : string => chr( (int) hexdec( $m[1] ) ), $contents );

		foreach ( self::PDF_ACTIVE_CONTENT as $name ) {
			// A name ends at a delimiter: "/JS" must not match "/JSomething".
			if ( preg_match( '#' . preg_quote( $name, '#' ) . '(?![A-Za-z0-9])#', $names ) ) {
				return new Exception( 'receipt_active_content', smliser__( 'The receipt PDF contains scripts or embedded files, which receipts do not need. Please export or print it to a plain PDF and upload that.' ), [ 'status' => 422, 'field_id' => 'receipt' ] );
			}
		}

		return null;
	}
}
