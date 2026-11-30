<?php
/**
 * SMTP connection contract.
 *
 * @package Callismart\MailClient\Smtp
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Smtp;

use Callismart\MailClient\Exceptions\EmailTransportException;

/**
 * A byte stream to an SMTP server.
 *
 * SMTPProvider speaks the protocol; implementations only move bytes, which
 * keeps the protocol testable without a network.
 */
interface ConnectionInterface {
	/**
	 * Write all of $data to the server.
	 *
	 * @param string $data
	 * @return void
	 * @throws EmailTransportException When the write fails.
	 */
	public function write( string $data ) : void;

	/**
	 * Read one line from the server, without its line ending.
	 *
	 * @return string
	 * @throws EmailTransportException On timeout or when the server closed the connection.
	 */
	public function read_line() : string;

	/**
	 * Upgrade the connection to TLS (after a successful STARTTLS reply).
	 *
	 * @return void
	 * @throws EmailTransportException When the TLS handshake fails.
	 */
	public function start_tls() : void;

	/**
	 * Whether the connection is encrypted.
	 *
	 * @return bool
	 */
	public function is_encrypted() : bool;

	/**
	 * Whether the connection still looks usable.
	 *
	 * @return bool
	 */
	public function is_open() : bool;

	/**
	 * Close the connection. Safe to call more than once.
	 *
	 * @return void
	 */
	public function close() : void;
}
