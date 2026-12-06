<?php
/**
 * The ServiceAccount class file
 * 
 * Represents a non-human actor for API/REST contexts.
 * 
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Security
 */

namespace SmartLicenseServer\Security\Actors;

use SmartLicenseServer\Schema\TableName;
use Callismart\DBPrism\Database;
use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Core\Collection;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Utils\BootKeyringTrait;
use SmartLicenseServer\Utils\DatePropertyAwareTrait;
use SmartLicenseServer\Utils\SanitizeAwareTrait;
use SmartLicenseServer\Utils\TokenDeliveryTrait;


/**
 * Represents a service account that can act as a Principal.
 *
 * Service accounts are non-human actors used primarily for
 * API or system-to-system authentication. They can be owned
 * by an individual Owner or an Organization.
 */
class ServiceAccount extends DataStore implements ActorInterface {

	use SanitizeAwareTrait, TokenDeliveryTrait, DatePropertyAwareTrait, BootKeyringTrait;

	/**
	 * find_all() key filter: accounts without an API key.
	 */
	public const KEY_FILTER_NONE = 'none';

	/**
	 * find_all() key filter: accounts whose API key was never used.
	 */
	public const KEY_FILTER_UNUSED = 'unused';

	/**
	 * find_all() key filter: accounts whose API key was not used for STALE_DAYS days.
	 */
	public const KEY_FILTER_STALE = 'stale';

	/**
	 * Days without use after which a key counts as stale.
	 */
	public const STALE_DAYS = 90;

	/**
	 * Service account active status.
	 */
	public const STATUS_ACTIVE = 'active';

	/**
	 * Service account suspended status.
	 */
	public const STATUS_SUSPENDED = 'suspended';

	/**
	 * Service account disabled status.
	 */
	public const STATUS_DISABLED = 'disabled';

	/**
	 * Unique service account ID.
	 *
	 * @var int
	 */
	protected int $id = 0;

	/**
	 * ID of the owning Owner entity.
	 *
	 * @var int
	 */
	protected int $owner_id = 0;

	/**
	 * Unique service account ID.
	 * 
	 * @var string $identifier
	 */
	protected string $identifier = '';

	/**
	 * Human-readable service account name.
	 *
	 * @var string
	 */
	protected string $display_name = '';

	/**
	 * Service account description.
	 *
	 * @var string
	 */
	protected string $description = '';

	/**
	 * Hashed API key for authentication.
	 *
	 * @var string
	 */
	protected string $api_key_hash = '';

	/**
	 * Service account lifecycle status.
	 *
	 * @var string
	 */
	protected string $status = self::STATUS_ACTIVE;

	/**
	 * Account creation timestamp.
	 *
	 * @var DateTimeImmutable|null
	 */
	protected ?DateTimeImmutable $created_at = null;

	/**
	 * Account last update timestamp.
	 *
	 * @var DateTimeImmutable|null
	 */
	protected ?DateTimeImmutable $updated_at = null;

	/**
	 * Last time this account was used.
	 *
	 * @var DateTimeImmutable|null
	 */
	protected ?DateTimeImmutable $last_used_at = null;

	/**
	 * Lazy-loaded Owner instance.
	 *
	 * @var Owner|null
	 */
	protected ?Owner $owner = null;

	/**
	 * Caches the result of exists() check.
	 *
	 * @var bool|null
	 */
	protected ?bool $exists_cache = null;

	/**
	 * Collection object used to deliver new api key data.
	 * 
	 * @var Collection|null
	 */
	protected ?Collection $new_api_key_data = null;

	/**
	 * IDs of the apps this account's key is limited to; empty for every app
	 * of its owner. Null until loaded.
	 *
	 * @var int[]|null
	 */
	protected ?array $app_ids = null;

	/**
	 * Constructor.
	 *
	 * Lightweight. Use setters or `from_array()` for hydration.
	 */
	public function __construct() {}

	/*
	|-----------
	| GETTERS
	|-----------
	*/
	/**
	 * Get the service account ID.
	 *
	 * @return int The unique ID of this service account.
	 */
	public function get_id() : int {
		return $this->id;
	}

