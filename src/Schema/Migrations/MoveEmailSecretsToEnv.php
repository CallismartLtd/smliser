<?php
/**
 * Move email provider secrets to .env migration class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Schema\Migrations
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Migrations;

use Callismart\DBPrism\Migrations\AbstractMigration;
use Callismart\DBPrism\Migrations\Contracts\ReversibleMigrationInterface;
use SmartLicenseServer\Core\DotEnv;
use SmartLicenseServer\Environments\Application\Installation\EnvFileWriter;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Utils\Format;

/**
 * Move email provider secrets that older versions saved in the database to .env.
 *
 * EmailProvidersRegistry keeps secrets in .env since 0.5.0 and still reads
 * ones left in the database, moving them on a provider's next save. This
 * moves them all at once, so no secret is left in the database waiting
 * for a save that may never come.
 *
 * up() writes each secret to .env (unless .env already holds a value for
 * it, which the registry would use anyway) and removes it from the
 * database. The snapshot records which entries moved, never their values,
 * so no secret is copied to another table.
 *
 * down() copies the current .env value of each moved entry back to the
 * database, then clears the .env entries up() created. A secret changed
 * after up() is restored with its new value, which is what an older
 * version, reading only the database, needs. A database value that .env
 * already overrode before up() was never used, so it is dropped, not
 * restored.
 *
 * When .env does not exist or cannot be written, nothing is moved and the
 * migration still completes: those secrets keep working from the database
 * and move when the provider is next saved. A migration cannot know the
 * provider classes of extensions, so only the built-in providers' secrets
 * move here; others move on save.
 */
final class MoveEmailSecretsToEnv extends AbstractMigration implements ReversibleMigrationInterface {

	/**
	 * Settings row that holds every provider's settings.
	 */
	private const OPTION_NAME = 'email_providers_options';

	/**
	 * Built-in provider secrets and their .env names, as of this migration.
	 *
	 * Frozen here rather than read from EmailProvidersRegistry, so later
	 * changes to the registry cannot change what this migration did.
	 *
	 * @var array<string, array<string, string>>
	 */
	private const SECRETS = [
		'smtp'       => [ 'password' => 'SMLISER_SMTP_PASSWORD' ],
		'brevo'      => [ 'api_key' => 'SMLISER_BREVO_API_KEY' ],
		'sendgrid'   => [ 'api_key' => 'SMLISER_SENDGRID_API_KEY' ],
		'mailgun'    => [ 'api_key' => 'SMLISER_MAILGUN_API_KEY' ],
		'postmark'   => [ 'server_token' => 'SMLISER_POSTMARK_SERVER_TOKEN' ],
		'resend'     => [ 'api_key' => 'SMLISER_RESEND_API_KEY' ],
		'amazon_ses' => [
			'access_key' => 'SMLISER_AWS_ACCESS_KEY_ID',
			'secret_key' => 'SMLISER_AWS_SECRET_ACCESS_KEY',
		],
	];

	/**
	 * The .env file to use instead of SMLISER_ROOT/.env (tests).
	 *
	 * @var string|null
	 */
	public static ?string $env_file = null;

	public static function get_description() : string {
		return smliser__( 'Move email provider secrets from the database to the .env file' );
	}

	public function up() : void {
		$snapshots = new MigrationSnapshotStore( $this->database() );
		$options   = $this->read_options();
		$env_file  = $this->env_file();

		if ( [] === $options || ! $this->env_is_writable( $env_file ) ) {
			if ( [] !== $this->secrets_in( $options ) ) {
				error_log( sprintf( 'Smart License Server: email provider secrets stay in the database until saved again, because %s cannot be written.', $env_file ) );
			}

			$snapshots->complete( self::class );
			return;
		}

		$env     = $this->read_env( $env_file );
		$writes  = [];
		$changed = $options;

		foreach ( $this->secrets_in( $options ) as [ $provider, $setting, $env_key, $value ] ) {
			$current = $this->to_string( $env[ $env_key ] ?? '' );
			$create  = '' === $current;

			// Record the move before making it; re-running up() keeps the first record.
			$snapshots->capture(
				self::class,
				$provider . '.' . $setting,
				[ 'provider' => $provider, 'setting' => $setting, 'env_key' => $env_key, 'env_was_empty' => $create ],
				[ 'in_database' => false ]
			);

			if ( $create ) {
				$writes[ $env_key ] = $value;
			}

			unset( $changed[ $provider ][ $setting ] );
		}

		// .env first: if the database write then fails, the secret is in both
		// places, which still works, and a re-run finishes the move.
		if ( [] !== $writes && ! $this->write_env( $env_file, $writes ) ) {
			throw new \RuntimeException( sprintf( 'Could not write the email provider secrets to %s.', $env_file ) );
		}

		if ( $changed !== $options ) {
			$this->write_options( $changed );
		}

		$snapshots->complete( self::class );
	}

