<?php
/**
 * License delivery details for confirmed sales.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Exceptions\StorageException;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\Storage\AppStorage;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Security\Actors\User;

/**
 * Builds the common buyer-facing credentials and temporary download links.
 */
final class LicenseDelivery {

	/**
	 * Lifetime of links sent to a buyer or shown after checkout.
	 */
	public const LINK_LIFETIME = 7 * 24 * 60 * 60;

	/**
	 * Maximum app archive size attached to the license email.
	 */
	public const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;

	public function __construct(
		private URLManager $urls
	) {}

	/**
	 * Build delivery links and available attachments for a license.
	 *
	 * @return array{
	 *   license_key: string,
	 *   service_id: string,
	 *   license_document_url: string,
	 *   app_download_url: string,
	 *   account_signup_url: string,
	 *   expires_at: string,
	 *   attachments: list<array<string, string>>
	 * }|Exception
	 */
	public function prepare( License $license ) : array|Exception {
		try {
			$purchase = Purchase::get_by_license_id( (int) $license->get_id() );

			if ( $purchase && 0 !== strcasecmp( trim( $purchase->get_buyer_email() ), trim( $license->get_licensee_email() ) ) ) {
				return new Exception( 'license_delivery_mismatch', smliser__( 'The license delivery email does not match this purchase.' ), [ 'status' => 409 ] );
			}
		} catch ( DatabaseException $e ) {
			return new Exception( 'license_delivery_mismatch', smliser__( 'The license delivery email does not match this purchase.' ), [ 'status' => 500 ] );
		}
		$app = $license->get_app();

		if ( ! $app instanceof AbstractHostedApp ) {
			return new Exception( 'license_app_missing', smliser__( 'The app for this license could not be found.' ), [ 'status' => 404 ] );
		}

		$token = \smliser_generate_item_token( $license, self::LINK_LIFETIME );

		if ( false === $token ) {
			return new Exception( 'license_download_token_error', smliser__( 'Temporary download links could not be created.' ), [ 'status' => 500 ] );
		}

		$package_url = '';
		$attachments = [
			[
				'type'     => 'base64',
				'content'  => base64_encode( $license->to_document() ),
				'filename' => sprintf( 'license-document-%d.txt', $license->get_id() ),
				'mime'     => 'text/plain',
			],
		];

		try {
			$package = $app->get_package();

			if ( null !== $package ) {
				$package_url = $this->urls
					->app_downloads_url( $app->get_type(), $app->get_slug() )
					->add_query_param( 'download_token', $token )
					->url();

				$storage = AppStorage::instance();
				$path    = $storage->local_path( $package );

				if ( null !== $path && is_file( $path ) ) {
					$size = $storage->stat( $package )['size'] ?? false;

					if ( false !== $size && $size <= self::MAX_ATTACHMENT_BYTES ) {
						$attachments[] = [
							'type'     => 'path',
							'content'  => $path,
							'filename' => sprintf( '%s.zip', $app->get_slug() ),
							'mime'     => 'application/zip',
						];
					}
				}
			}
		} catch ( StorageException $e ) {
			return new Exception( 'license_package_unavailable', smliser__( 'The app package could not be prepared for delivery.' ), [ 'status' => 500 ] );
		}

		$email     = $license->get_licensee_email();
		$signup_url = '' === $email || User::get_by_email( $email )
			? ''
			: $this->urls->login_url( 'signup', [ 'email' => $email ] )->url();

		return [
			'license_key'         => $license->get_license_key(),
			'service_id'          => $license->get_service_id(),
			'license_document_url' => $this->urls
				->document_download_url( (int) $license->get_id(), [ 'download_token' => $token ] )
				->url(),
			'app_download_url'    => $package_url,
			'account_signup_url'  => $signup_url,
			'expires_at'          => gmdate( 'c', time() + self::LINK_LIFETIME ),
			'attachments'         => $attachments,
		];
	}
}
