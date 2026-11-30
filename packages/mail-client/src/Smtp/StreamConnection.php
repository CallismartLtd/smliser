<?php
/**
 * Socket connection.
 *
 * @package Callismart\MailClient\Smtp
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Smtp;

use Callismart\MailClient\Exceptions\EmailTransportException;
use Callismart\MailClient\Translation;

/**
 * A PHP stream to an SMTP server.
 */
final class StreamConnection implements ConnectionInterface {
	/**
	 * Longest reply line accepted (RFC 5321 allows 512; some servers exceed it).
	 */
	private const MAX_LINE_BYTES = 65536;

	/**
	 * @var resource|null
	 */
	private $stream;

	/**
	 * @param resource   $stream    Connected stream.
	 * @param TlsOptions $tls       TLS options for STARTTLS.
	 * @param string     $host      Host, for the certificate name check.
	 * @param bool       $encrypted Whether TLS is already active (implicit TLS).
	 */
	public function __construct(
		$stream,
		private TlsOptions $tls,
		private string $host,
		private bool $encrypted = false
	) {
		$this->stream = $stream;
	}

	/**
	 * {@inheritDoc}
	 */
	public function write( string $data ) : void {
		$length  = strlen( $data );
		$written = 0;

		// fwrite() may write only part of the buffer, notably on TLS streams.
		while ( $written < $length ) {
			$result = null === $this->stream ? false : @fwrite( $this->stream, substr( $data, $written ) );

			if ( false === $result || 0 === $result ) {
				throw new EmailTransportException(
					Translation::__( 'Could not write to the SMTP server: the connection was lost.' ),
					0,
					true
				);
			}

			$written += $result;
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function read_line() : string {
		$line = '';

		while ( true ) {
			$chunk = null === $this->stream ? false : @fgets( $this->stream, 8192 );

			if ( false === $chunk ) {
				$meta = null === $this->stream ? [] : stream_get_meta_data( $this->stream );

				throw new EmailTransportException(
					! empty( $meta['timed_out'] )
						? Translation::__( 'Timed out waiting for the SMTP server to reply.' )
						: Translation::__( 'The SMTP server closed the connection.' ),
					0,
					true
				);
			}

			$line .= $chunk;

			if ( str_ends_with( $chunk, "\n" ) ) {
				return rtrim( $line, "\r\n" );
			}

			if ( strlen( $line ) > self::MAX_LINE_BYTES ) {
				throw new EmailTransportException(
					Translation::__( 'The SMTP server sent a reply line that is too long.' ),
					0,
					false
				);
			}
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function start_tls() : void {
		if ( null === $this->stream ) {
			throw new EmailTransportException( Translation::__( 'The SMTP server closed the connection.' ), 0, true );
		}

		$options = $this->tls->to_context_options( $this->host );

		if ( function_exists( 'stream_context_set_options' ) ) {
			stream_context_set_options( $this->stream, [ 'ssl' => $options ] ); // PHP 8.3+.
		} else {
			foreach ( $options as $name => $value ) {
				stream_context_set_option( $this->stream, 'ssl', $name, $value );
			}
		}

		$ok = self::capture_errors(
			fn () => stream_socket_enable_crypto( $this->stream, true, $this->tls->crypto_method() ),
			$warnings
		);

		if ( true !== $ok ) {
			$detail = trim( $warnings . ' ' . self::openssl_errors() );

			throw new EmailTransportException(
				'' !== $detail
					? sprintf(
						/* translators: %s: error details from OpenSSL */
						Translation::__( 'The TLS handshake with the SMTP server failed: %s' ),
						$detail
					)
					: Translation::__( 'The TLS handshake with the SMTP server failed.' ),
				0,
				false
			);
		}

		$this->encrypted = true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_encrypted() : bool {
		return $this->encrypted;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_open() : bool {
		return is_resource( $this->stream ) && ! feof( $this->stream );
	}

	/**
	 * {@inheritDoc}
	 */
	public function close() : void {
		if ( is_resource( $this->stream ) ) {
			@fclose( $this->stream );
		}

		$this->stream = null;
	}

	/**
	 * Run $operation and collect the PHP warnings it raises.
	 *
	 * @param callable    $operation
	 * @param string|null $warnings Receives the warnings, space separated.
	 * @return mixed The operation's result.
	 */
	public static function capture_errors( callable $operation, ?string &$warnings ) : mixed {
		$messages = [];

		set_error_handler( static function ( int $errno, string $message ) use ( &$messages ) : bool {
			$messages[] = preg_replace( '/^\w+\(\):\s*/', '', $message );
			return true;
		} );

		try {
			return $operation();
		} finally {
			restore_error_handler();
			$warnings = implode( ' ', array_unique( $messages ) );
		}
	}

	/**
	 * Drain and return OpenSSL's error queue.
	 *
	 * @return string
	 */
	public static function openssl_errors() : string {
		if ( ! function_exists( 'openssl_error_string' ) ) {
			return '';
		}

		$errors = [];
		while ( false !== ( $error = openssl_error_string() ) ) {
			$errors[] = $error;
		}

		return implode( ' ', array_unique( $errors ) );
	}

	/**
	 * Whether an error text points at a certificate problem (not worth retrying).
	 *
	 * @param string $detail
	 * @return bool
	 */
	public static function is_certificate_error( string $detail ) : bool {
		return 1 === preg_match( '/certificate|verify failed|peer name|self[- ]signed/i', $detail );
	}
}
