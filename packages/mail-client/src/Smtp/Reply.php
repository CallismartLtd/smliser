<?php
/**
 * SMTP reply.
 *
 * @package Callismart\MailClient\Smtp
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Smtp;

/**
 * One (possibly multi-line) server reply.
 */
final class Reply {
	/**
	 * @param int      $code  Three-digit reply code.
	 * @param string[] $lines Text of each line, without the code and separator.
	 */
	public function __construct(
		public readonly int $code,
		public readonly array $lines
	) {}

	/**
	 * Whether the code is in the 2xx range.
	 *
	 * @return bool
	 */
	public function is_success() : bool {
		return $this->code >= 200 && $this->code < 300;
	}

	/**
	 * The reply text on one line.
	 *
	 * @return string
	 */
	public function text() : string {
		return trim( implode( ' ', array_map( 'trim', $this->lines ) ) );
	}

	/**
	 * "<code> <text>", for error messages.
	 *
	 * @return string
	 */
	public function __toString() : string {
		return trim( $this->code . ' ' . $this->text() );
	}
}
