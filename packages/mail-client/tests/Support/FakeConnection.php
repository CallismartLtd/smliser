<?php
/**
 * In-memory connection for the tests.
 *
 * @package Callismart\MailClient\Tests
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Tests\Support;

use Callismart\MailClient\Exceptions\EmailTransportException;
use Callismart\MailClient\Smtp\ConnectionInterface;

/**
 * Pipes bytes to a FakeSmtpServer and buffers its answers.
 */
final class FakeConnection implements ConnectionInterface {
	private string $buffer;

	private bool $open = true;

	public function __construct( private FakeSmtpServer $server ) {
		$this->buffer = $server->greeting();
	}

	public function write( string $data ) : void {
		if ( ! $this->open || $this->server->closed ) {
			throw new EmailTransportException( 'The SMTP server closed the connection.', 0, true );
		}

		$this->buffer .= $this->server->receive( $data );
	}

	public function read_line() : string {
		$pos = strpos( $this->buffer, "\n" );

		if ( false === $pos ) {
			// A real socket would block until the timeout here.
			throw new EmailTransportException( 'Timed out waiting for the SMTP server to reply.', 0, true );
		}

		$line         = substr( $this->buffer, 0, $pos );
		$this->buffer = substr( $this->buffer, $pos + 1 );

		return rtrim( $line, "\r" );
	}

	public function start_tls() : void {
		$this->server->tls_started();
	}

	public function is_encrypted() : bool {
		return $this->server->tls;
	}

	public function is_open() : bool {
		return $this->open && ! $this->server->closed;
	}

	public function close() : void {
		$this->open = false;
	}
}
