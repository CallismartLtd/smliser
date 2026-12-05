<?php
/**
 * App activity log class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps;

use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\StorageException;
use SmartLicenseServer\HostedApps\Storage\AppStorage;
use SmartLicenseServer\HostedApps\Storage\AppStorageAdapterInterface;
use SmartLicenseServer\Security\Context\Principal;
use Throwable;

/**
 * Who did what on an app: a small log kept with the app's files.
 *
 * The log is the document "activity.log" in the app's storage, so it moves
 * with the app (slug rename, trash, restore) and goes when the app is
 * deleted for good. Each line is one JSON entry:
 *
 *     {"time":"2026-12-05T16:00:00Z","action":"package_updated",
 *      "actor":{"type":"service_account","id":3,"name":"CI"},
 *      "via":"api","ip":"203.0.113.5","details":{"from":"1.0.0","to":"1.1.0"}}
 *
 * Entries are stored in English with action codes; describe() turns one into
 * a translated sentence for display. Only the newest MAX_ENTRIES are kept.
 *
 * Recording never fails the change it records: a log that cannot be written
 * loses the entry, not the upload.
 */
final class AppActivityLog {

	/**
	 * Name of the log document in the app's storage.
	 *
	 * @var string
	 */
	public const DOCUMENT = 'activity.log';

	/**
	 * Number of entries kept; older ones are dropped.
	 *
	 * @var int
	 */
	public const MAX_ENTRIES = 500;

	public const APP_CREATED       = 'app_created';
	public const PACKAGE_UPDATED   = 'package_updated';
	public const DETAILS_UPDATED   = 'details_updated';
	public const STATUS_CHANGED    = 'status_changed';
	public const OWNER_CHANGED     = 'owner_changed';
	public const SLUG_RENAMED      = 'slug_renamed';
	public const ASSET_UPLOADED    = 'asset_uploaded';
	public const ASSET_DELETED     = 'asset_deleted';
	public const ARTIFACT_UPLOADED = 'artifact_uploaded';
	public const ARTIFACT_REPLACED = 'artifact_replaced';
	public const ARTIFACT_RENAMED  = 'artifact_renamed';
	public const ARTIFACT_DELETED  = 'artifact_deleted';

	/**
	 * Constructor.
	 *
	 * @param AppStorageAdapterInterface|null $storage The app storage; the site's when null.
	 */
	public function __construct( private ?AppStorageAdapterInterface $storage = null ) {}

	/**
	 * The storage the log is kept in.
	 *
	 * @return AppStorageAdapterInterface
	 */
	private function storage() : AppStorageAdapterInterface {
		return $this->storage ??= AppStorage::instance();
	}

	/**
	 * Record what someone did on an app.
	 *
	 * @param HostedAppsInterface  $app       The app, as stored now (after a rename, its new slug).
	 * @param string               $action    One of the action constants.
	 * @param array<string, mixed> $details   What changed, e.g. [ 'from' => '1.0.0', 'to' => '1.1.0' ].
	 * @param Principal|null       $principal Who did it; null for the system (a background job).
	 * @param Request|null         $request   The request it came with, for the channel and address.
	 * @return bool Whether the entry was stored.
	 */
	public function record( HostedAppsInterface $app, string $action, array $details = [], ?Principal $principal = null, ?Request $request = null ) : bool {
		if ( '' === $app->get_slug() ) {
			return false;
		}

		$entry = [
			'time'    => ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s\Z' ),
			'action'  => $action,
			'actor'   => self::actor( $principal ),
			'via'     => self::via( $request ),
			'ip'      => self::ip( $request ),
			'details' => $details,
		];

		$line = json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );

		if ( false === $line ) {
			return false;
		}

