<?php
/**
 * Module license class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Update
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Update;

/**
 * The license of a paid marketplace module: its key and service ID.
 *
 * UpdateServer exchanges it at the marketplace for a short-lived download
 * token; it is never sent with the download itself.
 */
final class ModuleLicense {

	/**
	 * Constructor.
	 *
	 * @param string $license_key The license key.
	 * @param string $service_id  The service ID the license was issued under.
	 */
	public function __construct(
		public readonly string $license_key,
		public readonly string $service_id
	) {}

	/**
	 * A license from two submitted values; null unless both are given.
	 *
	 * @param mixed $license_key
	 * @param mixed $service_id
	 * @return self|null
	 */
	public static function from( mixed $license_key, mixed $service_id ) : ?self {
		$license_key = is_string( $license_key ) ? trim( $license_key ) : '';
		$service_id  = is_string( $service_id ) ? trim( $service_id ) : '';

		return '' === $license_key || '' === $service_id ? null : new self( $license_key, $service_id );
	}
}
