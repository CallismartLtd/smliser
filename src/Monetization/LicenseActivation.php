<?php
/**
 * License Activation class file
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer
 * @subpackage Monetization
 */

namespace SmartLicenseServer\Monetization;

use DateTimeImmutable;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Utils\DatePropertyAwareTrait;
use SmartLicenseServer\Utils\SanitizeAwareTrait;

/**
 * One domain a license is activated on.
 *
 * Activations are created and removed through the license
 * (License::activate_domain(), License::remove_activated_domain()), which
 * enforces the license's domain limit; this class reads them.
 */
class LicenseActivation extends DataStore {
	use SanitizeAwareTrait, DatePropertyAwareTrait;

	/**
	 * The activation ID.
	 *
	 * @var int
	 */
	protected int $id = 0;

	/**
	 * The license ID.
	 *
	 * @var int
	 */
	protected int $license_id = 0;

	/**
	 * The activated host, e.g. "example.com".
	 *
	 * @var string
	 */
	protected string $host = '';

	/**
	 * The origin the license was activated from, e.g. "https://example.com".
	 *
	 * @var string
	 */
	protected string $origin = '';

	/**
	 * The HMAC of the site secret handed to the site at activation.
	 *
	 * @var string
	 */
	protected string $secret_hash = '';

	/**
	 * When the domain was activated.
	 *
	 * @var DateTimeImmutable|null
	 */
	protected ?DateTimeImmutable $activated_at = null;

	/*
	|---------
	| GETTERS
	|---------
	*/

	/**
	 * @return int
	 */
	public function get_id() : int {
		return $this->id;
	}

	/**
	 * @return int
	 */
	public function get_license_id() : int {
		return $this->license_id;
	}

	/**
	 * @return string
	 */
	public function get_host() : string {
		return $this->host;
	}

	/**
	 * @return string
	 */
	public function get_origin() : string {
		return $this->origin;
	}

	/**
	 * @return string
	 */
	public function get_secret_hash() : string {
		return $this->secret_hash;
	}

	/**
	 * @return DateTimeImmutable|null
	 */
	public function get_activated_at() : ?DateTimeImmutable {
		return $this->activated_at;
	}

	/*
	|---------
	| READERS
	|---------
	*/

	/**
	 * Get the activations of a license, keyed by host, oldest first.
	 *
	 * @param int $license_id
	 * @return array<string, static>
	 */
	public static function get_for_license( int $license_id ) : array {
		$sql = static::query()->select( '*' )->from( TableName::LICENSE_ACTIVATIONS->table() )
			->where( 'license_id', '=', $license_id )
			->order_by( 'id', 'ASC' );

		$activations = [];

		foreach ( static::$DB->get_results( $sql->build(), $sql->get_bindings() ) as $row ) {
			$activation = static::from_array( $row );

			$activations[ $activation->get_host() ] = $activation;
		}

		return $activations;
	}

	/**
	 * Count the activations of a license.
	 *
	 * @param int $license_id
	 * @return int
	 */
	public static function count_for_license( int $license_id ) : int {
		$sql = static::query()->select( 'COUNT(*)' )->from( TableName::LICENSE_ACTIVATIONS->table() )
			->where( 'license_id', '=', $license_id );

		return (int) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * Count the sites activated on the licenses of some apps.
	 *
	 * @param list<string> $app_props The apps, as "type/slug" (License::get_app_prop( 'view' )).
	 * @return int
	 */
	public static function count_for_apps( array $app_props ) : int {
		$app_props = array_values( array_unique( array_filter( array_map( 'strval', $app_props ) ) ) );

		if ( [] === $app_props ) {
			return 0;
		}

		$sql = static::query()->select( 'COUNT(*)' )->from( TableName::LICENSE_ACTIVATIONS->table() )
			->where_in_subquery(
				'license_id',
				static fn ( $licenses ) => $licenses->select( 'id' )->from( TableName::LICENSES->table() )
					->where_in( 'app_prop', $app_props )
			);

		return (int) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * The distinct sites (hosts) activated on the in-force licenses of apps.
	 *
	 * A site counts once per app, however many of that app's licenses it is
	 * activated on. Only licenses whose effective status (License::get_status())
	 * is active or lifetime count (License::in_force_condition()); sites on
	 * expired or stopped licenses are not. This is the basis of an app's
	 * "active installations" figure when it is licensed.
	 *
	 * @param list<string> $app_props The apps, as "type/slug"; empty for every app.
	 * @return array<string,int> [ "type/slug" => site count ]. An app with no
	 *         in-force activation is absent from the result.
	 */
	public static function count_sites_by_app( array $app_props = [] ) : array {
		$app_props = array_values( array_unique( array_filter( array_map( 'strval', $app_props ) ) ) );

		$sql = static::query()
			->select( 'l.app_prop', 'COUNT(DISTINCT a.host) as sites' )
			->from( TableName::LICENSE_ACTIVATIONS->table() . ' a' )
			->join( TableName::LICENSES->table() . ' l', 'a.license_id', '=', 'l.id' )
			->where_group( fn ( $group ) => License::in_force_condition( $group ) )
			->group_by( 'l.app_prop' );

		if ( [] !== $app_props ) {
			$sql->where_in( 'l.app_prop', $app_props );
		}

		$sites = [];

		foreach ( static::$DB->get_results( $sql->build(), $sql->get_bindings() ) as $row ) {
			$prop = (string) ( $row['app_prop'] ?? '' );

			if ( '' === $prop ) {
				continue;
			}

			$sites[ $prop ] = (int) ( $row['sites'] ?? 0 );
		}

		return $sites;
	}

	/**
	 * Hydrate from a database row.
	 *
	 * @param array<string, mixed> $data
	 * @return static
	 */
	public static function from_array( array $data ) : static {
		$static = new static();

		$static->id          = (int) ( $data['id'] ?? 0 );
		$static->license_id  = (int) ( $data['license_id'] ?? 0 );
		$static->host        = (string) ( $data['host'] ?? '' );
		$static->origin      = (string) ( $data['origin'] ?? '' );
		$static->secret_hash = (string) ( $data['secret_hash'] ?? '' );
		$static->set_date_prop( $data['activated_at'] ?? null, 'activated_at' );

		return $static;
	}

	/**
	 * The activation as the array the license API has always returned for a domain.
	 *
	 * @return array{origin: string, secret: string, activated_at: string|null}
	 */
	public function to_array() : array {
		return [
			'origin'       => $this->origin,
			'secret'       => $this->secret_hash,
			'activated_at' => $this->activated_at?->format( DateTimeImmutable::ATOM ),
		];
	}
}
