<?php
/**
 * SMTP connector contract.
 *
 * @package Callismart\MailClient\Smtp
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Smtp;

use Callismart\MailClient\Exceptions\EmailTransportException;

/**
 * Opens connections to SMTP servers.
 */
interface ConnectorInterface {
	/**
	 * Open a connection.
	 *
	 * @param string     $host         Host name or IP address (IPv6 without brackets).
	 * @param int        $port         TCP port.
	 * @param bool       $implicit_tls Negotiate TLS before the SMTP greeting (port 465 style).
	 * @param int        $timeout      Connect and read timeout in seconds.
	 * @param TlsOptions $tls          Certificate and protocol options for TLS.
	 * @return ConnectionInterface
	 * @throws EmailTransportException When the connection cannot be opened.
	 */
	public function connect( string $host, int $port, bool $implicit_tls, int $timeout, TlsOptions $tls ) : ConnectionInterface;
}
