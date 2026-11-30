<?php
/**
 * SMTP Mail Provider
 *
 * Sends email to any SMTP server, from RFC 821 servers that only know HELO
 * to modern submission servers that require STARTTLS and OAuth 2.0.
 *
 * - Encryption: none, implicit TLS (port 465), STARTTLS (587/25).
 * - Login: PLAIN, LOGIN, CRAM-MD5 and XOAUTH2, picked from what the server offers.
 * - Messages are 7-bit MIME with encoded, folded headers, so servers without
 *   SMTPUTF8 or 8BITMIME accept them.
 * - One connection is reused across send() calls and checked with NOOP
 *   after it has been idle.
 *
 * @package Callismart\MailClient\Providers
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Providers;

use Callismart\MailClient\EmailMessage;
use Callismart\MailClient\EmailResponse;
use Callismart\MailClient\Exceptions\EmailTransportException;
use Callismart\MailClient\Mime\MimeWriter;
use Callismart\MailClient\Smtp\ConnectionInterface;
use Callismart\MailClient\Smtp\ConnectorInterface;
use Callismart\MailClient\Smtp\Reply;
use Callismart\MailClient\Smtp\StreamConnector;
use Callismart\MailClient\Smtp\TlsOptions;
use Callismart\MailClient\Translation;
use InvalidArgumentException;
use Throwable;

class SMTPProvider implements EmailProviderInterface {

	public const ENCRYPTION_NONE     = '';
	public const ENCRYPTION_SSL      = 'ssl';
	public const ENCRYPTION_TLS      = 'tls';
	public const ENCRYPTION_STARTTLS = 'starttls';

	public const AUTH_AUTO     = '';
	public const AUTH_PLAIN    = 'plain';
	public const AUTH_LOGIN    = 'login';
	public const AUTH_CRAM_MD5 = 'cram-md5';
	public const AUTH_XOAUTH2  = 'xoauth2';

	protected const DEFAULT_TIMEOUT          = 15;
	protected const DEFAULT_PORT             = 587;
	protected const IMPLICIT_TLS_PORT        = 465;
	protected const MAX_SENDS_PER_CONNECTION = 100;

	/**
	 * Seconds a reused connection may sit idle before it is checked with NOOP.
	 */
	protected const IDLE_CHECK_SECONDS = 10;

	/**
	 * Reply lines read before giving up on a server that never ends a reply.
	 */
	protected const MAX_REPLY_LINES = 512;

	/**
	 * Mechanisms tried automatically, in order. XOAUTH2 needs a token, not a
	 * password, so it is only used when chosen explicitly.
	 */
	protected const AUTO_MECHANISMS = [ self::AUTH_PLAIN, self::AUTH_LOGIN, self::AUTH_CRAM_MD5 ];

	/**
	 * Normalised settings.
	 *
	 * @var array<string, mixed>
	 */
	protected array $settings = [];

	/**
	 * Whether set_settings() has been called.
	 *
	 * @var bool
	 */
	protected bool $configured = false;

	/**
	 * The open connection, if any.
	 *
	 * @var ConnectionInterface|null
	 */
	protected ?ConnectionInterface $connection = null;

	/**
	 * Opens connections.
	 *
	 * @var ConnectorInterface
	 */
	protected ConnectorInterface $connector;

	/**
	 * Messages sent over the current connection.
	 *
	 * @var int
	 */
	protected int $send_count = 0;

	/**
	 * Time of the last exchange with the server.
	 *
	 * @var float
	 */
	protected float $last_activity = 0.0;

	/**
	 * Whether the server accepted EHLO (ESMTP). False after a HELO fallback.
	 *
	 * @var bool
	 */
	protected bool $esmtp = false;

	/**
	 * Extensions from the EHLO reply, keyed by lowercase keyword.
	 * e.g. [ 'size' => '52428800', 'pipelining' => '', 'starttls' => '' ]
	 *
	 * @var array<string, string>
	 */
	protected array $extensions = [];

	/**
	 * Lowercase AUTH mechanisms the server offers, from both "AUTH x" and the
	 * pre-RFC 4954 "AUTH=x" lines.
	 *
	 * @var string[]
	 */
	protected array $auth_mechanisms = [];

	/**
	 * Whether credentials are set but the server offered no AUTH, so the
	 * session continued without logging in.
	 *
	 * @var bool
	 */
	protected bool $auth_skipped = false;

	/**
	 * The last reply received.
	 *
	 * @var Reply|null
	 */
	protected ?Reply $last_reply = null;

	/**
	 * Class constructor.
	 *
	 * @param string                  $default_sender_name  Used when neither the message nor the settings set a name.
	 * @param string                  $default_sender_email Used when neither the message nor the settings set an address.
	 * @param ConnectorInterface|null $connector            Opens connections; defaults to PHP streams.
	 */
	public function __construct(
		protected string $default_sender_name,
		protected string $default_sender_email,
		?ConnectorInterface $connector = null
	) {
		$this->connector = $connector ?? new StreamConnector();
	}

	/*
	|----------------------
	| INTERFACE — IDENTITY
	|----------------------
	*/

	public static function get_id() : string {
		return 'smtp';
	}

	public static function get_name() : string {
		return 'SMTP';
	}

	/*
	|------------------------------
	| INTERFACE — SETTINGS SCHEMA
	|------------------------------
	*/

	public static function get_settings_schema() : array {
		return [
			'host' => [
				'type'        => 'text',
				'label'       => Translation::__( 'SMTP Host' ),
				'required'    => true,
				'description' => Translation::__( 'SMTP server hostname. e.g. smtp.gmail.com' ),
			],
			'port' => [
				'type'        => 'number',
				'label'       => Translation::__( 'Port' ),
				'required'    => true,
				'description' => Translation::__( 'Typically 25 (plain), 465 (SSL), or 587 (STARTTLS/TLS).' ),
			],
			'encryption' => [
				'type'     => 'select',
				'label'    => Translation::__( 'Encryption' ),
				'required' => false,
				'options'  => [
					static::ENCRYPTION_NONE     => Translation::__( 'None' ),
					static::ENCRYPTION_SSL      => 'SSL',
					static::ENCRYPTION_TLS      => 'TLS',
					static::ENCRYPTION_STARTTLS => 'STARTTLS',
				],
				'description' => Translation::__( 'SSL: encrypted from the start, usually port 465. STARTTLS: upgrades a plain connection, usually port 587 or 25. TLS: SSL on port 465, STARTTLS on any other port.' ),
			],
			'auth_mechanism' => [
				'type'     => 'select',
				'label'    => Translation::__( 'Authentication Method' ),
				'required' => false,
				'options'  => [
					static::AUTH_AUTO     => Translation::__( 'Automatic' ),
					static::AUTH_PLAIN    => 'PLAIN',
					static::AUTH_LOGIN    => 'LOGIN',
					static::AUTH_CRAM_MD5 => 'CRAM-MD5',
					static::AUTH_XOAUTH2  => 'XOAUTH2 (OAuth 2.0)',
				],
				'description' => Translation::__( 'Automatic uses the best method the server offers. Choose XOAUTH2 to log in with an OAuth 2.0 access token instead of a password.' ),
				'default'     => static::AUTH_AUTO,
			],
			'username' => [
				'type'        => 'text',
				'label'       => Translation::__( 'Username' ),
				'required'    => false,
				'description' => Translation::__( 'SMTP username. Leave blank for open relay.' ),
			],
			'password' => [
				'type'        => 'password',
				'label'       => Translation::__( 'Password' ),
				'required'    => false,
				'description' => Translation::__( 'SMTP password, or the OAuth 2.0 access token for XOAUTH2. Leave blank for open relay.' ),
			],
			'from_email' => [
				'type'        => 'text',
				'label'       => Translation::__( 'From Email' ),
				'required'    => false,
				'description' => Translation::__( 'Sender email address. Leave blank to use the global from email.' ),
				'default'     => '',
			],
			'from_name' => [
				'type'        => 'text',
				'label'       => Translation::__( 'From Name' ),
				'required'    => false,
				'description' => Translation::__( 'Sender display name. Leave blank to use the global from name.' ),
				'default'     => '',
			],
			'timeout' => [
				'type'        => 'number',
				'label'       => Translation::__( 'Connection Timeout (seconds)' ),
				'required'    => false,
				'description' => sprintf(
					/* translators: %d: default timeout in seconds */
					Translation::__( 'Socket connection timeout. Default: %d seconds.' ),
					static::DEFAULT_TIMEOUT
				),
				'default'     => static::DEFAULT_TIMEOUT,
			],
			'helo_hostname' => [
				'type'        => 'text',
				'label'       => Translation::__( 'EHLO Hostname' ),
				'required'    => false,
				'description' => Translation::__( 'Hostname sent in the EHLO command. Must be an FQDN or IP literal like [1.2.3.4]. Leave blank to auto-detect.' ),
				'default'     => '',
			],
			'tls_verify' => [
				'type'     => 'select',
				'label'    => Translation::__( 'Verify TLS Certificate' ),
				'required' => false,
				'options'  => [
					'yes' => Translation::__( 'Yes' ),
					'no'  => Translation::__( 'No' ),
				],
				'description' => Translation::__( 'Check that the server certificate is valid and matches the host. Turn this off only for a trusted server with a self-signed certificate.' ),
				'default'     => 'yes',
			],
			'tls_ca_file' => [
				'type'        => 'text',
				'label'       => Translation::__( 'CA Certificate File' ),
				'required'    => false,
				'description' => Translation::__( 'Path on this server to a PEM file with the CA that signed the SMTP server certificate, for servers that use a private CA. Leave blank to use the system CA store.' ),
				'default'     => '',
			],
			'tls_peer_name' => [
				'type'        => 'text',
				'label'       => Translation::__( 'TLS Certificate Name' ),
				'required'    => false,
				'description' => Translation::__( 'Name the server certificate is issued to, when it differs from the SMTP host (for example when connecting by IP address). Leave blank to use the host.' ),
				'default'     => '',
			],
			'tls_legacy' => [
				'type'     => 'select',
				'label'    => Translation::__( 'Allow Old TLS Versions' ),
				'required' => false,
				'options'  => [
					'no'  => Translation::__( 'No' ),
					'yes' => Translation::__( 'Yes' ),
				],
				'description' => Translation::__( 'Allow TLS 1.0 and 1.1 and weak ciphers, for old servers that support nothing newer. This is less secure; use it only when the connection fails otherwise.' ),
				'default'     => 'no',
			],
		];
	}

	/*
	|----------------------
	| INTERFACE — SETTINGS
	|----------------------
	*/

	/**
	 * Set and validate provider configuration.
	 *
	 * @param array<string, mixed> $settings
	 * @throws InvalidArgumentException
	 */
	public function set_settings( array $settings ) : void {
		$host       = trim( (string) ( $settings['host'] ?? '' ) );
		$port       = (int) ( $settings['port'] ?? static::DEFAULT_PORT );
		$from_email = trim( (string) ( $settings['from_email'] ?? '' ) );
		$encryption = (string) ( $settings['encryption'] ?? static::ENCRYPTION_NONE );
		$mechanism  = strtolower( trim( (string) ( $settings['auth_mechanism'] ?? static::AUTH_AUTO ) ) );
		$timeout    = (int) ( $settings['timeout'] ?? static::DEFAULT_TIMEOUT );
		$helo       = trim( (string) ( $settings['helo_hostname'] ?? '' ) );
		$ca_file    = trim( (string) ( $settings['tls_ca_file'] ?? '' ) );
		$peer_name  = trim( (string) ( $settings['tls_peer_name'] ?? '' ) );

		// Settings saved for the old provider could carry a stream scheme, which
		// fsockopen() honoured: "ssl://" / "tls://" meant implicit TLS.
		if ( 1 === preg_match( '#^(ssl|tls|tcp)://#i', $host, $scheme ) ) {
			$host = substr( $host, strlen( $scheme[0] ) );

			if ( 'tcp' !== strtolower( $scheme[1] ) && static::ENCRYPTION_NONE === $encryption ) {
				$encryption = static::ENCRYPTION_SSL;
			}
		}

		// Accept "[2001:db8::1]" as well as the bare IPv6 address.
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$host = substr( $host, 1, -1 );
		}

		if ( '' === $host ) {
			throw new InvalidArgumentException( Translation::__( 'SMTPProvider: "host" is required.' ) );
		}

		if ( 1 !== preg_match( '/^[A-Za-z0-9._:-]+$/', $host ) ) {
			throw new InvalidArgumentException(
				Translation::__( 'SMTPProvider: "host" must be a host name or IP address, without a scheme or port.' )
			);
		}

		if ( $port < 1 || $port > 65535 ) {
			throw new InvalidArgumentException( Translation::__( 'SMTPProvider: "port" must be between 1 and 65535.' ) );
		}

		$sender = '' !== $from_email ? $from_email : $this->default_sender_email;
		if ( '' === $sender || ! filter_var( $sender, FILTER_VALIDATE_EMAIL ) ) {
			throw new InvalidArgumentException( Translation::__( 'SMTPProvider: a valid "from_email" is required.' ) );
		}

		$encryptions = [ static::ENCRYPTION_NONE, static::ENCRYPTION_SSL, static::ENCRYPTION_TLS, static::ENCRYPTION_STARTTLS ];
		if ( ! in_array( $encryption, $encryptions, true ) ) {
			throw new InvalidArgumentException(
				sprintf(
					/* translators: %s: comma-separated list of allowed values */
					Translation::__( 'SMTPProvider: "encryption" must be one of: %s.' ),
					implode( ', ', array_map( static fn ( string $e ) : string => '' === $e ? '""' : $e, $encryptions ) )
				)
			);
		}

		$mechanisms = [ static::AUTH_AUTO, static::AUTH_PLAIN, static::AUTH_LOGIN, static::AUTH_CRAM_MD5, static::AUTH_XOAUTH2 ];
		if ( ! in_array( $mechanism, $mechanisms, true ) ) {
			throw new InvalidArgumentException(
				sprintf(
					/* translators: %s: comma-separated list of allowed values */
					Translation::__( 'SMTPProvider: "auth_mechanism" must be one of: %s.' ),
					implode( ', ', array_filter( $mechanisms ) )
				)
			);
		}

		if ( $timeout < 1 ) {
			$timeout = static::DEFAULT_TIMEOUT;
		}

		if ( '' !== $helo && 1 !== preg_match( '/^(?:[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+|\[[A-Za-z0-9.:]+\])$/', $helo ) ) {
			throw new InvalidArgumentException(
				Translation::__( 'SMTPProvider: "helo_hostname" must be a fully qualified host name or an IP literal like [1.2.3.4].' )
			);
		}

		if ( '' !== $ca_file && ( ! is_file( $ca_file ) || ! is_readable( $ca_file ) ) ) {
			throw new InvalidArgumentException(
				sprintf(
					/* translators: %s: file path */
					Translation::__( 'SMTPProvider: the CA certificate file "%s" does not exist or cannot be read.' ),
					$ca_file
				)
			);
		}

		if ( '' !== $peer_name && 1 !== preg_match( '/^[A-Za-z0-9.*:-]+$/', $peer_name ) ) {
			throw new InvalidArgumentException(
				Translation::__( 'SMTPProvider: "tls_peer_name" must be a host name.' )
			);
		}

		if ( null !== $this->connection ) {
			$this->disconnect();
		}

		$this->settings = [
			'host'           => $host,
			'port'           => $port,
			'encryption'     => $encryption,
			'auth_mechanism' => $mechanism,
			// Credentials are used exactly as entered: spaces can be part of a password.
			'username'       => (string) ( $settings['username'] ?? '' ),
			'password'       => (string) ( $settings['password'] ?? '' ),
			'from_email'     => $from_email,
			'from_name'      => trim( (string) ( $settings['from_name'] ?? '' ) ),
			'timeout'        => $timeout,
			'helo_hostname'  => $helo,
			'tls_verify'     => static::to_bool( $settings['tls_verify'] ?? true ),
			'tls_ca_file'    => $ca_file,
			'tls_peer_name'  => $peer_name,
			'tls_legacy'     => static::to_bool( $settings['tls_legacy'] ?? false ),
		];

		$this->configured = true;
	}

	/*
	|--------------------
	| INTERFACE — SEND
	|--------------------
	*/

	/**
	 * Send an email message over SMTP.
	 *
	 * @param EmailMessage $message
	 * @return EmailResponse
	 * @throws EmailTransportException  When the server cannot be reached or rejects the message.
	 * @throws InvalidArgumentException If called before set_settings() or the addresses are invalid.
	 */
	public function send( EmailMessage $message ) : EmailResponse {
		if ( ! $this->configured ) {
			throw new InvalidArgumentException( 'SMTPProvider: call set_settings() before send().' );
		}

		$sender     = $this->resolve_sender( $message );
		$recipients = array_values( array_unique( array_merge(
			(array) $message->get( 'to', [] ),
			(array) $message->get( 'cc', [] ),
			(array) $message->get( 'bcc', [] ),
		) ) );

		$this->validate_envelope( $sender['email'], $recipients );
		$this->ensure_connected();

		try {
			$message_id = $this->transmit( $message, $sender, $recipients );
		} catch ( EmailTransportException $e ) {
			$this->recover_after_failure( $e );
			throw $e;
		}

		$this->send_count++;

		return EmailResponse::ok( $message_id, (string) $this->last_reply );
	}

	/**
	 * Close the connection politely (QUIT).
	 */
	public function close() : void {
		$this->disconnect();
	}

	/**
	 * The last server reply, for diagnostics.
	 *
	 * @return Reply|null
	 */
	public function get_last_reply() : ?Reply {
		return $this->last_reply;
	}

	/**
	 * Extensions the server advertised in its EHLO reply.
	 *
	 * @return array<string, string>
	 */
	public function get_extensions() : array {
		return $this->extensions;
	}

	/*
	|------------
	| CONNECTION
	|------------
	*/

	/**
	 * Make sure a healthy connection is open, reconnecting when needed.
	 *
	 * @throws EmailTransportException
	 */
	protected function ensure_connected() : void {
		if ( null !== $this->connection ) {
			$healthy = $this->send_count < static::MAX_SENDS_PER_CONNECTION && $this->connection->is_open();

			if ( $healthy && microtime( true ) - $this->last_activity >= static::IDLE_CHECK_SECONDS ) {
				try {
					$healthy = $this->command( 'NOOP' )->is_success();
				} catch ( EmailTransportException ) {
					$healthy = false;
				}
			}

			if ( ! $healthy ) {
				$this->disconnect();
			}
		}

		if ( null === $this->connection ) {
			$this->connect();
		}
	}

	/**
	 * How TLS is used: 'implicit', 'starttls' or 'none'.
	 *
	 * "tls" is ambiguous in mail clients, so it means implicit TLS on port
	 * 465 and STARTTLS on every other port.
	 *
	 * @return string
	 */
	protected function tls_mode() : string {
		return match ( $this->settings['encryption'] ) {
			static::ENCRYPTION_SSL      => 'implicit',
			static::ENCRYPTION_STARTTLS => 'starttls',
			static::ENCRYPTION_TLS      => static::IMPLICIT_TLS_PORT === $this->settings['port'] ? 'implicit' : 'starttls',
			default                     => 'none',
		};
	}

	/**
	 * TLS options from the settings.
	 *
	 * @return TlsOptions
	 */
	protected function tls_options() : TlsOptions {
		return new TlsOptions(
			$this->settings['tls_verify'],
			$this->settings['tls_peer_name'],
			$this->settings['tls_ca_file'],
			$this->settings['tls_legacy'],
		);
	}

	/**
	 * Open the connection, greet, upgrade to TLS and log in.
	 *
	 * @throws EmailTransportException
	 */
	protected function connect() : void {
		$mode = $this->tls_mode();

		$this->connection = $this->connector->connect(
			$this->settings['host'],
			$this->settings['port'],
			'implicit' === $mode,
			$this->settings['timeout'],
			$this->tls_options()
		);

		$this->send_count   = 0;
		$this->auth_skipped = false;

		try {
			$greeting = $this->read_reply();

			if ( 220 !== $greeting->code ) {
				throw new EmailTransportException(
					sprintf(
						/* translators: %s: server reply */
						Translation::__( 'The SMTP server refused the connection: %s' ),
						(string) $greeting
					),
					$greeting->code
				);
			}

			$this->hello();

			if ( 'starttls' === $mode ) {
				if ( ! isset( $this->extensions['starttls'] ) ) {
					throw new EmailTransportException(
						Translation::__( 'SMTPProvider: STARTTLS requested but server did not advertise STARTTLS capability.' ),
						0,
						false
					);
				}

				$this->expect( $this->command( 'STARTTLS' ), [ 220 ], 'STARTTLS' );
				$this->connection->start_tls();

				// The server forgets the session after the upgrade: introduce ourselves again.
				$this->hello();
			}

			$this->authenticate();
		} catch ( Throwable $e ) {
			$this->force_disconnect();
			throw $e;
		}
	}

	/**
	 * Send EHLO, falling back to HELO for servers that do not speak ESMTP.
	 *
	 * @throws EmailTransportException
	 */
	protected function hello() : void {
		$hostname = $this->get_local_hostname();
		$reply    = $this->command( 'EHLO ' . $hostname );

		if ( 250 === $reply->code ) {
			$this->esmtp = true;
			$this->parse_extensions( $reply );
			return;
		}

		// 500/502: command unknown (RFC 821 server). 501/504/550: some old servers.
		if ( ! in_array( $reply->code, [ 500, 501, 502, 504, 550 ], true ) ) {
			throw $this->rejection( 'EHLO', $reply );
		}

		$this->expect( $this->command( 'HELO ' . $hostname ), [ 250 ], 'HELO' );
		$this->esmtp           = false;
		$this->extensions      = [];
		$this->auth_mechanisms = [];
	}

	/**
	 * Read the extensions out of an EHLO reply.
	 *
	 * The first line is the server's greeting; each following line is a
	 * keyword with optional parameters. Both "AUTH PLAIN LOGIN" and the
	 * pre-standard "AUTH=PLAIN LOGIN" forms are understood and merged.
	 *
	 * @param Reply $reply
	 */
	protected function parse_extensions( Reply $reply ) : void {
		$this->extensions      = [];
		$this->auth_mechanisms = [];

		foreach ( array_slice( $reply->lines, 1 ) as $line ) {
			$line = trim( $line );

			if ( '' === $line ) {
				continue;
			}

			if ( 1 === preg_match( '/^AUTH[=\s]+(.*)$/i', $line, $match ) ) {
				$mechanisms            = preg_split( '/[\s=]+/', strtolower( trim( $match[1] ) ) ) ?: [];
				$this->auth_mechanisms = array_values( array_unique( array_merge( $this->auth_mechanisms, array_filter( $mechanisms ) ) ) );
				$this->extensions['auth'] = implode( ' ', $this->auth_mechanisms );
				continue;
			}

			$parts = preg_split( '/\s+/', $line, 2 ) ?: [ $line ];
			$this->extensions[ strtolower( $parts[0] ) ] = trim( $parts[1] ?? '' );
		}
	}

	/**
	 * Send QUIT and close the connection.
	 */
	protected function disconnect() : void {
		if ( null === $this->connection ) {
			return;
		}

		try {
			$this->command( 'QUIT' );
		} catch ( Throwable ) {
			// Tearing down regardless.
		}

		$this->force_disconnect();
	}

	/**
	 * Close the connection without QUIT and forget the session state.
	 */
	protected function force_disconnect() : void {
		if ( null !== $this->connection ) {
			$this->connection->close();
		}

		$this->connection      = null;
		$this->send_count      = 0;
		$this->esmtp           = false;
		$this->extensions      = [];
		$this->auth_mechanisms = [];
	}

	/**
	 * After a failed transaction, reset it with RSET so the connection can be
	 * reused; drop the connection when that is not possible.
	 *
	 * @param EmailTransportException $e
	 */
	protected function recover_after_failure( EmailTransportException $e ) : void {
		if ( null === $this->connection ) {
			return;
		}

		// No reply code: the connection itself failed. 421: the server is closing it.
		if ( 0 === $e->get_smtp_code() || 421 === $e->get_smtp_code() ) {
			$this->force_disconnect();
			return;
		}

		try {
			if ( ! $this->command( 'RSET' )->is_success() ) {
				$this->force_disconnect();
			}
		} catch ( Throwable ) {
			$this->force_disconnect();
		}
	}

	public function __destruct() {
		try {
			$this->disconnect();
		} catch ( Throwable ) {
			// Never throw from a destructor.
		}
	}

	/*
	|------------------
	| AUTHENTICATION
	|------------------
	*/

	/**
	 * Log in when credentials are set.
	 *
	 * With "Automatic", the first of PLAIN, LOGIN and CRAM-MD5 the server
	 * offers is used. When the server rejects a mechanism as unsupported or
	 * too weak (504, 534, 538) the next one is tried; wrong credentials (535)
	 * stop immediately so the account is not locked out.
	 *
	 * A server that offers no AUTH at all is treated as an open relay, as
	 * before: the session continues without logging in.
	 *
	 * @throws EmailTransportException
	 */
	protected function authenticate() : void {
		$username = $this->settings['username'];
		$secret   = $this->settings['password'];

		if ( '' === trim( $username ) || '' === $secret ) {
			return;
		}

		$chosen = $this->settings['auth_mechanism'];

		if ( static::AUTH_AUTO !== $chosen ) {
			if ( ! empty( $this->auth_mechanisms ) && ! in_array( $chosen, $this->auth_mechanisms, true ) ) {
				throw new EmailTransportException(
					sprintf(
						/* translators: 1: authentication method, 2: comma-separated methods the server offers */
						Translation::__( 'The SMTP server does not offer %1$s authentication. It offers: %2$s.' ),
						strtoupper( $chosen ),
						strtoupper( implode( ', ', $this->auth_mechanisms ) )
					),
					0,
					false
				);
			}

			$this->run_mechanism( $chosen, $username, $secret );
			return;
		}

		if ( empty( $this->auth_mechanisms ) ) {
			$this->auth_skipped = true;
			return;
		}

		$candidates = array_values( array_intersect( static::AUTO_MECHANISMS, $this->auth_mechanisms ) );

		if ( empty( $candidates ) ) {
			$offered = strtoupper( implode( ', ', $this->auth_mechanisms ) );
			$message = in_array( static::AUTH_XOAUTH2, $this->auth_mechanisms, true )
				? sprintf(
					/* translators: %s: comma-separated methods the server offers */
					Translation::__( 'The SMTP server only offers OAuth 2.0 login (%s). Set the authentication method to XOAUTH2 and use an access token as the password.' ),
					$offered
				)
				: sprintf(
					/* translators: %s: comma-separated methods the server offers */
					Translation::__( 'The SMTP server offers none of the supported login methods (PLAIN, LOGIN, CRAM-MD5, XOAUTH2). It offers: %s.' ),
					$offered
				);

			throw new EmailTransportException( $message, 0, false );
		}

		foreach ( $candidates as $i => $mechanism ) {
			try {
				$this->run_mechanism( $mechanism, $username, $secret );
				return;
			} catch ( EmailTransportException $e ) {
				$next = isset( $candidates[ $i + 1 ] );

				if ( ! $next || ! in_array( $e->get_smtp_code(), [ 504, 534, 538 ], true ) ) {
					throw $e;
				}
			}
		}
	}

	/**
	 * Run one SASL mechanism.
	 *
	 * @param string $mechanism One of the AUTH_* constants.
	 * @param string $username
	 * @param string $secret    Password, or access token for XOAUTH2.
	 * @throws EmailTransportException
	 */
	protected function run_mechanism( string $mechanism, string $username, string $secret ) : void {
		$name = strtoupper( $mechanism );

		switch ( $mechanism ) {
			case static::AUTH_PLAIN:
				// RFC 4616: authzid NUL authcid NUL passwd. The authzid stays empty:
				// some servers reject any authorization identity.
				$this->expect( $this->command( 'AUTH PLAIN' ), [ 334 ], 'AUTH PLAIN', true );
				$this->expect_auth( $this->command( base64_encode( "\0" . $username . "\0" . $secret ) ), $name );
				return;

			case static::AUTH_LOGIN:
				$this->expect( $this->command( 'AUTH LOGIN' ), [ 334 ], 'AUTH LOGIN', true );
				$this->expect( $this->command( base64_encode( $username ) ), [ 334 ], 'AUTH LOGIN', true );
				$this->expect_auth( $this->command( base64_encode( $secret ) ), $name );
				return;

			case static::AUTH_CRAM_MD5:
				$challenge = $this->expect( $this->command( 'AUTH CRAM-MD5' ), [ 334 ], 'AUTH CRAM-MD5', true );
				$decoded   = (string) base64_decode( $challenge->text(), true );
				$digest    = hash_hmac( 'md5', $decoded, $secret );
				$this->expect_auth( $this->command( base64_encode( $username . ' ' . $digest ) ), $name );
				return;

			case static::AUTH_XOAUTH2:
				$token = base64_encode( 'user=' . $username . "\x01auth=Bearer " . $secret . "\x01\x01" );
				$reply = $this->command( 'AUTH XOAUTH2 ' . $token );

				// On failure the server first sends a 334 with a base64 JSON error,
				// and only sends the final reply after an empty client response.
				if ( 334 === $reply->code ) {
					$error = (string) base64_decode( $reply->text(), true );
					$reply = $this->command( '' );

					if ( '' !== $error ) {
						$reply = new Reply( $reply->code, array_merge( $reply->lines, [ $error ] ) );
					}
				}

				$this->expect_auth( $reply, $name );
				return;
		}

		throw new InvalidArgumentException( "SMTPProvider: unknown authentication method '{$mechanism}'." );
	}

	/**
	 * Assert the final reply of an authentication exchange (235).
	 *
	 * @param Reply  $reply
	 * @param string $mechanism Mechanism name, for the error message.
	 * @throws EmailTransportException
	 */
	protected function expect_auth( Reply $reply, string $mechanism ) : void {
		if ( 235 === $reply->code ) {
			return;
		}

		throw new EmailTransportException(
			sprintf(
				/* translators: 1: authentication method, 2: server reply */
				Translation::__( 'SMTP login (%1$s) failed: %2$s' ),
				$mechanism,
				(string) $reply
			),
			$reply->code,
			$reply->code >= 400 && $reply->code < 500
		);
	}

	/*
	|----------------------
	| MESSAGE TRANSMISSION
	|----------------------
	*/

	/**
	 * Resolve the sender: the message's "from", then the settings, then the defaults.
	 *
	 * @param EmailMessage $message
	 * @return array{email: string, name: string}
	 */
	protected function resolve_sender( EmailMessage $message ) : array {
		$from  = (array) ( $message->get( 'from' ) ?? [] );
		$email = trim( (string) ( $from['email'] ?? '' ) );
		$name  = trim( (string) ( $from['name'] ?? '' ) );

		if ( '' === $email ) {
			$email = '' !== $this->settings['from_email'] ? $this->settings['from_email'] : $this->default_sender_email;
		}

		if ( '' === $name ) {
			$name = '' !== $this->settings['from_name'] ? $this->settings['from_name'] : $this->default_sender_name;
		}

		return [ 'email' => $email, 'name' => $name ];
	}

	/**
	 * Run the MAIL / RCPT / DATA transaction.
	 *
	 * @param EmailMessage                        $message
	 * @param array{email: string, name: string} $sender
	 * @param string[]                            $recipients
	 * @return string Generated Message-ID.
	 * @throws EmailTransportException
	 */
	protected function transmit( EmailMessage $message, array $sender, array $recipients ) : string {
		$mail_from = $this->command( 'MAIL FROM:<' . $sender['email'] . '>' );

		if ( ! $mail_from->is_success() ) {
			$exception = $this->rejection( 'MAIL FROM', $mail_from );

			// 530: authentication required. Say so when we never logged in.
			if ( $this->auth_skipped || '' === $this->settings['username'] ) {
				if ( 530 === $mail_from->code || str_starts_with( $mail_from->text(), '5.7.0' ) ) {
					$exception = new EmailTransportException(
						$exception->getMessage() . ' ' . Translation::__( 'The server requires you to log in: check the username, password and encryption settings.' ),
						$mail_from->code,
						false
					);
				}
			}

			throw $exception;
		}

		foreach ( $recipients as $recipient ) {
			// 250 and 251 ("user not local; will forward") both accept the recipient.
			$this->expect( $this->command( 'RCPT TO:<' . $recipient . '>' ), [], 'RCPT TO <' . $recipient . '>' );
		}

		$this->expect( $this->command( 'DATA' ), [ 354 ], 'DATA' );

		$message_id = $this->generate_message_id( $sender['email'] );

		foreach ( ( new MimeWriter() )->write( $message, $sender, $message_id ) as $chunk ) {
			// Dot-stuffing (RFC 5321 §4.5.2). Every chunk starts at a line start.
			$this->connection->write( (string) preg_replace( '/^\./m', '..', $chunk ) );
		}

		$this->connection->write( ".\r\n" );

		$accepted = $this->read_reply();
		if ( ! $accepted->is_success() ) {
			throw new EmailTransportException(
				sprintf(
					/* translators: %s: server reply */
					Translation::__( 'The SMTP server rejected the message: %s' ),
					(string) $accepted
				),
				$accepted->code
			);
		}

		return $message_id;
	}

	/*
	|-----------------------
	| ENVELOPE VALIDATION
	|-----------------------
	*/

	/**
	 * @param string   $from_email
	 * @param string[] $recipients
	 * @throws InvalidArgumentException
	 */
	protected function validate_envelope( string $from_email, array $recipients ) : void {
		if ( '' === $from_email || ! filter_var( $from_email, FILTER_VALIDATE_EMAIL ) ) {
			throw new InvalidArgumentException(
				sprintf(
					/* translators: %s: email address */
					Translation::__( 'SMTPProvider: invalid envelope sender address "%s".' ),
					$from_email
				)
			);
		}

		if ( empty( $recipients ) ) {
			throw new InvalidArgumentException( Translation::__( 'SMTPProvider: at least one recipient is required.' ) );
		}

		foreach ( $recipients as $address ) {
			if ( ! filter_var( $address, FILTER_VALIDATE_EMAIL ) ) {
				throw new InvalidArgumentException(
					sprintf(
						/* translators: %s: email address */
						Translation::__( 'SMTPProvider: invalid recipient address "%s".' ),
						(string) $address
					)
				);
			}
		}
	}

	/*
	|--------------------
	| PROTOCOL PRIMITIVES
	|--------------------
	*/

	/**
	 * Send a command line and read the reply.
	 *
	 * @param string $line Command without CRLF.
	 * @return Reply
	 * @throws EmailTransportException
	 */
	protected function command( string $line ) : Reply {
		if ( null === $this->connection ) {
			throw new EmailTransportException( Translation::__( 'The SMTP server closed the connection.' ), 0, true );
		}

		$this->connection->write( $line . "\r\n" );

		return $this->read_reply();
	}

	/**
	 * Read one reply, which may span several lines.
	 *
	 * Accepts "250 text", "250-text" continuation lines and the bare "250"
	 * with no text that RFC 5321 also allows.
	 *
	 * @return Reply
	 * @throws EmailTransportException
	 */
	protected function read_reply() : Reply {
		if ( null === $this->connection ) {
			throw new EmailTransportException( Translation::__( 'The SMTP server closed the connection.' ), 0, true );
		}

		$code  = null;
		$lines = [];

		for ( $i = 0; $i < static::MAX_REPLY_LINES; $i++ ) {
			$line = $this->connection->read_line();

			if ( 1 !== preg_match( '/^(\d{3})([ -]?)(.*)$/s', $line, $match ) ) {
				throw new EmailTransportException(
					sprintf(
						/* translators: %s: the line the server sent */
						Translation::__( 'The SMTP server sent an invalid reply: %s' ),
						substr( $line, 0, 200 )
					),
					0,
					false
				);
			}

			$code ??= (int) $match[1];
			$lines[] = $match[3];

			if ( '-' !== $match[2] ) {
				$this->last_activity = microtime( true );
				$this->last_reply    = new Reply( $code, $lines );

				return $this->last_reply;
			}
		}

		throw new EmailTransportException(
			Translation::__( 'SMTPProvider: server response exceeded maximum line limit.' ),
			0,
			false
		);
	}

	/**
	 * Assert a reply code.
	 *
	 * @param Reply  $reply
	 * @param int[]  $codes     Accepted codes; empty accepts any 2xx code.
	 * @param string $context   What was sent, for the error message.
	 * @param bool   $is_auth   Report failures as login failures.
	 * @return Reply
	 * @throws EmailTransportException
	 */
	protected function expect( Reply $reply, array $codes, string $context, bool $is_auth = false ) : Reply {
		$ok = empty( $codes ) ? $reply->is_success() : in_array( $reply->code, $codes, true );

		if ( $ok ) {
			return $reply;
		}

		if ( $is_auth ) {
			$this->expect_auth( $reply, substr( $context, 5 ) );
		}

		throw $this->rejection( $context, $reply );
	}

	/**
	 * Exception for a reply the server should not have sent.
	 *
	 * @param string $context What was sent.
	 * @param Reply  $reply
	 * @return EmailTransportException
	 */
	protected function rejection( string $context, Reply $reply ) : EmailTransportException {
		return new EmailTransportException(
			sprintf(
				/* translators: 1: the SMTP command or step, 2: server reply */
				Translation::__( 'The SMTP server rejected %1$s: %2$s' ),
				$context,
				(string) $reply
			),
			$reply->code
		);
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Read a yes/no style setting.
	 *
	 * @param mixed $value
	 * @return bool
	 */
	protected static function to_bool( mixed $value ) : bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		return in_array( strtolower( trim( (string) $value ) ), [ '1', 'yes', 'true', 'on' ], true );
	}

	/**
	 * Generate an RFC 5322 Message-ID.
	 *
	 * @param string $from_email
	 * @return string
	 */
	protected function generate_message_id( string $from_email ) : string {
		$domain = substr( strrchr( $from_email, '@' ) ?: '@localhost', 1 );
		return bin2hex( random_bytes( 16 ) ) . '@' . $domain;
	}

	/**
	 * Resolve the local hostname for the EHLO command.
	 *
	 * Priority:
	 *   1. Explicit override from settings (helo_hostname)
	 *   2. gethostname() if it is a fully qualified name (contains a dot)
	 *   3. gethostbyname() resolution of the system hostname
	 *   4. The node's IP address as an address literal
	 *   5. [127.0.0.1] as the last-resort fallback
	 *
	 * RFC 5321 §4.1.1.1 requires a fully qualified domain name or an address
	 * literal in square brackets.
	 *
	 * @return string
	 */
	public function get_local_hostname() : string {
		$override = (string) ( $this->settings['helo_hostname'] ?? '' );
		if ( '' !== $override ) {
			return $override;
		}

		$hostname = (string) gethostname();
		if ( '' !== $hostname && str_contains( $hostname, '.' ) && 1 === preg_match( '/^[A-Za-z0-9.-]+$/', $hostname ) ) {
			return filter_var( $hostname, FILTER_VALIDATE_IP ) ? '[' . $hostname . ']' : $hostname;
		}

		if ( '' !== $hostname ) {
			$resolved = gethostbyname( $hostname );
			if ( $resolved !== $hostname && 1 === preg_match( '/^[A-Za-z0-9.-]+$/', $resolved ) ) {
				return filter_var( $resolved, FILTER_VALIDATE_IP ) ? '[' . $resolved . ']' : $resolved;
			}
		}

		$ip = gethostbyname( php_uname( 'n' ) );
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return '[' . $ip . ']';
		}

		return '[127.0.0.1]';
	}
}
