<?php
/**
 * Socket front end for FakeSmtpServer, used by the integration tests.
 *
 * Usage: php socket-server.php <options-json>
 *
 * Options (besides FakeSmtpServer's): implicit_tls (bool), cert (path),
 * key (path), legacy_only (bool: TLS 1.0 only), connections (int).
 * Prints "PORT <n>" once listening, serves the connections, then prints
 * a JSON summary of what each session received.
 */

declare( strict_types = 1 );

require dirname( __DIR__, 2 ) . '/Support/FakeSmtpServer.php';

use Callismart\MailClient\Tests\Support\FakeSmtpServer;

$options     = json_decode( $argv[1] ?? '{}', true ) ?: [];
$implicit    = ! empty( $options['implicit_tls'] );
$legacy_only = ! empty( $options['legacy_only'] );
$connections = (int) ( $options['connections'] ?? 1 );

$ssl = [
	'local_cert'        => $options['cert'] ?? '',
	'local_pk'          => $options['key'] ?? '',
	'verify_peer'       => false,
	'allow_self_signed' => true,
];

if ( $legacy_only ) {
	$ssl['security_level'] = 0;
	$ssl['ciphers']        = 'DEFAULT:@SECLEVEL=0';
}

$method = $legacy_only
	? STREAM_CRYPTO_METHOD_TLSv1_0_SERVER
	: STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;

$context  = stream_context_create( [ 'ssl' => $ssl ] );
$listener = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context );

if ( false === $listener ) {
	fwrite( STDOUT, "ERROR {$errstr}\n" );
	exit( 1 );
}

$name = (string) stream_socket_get_name( $listener, false );
fwrite( STDOUT, 'PORT ' . substr( $name, strrpos( $name, ':' ) + 1 ) . "\n" );
fflush( STDOUT );

$summary = [];

for ( $n = 0; $n < $connections; $n++ ) {
	$client = @stream_socket_accept( $listener, 10 );

	if ( false === $client ) {
		$summary[] = [ 'error' => 'no client' ];
		break;
	}

	stream_set_timeout( $client, 5 );
	$server = new FakeSmtpServer( $options );
	$error  = null;

	if ( $implicit ) {
		if ( true !== @stream_socket_enable_crypto( $client, true, $method ) ) {
			$summary[] = [ 'error' => 'tls handshake failed' ];
			fclose( $client );
			continue;
		}
		$server->tls = true;
	}

	fwrite( $client, $server->greeting() );

	while ( ! $server->closed ) {
		$data = fread( $client, 65536 );

		if ( false === $data || ( '' === $data && feof( $client ) ) ) {
			break;
		}

		if ( '' === $data ) {
			$meta = stream_get_meta_data( $client );
			if ( $meta['timed_out'] ) {
				$error = 'timeout';
				break;
			}
			continue;
		}

		fwrite( $client, $server->receive( $data ) );

		if ( $server->tls_requested ) {
			if ( true !== @stream_socket_enable_crypto( $client, true, $method ) ) {
				$error = 'tls handshake failed';
				break;
			}
			$server->tls_started();
		}
	}

	fclose( $client );

	$summary[] = [
		'error'    => $error,
		'tls'      => $server->tls,
		'auth_ok'  => $server->auth_ok,
		'commands' => $server->commands,
		'messages' => $server->messages,
	];
}

fwrite( STDOUT, json_encode( $summary ) . "\n" );
