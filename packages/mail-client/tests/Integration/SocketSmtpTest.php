<?php
/**
 * SMTP over real sockets and TLS.
 *
 * Starts the fixture server in a child process, so STARTTLS, implicit TLS
 * and certificate checks run through OpenSSL exactly as in production.
 *
 * @package Callismart\MailClient\Tests
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Tests\Integration;

use Callismart\MailClient\EmailMessage;
use Callismart\MailClient\Exceptions\EmailTransportException;
use Callismart\MailClient\Providers\SMTPProvider;
use Callismart\MailClient\Tests\Support\FakeSmtpServer;
use PHPUnit\Framework\TestCase;

final class SocketSmtpTest extends TestCase {

	private static string $dir = '';

	/**
	 * Running fixture: process handle and pipes.
	 *
	 * @var array{process: resource, stdout: resource}|null
	 */
	private ?array $fixture = null;

	public static function setUpBeforeClass() : void {
		if ( ! extension_loaded( 'openssl' ) || ! function_exists( 'proc_open' ) ) {
			return;
		}

		self::$dir = sys_get_temp_dir() . '/mail-client-tls-' . bin2hex( random_bytes( 4 ) );
		mkdir( self::$dir );

		$config = self::$dir . '/openssl.cnf';
		file_put_contents( $config, implode( "\n", [
			'[req]',
			'distinguished_name = dn',
			'[dn]',
			'[ca]',
			'basicConstraints = critical,CA:TRUE',
			'keyUsage = critical,keyCertSign,cRLSign',
			'[server]',
			'basicConstraints = CA:FALSE',
			'subjectAltName = DNS:localhost',
			'',
		] ) );

		$args = static fn ( string $section ) : array => [ 'config' => $config, 'x509_extensions' => $section, 'digest_alg' => 'sha256' ];
		$key  = static fn () => openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $config ] );

		// A private CA and a server certificate for "localhost" it signed.
		$ca_key  = $key();
		$ca_cert = openssl_csr_sign( openssl_csr_new( [ 'commonName' => 'Mail Client Test CA' ], $ca_key, $args( 'ca' ) ), null, $ca_key, 2, $args( 'ca' ), 1 );
		$srv_key = $key();
		$srv     = openssl_csr_sign( openssl_csr_new( [ 'commonName' => 'localhost' ], $srv_key, $args( 'server' ) ), $ca_cert, $ca_key, 2, $args( 'server' ), 2 );

		// A self-signed certificate for "localhost".
		$self_key = $key();
		$self     = openssl_csr_sign( openssl_csr_new( [ 'commonName' => 'localhost' ], $self_key, $args( 'server' ) ), null, $self_key, 2, $args( 'server' ), 3 );

		openssl_x509_export_to_file( $ca_cert, self::$dir . '/ca.pem' );
		openssl_x509_export_to_file( $srv, self::$dir . '/server.pem' );
		openssl_pkey_export_to_file( $srv_key, self::$dir . '/server.key', null, [ 'config' => $config ] );
		openssl_x509_export_to_file( $self, self::$dir . '/self.pem' );
		openssl_pkey_export_to_file( $self_key, self::$dir . '/self.key', null, [ 'config' => $config ] );
	}

	public static function tearDownAfterClass() : void {
		if ( '' !== self::$dir && is_dir( self::$dir ) ) {
			array_map( 'unlink', glob( self::$dir . '/*' ) ?: [] );
			rmdir( self::$dir );
		}
	}

	protected function setUp() : void {
		if ( '' === self::$dir ) {
			$this->markTestSkipped( 'Needs ext-openssl and proc_open().' );
		}
	}

	protected function tearDown() : void {
		if ( null !== $this->fixture ) {
			proc_terminate( $this->fixture['process'] );
			proc_close( $this->fixture['process'] );
			$this->fixture = null;
		}
	}

	/**
	 * Start the fixture server; returns its port.
	 *
	 * @param array<string, mixed> $options
	 * @return int
	 */
	private function serve( array $options ) : int {
		$options += [ 'cert' => self::$dir . '/server.pem', 'key' => self::$dir . '/server.key' ];

		$process = proc_open(
			[ PHP_BINARY, __DIR__ . '/Fixtures/socket-server.php', json_encode( $options ) ],
			[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'file', self::$dir . '/server.log', 'a' ] ],
			$pipes
		);

		$this->assertIsResource( $process );
		$this->fixture = [ 'process' => $process, 'stdout' => $pipes[1] ];

		$line = (string) fgets( $pipes[1] );
		$this->assertMatchesRegularExpression( '/^PORT \d+$/', trim( $line ), 'Fixture did not start: ' . $line );

		return (int) substr( trim( $line ), 5 );
	}

	/**
	 * Wait for the fixture to finish and return its session summaries.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function summary() : array {
		$line = (string) fgets( $this->fixture['stdout'] );
		return json_decode( $line, true ) ?: [];
	}

	/**
	 * A provider for the fixture.
	 *
	 * @param int                  $port
	 * @param array<string, mixed> $settings
	 * @return SMTPProvider
	 */
	private function provider( int $port, array $settings ) : SMTPProvider {
		$provider = new SMTPProvider( 'Test', 'sender@example.com' );
		$provider->set_settings( $settings + [
			'host'          => 'localhost',
			'port'          => $port,
			'timeout'       => 5,
			'helo_hostname' => 'client.example.com',
			'tls_ca_file'   => self::$dir . '/ca.pem',
		] );

		return $provider;
	}

	private function message() : EmailMessage {
		return new EmailMessage( [
			'to'      => 'rcpt@example.org',
			'subject' => 'Integration',
			'body'    => '<p>Hello over TLS</p>',
			'text'    => 'Hello over TLS',
		] );
	}

	public function test_starttls_with_private_ca_and_login() : void {
		$port     = $this->serve( [ 'starttls' => true, 'auth_after_tls' => 'PLAIN LOGIN' ] );
		$provider = $this->provider( $port, [
			'encryption' => 'starttls',
			'username'   => FakeSmtpServer::USER,
			'password'   => FakeSmtpServer::PASSWORD,
		] );

		$this->assertTrue( $provider->send( $this->message() )->is_success() );
		$provider->close();

		$session = $this->summary()[0];
		$this->assertTrue( $session['tls'] );
		$this->assertTrue( $session['auth_ok'] );
		$this->assertStringContainsString( 'Hello over TLS', $session['messages'][0] );
	}

	public function test_implicit_tls() : void {
		$port     = $this->serve( [ 'implicit_tls' => true, 'auth' => 'PLAIN' ] );
		$provider = $this->provider( $port, [
			'encryption' => 'ssl',
			'username'   => FakeSmtpServer::USER,
			'password'   => FakeSmtpServer::PASSWORD,
		] );

		$provider->send( $this->message() );
		$provider->close();

		$this->assertTrue( $this->summary()[0]['auth_ok'] );
	}

	public function test_large_message_over_tls_is_not_truncated() : void {
		$file = self::$dir . '/big.bin';
		file_put_contents( $file, random_bytes( 3 * 1024 * 1024 ) );

		$port     = $this->serve( [ 'implicit_tls' => true ] );
		$provider = $this->provider( $port, [ 'encryption' => 'ssl' ] );

		$provider->send( new EmailMessage( [
			'to'          => 'rcpt@example.org',
			'subject'     => 'Big',
			'body'        => '<p>Big</p>',
			'attachments' => [ $file ],
		] ) );
		$provider->close();

		$raw   = $this->summary()[0]['messages'][0];
		$start = strpos( $raw, "\r\n\r\n", (int) strpos( $raw, 'Content-Disposition: attachment' ) ) + 4;
		$end   = strpos( $raw, "\r\n\r\n--", $start );
		$body  = substr( $raw, $start, $end - $start );

		$this->assertSame( md5_file( $file ), md5( (string) base64_decode( str_replace( "\r\n", '', $body ) ) ) );
	}

	public function test_untrusted_certificate_is_rejected() : void {
		$port     = $this->serve( [ 'implicit_tls' => true, 'cert' => self::$dir . '/self.pem', 'key' => self::$dir . '/self.key' ] );
		$provider = $this->provider( $port, [ 'encryption' => 'ssl' ] );

		try {
			$provider->send( $this->message() );
			$this->fail( 'A self-signed certificate must not be trusted by default.' );
		} catch ( EmailTransportException $e ) {
			$this->assertMatchesRegularExpression( '/certificate|verify/i', $e->getMessage() );
			$this->assertFalse( $e->is_transient() );
		}
	}

	public function test_self_signed_certificate_with_verification_off() : void {
		$port     = $this->serve( [ 'starttls' => true, 'cert' => self::$dir . '/self.pem', 'key' => self::$dir . '/self.key' ] );
		$provider = $this->provider( $port, [ 'encryption' => 'starttls', 'tls_verify' => 'no', 'tls_ca_file' => '' ] );

		$this->assertTrue( $provider->send( $this->message() )->is_success() );
	}

	public function test_certificate_name_must_match_unless_overridden() : void {
		$port     = $this->serve( [ 'implicit_tls' => true, 'connections' => 2 ] );
		$by_ip    = $this->provider( $port, [ 'encryption' => 'ssl', 'host' => '127.0.0.1' ] );

		try {
			$by_ip->send( $this->message() );
			$this->fail( 'The certificate is for "localhost", not 127.0.0.1.' );
		} catch ( EmailTransportException $e ) {
			$this->assertMatchesRegularExpression( '/match|peer|certificate|verify/i', $e->getMessage() );
		}

		$named = $this->provider( $port, [ 'encryption' => 'ssl', 'host' => '127.0.0.1', 'tls_peer_name' => 'localhost' ] );
		$this->assertTrue( $named->send( $this->message() )->is_success() );
	}

	public function test_tls_1_0_server_needs_legacy_mode() : void {
		$port   = $this->serve( [ 'implicit_tls' => true, 'legacy_only' => true, 'connections' => 2 ] );
		$modern = $this->provider( $port, [ 'encryption' => 'ssl' ] );

		try {
			$modern->send( $this->message() );
			$this->fail( 'TLS 1.0 must not be negotiated by default.' );
		} catch ( EmailTransportException ) {
			$this->addToAssertionCount( 1 );
		}

		$legacy = $this->provider( $port, [ 'encryption' => 'ssl', 'tls_legacy' => 'yes' ] );

		try {
			$this->assertTrue( $legacy->send( $this->message() )->is_success() );
		} catch ( EmailTransportException $e ) {
			$this->markTestSkipped( 'This OpenSSL build cannot negotiate TLS 1.0 at all: ' . $e->getMessage() );
		}
	}

	public function test_unreachable_server_is_transient() : void {
		$port     = $this->serve( [] );
		proc_terminate( $this->fixture['process'] );
		proc_close( $this->fixture['process'] );
		$this->fixture = null;

		$provider = $this->provider( $port, [ 'timeout' => 2 ] );

		try {
			$provider->send( $this->message() );
			$this->fail( 'Expected an exception.' );
		} catch ( EmailTransportException $e ) {
			$this->assertStringContainsString( 'Could not connect', $e->getMessage() );
			$this->assertTrue( $e->is_transient() );
		}
	}
}
