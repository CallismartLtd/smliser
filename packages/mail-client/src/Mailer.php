<?php
/**
 * Mailer class file.
 *
 * Wraps an email provider and exposes a small sending interface.
 *
 * Send a prepared message:
 *
 *   ( new Mailer( $provider ) )->send(
 *       new EmailMessage( [
 *           'to'      => 'user@example.com',
 *           'subject' => 'Your license key',
 *           'body'    => '<p>Here is your key...</p>',
 *       ] )
 *   );
 *
 * Fluent usage:
 *
 *   Mailer::with_provider( $provider )
 *       ->to( 'user@example.com' )
 *       ->subject( 'Your license key' )
 *       ->body( '<p>Here is your key...</p>' )
 *       ->text( 'Here is your key...' )
 *       ->send();
 *
 * @package Callismart\MailClient
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient;

use Callismart\MailClient\Providers\EmailProviderInterface;
use Callismart\MailClient\Exceptions\EmailTransportException;
use InvalidArgumentException;
use RuntimeException;

class Mailer {
	/**
	 * The active email provider.
	 *
	 * @var EmailProviderInterface|null
	 */
	protected ?EmailProviderInterface $provider = null;

	/**
	 * Fluent message being built.
	 *
	 * Reset after each send().
	 *
	 * @var array<string, mixed>
	 */
	protected array $pending = [];

	/**
	 * Class constructor.
	 * 
	 * @param EmailProviderInterface $provider
	 */
	public function __construct( ?EmailProviderInterface $provider = null ) {
		$this->provider = $provider;
	}

	/*
	|-------------------
	| PROVIDER CONTROL
	|-------------------
	*/

	/**
	 * Return a copy of the mailer using a specific provider.
	 *
	 * @param EmailProviderInterface $provider
	 * @return static
	 * @throws InvalidArgumentException If the provider is not registered.
	 */
	public static function with_provider( EmailProviderInterface $provider ) : static {
		$static           = new static( $provider );
		$static->provider = $provider;

		return $static;
	}

	/**
	 * Set the active provider directly.
	 *
	 * Useful for testing — inject a mock provider without touching
	 * the EmailProvidersRegistry.
	 *
	 * @param EmailProviderInterface $provider
	 * @return static Fluent.
	 */
	public function set_provider( EmailProviderInterface $provider ) : static {
		$this->provider = $provider;
		return $this;
	}

	/**
	 * Return the provider messages are sent with.
	 *
	 * @return ?EmailProviderInterface
	 */
	public function get_provider() : ?EmailProviderInterface {
		return $this->provider;
	}

	/*
	|----------------
	| FLUENT BUILDER
	|----------------
	*/

	/**
	 * Set the recipient(s).
	 *
	 * @param string|string[] $to
	 * @return static Fluent.
	 */
	public function to( string|array $to ) : static {
		$this->pending['to'] = $to;
		return $this;
	}

	/**
	 * Set the CC recipient(s).
	 *
	 * @param string|string[] $cc
	 * @return static Fluent.
	 */
	public function cc( string|array $cc ) : static {
		$this->pending['cc'] = $cc;
		return $this;
	}

	/**
	 * Set the BCC recipient(s).
	 *
	 * @param string|string[] $bcc
	 * @return static Fluent.
	 */
	public function bcc( string|array $bcc ) : static {
		$this->pending['bcc'] = $bcc;
		return $this;
	}

	/**
	 * Set the sender.
	 *
	 * Accepts a plain email string or ['email' => '...', 'name' => '...'].
	 *
	 * @param string|array<string,string> $from
	 * @return static Fluent.
	 */
	public function from( string|array $from ) : static {
		$this->pending['from'] = $from;
		return $this;
	}

	/**
	 * Set the email subject.
	 *
	 * @param string $subject
	 * @return static Fluent.
	 */
	public function subject( string $subject ) : static {
		$this->pending['subject'] = $subject;
		return $this;
	}

	/**
	 * Set the email body (HTML).
	 *
	 * @param string $body
	 * @return static Fluent.
	 */
	public function body( string $body ) : static {
		$this->pending['body'] = $body;
		return $this;
	}

	/**
	 * Set the plain-text alternative of the body.
	 *
	 * @param string $text
	 * @return static Fluent.
	 */
	public function text( string $text ) : static {
		$this->pending['text'] = $text;
		return $this;
	}

	/**
	 * Set the reply-to address.
	 *
	 * @param string|array<string,string> $reply_to
	 * @return static Fluent.
	 */
	public function reply_to( string|array $reply_to ) : static {
		$this->pending['reply_to'] = $reply_to;
		return $this;
	}

	/**
	 * Add an attachment to the pending message.
	 *
	 * @param string $path     Absolute file path.
	 * @param string $filename Filename shown in the email. Defaults to basename.
	 * @param string $mime     MIME type. Defaults to application/octet-stream.
	 * @return static Fluent.
	 */
	public function attach( string $path, string $filename = '', string $mime = 'application/octet-stream' ) : static {
		$this->pending['attachments'][] = [
			'type'     => 'path',
			'content'  => $path,
			'filename' => '' !== $filename ? $filename : basename( $path ),
			'mime'     => $mime,
		];

		return $this;
	}

	/**
	 * Add a custom header to the pending message.
	 *
	 * @param string $name
	 * @param string $value
	 * @return static Fluent.
	 */
	public function header( string $name, string $value ) : static {
		$this->pending['headers'][ $name ] = $value;
		return $this;
	}

	/*
	|--------
	| SEND
	|--------
	*/

	/**
	 * Send an email.
	 *
	 * Accepts either an explicit EmailMessage or uses the fluent pending
	 * data accumulated via the builder methods.
	 *
	 * Resets the fluent builder state after a successful or failed send.
	 *
	 * @param EmailMessage|null $message Explicit message, or null to use fluent builder.
	 * @return EmailResponse
	 * @throws InvalidArgumentException If the message data is invalid.
	 * @throws EmailTransportException  On provider send failure.
	 * @throws RuntimeException         If no provider is configured.
	 */
	public function send( ?EmailMessage $message = null ) : EmailResponse {
		if ( null === $message ) {
			$message = $this->build_message_from_pending();
		}

		try {
			if ( null === $this->provider ) {
				throw new RuntimeException( 'Mailer: no email provider is configured.' );
			}

			return $this->provider->send( $message );
		} finally {
			// Always reset the fluent builder, even if send() throws.
			$this->pending = [];
		}
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Build an EmailMessage from the accumulated fluent builder state.
	 *
	 * @return EmailMessage
	 * @throws InvalidArgumentException If required fields are missing.
	 */
	protected function build_message_from_pending() : EmailMessage {
		if ( empty( $this->pending ) ) {
			throw new InvalidArgumentException(
				'Mailer: no message data provided. '
				. 'Use the fluent builder or pass an EmailMessage to send().'
			);
		}

		return new EmailMessage( $this->pending );
	}
}
