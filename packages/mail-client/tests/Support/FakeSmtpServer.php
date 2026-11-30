<?php
/**
 * Scripted SMTP server used by the tests.
 *
 * @package Callismart\MailClient\Tests
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Tests\Support;

/**
 * A small SMTP server state machine.
 *
 * It only turns client bytes into server bytes, so the same logic runs
 * in memory (FakeConnection) and behind a real socket (the integration
 * fixture). Options switch on old or unusual server behaviour.
 */
final class FakeSmtpServer {
	public const USER     = 'user@example.com';
	public const PASSWORD = ' s3cret pass ';
	public const TOKEN    = 'ya29.access-token';

	/**
	 * Behaviour switches.
	 *
	 * - starttls (bool)          advertise and accept STARTTLS
	 * - auth (string)            mechanisms in an "AUTH x y" line
	 * - auth_eq (string)         mechanisms in an old "AUTH=x y" line
	 * - auth_after_tls (string)  mechanisms advertised only once TLS is active
	 * - no_ehlo (bool)           reject EHLO with 500 (RFC 821 server)
	 * - bare_codes (bool)        send "250" with no text where possible
	 * - greeting (string[])      greeting lines (code included)
	 * - rcpt_code (int)          reply to RCPT TO
	 * - mail_code (int)          reply to MAIL FROM
	 * - eol (string)             line ending the server sends
	 * - strict_authzid (bool)    reject AUTH PLAIN with a non-empty authzid
	 * - reject_mechanisms (string[]) answer 504 to these AUTH mechanisms
	 * - ext (string[])           extra EHLO lines
	 *
	 * @var array<string, mixed>
	 */
	private array $options;

	private string $input = '';

	private string $state = 'command';

	/** @var string[] */
	private array $data_lines = [];

	private ?string $auth_mechanism = null;

	private ?string $login_user = null;

	private string $challenge = '<1896.697170952@mx.example.com>';

	public bool $tls = false;

	public bool $tls_requested = false;

	public bool $closed = false;

	public ?bool $auth_ok = null;

	/** @var string[] */
	public array $plain_fields = [];

	/** @var string[] Client lines (auth payloads masked). */
	public array $commands = [];

	/** @var string[] DATA payloads, one per accepted message, dot-unstuffed. */
	public array $messages = [];

	/** @var string[] */
	public array $envelope = [];

	/**
	 * @param array<string, mixed> $options
	 */
	public function __construct( array $options = [] ) {
		$this->options = $options + [
			'starttls'          => false,
			'auth'              => '',
			'auth_eq'           => '',
			'auth_after_tls'    => '',
			'no_ehlo'           => false,
			'bare_codes'        => false,
			'greeting'          => [ '220 mx.example.com ESMTP ready' ],
			'rcpt_code'         => 250,
			'mail_code'         => 250,
			'eol'               => "\r\n",
			'strict_authzid'    => false,
			'reject_mechanisms' => [],
			'ext'               => [ 'SIZE 52428800', '8BITMIME', 'PIPELINING' ],
		];
	}

	/**
	 * Bytes the server sends when the client connects.
	 *
	 * @return string
	 */
	public function greeting() : string {
		return $this->lines( $this->options['greeting'] );
	}

	/**
	 * Feed client bytes; returns the server's answer bytes.
	 *
	 * @param string $bytes
	 * @return string
	 */
	public function receive( string $bytes ) : string {
		$this->input .= $bytes;
		$output       = '';

		while ( false !== ( $pos = strpos( $this->input, "\r\n" ) ) ) {
			$line        = substr( $this->input, 0, $pos );
			$this->input = substr( $this->input, $pos + 2 );
			$output .= $this->handle( $line );

			if ( $this->closed || $this->tls_requested ) {
				break;
			}
		}

		return $output;
	}

	/**
	 * Mark TLS active (the caller did the handshake).
	 */
	public function tls_started() : void {
		$this->tls           = true;
		$this->tls_requested = false;
		$this->input         = '';
	}

