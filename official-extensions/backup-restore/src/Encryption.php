<?php
/**
 * Optional encryption for backup archives.
 *
 * Encryption wraps an archive file (or stream) with AES-256-GCM authenticated
 * encryption. A per-backup random data key is encrypted with either an
 * installation key (stored in SMLISER_CONTROL_DIR, outside backups) or a
 * per-backup passphrase-derived key. Key material is never included in
 * backups; losing the key means the backup is unrecoverable.
 *
 * @package Callismart\BackupRestore
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore;

use SodiumException;

/**
 * Encrypts and decrypts backup archive files.
 *
 * Format (encrypted file):
 *   4 bytes  magic   "SBEN" (Smliser Backup ENcrypted)
 *   2 bytes  version 0x0001
 *   1 byte   algorithm (0x01 = aes-256-gcm)
 *   1 byte   kdf       (0x01 = argon2id)
 *   16 bytes salt      random KDF salt
 *   3 bytes  nonce prefix length (nonce is 12 bytes for GCM)
 *   12 bytes nonce
 *   16 bytes tag       GCM authentication tag
 *   4 bytes  encrypted data key length N
 *   N bytes  encrypted data key (encrypted with key-encryption key)
 *   ...      ciphertext (encrypted archive bytes)
 *
 * The key-encryption key is either:
 *   - the installation key (32 random bytes stored in SMLISER_CONTROL_DIR),
 *   - or Argon2id(passphrase, salt).
 */
final class Encryption {

	public const MAGIC = 'SBEN';
	public const VERSION = 1;
	public const ALGO_AES_256_GCM = 0x01;
	public const KDF_ARGON2ID = 0x01;

	/**
	 * Install key path inside SMLISER_CONTROL_DIR.
	 */
	public const INSTALL_KEY_FILE = 'backup-install.key';

	/**
	 * @var string|null Installation key (32 bytes), null until loaded.
	 */
	private ?string $installKey = null;

	/**
	 * @var string|null Per-backup passphrase, null when using install key.
	 */
	private ?string $passphrase = null;

	/**
	 * @var bool Whether encryption is enabled.
	 */
	private bool $enabled = false;

	public function __construct( private string $controlDir ) {}

	/**
	 * Enable encryption using the installation key.
	 *
	 * The key is created on first use and stored in SMLISER_CONTROL_DIR.
	 * It is never included in backups.
	 *
	 * @return void
	 * @throws \RuntimeException When the key cannot be created or read.
	 */
	public function useInstallationKey() : void {
		$this->enabled   = true;
		$this->passphrase = null;
		$this->installKey = $this->loadOrCreateInstallKey();
	}

	/**
	 * Enable encryption using a per-backup passphrase.
	 *
	 * @param string $passphrase The passphrase; must be remembered by the admin.
	 * @return void
	 */
	public function usePassphrase( string $passphrase ) : void {
		$this->enabled   = true;
		$this->passphrase = $passphrase;
		$this->installKey = null;
	}

	/**
	 * Disable encryption.
	 *
	 * @return void
	 */
	public function disable() : void {
		$this->enabled   = false;
		$this->passphrase = null;
		$this->installKey = null;
	}

	/**
	 * Whether encryption is enabled.
	 *
	 * @return bool
	 */
	public function enabled() : bool {
		return $this->enabled;
	}

	/**
	 * Encrypt a file, writing the encrypted output to $outputPath.
	 *
	 * @param string $inputPath  Path to the plaintext archive file.
	 * @param string $outputPath Path for the encrypted output file.
	 * @return void
	 * @throws \RuntimeException When encryption fails.
	 */
	public function encryptFile( string $inputPath, string $outputPath ) : void {
		if ( ! $this->enabled ) {
			@copy( $inputPath, $outputPath );
			return;
		}

		$plaintext = file_get_contents( $inputPath );
		if ( false === $plaintext ) {
			throw new \RuntimeException( smliser__( 'Cannot read the archive for encryption.' ) );
		}

		$encrypted = $this->encryptString( $plaintext );
		if ( false === file_put_contents( $outputPath, $encrypted ) ) {
			throw new \RuntimeException( smliser__( 'Cannot write the encrypted archive.' ) );
		}
	}

