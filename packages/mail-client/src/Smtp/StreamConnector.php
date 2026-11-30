<?php
/**
 * Socket connector.
 *
 * @package Callismart\MailClient\Smtp
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Smtp;

use Callismart\MailClient\Exceptions\EmailTransportException;
use Callismart\MailClient\Translation;

/**
 * Opens TCP or implicit-TLS connections with PHP streams.
 */
final class StreamConnector implements ConnectorInterface {
	/**
	 * {@inheritDoc}
	 */
	public function connect( string $host, int $port, bool $implicit_tls, int $timeout, TlsOptions $tls ) : ConnectionInterface {
		$address = ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? "[{$host}]" : $host ) . ':' . $port;
		$context = stream_context_create( [ 'ssl' => $tls->to_context_options( $host ) ] );
		$scheme  = $implicit_tls ? 'ssl://' : 'tcp://';
		$errno   = 0;
		$errstr  = '';

		$stream = StreamConnection::capture_errors(
			static function () use ( $scheme, $address, $timeout, $context, &$errno, &$errstr ) {
				return stream_socket_client( $scheme . $address, $errno, $errstr, (float) $timeout, STREAM_CLIENT_CONNECT, $context );
			},
			$warnings
		);

		if ( false === $stream ) {
			$detail = trim( implode( ' ', array_filter( [ $errstr, $warnings, StreamConnection::openssl_errors() ] ) ) );

			$message = '' !== $detail
				? sprintf(
					/* translators: 1: host, 2: port, 3: error details from the system */
					Translation::__( 'Could not connect to the SMTP server %1$s:%2$d: %3$s' ),
					$host,
					$port,
					$detail
				)
				: sprintf(
					/* translators: 1: host, 2: port */
					Translation::__( 'Could not connect to the SMTP server %1$s:%2$d.' ),
					$host,
					$port
				);

			throw new EmailTransportException( $message, 0, ! StreamConnection::is_certificate_error( $detail ) );
		}

		stream_set_timeout( $stream, $timeout );

		return new StreamConnection( $stream, $tls, $host, $implicit_tls );
	}
}