	/**
	 * Get the owner ID of this service account.
	 *
	 * @return int The owner ID that this account belongs to.
	 */
	public function get_owner_id() : int {
		return $this->owner_id;
	}

	/**
	 * Get the unique service account identifier.
	 * 
	 * @return string
	 */
	public function get_identifier() : string {
		return $this->identifier;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_unique_identifier() : string {
		return md5( $this->get_identifier() );
	}

	/**
	 * Get the human-readable service account display name.
	 *
	 * @return string
	 */
	public function get_display_name() : string {
		return $this->display_name;
	}

	/**
	 * Get the service account description.
	 *
	 * @return string
	 */
	public function get_description() : string {
		return $this->description;
	}

	/**
	 * Get the hashed API key for this account.
	 *
	 * @return string Hashed API key string.
	 */
	public function get_api_key_hash() : string {
		return $this->api_key_hash;
	}

	/**
	 * Get the current status of this service account.
	 *
	 * @return string One of 'active', 'suspended', or 'disabled'.
	 */
	public function get_status() : string {
		return $this->status;
	}

	/**
	 * Get the creation timestamp.
	 *
	 * @return DateTimeImmutable|null The date the account was created.
	 */
	public function get_created_at() : ?DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Get the last update timestamp.
	 *
	 * @return DateTimeImmutable|null The last time this account was updated.
	 */
	public function get_updated_at() : ?DateTimeImmutable {
		return $this->updated_at;
	}

	/**
	 * Get the last usage timestamp.
	 *
	 * @return DateTimeImmutable|null The last time this service account was used.
	 */
	public function get_last_used_at() : ?DateTimeImmutable {
		return $this->last_used_at;
	}

	/**
	 * Lazy-load owner instance.
	 *
	 * @return Owner|null
	 */
	public function get_owner() : ?Owner {
		if ( $this->owner ) {
			return $this->owner;
		}

		if ( $this->owner_id ) {
			$this->owner = Owner::get_by_id( $this->owner_id );
		}

		return $this->owner;
	}

	/**
	 * Get new API key data after generation.
	 * 
	 * @return Collection|null
	 * @throws Exception If no new API key was generated.
	 */
	public function get_new_api_key_data() : Collection {
		if ( is_null( $this->new_api_key_data ) ) {
			throw new Exception(
				'no_new_api_key',
				smliser__( 'No new API key data available.' ),
				[ 'status' => 400 ]
			);
		}

		return $this->new_api_key_data;
	}

	/*
	|--------------
	| SETTERS
	|--------------
	*/

	/**
	 * Set the service account ID.
	 *
	 * @param int $id The unique service account ID.
	 * @return static Fluent instance.
	 */
	public function set_id( $id ) : static {
		$this->id = self::sanitize_int( $id );
		return $this;
	}

	/**
	 * Set the owner ID.
	 *
	 * @param int $owner_id The ID of the owner this account belongs to.
	 * @return static Fluent instance.
	 */
	public function set_owner_id( $owner_id ) : static {
		$this->owner_id = self::sanitize_int( $owner_id );
		return $this;
	}

	/**
	 * Set the unique service account identifier.
	 *
	 * @param string $identifier Unique identifier for the service account.
	 * @return static Fluent instance.
	 */
	public function set_identifier( $identifier ) : static {
		$this->identifier = self::sanitize_text( $identifier );
		return $this;
	}

	/**
	 * Set the human-readable name.
	 *
	 * @param string $name Name of the service account.
	 * @return static Fluent instance.
	 */
	public function set_display_name( $name ) : static {
		$this->display_name = self::sanitize_text( $name );
		return $this;
	}

	/**
	 * Set the service account description.
	 *
	 * @param string $description Description of the service account.
	 * @return static Fluent instance.
	 */
	public function set_description( $description ) : static {
		$this->description = self::sanitize_textarea( $description );
		return $this;
	}

	/**
	 * Set the hashed API key.
	 *
	 * @param string $hash Pre-hashed API key.
	 * @return static Fluent instance.
	 */
	public function set_api_key_hash( $hash ) : static {
		$this->api_key_hash = self::sanitize_text( $hash );
		return $this;
	}

	/**
	 * Set the service account status.
	 *
	 * @param string $status One of 'active', 'suspended', or 'disabled'.
	 * @return static Fluent instance.
	 */
	public function set_status( $status ) : static {
		$status = self::sanitize_text( $status );
		if ( ! in_array( $status, [ self::STATUS_ACTIVE, self::STATUS_SUSPENDED, self::STATUS_DISABLED ], true ) ) {
			return $this;
		}
		$this->status = $status;
		return $this;
	}

	/**
	 * Set creation date.
	 *
	 * @param string|DateTimeImmutable $date Creation date.
	 * @return static Fluent instance.
	 */
	public function set_created_at( $date ) : static {
		return $this->set_date_prop( $date, 'created_at' );
	}

	/**
	 * Set last update date.
	 *
	 * @param string|DateTimeImmutable $date Creation date.
	 * @return static Fluent instance.
	 */
	public function set_updated_at( $date ) : static {
		return $this->set_date_prop( $date, 'updated_at' );
	}

	/**
	 * Set the last used timestamp.
	 *
	 * @param string|DateTimeImmutable $date
	 * @return static Fluent instance
	 */
	public function set_last_used_at( $date ) : static {
		return $this->set_date_prop( $date, 'last_used_at' );
	}

	/*
	|--------------
	| CRUD METHODS
	|--------------
	*/

	/**
	 * Save service account to DB.
	 *
	 * @return bool
	 */
	public function save() : bool {
		return (bool) static::$DB->transactional( function( Database $db ) {
			$table = TableName::SERVICE_ACCOUNTS->table();
			$now   = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

			$data = [
				'owner_id'     => $this->get_owner_id(),
				'display_name' => $this->get_display_name(),
				'description'  => $this->get_description(),
				'status'       => $this->get_status(),
				'updated_at'   => $now->format( 'Y-m-d H:i:s' )
			];

			if ( ! empty( $this->get_last_used_at() ) ) {
				$data['last_used_at'] = $this->get_last_used_at()->format( 'Y-m-d H:i:s' );
			}

			$lock_sql = static::query()
				->select( 'id' )->from( $table )
				->where( 'id', '=', $this->get_id() )
				->limit( 1 )->lock_for_update();
			$id = (int) $db->get_var( $lock_sql->build(), $lock_sql->get_bindings() );

			if ( $id ) {
				$result = $db->update( $table, $data, [ 'id' => $id ] );
			} else {
				// This is new key generation.
				$plain_key = $this->generate_api_key();

				$data['identifier']   = $this->get_identifier();
				$data['api_key_hash'] = $this->get_api_key_hash();
				$data['created_at']   = $now->format( 'Y-m-d H:i:s' );
				$result               = $db->insert( $table, $data );
				
				$this->set_id( $db->get_insert_id() )
					->set_created_at( $now )
					->set_updated_at( $now );
				

				// Store new API key data for retrieval.
				$this->new_api_key_data = Collection::make( [
					'api_key'      => $plain_key,
					'identifier'   => $this->get_identifier(),
					'display_name' => $this->get_display_name(),
					'description'  => $this->get_description()
				] );
			}

			return false !== $result;
		} );
	}

	/**
	 * Get ServiceAccount by ID.
	 *
	 * @param int $id
	 * @return static|null
	 */
	public static function get_by_id( int $id ) : ?static {
		static $accounts = [];

		if ( ! array_key_exists( $id, $accounts ) ) {
			$data            = static::fetch_by( 'id', $id, TableName::SERVICE_ACCOUNTS->table() );
			$accounts[ $id ] = $data ? static::from_array( $data ) : null;
		}

		return $accounts[ $id ];
	}

	/**
	 * Get all service accounts.
	 * 
	 * @param int $page
	 * @param int $limit
	 * @return static[]
	 */
	public static function get_all( int $page = 1, int $limit = 25 ) : array {
		return \array_map(
			[static::class, 'from_array'],
			static::fetch( TableName::SERVICE_ACCOUNTS->table(), $page, $limit )
		);
	}

	/**
	 * Get a service account by its identifier ("sa_…").
	 *
	 * @param string $identifier
	 * @return static|null
	 */
	public static function get_by_identifier( string $identifier ) : ?static {
		if ( '' === $identifier ) {
			return null;
		}

		$data = static::fetch_by( 'identifier', $identifier, TableName::SERVICE_ACCOUNTS->table() );

		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * Get the service accounts that can authenticate, optionally of one owner.
	 *
	 * @param int|null $owner_id The owner ID; null for every owner.
	 * @return static[] Ordered by display name.
	 */
	public static function get_active( ?int $owner_id = null ) : array {
		$sql = static::query()->select( '*' )->from( TableName::SERVICE_ACCOUNTS->table() )
			->where( 'status', '=', self::STATUS_ACTIVE )
			->order_by( 'display_name', 'ASC' );

		if ( null !== $owner_id ) {
			$sql->where( 'owner_id', '=', $owner_id );
		}

		return array_map( [ static::class, 'from_array' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) );
	}

	/**
	 * How many service accounts have no API key, a key never used, or a key
	 * unused for $stale_days days.
	 *
	 * @param int $stale_days
	 * @return array{no_key: int, never_used: int, stale: int}
	 */
	public static function count_key_health( int $stale_days = self::STALE_DAYS ) : array {
		static::ensure_db();

		$table  = TableName::SERVICE_ACCOUNTS->table();
		$cutoff = self::stale_cutoff( $stale_days );

		$no_key = static::query()->select( 'COUNT(*)' )->from( $table )->where( 'api_key_hash', '=', '' );
		$never  = static::query()->select( 'COUNT(*)' )->from( $table )->where( 'api_key_hash', '!=', '' )->where_null( 'last_used_at' );
		$stale  = static::query()->select( 'COUNT(*)' )->from( $table )->where( 'api_key_hash', '!=', '' )->where( 'last_used_at', '<', $cutoff );

		return [
			'no_key'     => (int) static::$DB->get_var( $no_key->build(), $no_key->get_bindings() ),
			'never_used' => (int) static::$DB->get_var( $never->build(), $never->get_bindings() ),
			'stale'      => (int) static::$DB->get_var( $stale->build(), $stale->get_bindings() ),
		];
	}

	/**
	 * The UTC time $days days ago, as stored in last_used_at.
	 *
	 * @param int $days
	 * @return string
	 */
	private static function stale_cutoff( int $days ) : string {
		return ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )
			->modify( sprintf( '-%d days', max( 1, $days ) ) )
			->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Find service accounts, newest first.
	 *
	 * @param string $search Part of the name or identifier; empty for all.
	 * @param string $status Only service accounts with this status; empty for all.
	 * @param int    $page   Page number.
	 * @param int    $limit  Service accounts per page.
	 * @param string $key    `none` for accounts without an API key, `unused` for keys never used,
	 *                       `stale` for keys not used for STALE_DAYS days; empty for all.
	 * @return array{
	 *  items: static[],
	 *  pagination: array{page: int, limit: int, total: int, total_pages: int}
	 * }
	 */
	public static function find_all( string $search = '', string $status = '', int $page = 1, int $limit = 20, string $key = '' ) : array {
		static::ensure_db();

		$page   = max( 1, $page );
		$limit  = max( 1, $limit );
		$table  = TableName::SERVICE_ACCOUNTS->table();
		$sql    = static::query()->select( '*' )->from( $table );
		$count  = static::query()->select( 'COUNT(*)' )->from( $table );
		$search = trim( $search );

		foreach ( [ $sql, $count ] as $query ) {
			if ( '' !== $status ) {
				$query->where( 'status', '=', $status );
			}

			if ( '' !== $search ) {
				$query->where_group(
					static function ( $group ) use ( $search ) : void {
						$group->where_contains( 'display_name', $search )->or_where_contains( 'identifier', $search );
					}
				);
			}

			if ( self::KEY_FILTER_NONE === $key ) {
				$query->where( 'api_key_hash', '=', '' );
			} elseif ( self::KEY_FILTER_UNUSED === $key ) {
				$query->where( 'api_key_hash', '!=', '' )->where_null( 'last_used_at' );
			} elseif ( self::KEY_FILTER_STALE === $key ) {
				$query->where( 'api_key_hash', '!=', '' )->where( 'last_used_at', '<', self::stale_cutoff( self::STALE_DAYS ) );
			}
		}

		$sql->order_by( 'id', 'DESC' )->limit( $limit )->offset( static::$DB->calculate_query_offset( $page, $limit ) );

		$total = (int) static::$DB->get_var( $count->build(), $count->get_bindings() );

		return [
			'items'      => array_map( [ static::class, 'from_array' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) ),
			'pagination' => [
				'page'        => $page,
				'limit'       => $limit,
				'total'       => $total,
				'total_pages' => (int) ceil( $total / $limit ),
			],
		];
	}

	/**
	 * Count total records by status
	 * 
	 * @param string $status
	 * @return int
	 */
	public static function count_status( $status ) : int {
		$status          = self::sanitize_text( $status );
		static $statuses = [];

		if ( ! array_key_exists( $status, $statuses ) ) {
			$table = TableName::SERVICE_ACCOUNTS->table();

			$sql = static::query()
				->select( 'COUNT(*)' )->from( $table )
				->where( 'status', '=', $status );

			$total = static::$DB->get_var( $sql->build(), $sql->get_bindings() );

			$statuses[$status] = (int) $total;
		}

		return $statuses[$status];
	}

	/*
	|----------------------
	| UTILITY METHODS
	|----------------------
	*/

	/**
	 * Hydrate from array.
	 *
	 * @param array $data
	 * @return static
	 */
	public static function from_array( array $data ) : static {
		return static::from_array_helper( TableName::SERVICE_ACCOUNTS->table(), $data );
	}

	public function get_type() : string {
		return 'service_account';
	}

	/*
	|----------------------
	| APP SCOPE
	|----------------------
	*/

	/**
	 * IDs of the apps this account's API key is limited to.
	 *
	 * An empty list means no limit: the key works on every app of the
	 * account's owner, as its role allows. A limited key works only on the
	 * listed apps and creates no apps.
	 *
	 * @return int[] Sorted app IDs.
	 */
	public function get_app_ids() : array {
		if ( null === $this->app_ids ) {
			$this->app_ids = [];

			if ( $this->exists() ) {
				$sql = static::query()->select( 'app_id' )
					->from( TableName::SERVICE_ACCOUNT_APPS->table() )
					->where( 'service_account_id', '=', $this->get_id() );

				foreach ( (array) static::$DB->get_col( $sql->build(), $sql->get_bindings() ) as $app_id ) {
					$this->app_ids[] = (int) $app_id;
				}

				sort( $this->app_ids );
			}
		}

		return $this->app_ids;
	}

	/**
	 * Set the apps this account's API key is limited to, in memory.
	 *
	 * save_app_ids() stores them.
	 *
	 * @param iterable<int|string> $app_ids App IDs; empty for no limit.
	 * @return static
	 */
	public function set_app_ids( iterable $app_ids ) : static {
		$ids = [];

		foreach ( $app_ids as $app_id ) {
			$app_id = (int) $app_id;

			if ( $app_id > 0 ) {
				$ids[ $app_id ] = $app_id;
			}
		}

		$ids = array_values( $ids );
		sort( $ids );

		$this->app_ids = $ids;

		return $this;
	}

	/**
	 * Whether this account's API key is limited to some apps.
	 *
	 * @return bool
	 */
	public function is_app_scoped() : bool {
		return [] !== $this->get_app_ids();
	}

	/**
	 * Whether this account's API key may work on an app.
	 *
	 * @param int $app_id The app ID; 0 for an app that does not exist yet.
	 * @return bool True for every existing app when the key is not limited.
	 */
	public function may_work_on_app( int $app_id ) : bool {
		if ( ! $this->is_app_scoped() ) {
			return true;
		}

		return $app_id > 0 && in_array( $app_id, $this->get_app_ids(), true );
	}

	/**
	 * Store the app IDs set with set_app_ids(), replacing the stored ones.
	 *
	 * @return bool
	 */
	public function save_app_ids() : bool {
		if ( ! $this->exists() ) {
			return false;
		}

		$app_ids = $this->get_app_ids();

		return (bool) static::$DB->transactional( function ( Database $db ) use ( $app_ids ) : bool {
			$table = TableName::SERVICE_ACCOUNT_APPS->table();
			$now   = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s' );

			if ( false === $db->delete( $table, [ 'service_account_id' => $this->get_id() ] ) ) {
				return false;
			}

			foreach ( $app_ids as $app_id ) {
				$row = [ 'service_account_id' => $this->get_id(), 'app_id' => $app_id, 'created_at' => $now ];

				if ( false === $db->insert( $table, $row ) ) {
					return false;
				}
			}

			return true;
		} );
	}

	/**
	 * Determine if account can authenticate.
	 *
	 * @return bool
	 */
	public function can_authenticate() : bool {
		return self::STATUS_ACTIVE === $this->status;
	}

	/**
	 * Whether the account has an API key: false once the key is revoked.
	 *
	 * @return bool
	 */
	public function has_api_key() : bool {
		return '' !== $this->api_key_hash;
	}

	/**
	 * Replace the account's API key with a new one.
	 *
	 * The old key stops working at once. The new key is returned once and
	 * only its hash is stored.
	 *
	 * @return Collection The new key data: api_key, identifier, display_name, description.
	 * @throws Exception 404 when the account is not saved; 500 when the key cannot be stored.
	 */
	public function regenerate_api_key() : Collection {
		$this->assert_saved();

		$plain_key = $this->generate_api_key();

		$this->store_api_key_hash();

		$this->new_api_key_data = Collection::make( [
			'api_key'      => $plain_key,
			'identifier'   => $this->get_identifier(),
			'display_name' => $this->get_display_name(),
			'description'  => $this->get_description(),
		] );

		return $this->new_api_key_data;
	}

	/**
	 * Revoke the account's API key: it stops working until a new one is generated.
	 *
	 * @return void
	 * @throws Exception 404 when the account is not saved; 500 when the change cannot be stored.
	 */
	public function revoke_api_key() : void {
		$this->assert_saved();

		$this->set_api_key_hash( '' );
		$this->store_api_key_hash();
	}

	/**
	 * @throws Exception 404 when the account is not saved.
	 */
	private function assert_saved() : void {
		if ( ! $this->exists() ) {
			throw new Exception( 'not_found', smliser__( 'Service account not found.' ), [ 'status' => 404 ] );
		}
	}

	/**
	 * Write the current key hash to the database.
	 *
	 * @throws Exception 500 when the update fails.
	 */
	private function store_api_key_hash() : void {
		static::ensure_db();

		$now    = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$result = static::$DB->update(
			TableName::SERVICE_ACCOUNTS->table(),
			[ 'api_key_hash' => $this->get_api_key_hash(), 'updated_at' => $now->format( 'Y-m-d H:i:s' ) ],
			[ 'id' => $this->get_id() ]
		);

		if ( false === $result ) {
			throw new Exception( 'database_error', smliser__( 'Unable to save the API key.' ), [ 'status' => 500 ] );
		}

		$this->set_updated_at( $now );
	}

	/**
	 * Determine if service account exists in DB.
	 *
	 * @return bool
	 */
	public function exists() : bool {
		return $this->id > 0;
	}

	/**
	 * Get allowed statuses.
	 *
	 * @return array
	 */
	public static function get_allowed_statuses() : array {
		return [ self::STATUS_ACTIVE, self::STATUS_SUSPENDED, self::STATUS_DISABLED ];
	}

	/**
	 * Generate a secure API key for this service account.
	 *
	 * The API key consists of:
	 *  - raw key (bcrypt-protected for storage)
	 *  - minimal payload hinting (sa_id, owner_id, timestamp)
	 *  - HMAC signature for integrity
	 *
	 * @param int $length Length of random raw key in bytes (default 32)
	 * @return string Base64-url encoded API key for client
	 */
	private function generate_api_key( int $length = 32 ) : string {
		$raw_key = self::generate_secure_token( $length );

		// Hash the raw key with bcrypt for storage. A new key keeps the
		// account's identifier, so its avatar and logs stay linked to it.
		$this->set_api_key_hash( self::hash_password( $raw_key ) );

		if ( '' === $this->get_identifier() ) {
			$this->set_identifier( 'sa_' . self::generate_uuid_v4() );
		}

		$payload = [
			'sa_id'     => $this->get_identifier(),
			'owner_id'  => $this->get_owner_id(),
			'timestamp' => time()
		];

		$encoded_payload = \smliser_safe_json_encode( $payload );

		// Sign payload.
		$secret    = self::keyring_key( 'service_account_api_key' );
		$signature = self::hmac_hash( $encoded_payload, $secret, 'sha256' );
		
		// Return client API key.
		$api_key = sprintf( '%s.%s.%s', $encoded_payload, $signature, $raw_key );

		return self::base64url_encode( $api_key );
	}

	/**
	 * Verify a client API key and return a fully hydrated ServiceAccount.
	 *
	 * @param string $key Base64-url encoded API key
	 * @return static Fully hydrated ServiceAccount
	 * @throws \SmartLicenseServer\Exceptions\Exception If invalid or inactive
	 */
	public static function verify_api_key( string $key ) : static {
		$decoded = self::base64url_decode( $key );

		// Expect format: payload.signature.raw_key
		$parts = explode( '.', $decoded, 3 );
		if ( 3 !== count( $parts ) ) {
			throw new \SmartLicenseServer\Exceptions\Exception(
				'malformed_payload',
				smliser__( 'Malformed API key' ),
				['status' => 400]
			);
		}

		[$encoded_payload, $signature, $raw_key] = $parts;

		// Validate HMAC signature.
		$secret     = self::keyring_key( 'service_account_api_key' );
		$known_hash = self::hmac_hash( $encoded_payload, $secret, 'sha256' );
		if ( ! hash_equals( $known_hash, $signature ) ) {
			throw new \SmartLicenseServer\Exceptions\Exception(
				'signature_mismatch',
				smliser__( 'Invalid API key signature' ),
				['status' => 403]
			);
		}

		// Decode payload
		$payload = json_decode( $encoded_payload, true );
		
		if ( ! is_array( $payload ) || empty( $payload['sa_id'] ) ) {
			throw new \SmartLicenseServer\Exceptions\Exception(
				'invalid_payload',
				smliser__( 'Invalid API key payload' ),
				['status' => 400]
			);
		}

		// Hydrate ServiceAccount.
		$data = static::fetch_by( 'identifier', $payload['sa_id'], TableName::SERVICE_ACCOUNTS->table() );
		$sa   = $data ? static::from_array( $data ) : null;
		
		if ( ! $sa ) {
			throw new Exception(
				'invalid_credentials',
				smliser__( 'Invalid api key credentials.' ),
				['status' => 401]
			);
		}
		
		if ( ! $sa->can_authenticate() ) {
			throw new \SmartLicenseServer\Exceptions\Exception(
				'service_account_disabled',
				smliser__( 'Service account not active' ),
				['status' => 403]
			);
		}

		// Verify raw key against stored bcrypt hash.
		if ( ! $sa->has_api_key() || ! self::verify_password( $raw_key, $sa->get_api_key_hash() ) ) {
			throw new \SmartLicenseServer\Exceptions\Exception(
				'key_mismatch',
				smliser__( 'API cannot be verified.' ),
				['status' => 403]
			);
		}
		
		// Smart "Last Used" Update (Throttle to once every 5 minutes).
		$now       = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$last_used = $sa->get_last_used_at();
		
		if ( ! $last_used || ( $now->getTimestamp() - $last_used->getTimestamp() ) > 300 ) {
			$sa->set_last_used_at( $now )->save();
		}

		return $sa;
	}
}