	/**
	 * Decrypt a file, writing the plaintext output to $outputPath.
	 *
	 * @param string $inputPath  Path to the encrypted archive file.
	 * @param string $outputPath Path for the plaintext output file.
	 * @return void
	 * @throws \RuntimeException When decryption fails (wrong key or corrupted file).
	 */
	public function decryptFile( string $inputPath, string $outputPath ) : void {
		if ( ! $this->enabled ) {
			@copy( $inputPath, $outputPath );
			return;
		}

		$ciphertext = file_get_contents( $inputPath );
		if ( false === $ciphertext ) {
			throw new \RuntimeException( smliser__( 'Cannot read the encrypted archive.' ) );
		}

		$plaintext = $this->decryptString( $ciphertext );
		if ( false === file_put_contents( $outputPath, $plaintext ) ) {
			throw new \RuntimeException( smliser__( 'Cannot write the decrypted archive.' ) );
		}
	}

	/**
	 * Encrypt a string and return the encrypted binary.
	 *
	 * @param string $plaintext
	 * @return string
	 * @throws \RuntimeException
	 */
	private function encryptString( string $plaintext ) : string {
		$dataKey = random_bytes( 32 ); // per-backup data key

		$nonce = random_bytes( 12 );
		$ciphertext = sodium_crypto_aead_aes256gcm_encrypt(
			$plaintext,
			'', // no additional data
			$nonce,
			$dataKey
		);

		$salt = random_bytes( 16 );
		$kek = $this->keyEncryptionKey( $salt );
		$encryptedKey = $this->encryptKey( $dataKey, $kek );

		$out = '';
		$out .= self::MAGIC;
		$out .= pack( 'n', self::VERSION );
		$out .= pack( 'C', self::ALGO_AES_256_GCM );
		$out .= pack( 'C', self::KDF_ARGON2ID );
		$out .= $salt;
		$out .= $nonce;
		$out .= pack( 'N', strlen( $encryptedKey ) );
		$out .= $encryptedKey;
		$out .= $ciphertext;

		return $out;
	}

	/**
	 * Decrypt an encrypted binary and return the plaintext string.
	 *
	 * @param string $ciphertext
	 * @return string
	 * @throws \RuntimeException
	 */
	private function decryptString( string $ciphertext ) : string {
		if ( strlen( $ciphertext ) < 4 + 2 + 1 + 1 + 16 + 12 + 4 ) {
			throw new \RuntimeException( smliser__( 'Encrypted archive is too short.' ) );
		}

		$pos = 0;

		$magic = substr( $ciphertext, $pos, 4 ); $pos += 4;
		if ( self::MAGIC !== $magic ) {
			throw new \RuntimeException( smliser__( 'Not an encrypted backup archive.' ) );
		}

		$version = unpack( 'n', substr( $ciphertext, $pos, 2 ) )[1]; $pos += 2;
		if ( self::VERSION !== $version ) {
			throw new \RuntimeException( smliser__( 'Unsupported encryption version.' ) );
		}

		$algo = ord( substr( $ciphertext, $pos, 1 ) ); $pos += 1;
		if ( self::ALGO_AES_256_GCM !== $algo ) {
			throw new \RuntimeException( smliser__( 'Unsupported encryption algorithm.' ) );
		}

		$kdf = ord( substr( $ciphertext, $pos, 1 ) ); $pos += 1;
		if ( self::KDF_ARGON2ID !== $kdf ) {
			throw new \RuntimeException( smliser__( 'Unsupported key derivation.' ) );
		}

		$salt = substr( $ciphertext, $pos, 16 ); $pos += 16;
		$nonce = substr( $ciphertext, $pos, 12 ); $pos += 12;

		$keyLen = unpack( 'N', substr( $ciphertext, $pos, 4 ) )[1]; $pos += 4;
		$encryptedKey = substr( $ciphertext, $pos, $keyLen ); $pos += $keyLen;
		$encryptedArchive = substr( $ciphertext, $pos );

		$kek = $this->keyEncryptionKey( $salt );
		$dataKey = $this->decryptKey( $encryptedKey, $kek );

		try {
			return sodium_crypto_aead_aes256gcm_decrypt(
				$encryptedArchive,
				'',
				$nonce,
				$dataKey
			);
		} catch ( SodiumException $e ) {
			throw new \RuntimeException( smliser__( 'Decryption failed: the key is wrong or the archive is corrupted.' ), 0, $e );
		}
	}

