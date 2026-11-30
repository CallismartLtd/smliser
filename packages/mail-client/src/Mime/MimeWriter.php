<?php
/**
 * MIME message writer.
 *
 * @package Callismart\MailClient\Mime
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Mime;

use Callismart\MailClient\EmailMessage;
use Generator;

/**
 * Renders an EmailMessage as a 7-bit MIME message (RFC 5322 / RFC 2045).
 *
 * Output is produced in chunks that each end with CRLF, so large attachments
 * are streamed from disk instead of being held in memory. Every line stays
 * under 998 characters and contains only ASCII.
 */
final class MimeWriter {
	private const EOL = "\r\n";

	/**
	 * Headers the writer sets itself; custom headers with these names are ignored.
	 */
	private const RESERVED_HEADERS = [
		'bcc', 'cc', 'content-transfer-encoding', 'content-type', 'date', 'from',
		'message-id', 'mime-version', 'reply-to', 'subject', 'to',
	];

	/**
	 * Raw bytes read per attachment chunk; a multiple of 57 so each base64 line is 76 characters.
	 */
	private const ATTACHMENT_CHUNK = 57 * 1024;

	/**
	 * Render the message.
	 *
	 * @param EmailMessage                        $message    The message.
	 * @param array{email: string, name: string} $from       Resolved sender.
	 * @param string                              $message_id Message-ID without angle brackets.
	 * @return Generator<int, string>
	 */
	public function write( EmailMessage $message, array $from, string $message_id ) : Generator {
		$html        = (string) $message->get( 'body', '' );
		$text        = (string) ( $message->get( 'text', '' ) ?? '' );
		$attachments = (array) $message->get( 'attachments', [] );

		$headers   = [];
		$headers[] = 'Message-ID: <' . HeaderEncoder::sanitize( $message_id ) . '>';
		$headers[] = 'Date: ' . date( 'r' );
		$headers[] = HeaderEncoder::address_list( 'From', [ $from ] );
		$headers[] = HeaderEncoder::address_list( 'To', $this->mailboxes( (array) $message->get( 'to', [] ) ) );

		$cc = (array) $message->get( 'cc', [] );
		if ( ! empty( $cc ) ) {
			$headers[] = HeaderEncoder::address_list( 'Cc', $this->mailboxes( $cc ) );
		}

		$reply_to = $message->get( 'reply_to' );
		if ( is_array( $reply_to ) && ! empty( $reply_to['email'] ) ) {
			$headers[] = HeaderEncoder::address_list( 'Reply-To', [ $reply_to ] );
		}

		$headers[] = HeaderEncoder::unstructured( 'Subject', (string) $message->get( 'subject', '' ) );
		$headers[] = 'MIME-Version: 1.0';

		foreach ( (array) $message->get( 'headers', [] ) as $name => $value ) {
			$name = trim( (string) $name );

			if ( ! HeaderEncoder::is_valid_name( $name ) || in_array( strtolower( $name ), self::RESERVED_HEADERS, true ) ) {
				continue;
			}

			$headers[] = HeaderEncoder::unstructured( $name, (string) $value );
		}

		$mixed = $this->boundary();
		$alt   = $this->boundary();

		if ( ! empty( $attachments ) ) {
			$headers[] = 'Content-Type: multipart/mixed;' . self::EOL . ' boundary="' . $mixed . '"';
			yield implode( self::EOL, $headers ) . self::EOL . self::EOL;

			yield '--' . $mixed . self::EOL;
			yield from $this->body_parts( $html, $text, $alt );

			foreach ( $attachments as $attachment ) {
				yield self::EOL . '--' . $mixed . self::EOL;
				yield from $this->attachment( (array) $attachment );
			}

			yield self::EOL . '--' . $mixed . '--' . self::EOL;
			return;
		}

		yield implode( self::EOL, $headers ) . self::EOL;
		yield from $this->body_parts( $html, $text, $alt );
	}