	/**
	 * Handle one client line.
	 *
	 * @param string $line
	 * @return string
	 */
	private function handle( string $line ) : string {
		if ( 'data' === $this->state ) {
			if ( '.' === $line ) {
				$this->messages[] = implode( "\r\n", $this->data_lines );
				$this->data_lines = [];
				$this->state      = 'command';
				return $this->reply( 250, [ '2.0.0 queued as ABC123' ] );
			}

			$this->data_lines[] = str_starts_with( $line, '.' ) ? substr( $line, 1 ) : $line;
			return '';
		}

		if ( 'auth' === $this->state ) {
			$this->commands[] = '[auth data]';
			return $this->auth_step( $line );
		}

		$this->commands[] = str_starts_with( strtoupper( $line ), 'AUTH XOAUTH2 ' ) ? 'AUTH XOAUTH2 [token]' : $line;
		$verb             = strtoupper( (string) strtok( $line, ' :' ) );

		switch ( $verb ) {
			case 'EHLO':
				if ( $this->options['no_ehlo'] ) {
					return $this->reply( 500, [ '5.5.1 command unrecognized' ] );
				}
				return $this->reply( 250, $this->ehlo_lines() );

			case 'HELO':
				return $this->reply( 250, [ 'mx.example.com' ] );

			case 'STARTTLS':
				if ( ! $this->options['starttls'] || $this->tls ) {
					return $this->reply( 502, [ '5.5.1 not available' ] );
				}
				$this->tls_requested = true;
				return $this->reply( 220, [ '2.0.0 ready to start TLS' ] );

			case 'AUTH':
				return $this->auth_start( trim( substr( $line, 5 ) ) );

			case 'MAIL':
				$this->envelope = [ $line ];
				$code           = (int) $this->options['mail_code'];
				return $this->reply( $code, 250 === $code ? [ '' ] : [ '5.7.0 Authentication required' ] );

			case 'RCPT':
				$this->envelope[] = $line;
				$code             = (int) $this->options['rcpt_code'];
				return $this->reply( $code, [ 450 === $code ? '4.7.1 greylisted, try again later' : '2.1.5 ok' ] );

			case 'DATA':
				$this->state = 'data';
				return $this->reply( 354, [ '' ] );

			case 'RSET':
			case 'NOOP':
				return $this->reply( 250, [ '2.0.0 ok' ] );

			case 'QUIT':
				$this->closed = true;
				return $this->reply( 221, [ '2.0.0 bye' ] );
		}

		return $this->reply( 502, [ '5.5.2 command not implemented' ] );
	}

	/**
	 * EHLO reply lines.
	 *
	 * @return string[]
	 */
	private function ehlo_lines() : array {
		$lines = array_merge( [ 'mx.example.com' ], $this->options['ext'] );

		if ( $this->options['starttls'] && ! $this->tls ) {
			$lines[] = 'STARTTLS';
		}

		if ( '' !== $this->options['auth_eq'] ) {
			$lines[] = 'AUTH=' . $this->options['auth_eq'];
		}

		$auth = $this->tls && '' !== $this->options['auth_after_tls'] ? $this->options['auth_after_tls'] : $this->options['auth'];
		if ( '' !== $auth ) {
			$lines[] = 'AUTH ' . $auth;
		}

		return $lines;
	}

