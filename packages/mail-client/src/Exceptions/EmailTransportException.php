<?php
/**
 * Email transport exception.
 *
 * @package Callismart\MailClient\Exceptions
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when a message cannot be delivered to the provider.
 *
 * is_transient() tells callers whether retrying later can succeed: SMTP 4xx
 * replies (greylisting, rate limits, a full mailbox) and lost connections are
 * transient; 5xx replies and configuration errors are not.
 */
class EmailTransportException extends RuntimeException {
	/**
	 * @param string         $message   Error message.
	 * @param int            $smtp_code SMTP reply code, or 0 when there was none.
	 * @param bool|null      $transient Whether a retry can succeed; null derives it from $smtp_code.
	 * @param Throwable|null $previous  Previous exception.
	 */
	public function __construct(
		string $message,
		protected int $smtp_code = 0,
		protected ?bool $transient = null,
		?Throwable $previous = null
	) {
		parent::__construct( $message, $smtp_code, $previous );
	}

	/**
	 * The SMTP reply code that caused the failure, or 0.
	 *
	 * @return int
	 */
	public function get_smtp_code() : int {
		return $this->smtp_code;
	}

	/**
	 * Whether retrying later may succeed.
	 *
	 * @return bool
	 */
	public function is_transient() : bool {
		if ( null !== $this->transient ) {
			return $this->transient;
		}

		return $this->smtp_code >= 400 && $this->smtp_code < 500;
	}
}
