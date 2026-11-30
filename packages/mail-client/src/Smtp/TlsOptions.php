<?php
/**
 * TLS options for SMTP connections.
 *
 * @package Callismart\MailClient\Smtp
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Smtp;

/**
 * How the server certificate is checked and which protocol versions are allowed.
 */
final class TlsOptions {
	/**
	 * @param bool   $verify_peer Verify the certificate chain and the host name.
	 * @param string $peer_name   Name expected on the certificate; '' uses the host.
	 * @param string $ca_file     PEM CA bundle; '' uses the system store.
	 * @param bool   $allow_legacy Allow TLS 1.0/1.1 and weak ciphers (OpenSSL security level 0), for old servers.
	 */
	public function __construct(
		public readonly bool $verify_peer = true,
		public readonly string $peer_name = '',
		public readonly string $ca_file = '',
		public readonly bool $allow_legacy = false,
	) {}

	/**
	 * The PHP "ssl" stream context options.
	 *
	 * @param string $host Host the connection goes to.
	 * @return array<string, mixed>
	 */
	public function to_context_options( string $host ) : array {
		$options = [
			'verify_peer'       => $this->verify_peer,
			'verify_peer_name'  => $this->verify_peer,
			'allow_self_signed' => ! $this->verify_peer,
			'peer_name'         => '' !== $this->peer_name ? $this->peer_name : $host,
			'SNI_enabled'       => true,
			'crypto_method'     => $this->crypto_method(),
		];

		if ( '' !== $this->ca_file ) {
			$options['cafile'] = $this->ca_file;
		}

		if ( $this->allow_legacy ) {
			$options['security_level'] = 0;
			$options['ciphers']        = 'DEFAULT:@SECLEVEL=0';
		}

		return $options;
	}

	/**
	 * TLS versions to offer.
	 *
	 * By default every version the local OpenSSL allows (normally 1.2 and 1.3).
	 * Legacy mode adds 1.0 and 1.1 explicitly; the lowered security level is
	 * what lets OpenSSL 3 actually negotiate them.
	 *
	 * @return int
	 */
	public function crypto_method() : int {
		$method = STREAM_CRYPTO_METHOD_TLS_CLIENT
			| STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
			| STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

		if ( $this->allow_legacy ) {
			$method |= STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT;
		}

		return $method;
	}
}