	/**
	 * Start an AUTH exchange.
	 *
	 * @param string $argument
	 * @return string
	 */
	private function auth_start( string $argument ) : string {
		[ $mechanism, $initial ] = array_pad( explode( ' ', $argument, 2 ), 2, '' );
		$mechanism               = strtoupper( $mechanism );

		if ( in_array( $mechanism, (array) $this->options['reject_mechanisms'], true ) ) {
			return $this->reply( 504, [ '5.5.4 mechanism not available' ] );
		}

		$this->auth_mechanism = $mechanism;

		switch ( $mechanism ) {
			case 'PLAIN':
				if ( '' !== $initial ) {
					return $this->auth_step( $initial );
				}
				$this->state = 'auth';
				return $this->reply( 334, [ '' ] );

			case 'LOGIN':
				$this->state = 'auth';
				return $this->reply( 334, [ 'VXNlcm5hbWU6' ] );

			case 'CRAM-MD5':
				$this->state = 'auth';
				return $this->reply( 334, [ base64_encode( $this->challenge ) ] );

			case 'XOAUTH2':
				$decoded = (string) base64_decode( $initial, true );
				$ok      = "user=" . self::USER . "\x01auth=Bearer " . self::TOKEN . "\x01\x01" === $decoded;
				return $this->finish_auth( $ok, $ok ? '' : base64_encode( '{"status":"401","schemes":"Bearer","scope":"https://mail.google.com/"}' ) );
		}

		return $this->reply( 504, [ '5.5.4 unrecognized mechanism' ] );
	}

	/**
	 * Continue an AUTH exchange.
	 *
	 * @param string $line
	 * @return string
	 */
	private function auth_step( string $line ) : string {
		switch ( $this->auth_mechanism ) {
			case 'PLAIN':
				$parts              = explode( "\0", (string) base64_decode( $line, true ) );
				$this->plain_fields = array_slice( $parts, 0, 2 );

				if ( $this->options['strict_authzid'] && '' !== ( $parts[0] ?? '' ) ) {
					$this->state = 'command';
					$this->auth_ok = false;
					return $this->reply( 535, [ '5.7.8 authorization identity not permitted' ] );
				}

				return $this->finish_auth( 3 === count( $parts ) && self::USER === $parts[1] && self::PASSWORD === $parts[2] );

			case 'LOGIN':
				if ( null === $this->login_user ) {
					$this->login_user = (string) base64_decode( $line, true );
					return $this->reply( 334, [ 'UGFzc3dvcmQ6' ] );
				}
				return $this->finish_auth( self::USER === $this->login_user && self::PASSWORD === base64_decode( $line, true ) );

			case 'CRAM-MD5':
				[ $user, $digest ] = array_pad( explode( ' ', (string) base64_decode( $line, true ), 2 ), 2, '' );
				return $this->finish_auth( self::USER === $user && hash_hmac( 'md5', $this->challenge, self::PASSWORD ) === $digest );

			case 'XOAUTH2':
				// Empty client response after the error challenge.
				$this->state = 'command';
				return $this->reply( 535, [ '5.7.8 Username and Password not accepted' ] );
		}

		$this->state = 'command';
		return $this->reply( 502, [ '5.5.2 unexpected' ] );
	}

	/**
	 * End an AUTH exchange.
	 *
	 * @param bool   $ok
	 * @param string $challenge Error challenge to send first (XOAUTH2).
	 * @return string
	 */
	private function finish_auth( bool $ok, string $challenge = '' ) : string {
		$this->auth_ok    = $ok;
		$this->login_user = null;

		if ( ! $ok && '' !== $challenge ) {
			$this->state = 'auth';
			return $this->reply( 334, [ $challenge ] );
		}

		$this->state = 'command';
		return $ok ? $this->reply( 235, [ '2.7.0 Authentication successful' ] ) : $this->reply( 535, [ '5.7.8 Authentication credentials invalid' ] );
	}

	/**
	 * Format a reply.
	 *
	 * @param int      $code
	 * @param string[] $lines
	 * @return string
	 */
	private function reply( int $code, array $lines ) : string {
		$out  = '';
		$last = count( $lines ) - 1;

		foreach ( $lines as $i => $text ) {
			if ( $this->options['bare_codes'] && '' === $text && $i === $last ) {
				$out .= $code . $this->options['eol'];
				continue;
			}

			$out .= $code . ( $i === $last ? ' ' : '-' ) . $text . $this->options['eol'];
		}

		return $out;
	}

	/**
	 * Format greeting lines.
	 *
	 * @param string[] $lines
	 * @return string
	 */
	private function lines( array $lines ) : string {
		return implode( '', array_map( fn ( string $l ) : string => $l . $this->options['eol'], $lines ) );
	}
}
