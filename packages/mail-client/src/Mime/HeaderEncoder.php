<?php
/**
 * Header encoding helpers.
 *
 * @package Callismart\MailClient\Mime
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\MailClient\Mime;

/**
 * Builds 7-bit safe, folded message headers (RFC 5322, RFC 2047, RFC 2231).
 *
 * Everything this class returns is plain ASCII, so messages are accepted by
 * servers that do not support SMTPUTF8 or 8BITMIME.
 */
final class HeaderEncoder {
	/**
	 * Recommended maximum header line length (RFC 5322 §2.1.1).
	 */
	public const LINE_LENGTH = 78;

	/**
	 * Raw bytes per encoded word: base64 of 39 bytes is 52 characters, so a
	 * word is 64 characters ("=?UTF-8?B?" + 52 + "?="). That is within the
	 * 75-character limit and leaves room for the header name on the first line.
	 */
	private const WORD_BYTES = 39;

	/**
	 * Remove line breaks and NUL bytes, which would end the header early
	 * (header injection) and are never valid inside a header value.
	 *
	 * @param string $value
	 * @return string
	 */
	public static function sanitize( string $value ) : string {
		return trim( (string) preg_replace( '/[\r\n\0]+/', ' ', $value ) );
	}

	/**
	 * Whether a header field name is valid (RFC 5322 §3.6.8 ftext).
	 *
	 * @param string $name
	 * @return bool
	 */
	public static function is_valid_name( string $name ) : bool {
		return 1 === preg_match( '/^[\x21-\x39\x3B-\x7E]+$/', $name );
	}

	/**
	 * A complete unstructured header such as Subject, folded and encoded.
	 *
	 * @param string $name  Header name.
	 * @param string $value Header value (UTF-8).
	 * @return string "Name: value" without a trailing line break.
	 */
	public static function unstructured( string $name, string $value ) : string {
		$value  = self::sanitize( $value );
		$prefix = $name . ': ';

		if ( self::is_printable_ascii( $value ) ) {
			return self::fold_words( $prefix, preg_split( '/(?<= )/', $value ) ?: [ $value ] );
		}

		return self::fold_words( $prefix, self::encoded_words( $value ) );
	}

	/**
	 * A complete address header (From, To, Cc, Reply-To), folded after commas.
	 *
	 * @param string                                   $name      Header name.
	 * @param array<int, array{email: string, name?: string}> $mailboxes Addresses.
	 * @return string "Name: a, b" without a trailing line break.
	 */
	public static function address_list( string $name, array $mailboxes ) : string {
		$items = [];

		foreach ( $mailboxes as $mailbox ) {
			$items[] = self::mailbox( (string) $mailbox['email'], (string) ( $mailbox['name'] ?? '' ) );
		}

		$tokens = [];
		$last   = count( $items ) - 1;

		foreach ( $items as $i => $item ) {
			// Fold points are the spaces between words (allowed inside quoted names too).
			$parts = preg_split( '/(?<= )/', $item ) ?: [ $item ];
			foreach ( $parts as $j => $part ) {
				$tokens[] = $part . ( $i < $last && count( $parts ) - 1 === $j ? ', ' : '' );
			}
		}

		return self::fold_words( $name . ': ', $tokens );
	}

	/**
	 * One mailbox: "Display Name <user@example.com>" or the bare address.
	 *
	 * @param string $email
	 * @param string $display_name
	 * @return string
	 */
	public static function mailbox( string $email, string $display_name = '' ) : string {
		$email        = self::sanitize( $email );
		$display_name = self::sanitize( $display_name );

		if ( '' === $display_name ) {
			return $email;
		}

		return self::phrase( $display_name ) . ' <' . $email . '>';
	}