	/**
	 * Derive or load the key-encryption key (KEK).
	 *
	 * @param string $salt
	 * @return string 32-byte KEK
	 * @throws \RuntimeException
	 */
	private function keyEncryptionKey( string $salt ) : string {
		if ( null !== $this->installKey ) {
			return $this->installKey;
		}

		if ( null !== $this->passphrase && '' !== $this->passphrase ) {
			return sodium_crypto_pwhash_argon2id(
				32,
				$this->passphrase,
				$salt,
				sodium_crypto_pwhash_argon2id_opslimit_moderate(),
				sodium_crypto_pwhash_argon2id_memlimit_moderate()
			);
		}

		throw new \RuntimeException( smliser__( 'No encryption key is configured.' ) );
	}

	/**
	 * Encrypt a data key with the KEK (XChaCha20-Poly1305).
	 *
	 * @param string $dataKey 32 bytes
	 * @param string $kek     32 bytes
	 * @return string
	 */
	private function encryptKey( string $dataKey, string $kek ) : string {
		$nonce = random_bytes( 24 );
		return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
			$dataKey,
			'',
			$nonce,
			$kek
		);
	}

	/**
	 * Decrypt a data key.
	 *
	 * @param string $encryptedKey
	 * @param string $kek 32 bytes
	 * @return string
	 * @throws \RuntimeException
	 */
	private function decryptKey( string $encryptedKey, string $kek ) : string {
		if ( strlen( $encryptedKey ) < 24 + 16 ) {
			throw new \RuntimeException( smliser__( 'Encrypted data key is malformed.' ) );
		}

		$nonce = substr( $encryptedKey, 0, 24 );
		$ciphertext = substr( $encryptedKey, 24 );

		try {
			return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
				$ciphertext,
				'',
				$nonce,
				$kek
			);
		} catch ( SodiumException $e ) {
			throw new \RuntimeException( smliser__( 'Cannot unwrap the data key.' ), 0, $e );
		}
	}

	/**
	 * Load the installation key from SMLISER_CONTROL_DIR, or create it.
	 *
	 * @return string 32-byte key
	 * @throws \RuntimeException
	 */
	private function loadOrCreateInstallKey() : string {
		$file = rtrim( $this->controlDir, '/\\' ) . '/' . self::INSTALL_KEY_FILE;

		if ( is_file( $file ) ) {
			$key = file_get_contents( $file );
			if ( false === $key || 32 !== strlen( $key ) ) {
				throw new \RuntimeException( smliser__( 'Installation backup key is damaged.' ) );
			}
			return $key;
		}

		$dir = dirname( $file );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
			throw new \RuntimeException( smliser__( 'Cannot create the control directory for the backup key.' ) );
		}

		$key = random_bytes( 32 );
		if ( false === file_put_contents( $file, $key, LOCK_EX ) ) {
			throw new \RuntimeException( smliser__( 'Cannot write the installation backup key.' ) );
		}

		@chmod( $file, 0600 );

		return $key;
	}
}