	/**
	 * The text/html part, or a multipart/alternative of text and HTML.
	 *
	 * Starts with the part's own headers, so it can follow the message
	 * headers directly or a multipart boundary line.
	 *
	 * @param string $html
	 * @param string $text
	 * @param string $boundary
	 * @return Generator<int, string>
	 */
	private function body_parts( string $html, string $text, string $boundary ) : Generator {
		if ( '' === trim( $text ) ) {
			yield $this->text_part( 'text/html', $html );
			return;
		}

		yield 'Content-Type: multipart/alternative;' . self::EOL . ' boundary="' . $boundary . '"' . self::EOL . self::EOL;
		yield '--' . $boundary . self::EOL;
		yield $this->text_part( 'text/plain', $text );
		yield self::EOL . '--' . $boundary . self::EOL;
		yield $this->text_part( 'text/html', $html );
		yield self::EOL . '--' . $boundary . '--' . self::EOL;
	}

	/**
	 * A quoted-printable text part (headers and body), ending with CRLF.
	 *
	 * @param string $type    MIME type.
	 * @param string $content UTF-8 content.
	 * @return string
	 */
	private function text_part( string $type, string $content ) : string {
		$content = (string) preg_replace( '/\r\n|\r|\n/', self::EOL, $content );
		$encoded = quoted_printable_encode( $content );

		return 'Content-Type: ' . $type . '; charset=UTF-8' . self::EOL
			. 'Content-Transfer-Encoding: quoted-printable' . self::EOL . self::EOL
			. rtrim( $encoded, self::EOL ) . self::EOL;
	}

	/**
	 * A base64 attachment part, streamed from disk for path attachments.
	 *
	 * @param array<string, mixed> $attachment Normalised attachment (type, content, filename, mime).
	 * @return Generator<int, string>
	 */
	private function attachment( array $attachment ) : Generator {
		$filename = (string) ( $attachment['filename'] ?? '' );
		$mime     = (string) ( $attachment['mime'] ?? '' );

		if ( 1 !== preg_match( '/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/i', $mime ) ) {
			$mime = 'application/octet-stream';
		}

		if ( '' === $filename ) {
			$filename = 'attachment';
		}

		yield 'Content-Type: ' . $mime . '; ' . HeaderEncoder::filename_param( 'name', $filename ) . self::EOL
			. 'Content-Transfer-Encoding: base64' . self::EOL
			. 'Content-Disposition: attachment; ' . HeaderEncoder::filename_param( 'filename', $filename ) . self::EOL . self::EOL;

		if ( 'path' === ( $attachment['type'] ?? 'path' ) ) {
			$path   = (string) ( $attachment['content'] ?? '' );
			$handle = ( '' !== $path && is_file( $path ) && is_readable( $path ) ) ? @fopen( $path, 'rb' ) : false;

			if ( false === $handle ) {
				return;
			}

			try {
				while ( ! feof( $handle ) ) {
					$chunk = fread( $handle, self::ATTACHMENT_CHUNK );
					if ( false === $chunk || '' === $chunk ) {
						break;
					}
					yield chunk_split( base64_encode( $chunk ), 76, self::EOL );
				}
			} finally {
				fclose( $handle );
			}

			return;
		}

		// Inline content is already base64; normalise it to 76-character lines.
		$encoded = (string) preg_replace( '/[^A-Za-z0-9+\/=]/', '', (string) ( $attachment['content'] ?? '' ) );
		if ( '' !== $encoded ) {
			yield chunk_split( $encoded, 76, self::EOL );
		}
	}

	/**
	 * Turn a list of addresses into mailboxes.
	 *
	 * @param string[] $addresses
	 * @return array<int, array{email: string, name: string}>
	 */
	private function mailboxes( array $addresses ) : array {
		return array_map( static fn ( $email ) : array => [ 'email' => (string) $email, 'name' => '' ], array_values( $addresses ) );
	}

	/**
	 * A random boundary that cannot appear in quoted-printable or base64 output.
	 *
	 * @return string
	 */
	private function boundary() : string {
		return '=_' . bin2hex( random_bytes( 16 ) );
	}
}
