<?php
/**
 * Translations for the callismart/mail-client library.
 *
 * @package SmartLicenseServer\Email
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Email;

use Callismart\MailClient\Translation;
use SmartLicenseServer\I18n\I18n;
use SmartLicenseServer\I18n\TranslatorInterface;

/**
 * Connects the mail client's translation hook to the app translator and
 * lists the library's strings for the string extractor.
 *
 * The library passes English text to Translation::__(). Those calls are
 * not in the extractor's sources, so strings() repeats every one of them as
 * a literal smliser__() call; that keeps them in languages/smliser.pot.
 * MailClientTranslationsTest fails when the list and the library drift apart.
 */
final class MailClientTranslations {
	/**
	 * Translate the library's strings with the app translator, in the "smliser" domain.
	 *
	 * The translator is looked up on every call, so a locale switched later still applies.
	 *
	 * @return void
	 */
	public static function install() : void {
		Translation::set_translator(
			static fn ( string $text ) : string => I18n::translator()->translate( $text, TranslatorInterface::DEFAULT_DOMAIN )
		);
	}

	/**
	 * Every string the library translates. Never called at runtime; read by
	 * the string extractor and the drift test.
	 *
	 * @return string[]
	 */
	public static function strings() : array {
		return [
			smliser__( 'API Key' ),
			smliser__( 'API Region' ),
			smliser__( 'AWS Access Key ID' ),
			smliser__( 'AWS Region' ),
			smliser__( 'AWS Secret Access Key' ),
			smliser__( 'AWS region where your SES is configured. e.g. us-east-1' ),
			smliser__( 'Allow Old TLS Versions' ),
			smliser__( 'Allow TLS 1.0 and 1.1 and weak ciphers, for old servers that support nothing newer. This is less secure; use it only when the connection fails otherwise.' ),
			smliser__( 'Amazon SES' ),
			smliser__( 'Authentication Method' ),
			smliser__( 'Automatic' ),
			smliser__( 'Automatic uses the best method the server offers. Choose XOAUTH2 to log in with an OAuth 2.0 access token instead of a password.' ),
			smliser__( 'CA Certificate File' ),
			smliser__( 'Cannot send email. No valid "to" recipient was provided.' ),
			smliser__( 'Cannot send email. The function "mail()" does not exist.' ),
			smliser__( 'Cannot send email. The resolved "from" address is invalid.' ),
			smliser__( 'Check that the server certificate is valid and matches the host. Turn this off only for a trusted server with a self-signed certificate.' ),
			smliser__( 'Configuration Set Name' ),
			smliser__( 'Connection Timeout (seconds)' ),
			/* translators: 1: host, 2: port */
			smliser__( 'Could not connect to the SMTP server %1$s:%2$d.' ),
			/* translators: 1: host, 2: port, 3: error details from the system */
			smliser__( 'Could not connect to the SMTP server %1$s:%2$d: %3$s' ),
			smliser__( 'Could not write to the SMTP server: the connection was lost.' ),
			smliser__( 'Default sender display name.' ),
			smliser__( 'Default sender email address(Must be a verified Sender Signature in Postmark). Leave blank to use the global from email.' ),
			smliser__( 'Default sender email address(Must be from a verified domain in Resend). Leave blank to use the global from email.' ),
			smliser__( 'Default sender email address(must be verified in Amazon SES). Leave blank to use the global from email.' ),
			smliser__( 'Default sender email address.' ),
			smliser__( 'Default sender email. Must be a verified sender identity in SendGrid.' ),
			smliser__( 'Default sender name.' ),
			smliser__( 'EHLO Hostname' ),
			smliser__( 'Encryption' ),
			smliser__( 'Failed to send email via PHP mail().' ),
			smliser__( 'From Email' ),
			smliser__( 'From Name' ),
			smliser__( 'Hostname sent in the EHLO command. Must be an FQDN or IP literal like [1.2.3.4]. Leave blank to auto-detect.' ),
			smliser__( 'Message Stream' ),
			smliser__( 'Name the server certificate is issued to, when it differs from the SMTP host (for example when connecting by IP address). Leave blank to use the host.' ),
			smliser__( 'No' ),
			smliser__( 'None' ),
			smliser__( 'Optional SES configuration set for tracking and event publishing.' ),
			smliser__( 'PHP Mail' ),
			smliser__( 'Password' ),
			smliser__( 'Path on this server to a PEM file with the CA that signed the SMTP server certificate, for servers that use a private CA. Leave blank to use the system CA store.' ),
			smliser__( 'Port' ),
			smliser__( 'Postmark message stream ID. Defaults to "outbound" if not specified.' ),
			smliser__( 'SMTP Host' ),
			/* translators: 1: authentication method, 2: server reply */
			smliser__( 'SMTP login (%1$s) failed: %2$s' ),
			smliser__( 'SMTP password, or the OAuth 2.0 access token for XOAUTH2. Leave blank for open relay.' ),
			smliser__( 'SMTP server hostname. e.g. smtp.gmail.com' ),
			smliser__( 'SMTP username. Leave blank for open relay.' ),
			/* translators: %s: comma-separated list of allowed values */
			smliser__( 'SMTPProvider: "auth_mechanism" must be one of: %s.' ),
			/* translators: %s: comma-separated list of allowed values */
			smliser__( 'SMTPProvider: "encryption" must be one of: %s.' ),
			smliser__( 'SMTPProvider: "helo_hostname" must be a fully qualified host name or an IP literal like [1.2.3.4].' ),
			smliser__( 'SMTPProvider: "host" is required.' ),
			smliser__( 'SMTPProvider: "host" must be a host name or IP address, without a scheme or port.' ),
			smliser__( 'SMTPProvider: "port" must be between 1 and 65535.' ),
			smliser__( 'SMTPProvider: "tls_peer_name" must be a host name.' ),
			smliser__( 'SMTPProvider: STARTTLS requested but server did not advertise STARTTLS capability.' ),
			smliser__( 'SMTPProvider: a valid "from_email" is required.' ),
			smliser__( 'SMTPProvider: at least one recipient is required.' ),
			/* translators: %s: email address */
			smliser__( 'SMTPProvider: invalid envelope sender address "%s".' ),
			/* translators: %s: email address */
			smliser__( 'SMTPProvider: invalid recipient address "%s".' ),
			smliser__( 'SMTPProvider: server response exceeded maximum line limit.' ),
			/* translators: %s: file path */
			smliser__( 'SMTPProvider: the CA certificate file "%s" does not exist or cannot be read.' ),
			smliser__( 'SSL: encrypted from the start, usually port 465. STARTTLS: upgrades a plain connection, usually port 587 or 25. TLS: SSL on port 465, STARTTLS on any other port.' ),
			smliser__( 'Sender display name. Leave blank to use the global from name' ),
			smliser__( 'Sender display name. Leave blank to use the global from name.' ),
			smliser__( 'Sender email address(must be a verified sender in Brevo). Leave blank to use the global from email.' ),
			smliser__( 'Sender email address. Leave blank to use the global from email.' ),
			smliser__( 'Sending Domain' ),
			smliser__( 'Server API Token' ),
			/* translators: %d: default timeout in seconds */
			smliser__( 'Socket connection timeout. Default: %d seconds.' ),
			smliser__( 'TLS Certificate Name' ),
			smliser__( 'The SMTP server closed the connection.' ),
			/* translators: 1: authentication method, 2: comma-separated methods the server offers */
			smliser__( 'The SMTP server does not offer %1$s authentication. It offers: %2$s.' ),
			/* translators: %s: comma-separated methods the server offers */
			smliser__( 'The SMTP server offers none of the supported login methods (PLAIN, LOGIN, CRAM-MD5, XOAUTH2). It offers: %s.' ),
			/* translators: %s: comma-separated methods the server offers */
			smliser__( 'The SMTP server only offers OAuth 2.0 login (%s). Set the authentication method to XOAUTH2 and use an access token as the password.' ),
			/* translators: %s: server reply */
			smliser__( 'The SMTP server refused the connection: %s' ),
			/* translators: 1: the SMTP command or step, 2: server reply */
			smliser__( 'The SMTP server rejected %1$s: %2$s' ),
			/* translators: %s: server reply */
			smliser__( 'The SMTP server rejected the message: %s' ),
			smliser__( 'The SMTP server sent a reply line that is too long.' ),
			/* translators: %s: the line the server sent */
			smliser__( 'The SMTP server sent an invalid reply: %s' ),
			smliser__( 'The TLS handshake with the SMTP server failed.' ),
			/* translators: %s: error details from OpenSSL */
			smliser__( 'The TLS handshake with the SMTP server failed: %s' ),
			smliser__( 'The server requires you to log in: check the username, password and encryption settings.' ),
			smliser__( 'Timed out waiting for the SMTP server to reply.' ),
			smliser__( 'Typically 25 (plain), 465 (SSL), or 587 (STARTTLS/TLS).' ),
			smliser__( 'US (default)' ),
			smliser__( 'Unknown Amazon SES error.' ),
			smliser__( 'Unknown Brevo API error.' ),
			smliser__( 'Unknown Mailgun API error.' ),
			smliser__( 'Unknown Postmark API error.' ),
			smliser__( 'Unknown Resend API error.' ),
			smliser__( 'Unknown SendGrid API error.' ),
			smliser__( 'Use EU region if your Mailgun account is hosted in Europe.' ),
			smliser__( 'Username' ),
			smliser__( 'Verify TLS Certificate' ),
			smliser__( 'Yes' ),
			smliser__( 'Your AWS IAM Access Key ID with SES send permissions.' ),
			smliser__( 'Your AWS IAM Secret Access Key.' ),
			smliser__( 'Your Brevo API key. Found under SMTP & API in your Brevo account.' ),
			smliser__( 'Your Mailgun private API key. Found under API Security in your Mailgun account.' ),
			smliser__( 'Your Postmark Server API Token. Found under your server\'s API Tokens tab.' ),
			smliser__( 'Your Resend API key. Found under API Keys in your Resend dashboard.' ),
			smliser__( 'Your SendGrid API key. Requires Mail Send permission.' ),
			smliser__( 'Your verified Mailgun sending domain. e.g. mg.yourdomain.com' ),
		];
	}
}
