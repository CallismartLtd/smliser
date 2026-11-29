<?php
/**
 * Completion result class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Console\Completion
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Console\Completion;

/**
 * The candidates for the word under the cursor, and where that word starts.
 */
final readonly class CompletionResult {

	/**
	 * @param int      $start      Byte offset in the line where the word being completed starts.
	 * @param string   $word       The word as typed so far (from $start up to the cursor).
	 * @param string[] $candidates Full replacements for $word, sorted. Each one starts with $word.
	 */
	public function __construct(
		public int $start,
		public string $word,
		public array $candidates
	) {}

	/**
	 * A result with nothing to offer.
	 *
	 * @param int    $start
	 * @param string $word
	 * @return self
	 */
	public static function none( int $start, string $word ) : self {
		return new self( $start, $word, [] );
	}

	/**
	 * Whether there are no candidates.
	 *
	 * @return bool
	 */
	public function is_empty() : bool {
		return [] === $this->candidates;
	}

	/**
	 * The longest prefix every candidate shares.
	 *
	 * @return string
	 */
	public function common_prefix() : string {
		if ( [] === $this->candidates ) {
			return $this->word;
		}

		$prefix = (string) $this->candidates[0];

		foreach ( $this->candidates as $candidate ) {
			$length = min( strlen( $prefix ), strlen( $candidate ) );
			$i      = 0;

			while ( $i < $length && $prefix[ $i ] === $candidate[ $i ] ) {
				++$i;
			}

			$prefix = substr( $prefix, 0, $i );
		}

		return $prefix;
	}
}
