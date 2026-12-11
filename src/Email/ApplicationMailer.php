<?php
/**
 * Application mail defaults.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Email;

use Callismart\Mail\EmailMessage;
use Callismart\Mail\EmailResponse;
use Callismart\Mail\Mailer;
use Callismart\Mail\Providers\EmailProviderInterface;

/**
 * Applies the site's reply address without overriding an individual message.
 */
class ApplicationMailer extends Mailer {

	public function __construct( ?EmailProviderInterface $provider = null, private ?EmailProvidersRegistry $registry = null ) {
		parent::__construct( $provider );
	}

	public function send( ?EmailMessage $message = null ) : EmailResponse {
		try {
			$message ??= $this->build_message_from_pending();
			$message = clone $message;

			if ( ! $message->has( 'reply_to' ) ) {
				$registry = $this->registry ?? EmailProvidersRegistry::instance();
				$reply_to = $registry->get_default_reply_to();
				// Without Reply-To, mail clients reply to the provider's actual From address.
				if ( '' !== $reply_to ) {
					$message->set( 'reply_to', $reply_to )->validate();
				}
			}

			return parent::send( $message );
		} finally {
			$this->pending = [];
		}
	}
}
