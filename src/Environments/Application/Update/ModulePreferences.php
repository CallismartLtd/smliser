<?php
/**
 * Module preferences class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Update
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Update;

use RuntimeException;
use SmartLicenseServer\RuntimeConfig;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * Stores encrypted marketplace credentials and per-module automatic-update choices.
 */
final class ModulePreferences {

	private const LICENSE_PREFIX = 'module_license_';
	private const AUTO_UPDATES_KEY = 'module_auto_updates';
	private const CIPHER_CONTEXT = 'smliser-module-license-v1';

	public function __construct(
		private Settings $settings,
		private RuntimeConfig $runtime
	) {}

	public function license( string $kind, string $slug ) : ?ModuleLicense {
		$stored = $this->settings->get( $this->license_setting( $kind, $slug ) );

		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}

		$binary = base64_decode( $stored, true );
		$nonce_size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

		if ( false === $binary || strlen( $binary ) <= $nonce_size ) {
			throw new RuntimeException( smliser__( 'The saved license credentials could not be read.' ) );
		}

		$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
			substr( $binary, $nonce_size ),
			$this->associated_data( $kind, $slug ),
			substr( $binary, 0, $nonce_size ),
			$this->encryption_key()
		);

		if ( false === $plain ) {
			throw new RuntimeException( smliser__( 'The saved license credentials could not be decrypted. Save them again.' ) );
		}

		$values = json_decode( $plain, true );

		if ( ! is_array( $values ) ) {
			throw new RuntimeException( smliser__( 'The saved license credentials could not be read.' ) );
		}

		if ( ! is_string( $values['license_key'] ?? null ) || ! is_string( $values['service_id'] ?? null ) || '' === trim( $values['license_key'] ) || '' === trim( $values['service_id'] ) ) {
			throw new RuntimeException( smliser__( 'The saved license credentials could not be read.' ) );
		}

		return new ModuleLicense( $values['license_key'], $values['service_id'] );
	}

	public function save_license( string $kind, string $slug, ModuleLicense $license ) : void {
		$setting = $this->license_setting( $kind, $slug );
		$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$plain = json_encode( [
			'license_key' => $license->license_key,
			'service_id'  => $license->service_id,
		], JSON_THROW_ON_ERROR );
		$cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
			$plain,
			$this->associated_data( $kind, $slug ),
			$nonce,
			$this->encryption_key()
		);
		if ( ! $this->settings->set( $setting, base64_encode( $nonce . $cipher ) ) ) {
			throw new RuntimeException( smliser__( 'The module preferences could not be saved.' ) );
		}
	}

	public function delete_license( string $kind, string $slug ) : void {
		$setting = $this->license_setting( $kind, $slug );

		if ( $this->settings->has( $setting ) && ! $this->settings->delete( $setting ) ) {
			throw new RuntimeException( smliser__( 'The module preferences could not be saved.' ) );
		}
	}

	public function has_license( string $kind, string $slug ) : bool {
		return null !== $this->license( $kind, $slug );
	}

	public function automatic_updates( string $kind, string $slug ) : bool {
		$value = $this->map( self::AUTO_UPDATES_KEY )[ $this->module_key( $kind, $slug ) ] ?? false;

		if ( ! is_bool( $value ) ) {
			throw new RuntimeException( smliser__( 'The saved module preferences could not be read.' ) );
		}

		return $value;
	}

	public function has_automatic_updates() : bool {
		foreach ( $this->map( self::AUTO_UPDATES_KEY ) as $enabled ) {
			if ( ! is_bool( $enabled ) ) {
				throw new RuntimeException( smliser__( 'The saved module preferences could not be read.' ) );
			}

			if ( $enabled ) {
				return true;
			}
		}

		return false;
	}

	public function set_automatic_updates( string $kind, string $slug, bool $enabled ) : void {
		$preferences = $this->map( self::AUTO_UPDATES_KEY );
		$key = $this->module_key( $kind, $slug );

		if ( $enabled ) {
			$preferences[ $key ] = true;
		} else {
			unset( $preferences[ $key ] );
		}

		$this->write_map( self::AUTO_UPDATES_KEY, $preferences );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function map( string $setting ) : array {
		$value = $this->settings->get( $setting, [] );

		if ( ! is_array( $value ) ) {
			throw new RuntimeException( smliser__( 'The saved module preferences could not be read.' ) );
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function write_map( string $setting, array $values ) : void {
		if ( ! $this->settings->set( $setting, $values ) ) {
			throw new RuntimeException( smliser__( 'The module preferences could not be saved.' ) );
		}
	}

	private function module_key( string $kind, string $slug ) : string {
		if ( ! in_array( $kind, [ 'theme', 'extension' ], true ) || 1 !== preg_match( '/\A[a-z0-9][a-z0-9-]*\z/D', $slug ) ) {
			throw new RuntimeException( smliser__( 'The module identity is invalid.' ) );
		}

		return $kind . ':' . $slug;
	}

	private function associated_data( string $kind, string $slug ) : string {
		return self::CIPHER_CONTEXT . ':' . $this->module_key( $kind, $slug );
	}

	private function license_setting( string $kind, string $slug ) : string {
		return self::LICENSE_PREFIX . hash( 'sha256', $this->module_key( $kind, $slug ) );
	}

	private function encryption_key() : string {
		if ( '' === $this->runtime->secret ) {
			throw new RuntimeException( smliser__( 'Module credentials cannot be encrypted because the application secret is missing.' ) );
		}

		return hash_hkdf( 'sha256', $this->runtime->secret, 32, self::CIPHER_CONTEXT, $this->runtime->salt );
	}
}