	public function down() : void {
		$snapshots = new MigrationSnapshotStore( $this->database() );
		$records   = $snapshots->rows( self::class );

		if ( [] === $records ) {
			$snapshots->clear( self::class );
			return;
		}

		$env_file = $this->env_file();
		$env      = is_file( $env_file ) ? $this->read_env( $env_file ) : [];
		$options  = $this->read_options();
		$restored = $options;
		$clear    = [];

		foreach ( $records as $record ) {
			$before   = $record['before'];
			$provider = (string) ( $before['provider'] ?? '' );
			$setting  = (string) ( $before['setting'] ?? '' );
			$env_key  = (string) ( $before['env_key'] ?? '' );

			if ( '' === $provider || '' === $setting || '' === $env_key ) {
				continue;
			}

			$value = $this->to_string( $env[ $env_key ] ?? '' );

			// Saved to the database again since (e.g. by an older version): keep that.
			if ( '' !== $value && ! isset( $restored[ $provider ][ $setting ] ) ) {
				$restored[ $provider ]             = is_array( $restored[ $provider ] ?? null ) ? $restored[ $provider ] : [];
				$restored[ $provider ][ $setting ] = $value;
			}

			if ( ! empty( $before['env_was_empty'] ) ) {
				$clear[ $env_key ] = '';
			}
		}

		// Database first, so a secret is never in neither place.
		if ( $restored !== $options ) {
			$this->write_options( $restored );
		}

		if ( [] !== $clear && ( ! $this->env_is_writable( $env_file ) || ! $this->write_env( $env_file, $clear ) ) ) {
			error_log( sprintf( 'Smart License Server: the email provider secrets are back in the database, but could not be removed from %s.', $env_file ) );
		}

		$snapshots->clear( self::class );
	}

	/**
	 * The secrets saved in the database: [ provider, setting, .env name, value ].
	 *
	 * @param array<string, mixed> $options
	 * @return list<array{0: string, 1: string, 2: string, 3: string}>
	 */
	private function secrets_in( array $options ) : array {
		$found = [];

		foreach ( self::SECRETS as $provider => $settings ) {
			$saved = $options[ $provider ] ?? null;

			if ( ! is_array( $saved ) ) {
				continue;
			}

			foreach ( $settings as $setting => $env_key ) {
				if ( ! array_key_exists( $setting, $saved ) ) {
					continue;
				}

				$value = $this->to_string( $saved[ $setting ] );

				// An empty secret moves nothing, but is still removed from the database.
				$found[] = [ $provider, $setting, $env_key, $value ];
			}
		}

		return $found;
	}

	/**
	 * The decoded settings row, or [] when there is none.
	 *
	 * @return array<string, mixed>
	 */
	private function read_options() : array {
		$select = $this->query()
			->select( 'option_value' )
			->from( TableName::OPTIONS->table() )
			->where( 'option_name', '=', self::OPTION_NAME )
			->limit( 1 );

		$raw   = $this->database()->get_var( $select->build(), $select->get_bindings() );
		$value = null === $raw ? [] : Format::decode( $raw );

		return is_array( $value ) ? $value : [];
	}

	/**
	 * Replace the settings row, encoded the way SettingsAPI\Providers\Options stores it.
	 *
	 * @param array<string, mixed> $options
	 */
	private function write_options( array $options ) : void {
		$update = $this->query()
			->update( TableName::OPTIONS->table() )
			->set( [ 'option_value' => Format::encode( $options, Format::ENCODING_PHP ) ] )
			->where( 'option_name', '=', self::OPTION_NAME );

		if ( false === $this->database()->execute( $update->build(), $update->get_bindings() ) ) {
			throw new \RuntimeException( 'Could not update the email provider settings.' );
		}
	}

	/**
	 * The .env file.
	 *
	 * @return string
	 */
	private function env_file() : string {
		return self::$env_file ?? ( \defined( 'SMLISER_ROOT' ) ? \SMLISER_ROOT . '.env' : '' );
	}

	/**
	 * Whether .env exists and can be written.
	 *
	 * @param string $file
	 * @return bool
	 */
	private function env_is_writable( string $file ) : bool {
		return '' !== $file && is_file( $file ) && is_writable( $file ) && is_writable( dirname( $file ) );
	}

	/**
	 * Parsed .env values.
	 *
	 * @param string $file
	 * @return array<string, mixed>
	 */
	private function read_env( string $file ) : array {
		return ( new DotEnv( dirname( $file ) ) )->parse( basename( $file ) );
	}

	/**
	 * Write values to .env, keeping its comments and order.
	 *
	 * @param string                $file
	 * @param array<string, string> $values
	 * @return bool
	 */
	private function write_env( string $file, array $values ) : bool {
		try {
			return ( new EnvFileWriter( $file, $this->filesystem() ) )->set_multiple( $values )->save();
		} catch ( \RuntimeException ) {
			return false;
		}
	}

	/**
	 * The filesystem API; migrations can run before the application sets it up.
	 *
	 * @return FileSystem
	 */
	private function filesystem() : FileSystem {
		try {
			return FileSystem::instance();
		} catch ( \RuntimeException ) {
			return FileSystem::instance(
				new DirectFileSystem(
					\defined( 'SMLISER_FILE_PERMISSION' ) ? \SMLISER_FILE_PERMISSION : 0644,
					\defined( 'SMLISER_DIR_PERMISSION' ) ? \SMLISER_DIR_PERMISSION : 0755
				)
			);
		}
	}

	/**
	 * A stored or parsed value as a string.
	 *
	 * @param mixed $value
	 * @return string
	 */
	private function to_string( mixed $value ) : string {
		return match ( true ) {
			true === $value     => 'true',
			false === $value    => 'false',
			is_scalar( $value ) => (string) $value,
			default             => '',
		};
	}
}
