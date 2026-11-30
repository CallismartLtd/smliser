<?php
/**
 * SMTP provider tests against an in-memory server.
 *
 * @package Callismart\MailClient\Tests
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Tests\Unit;

use Callismart\MailClient\EmailMessage;
use Callismart\MailClient\Exceptions\EmailTransportException;
use Callismart\MailClient\Providers\SMTPProvider;
use Callismart\MailClient\Tests\Support\FakeConnector;
use Callismart\MailClient\Tests\Support\FakeSmtpServer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SMTPProviderTest extends TestCase {

	/**
	 * Build a configured provider talking to a fake server.
	 *
	 * @param array<string, mixed> $server   FakeSmtpServer options.
	 * @param array<string, mixed> $settings Provider settings.
	 * @return array{0: SMTPProvider, 1: FakeConnector}
	 */
	private function provider( array $server = [], array $settings = [] ) : array {
		$connector = new FakeConnector( $server );
		$provider  = new SMTPProvider( 'Default Sender', 'default@example.com', $connector );
		$provider->set_settings( $settings + [
			'host'          => 'smtp.example.com',
			'port'          => 587,
			'helo_hostname' => 'client.example.com',
		] );

		return [ $provider, $connector ];
	}

	/**
	 * Credentials the fake server accepts.
	 *
	 * @return array<string, string>
	 */
	private function credentials() : array {
		return [ 'username' => FakeSmtpServer::USER, 'password' => FakeSmtpServer::PASSWORD ];
	}

	/**
	 * A message.
	 *
	 * @param array<string, mixed> $overrides
	 * @return EmailMessage
	 */
	private function message( array $overrides = [] ) : EmailMessage {
		return new EmailMessage( $overrides + [
			'to'      => 'rcpt@example.org',
			'subject' => 'Hello',
			'body'    => '<p>Hello</p>',
			'text'    => 'Hello',
		] );
	}

	/**
	 * Split a sent message into its header block and body.
	 *
	 * @param string $raw
	 * @return array{0: string, 1: string}
	 */
	private function split( string $raw ) : array {
		$parts = explode( "\r\n\r\n", $raw, 2 );
		return [ $parts[0], $parts[1] ?? '' ];
	}

	/*
	|--------------------------
	| Modern servers
	|--------------------------
	*/

	public function test_starttls_with_auth_plain() : void {
		[ $provider, $connector ] = $this->provider(
			[ 'starttls' => true, 'auth_after_tls' => 'PLAIN LOGIN' ],
			[ 'encryption' => 'starttls' ] + $this->credentials()
		);

		$response = $provider->send( $this->message() );
		$server   = $connector->server();

		$this->assertTrue( $response->is_success() );
		$this->assertTrue( $server->tls );
		$this->assertTrue( $server->auth_ok );
		$this->assertSame( [ '', FakeSmtpServer::USER ], $server->plain_fields, 'authzid must be empty (RFC 4616)' );
		$this->assertFalse( $connector->calls[0]['implicit_tls'] );
		$this->assertSame( [ 'EHLO client.example.com', 'STARTTLS', 'EHLO client.example.com', 'AUTH PLAIN', '[auth data]' ], array_slice( $server->commands, 0, 5 ) );
		$this->assertCount( 1, $server->messages );
	}

	public function test_password_spaces_are_kept() : void {
		[ $provider, $connector ] = $this->provider( [ 'auth' => 'LOGIN' ], $this->credentials() );

		$provider->send( $this->message() );

		$this->assertTrue( $connector->server()->auth_ok );
	}

	public function test_ssl_uses_implicit_tls() : void {
		[ $provider, $connector ] = $this->provider( [ 'auth' => 'PLAIN' ], [ 'encryption' => 'ssl', 'port' => 465 ] + $this->credentials() );

		$provider->send( $this->message() );

		$this->assertTrue( $connector->calls[0]['implicit_tls'] );
		$this->assertNotContains( 'STARTTLS', $connector->server()->commands );
	}

	public function test_tls_on_port_465_is_implicit_tls() : void {
		[ $provider, $connector ] = $this->provider( [], [ 'encryption' => 'tls', 'port' => 465 ] );

		$provider->send( $this->message() );

		$this->assertTrue( $connector->calls[0]['implicit_tls'] );
	}

	public function test_tls_on_port_587_is_starttls() : void {
		[ $provider, $connector ] = $this->provider( [ 'starttls' => true ], [ 'encryption' => 'tls', 'port' => 587 ] );

		$provider->send( $this->message() );

		$this->assertFalse( $connector->calls[0]['implicit_tls'] );
		$this->assertContains( 'STARTTLS', $connector->server()->commands );
	}

	public function test_starttls_required_but_not_offered() : void {
		[ $provider ] = $this->provider( [], [ 'encryption' => 'starttls' ] );

		try {
			$provider->send( $this->message() );
			$this->fail( 'Expected an exception.' );
		} catch ( EmailTransportException $e ) {
			$this->assertStringContainsString( 'STARTTLS', $e->getMessage() );
			$this->assertFalse( $e->is_transient() );
		}
	}

	public function test_xoauth2_with_access_token() : void {
		[ $provider, $connector ] = $this->provider(
			[ 'starttls' => true, 'auth_after_tls' => 'XOAUTH2 OAUTHBEARER' ],
			[ 'encryption' => 'starttls', 'auth_mechanism' => 'xoauth2', 'username' => FakeSmtpServer::USER, 'password' => FakeSmtpServer::TOKEN ]
		);

		$provider->send( $this->message() );

		$this->assertTrue( $connector->server()->auth_ok );
	}

	public function test_xoauth2_failure_reports_the_server_error() : void {
		[ $provider ] = $this->provider(
			[ 'auth' => 'XOAUTH2' ],
			[ 'auth_mechanism' => 'xoauth2', 'username' => FakeSmtpServer::USER, 'password' => 'expired-token' ]
		);

		$this->expectException( EmailTransportException::class );
		$this->expectExceptionMessageMatches( '/XOAUTH2.*535.*"status":"401"/' );

		$provider->send( $this->message() );
	}

	public function test_oauth_only_server_explains_what_to_choose() : void {
		[ $provider ] = $this->provider( [ 'auth' => 'XOAUTH2 OAUTHBEARER' ], $this->credentials() );

		$this->expectException( EmailTransportException::class );
		$this->expectExceptionMessageMatches( '/XOAUTH2.*access token/' );

		$provider->send( $this->message() );
	}

	/*
	|--------------------------
	| Old and unusual servers
	|--------------------------
	*/

	public function test_falls_back_to_helo_on_rfc821_server() : void {
		[ $provider, $connector ] = $this->provider( [ 'no_ehlo' => true ] );

		$provider->send( $this->message() );

		$this->assertSame( [ 'EHLO client.example.com', 'HELO client.example.com' ], array_slice( $connector->server()->commands, 0, 2 ) );
		$this->assertCount( 1, $connector->server()->messages );
	}

	public function test_reply_codes_without_text() : void {
		[ $provider, $connector ] = $this->provider( [ 'bare_codes' => true ] );

		$provider->send( $this->message() );

		$this->assertCount( 1, $connector->server()->messages );
	}

	public function test_multiline_greeting() : void {
		[ $provider, $connector ] = $this->provider( [ 'greeting' => [ '220-mx.example.com ESMTP', '220-No UCE', '220 ready' ] ] );

		$provider->send( $this->message() );

		$this->assertCount( 1, $connector->server()->messages );
	}

	public function test_server_sending_bare_lf() : void {
		[ $provider, $connector ] = $this->provider( [ 'eol' => "\n", 'auth' => 'LOGIN' ], $this->credentials() );

		$provider->send( $this->message() );

		$this->assertTrue( $connector->server()->auth_ok );
	}

	public function test_rcpt_251_is_accepted() : void {
		[ $provider, $connector ] = $this->provider( [ 'rcpt_code' => 251 ] );

		$provider->send( $this->message() );

		$this->assertCount( 1, $connector->server()->messages );
	}

	public function test_old_auth_equals_line_only() : void {
		[ $provider, $connector ] = $this->provider( [ 'auth_eq' => 'LOGIN' ], $this->credentials() );

		$provider->send( $this->message() );

		$this->assertTrue( $connector->server()->auth_ok );
		$this->assertContains( 'AUTH LOGIN', $connector->server()->commands );
	}

	public function test_cram_md5_only_server() : void {
		[ $provider, $connector ] = $this->provider( [ 'auth' => 'CRAM-MD5' ], $this->credentials() );

		$provider->send( $this->message() );

		$this->assertTrue( $connector->server()->auth_ok );
	}

	public function test_server_rejecting_authzid_accepts_ours() : void {
		[ $provider, $connector ] = $this->provider( [ 'auth' => 'PLAIN', 'strict_authzid' => true ], $this->credentials() );

		$provider->send( $this->message() );

		$this->assertTrue( $connector->server()->auth_ok );
	}

	public function test_unsupported_mechanism_falls_back_to_the_next() : void {
		[ $provider, $connector ] = $this->provider( [ 'auth' => 'PLAIN LOGIN', 'reject_mechanisms' => [ 'PLAIN' ] ], $this->credentials() );

		$provider->send( $this->message() );

		$this->assertContains( 'AUTH LOGIN', $connector->server()->commands );
		$this->assertTrue( $connector->server()->auth_ok );
	}

	public function test_wrong_password_does_not_try_other_mechanisms() : void {
		[ $provider, $connector ] = $this->provider( [ 'auth' => 'PLAIN LOGIN' ], [ 'username' => FakeSmtpServer::USER, 'password' => 'wrong' ] );

		try {
			$provider->send( $this->message() );
			$this->fail( 'Expected an exception.' );
		} catch ( EmailTransportException $e ) {
			$this->assertSame( 535, $e->get_smtp_code() );
			$this->assertStringContainsString( 'PLAIN', $e->getMessage() );
			$this->assertStringNotContainsString( 'wrong', $e->getMessage() );
		}

		$this->assertNotContains( 'AUTH LOGIN', $connector->server()->commands );
	}

	public function test_explicit_mechanism_not_offered() : void {
		[ $provider ] = $this->provider( [ 'auth' => 'PLAIN' ], [ 'auth_mechanism' => 'cram-md5' ] + $this->credentials() );

		$this->expectException( EmailTransportException::class );
		$this->expectExceptionMessage( 'does not offer CRAM-MD5' );

		$provider->send( $this->message() );
	}

	public function test_open_relay_without_auth_still_sends() : void {
		[ $provider, $connector ] = $this->provider( [], $this->credentials() );

		$provider->send( $this->message() );

		$this->assertNull( $connector->server()->auth_ok );
		$this->assertCount( 1, $connector->server()->messages );
	}

	public function test_auth_required_rejection_explains_the_fix() : void {
		[ $provider ] = $this->provider( [ 'mail_code' => 530 ] );

		$this->expectException( EmailTransportException::class );
		$this->expectExceptionMessageMatches( '/530.*log in/' );

		$provider->send( $this->message() );
	}

	public function test_greylisting_is_transient_and_the_connection_is_reused() : void {
		[ $provider, $connector ] = $this->provider( [ 'rcpt_code' => 450 ] );

		try {
			$provider->send( $this->message() );
			$this->fail( 'Expected an exception.' );
		} catch ( EmailTransportException $e ) {
			$this->assertSame( 450, $e->get_smtp_code() );
			$this->assertTrue( $e->is_transient() );
		}

		$this->assertContains( 'RSET', $connector->server()->commands );

		try {
			$provider->send( $this->message() );
		} catch ( EmailTransportException ) {
			// Still greylisted.
		}

		$this->assertCount( 1, $connector->calls, 'The connection should survive a rejected transaction.' );
	}

	public function test_connection_is_reused_across_sends() : void {
		[ $provider, $connector ] = $this->provider();

		$provider->send( $this->message() );
		$provider->send( $this->message( [ 'subject' => 'Second' ] ) );

		$this->assertCount( 1, $connector->calls );
		$this->assertCount( 2, $connector->server()->messages );
	}

	/*
	|--------------------------
	| Message content
	|--------------------------
	*/

	public function test_header_injection_is_neutralised() : void {
		[ $provider, $connector ] = $this->provider();

		$provider->send( $this->message( [
			'subject' => "Hi\r\nBcc: victim@evil.test",
			'headers' => [
				'X-Tag'          => "a\r\nX-Injected: yes",
				"X-Bad\r\nName"  => 'x',
				'From'           => 'spoof@evil.test',
			],
		] ) );

		[ $headers ] = $this->split( $connector->server()->messages[0] );

		$this->assertStringContainsString( 'Subject: Hi Bcc: victim@evil.test', $headers );
		$this->assertStringContainsString( 'X-Tag: a X-Injected: yes', $headers );
		$this->assertDoesNotMatchRegularExpression( '/^(Bcc|X-Injected|X-Bad):/mi', $headers );
		$this->assertSame( 1, preg_match_all( '/^From:/m', $headers ) );
	}

	public function test_display_names_are_encoded() : void {
		[ $provider, $connector ] = $this->provider();

		$provider->send( $this->message( [
			'from'     => [ 'email' => 'user@example.com', 'name' => 'Jöhn Dœ' ],
			'reply_to' => [ 'email' => 'reply@example.com', 'name' => 'Doe, John' ],
		] ) );

		[ $headers ] = $this->split( $connector->server()->messages[0] );

		$this->assertStringContainsString( 'From: =?UTF-8?B?' . base64_encode( 'Jöhn Dœ' ) . '?= <user@example.com>', $headers );
		$this->assertStringContainsString( 'Reply-To: "Doe, John" <reply@example.com>', $headers );
		$this->assertSame( 1, preg_match( '/^[\x00-\x7F]*$/', $connector->server()->messages[0] ), 'The message must be 7-bit.' );
	}

	public function test_long_headers_are_folded() : void {
		[ $provider, $connector ] = $this->provider();

		$provider->send( $this->message( [ 'subject' => str_repeat( 'Überlänge ', 60 ) ] ) );

		[ $headers ] = $this->split( $connector->server()->messages[0] );

		foreach ( explode( "\r\n", $headers ) as $line ) {
			$this->assertLessThanOrEqual( 78, strlen( $line ), $line );
		}

		$decoded = iconv_mime_decode( preg_replace( '/\r\n /', ' ', (string) strstr( $headers, 'Subject:' ) ), 0, 'UTF-8' );
		$this->assertStringContainsString( trim( str_repeat( 'Überlänge ', 60 ) ), (string) $decoded );
	}

	public function test_body_lines_are_dot_stuffed_and_newlines_normalised() : void {
		[ $provider, $connector ] = $this->provider();

		$provider->send( $this->message( [ 'text' => "line one\n.leading dot\n..two dots", 'body' => "<p>a</p>\n.x" ] ) );

		$raw = $connector->server()->messages[0];

		$this->assertStringContainsString( "line one\r\n.leading dot\r\n..two dots", quoted_printable_decode( $raw ) );
		$this->assertStringNotContainsString( '=0A', $raw );
		$this->assertStringNotContainsString( "\n\n", str_replace( "\r\n", '', $raw ) );
	}

	public function test_html_only_message_is_single_part() : void {
		[ $provider, $connector ] = $this->provider();

		$provider->send( new EmailMessage( [ 'to' => 'rcpt@example.org', 'subject' => 'Hi', 'body' => '<p>Hi</p>' ] ) );

		[ $headers ] = $this->split( $connector->server()->messages[0] );

		$this->assertStringContainsString( 'Content-Type: text/html; charset=UTF-8', $headers );
		$this->assertStringNotContainsString( 'multipart', $headers );
	}

	public function test_attachments_are_streamed_with_encoded_names() : void {
		$file = tempnam( sys_get_temp_dir(), 'att' );
		file_put_contents( $file, random_bytes( 100000 ) );

		try {
			[ $provider, $connector ] = $this->provider();

			$provider->send( $this->message( [
				'attachments' => [ [ 'type' => 'path', 'content' => $file, 'filename' => 'résumé.pdf', 'mime' => 'application/pdf' ] ],
			] ) );

			$raw = $connector->server()->messages[0];

			$this->assertStringContainsString( 'Content-Type: multipart/mixed;', $raw );
			$this->assertStringContainsString( "filename*=UTF-8''r%C3%A9sum%C3%A9.pdf", $raw );

			preg_match( '/Content-Transfer-Encoding: base64\r\nContent-Disposition:[^\r]*\r\n\r\n(.*?)\r\n\r\n--/s', $raw, $m );
			$this->assertSame( file_get_contents( $file ), base64_decode( str_replace( "\r\n", '', $m[1] ?? '' ) ) );

			foreach ( explode( "\r\n", $raw ) as $line ) {
				$this->assertLessThanOrEqual( 998, strlen( $line ) );
			}
		} finally {
			unlink( $file );
		}
	}

	public function test_bcc_is_in_the_envelope_only() : void {
		[ $provider, $connector ] = $this->provider();

		$provider->send( $this->message( [ 'bcc' => 'hidden@example.org' ] ) );

		$this->assertContains( 'RCPT TO:<hidden@example.org>', $connector->server()->envelope );
		$this->assertStringNotContainsString( 'hidden@example.org', $connector->server()->messages[0] );
	}

	/*
	|--------------------------
	| Settings
	|--------------------------
	*/

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function invalid_settings() : array {
		return [
			'missing host'     => [ [ 'host' => '' ] ],
			'host with path'   => [ [ 'host' => 'smtp.example.com/x' ] ],
			'host with space'  => [ [ 'host' => "smtp.example.com\r\nX" ] ],
			'port out of range' => [ [ 'port' => 70000 ] ],
			'bad encryption'   => [ [ 'encryption' => 'tls1.3' ] ],
			'bad mechanism'    => [ [ 'auth_mechanism' => 'ntlm' ] ],
			'helo injection'   => [ [ 'helo_hostname' => "client.example.com\r\nMAIL FROM:<x@y>" ] ],
			'missing ca file'  => [ [ 'tls_ca_file' => '/nonexistent/ca.pem' ] ],
		];
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_settings' )]
	public function test_invalid_settings_are_rejected( array $settings ) : void {
		$provider = new SMTPProvider( 'Default', 'default@example.com', new FakeConnector() );

		$this->expectException( InvalidArgumentException::class );

		$provider->set_settings( $settings + [ 'host' => 'smtp.example.com', 'port' => 587 ] );
	}

	public function test_legacy_ssl_scheme_in_host_means_implicit_tls() : void {
		[ $provider, $connector ] = $this->provider( [], [ 'host' => 'ssl://smtp.example.com', 'port' => 465 ] );

		$provider->send( $this->message() );

		$this->assertSame( 'smtp.example.com', $connector->calls[0]['host'] );
		$this->assertTrue( $connector->calls[0]['implicit_tls'] );
	}

	public function test_bracketed_ipv6_host_is_accepted() : void {
		[ $provider, $connector ] = $this->provider( [], [ 'host' => '[2001:db8::25]' ] );

		$provider->send( $this->message() );

		$this->assertSame( '2001:db8::25', $connector->calls[0]['host'] );
	}

	public function test_tls_settings_reach_the_connector() : void {
		$ca = tempnam( sys_get_temp_dir(), 'ca' );

		try {
			[ $provider, $connector ] = $this->provider( [], [
				'encryption'    => 'ssl',
				'tls_verify'    => 'no',
				'tls_ca_file'   => $ca,
				'tls_peer_name' => 'mail.example.com',
				'tls_legacy'    => 'yes',
			] );

			$provider->send( $this->message() );

			$tls     = $connector->calls[0]['tls'];
			$options = $tls->to_context_options( 'smtp.example.com' );

			$this->assertFalse( $options['verify_peer'] );
			$this->assertTrue( $options['allow_self_signed'] );
			$this->assertSame( $ca, $options['cafile'] );
			$this->assertSame( 'mail.example.com', $options['peer_name'] );
			$this->assertSame( 0, $options['security_level'] );
		} finally {
			unlink( $ca );
		}
	}

	public function test_certificates_are_verified_by_default() : void {
		[ $provider, $connector ] = $this->provider();

		$provider->send( $this->message() );

		$options = $connector->calls[0]['tls']->to_context_options( 'smtp.example.com' );

		$this->assertTrue( $options['verify_peer'] );
		$this->assertTrue( $options['verify_peer_name'] );
		$this->assertSame( 'smtp.example.com', $options['peer_name'] );
		$this->assertArrayNotHasKey( 'security_level', $options );
	}
}