		try {
			$lines   = self::lines( $this->storage()->get_document( $app->get_type(), $app->get_slug(), self::DOCUMENT ) );
			$lines[] = $line;
			$lines   = array_slice( $lines, -self::MAX_ENTRIES );

			$this->storage()->put_document( $app->get_type(), $app->get_slug(), self::DOCUMENT, implode( "\n", $lines ) . "\n" );
		} catch ( StorageException ) {
			return false;
		} catch ( Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * The newest entries of an app's log.
	 *
	 * @param HostedAppsInterface $app
	 * @param int                 $limit Most entries to return.
	 * @return list<array{time: string, action: string, actor: array{type: string, id: int, name: string}, via: string, ip: string, details: array<string, mixed>}>
	 *         Newest first.
	 */
	public function entries( HostedAppsInterface $app, int $limit = 50 ) : array {
		if ( '' === $app->get_slug() || $limit < 1 ) {
			return [];
		}

		try {
			$contents = $this->storage()->get_document( $app->get_type(), $app->get_slug(), self::DOCUMENT );
		} catch ( StorageException ) {
			return [];
		}

		$entries = [];

		foreach ( array_reverse( self::lines( $contents ) ) as $line ) {
			$entry = json_decode( $line, true );

			if ( ! is_array( $entry ) || ! is_string( $entry['action'] ?? null ) ) {
				continue;
			}

			$actor = is_array( $entry['actor'] ?? null ) ? $entry['actor'] : [];

			$entries[] = [
				'time'    => (string) ( $entry['time'] ?? '' ),
				'action'  => $entry['action'],
				'actor'   => [
					'type' => (string) ( $actor['type'] ?? 'system' ),
					'id'   => (int) ( $actor['id'] ?? 0 ),
					'name' => (string) ( $actor['name'] ?? '' ),
				],
				'via'     => (string) ( $entry['via'] ?? '' ),
				'ip'      => (string) ( $entry['ip'] ?? '' ),
				'details' => is_array( $entry['details'] ?? null ) ? $entry['details'] : [],
			];

			if ( count( $entries ) >= $limit ) {
				break;
			}
		}

		return $entries;
	}

	/**
	 * A log entry as a translated sentence, e.g. "Uploaded version 1.1.0 (was 1.0.0)."
	 *
	 * @param array{action: string, details: array<string, mixed>} $entry
	 * @return string
	 */
	public static function describe( array $entry ) : string {
		$details = $entry['details'];
		$detail  = static fn( string $key ) : string => is_scalar( $details[ $key ] ?? null ) ? (string) $details[ $key ] : '';

		return match ( $entry['action'] ) {
			/* translators: %s: version */
			self::APP_CREATED       => sprintf( smliser__( 'Created the app with version %s.' ), $detail( 'version' ) ?: '?' ),
			self::PACKAGE_UPDATED   => $detail( 'from' ) === $detail( 'to' )
				/* translators: %s: version */
				? sprintf( smliser__( 'Replaced the package of version %s.' ), $detail( 'to' ) ?: '?' )
				/* translators: 1: new version, 2: previous version */
				: sprintf( smliser__( 'Uploaded version %1$s (was %2$s).' ), $detail( 'to' ) ?: '?', $detail( 'from' ) ?: '?' ),
			self::DETAILS_UPDATED   => smliser__( 'Updated the app details.' ),
			/* translators: 1: previous status, 2: new status */
			self::STATUS_CHANGED    => sprintf( smliser__( 'Changed the status from %1$s to %2$s.' ), $detail( 'from' ), $detail( 'to' ) ),
			/* translators: 1: previous owner ID, 2: new owner ID */
			self::OWNER_CHANGED     => sprintf( smliser__( 'Moved the app from owner #%1$s to owner #%2$s.' ), $detail( 'from' ), $detail( 'to' ) ),
			/* translators: 1: previous slug, 2: new slug */
			self::SLUG_RENAMED      => sprintf( smliser__( 'Renamed the slug from %1$s to %2$s.' ), $detail( 'from' ), $detail( 'to' ) ),
			/* translators: 1: file name, 2: asset type, e.g. icon */
			self::ASSET_UPLOADED    => sprintf( smliser__( 'Uploaded the image %1$s (%2$s).' ), $detail( 'name' ), $detail( 'type' ) ),
			/* translators: %s: file name */
			self::ASSET_DELETED     => sprintf( smliser__( 'Deleted the image %s.' ), $detail( 'name' ) ),
			/* translators: %s: file name */
			self::ARTIFACT_UPLOADED => sprintf( smliser__( 'Uploaded the artifact %s.' ), $detail( 'name' ) ),
			/* translators: %s: file name */
			self::ARTIFACT_REPLACED => sprintf( smliser__( 'Replaced the artifact %s.' ), $detail( 'name' ) ),
			/* translators: 1: previous file name, 2: new file name */
			self::ARTIFACT_RENAMED  => sprintf( smliser__( 'Renamed the artifact %1$s to %2$s.' ), $detail( 'from' ), $detail( 'to' ) ),
			/* translators: %s: file name */
			self::ARTIFACT_DELETED  => sprintf( smliser__( 'Deleted the artifact %s.' ), $detail( 'name' ) ),
			/* translators: %s: action code */
			default                 => sprintf( smliser__( 'Did "%s".' ), $entry['action'] ),
		};
	}

	/**
	 * Who did it, for display: a name and the kind of account.
	 *
	 * @param array{actor: array{type: string, id: int, name: string}} $entry
	 * @return array{name: string, kind: string}
	 */
	public static function describe_actor( array $entry ) : array {
		$actor = $entry['actor'];
		$kind  = match ( $actor['type'] ) {
			'individual', 'user' => smliser__( 'User' ),
			'service_account'    => smliser__( 'Service account' ),
			'system'             => smliser__( 'System' ),
			default              => $actor['type'],
		};

		$name = '' !== $actor['name'] ? $actor['name'] : ( 'system' === $actor['type'] ? smliser__( 'System' ) : '#' . $actor['id'] );

		return [ 'name' => $name, 'kind' => $kind ];
	}

	/**
	 * The channel of an entry, for display.
	 *
	 * @param array{via: string} $entry
	 * @return string
	 */
	public static function describe_via( array $entry ) : string {
		return match ( $entry['via'] ) {
			'api'   => smliser__( 'REST API' ),
			'cli'   => smliser__( 'Command line' ),
			'web'   => smliser__( 'Dashboard' ),
			default => '',
		};
	}

	/**
	 * The actor of an entry.
	 *
	 * @param Principal|null $principal
	 * @return array{type: string, id: int, name: string}
	 */
	private static function actor( ?Principal $principal ) : array {
		if ( null === $principal ) {
			return [ 'type' => 'system', 'id' => 0, 'name' => '' ];
		}

		$actor = $principal->get_actor();

		return [
			'type' => $actor->get_type(),
			'id'   => $actor->get_id(),
			'name' => $actor->get_display_name(),
		];
	}

	/**
	 * The channel a change came through: "api", "cli" or "web".
	 *
	 * @param Request|null $request
	 * @return string
	 */
	private static function via( ?Request $request ) : string {
		if ( null !== $request && str_contains( $request->path(), '/smliser/v1/' ) ) {
			return 'api';
		}

		return 'cli' === PHP_SAPI ? 'cli' : 'web';
	}

	/**
	 * The address a request came from; empty when unknown.
	 *
	 * @param Request|null $request
	 * @return string
	 */
	private static function ip( ?Request $request ) : string {
		$ip = null !== $request ? $request->ip() : '';

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * The non-empty lines of a log.
	 *
	 * @param string|null $contents
	 * @return list<string>
	 */
	private static function lines( ?string $contents ) : array {
		if ( null === $contents || '' === $contents ) {
			return [];
		}

		return array_values( array_filter( explode( "\n", $contents ), static fn( string $line ) : bool => '' !== trim( $line ) ) );
	}
}
