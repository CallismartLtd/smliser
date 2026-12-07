<?php
/**
 * Extension class map class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

/**
 * What the class loader loads for a set of enabled extensions: compiled by
 * ExtensionLibraries, cached in a PHP file, read on every request.
 */
final class ExtensionClassMap {

	/**
	 * Where a shared library comes from when the app ships it.
	 */
	public const FROM_APP = '@app';

	/**
	 * Constructor.
	 *
	 * @param string                                                      $fingerprint What it was compiled from.
	 * @param array<string, string>                                       $classes     Class => absolute file.
	 * @param array<string, string>                                       $files       Files to load before the extensions register, in order:
	 *                                                                                  Composer's file identifier => absolute file.
	 * @param array<string, string[]>                                     $namespaces  PSR-4 namespaces of the extensions' composer.json => folders.
	 * @param array<string, array<string, array{version: string, from: string}>> $libraries Slug => package => its version and who
	 *                                                                                  loads it (the slug itself, another slug, or FROM_APP).
	 * @param array<string, string>                                       $rejected    Slug => why its libraries cannot load.
	 */
	public function __construct(
		public readonly string $fingerprint,
		public readonly array $classes,
		public readonly array $files,
		public readonly array $namespaces,
		public readonly array $libraries,
		public readonly array $rejected
	) {}

	/**
	 * Rebuild from to_array().
	 *
	 * @param array<string, mixed> $data
	 * @return self|null Null when the data is not a class map.
	 */
	public static function from_array( array $data ) : ?self {
		foreach ( [ 'classes', 'files', 'namespaces', 'libraries', 'rejected' ] as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
				return null;
			}
		}

		if ( ! is_string( $data['fingerprint'] ?? null ) ) {
			return null;
		}

		return new self( $data['fingerprint'], $data['classes'], $data['files'], $data['namespaces'], $data['libraries'], $data['rejected'] );
	}

	/**
	 * The data to cache.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array() : array {
		return [
			'fingerprint' => $this->fingerprint,
			'classes'     => $this->classes,
			'files'       => $this->files,
			'namespaces'  => $this->namespaces,
			'libraries'   => $this->libraries,
			'rejected'    => $this->rejected,
		];
	}
}
