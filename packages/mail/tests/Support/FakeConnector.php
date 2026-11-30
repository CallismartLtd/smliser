<?php
/**
 * In-memory connector for the tests.
 *
 * @package Callismart\Mail\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Mail\Tests\Support;

use Callismart\Mail\Smtp\ConnectionInterface;
use Callismart\Mail\Smtp\ConnectorInterface;
use Callismart\Mail\Smtp\TlsOptions;

/**
 * Hands out FakeConnections to new FakeSmtpServer instances.
 */
final class FakeConnector implements ConnectorInterface {
	/** @var FakeSmtpServer[] One per connection opened. */
	public array $servers = [];

	/** @var array<int, array<string, mixed>> Arguments of each connect() call. */
	public array $calls = [];

	/**
	 * @param array<string, mixed> $options FakeSmtpServer options.
	 */
	public function __construct( private array $options = [] ) {}

	public function connect( string $host, int $port, bool $implicit_tls, int $timeout, TlsOptions $tls ) : ConnectionInterface {
		$this->calls[]   = compact( 'host', 'port', 'implicit_tls', 'timeout', 'tls' );
		$server          = new FakeSmtpServer( $this->options );
		$server->tls     = $implicit_tls;
		$this->servers[] = $server;

		return new FakeConnection( $server );
	}

	/**
	 * The most recent server.
	 *
	 * @return FakeSmtpServer
	 */
	public function server() : FakeSmtpServer {
		return $this->servers[ count( $this->servers ) - 1 ];
	}
}