	/**
	 * Encode a display name (RFC 5322 phrase).
	 *
	 * Plain atoms stay as they are, names with specials such as "Doe, John"
	 * are quoted, and non-ASCII names become encoded words.
	 *
	 * @param string $text
	 * @return string
	 */
	public static function phrase( string $text ) : string {
		$text = self::sanitize( $text );

		if ( ! self::is_printable_ascii( $text ) ) {
			return implode( ' ', self::encoded_words( $text ) );
		}

		if ( 1 === preg_match( '/^[A-Za-z0-9!#$%&\'*+\/=?^_`{|}~ -]+$/', $text ) ) {
			return $text;
		}

		return '"' . addcslashes( $text, '"\\' ) . '"';
	}

	/**
	 * Content-Type / Content-Disposition filename parameters.
	 *
	 * ASCII names are quoted; other names get RFC 2231 "filename*" plus an
	 * encoded-word fallback for clients that only read the plain parameter.
	 *
	 * @param string $param    "name" or "filename".
	 * @param string $filename UTF-8 file name.
	 * @return string e.g. 'filename="report.pdf"'
	 */
	public static function filename_param( string $param, string $filename ) : string {
		$filename = self::sanitize( str_replace( [ '/', '\\' ], '_', $filename ) );

		if ( self::is_printable_ascii( $filename ) ) {
			return $param . '="' . addcslashes( $filename, '"\\' ) . '"';
		}

		$fallback = implode( ' ', self::encoded_words( $filename ) );

		return $param . '="' . $fallback . '"; ' . $param . "*=UTF-8''" . rawurlencode( $filename );
	}

	/**
	 * Split UTF-8 text into RFC 2047 "B" encoded words without splitting characters.
	 *
	 * Spaces are encoded inside the words, because readers drop the
	 * whitespace between two encoded words.
	 *
	 * @param string $text
	 * @return string[]
	 */
	public static function encoded_words( string $text ) : array {
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );

		if ( false === $chars ) {
			// Not valid UTF-8: encode the raw bytes rather than fail.
			$chars = str_split( $text );
		}

		$words  = [];
		$buffer = '';

		foreach ( $chars as $char ) {
			if ( '' !== $buffer && strlen( $buffer ) + strlen( $char ) > self::WORD_BYTES ) {
				$words[] = '=?UTF-8?B?' . base64_encode( $buffer ) . '?=';
				$buffer  = '';
			}
			$buffer .= $char;
		}

		if ( '' !== $buffer ) {
			$words[] = '=?UTF-8?B?' . base64_encode( $buffer ) . '?=';
		}

		return $words;
	}

	/**
	 * Whether $text is printable ASCII only.
	 *
	 * @param string $text
	 * @return bool
	 */
	public static function is_printable_ascii( string $text ) : bool {
		return 1 === preg_match( '/^[\x20-\x7E]*$/', $text );
	}

	/**
	 * Join tokens after $prefix, folding with CRLF + space before a token
	 * that would push the line past LINE_LENGTH.
	 *
	 * @param string   $prefix "Name: ".
	 * @param string[] $tokens Pieces that may be separated by a fold.
	 * @return string
	 */
	private static function fold_words( string $prefix, array $tokens ) : string {
		$lines   = [];
		$current = $prefix;

		foreach ( $tokens as $token ) {
			if ( '' === $token ) {
				continue;
			}

			$fits = strlen( $current ) + strlen( rtrim( $token ) ) <= self::LINE_LENGTH;

			// Fold before a token that does not fit, even right after the
			// header name: "Subject:" CRLF SP word is valid (RFC 5322 FWS).
			if ( ! $fits && '' !== trim( $current ) ) {
				$lines[] = rtrim( $current );
				$current = ' ';
			}

			// Encoded words must be separated by whitespace, which folding provides.
			if ( str_starts_with( $token, '=?' ) && ! in_array( substr( $current, -1 ), [ ' ', '' ], true ) ) {
				$current .= ' ';
			}

			$current .= $token;
		}

		$lines[] = rtrim( $current );

		return implode( "\r\n", $lines );
	}
}
