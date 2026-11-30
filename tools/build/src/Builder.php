<?php
/**
 * Builder class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Build
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Build;

/**
 * Builds the application and its release artifacts.
 */
final class Builder {

	/**
	 * Repository directories every build copies.
	 */
	private const SOURCE_DIRS = [ 'src', 'templates', 'assets', 'themes', 'languages' ];

	/**
	 * Number of files copied in this run.
	 *
	 * @var int
	 */
	private int $copied = 0;

	/**
	 * Constructor.
	 *
	 * @param BuildContext $context Build context.
	 * @param BuildConsole $console Console.
	 */
	public function __construct(
		private readonly BuildContext $context,
		private readonly BuildConsole $console
	) {}

	/**
	 * Build the application into the given layout, then package it.
	 *
	 * @param Layout $layout Build layout.
	 * @throws BuildException On any failure.
	 */
	public function run( Layout $layout ) : void {
		$started = microtime( true );

		$this->console->write(
			sprintf( 'Building %s %s (core: %s)', $this->context->project->name, $this->context->project->version, $layout->core_path() )
		);

		$this->validate( $layout );
		$this->prepare_output();
		$this->copy_sources( $layout );
		$this->configure_update_server( $layout );
		$this->copy_root_files( $layout );

		if ( $this->context->minify ) {
			( new AssetMinifier( $this->context, $this->console ) )->run( $this->context->target( $layout->assets_path() ) );
		}

		$this->install_dependencies( $layout );
		$this->write_generated_files( $layout );

		// One timestamp for the manifest and every zip entry. SOURCE_DATE_EPOCH
		// (reproducible-builds.org) pins it, so rebuilding the same source can
		// give an identical zip.
		$time = false !== getenv( 'SOURCE_DATE_EPOCH' ) ? (int) getenv( 'SOURCE_DATE_EPOCH' ) : time();

		// Check again on what actually ships, after every step that writes files.
		$this->console->step( 'Checking release keys' );
		( new ReleaseKeyGuard( $this->context, $this->console ) )->check( $this->context->out_dir, 'Build' );

		( new ReleaseManifest( $this->context, $this->console ) )->write( $time );
		( new ReleasePackager( $this->context, $this->console ) )->run( $time );

		$this->console->write(
			sprintf( '%sDone in %.1fs → %s', PHP_EOL, microtime( true ) - $started, $this->context->out_dir )
		);
	}

	/**
	 * Set the update server URL in the copied application for production builds.
	 *
	 * The repository source stays configured for local development.
	 *
	 * @param Layout $layout Build layout.
	 * @throws BuildException When the copied UpdateServer source cannot be updated.
	 */
	private function configure_update_server( Layout $layout ) : void {
		if ( ! $this->context->production ) {
			return;
		}

		$path	= $this->context->target( $layout->core_path() . '/Environments/Application/Update/UpdateServer.php' );

		$source = @file_get_contents( $path );

		if ( false === $source ) {
			throw new BuildException( 'Could not read the copied UpdateServer.php for production configuration.' );
		}

		$local_host = "public const HOST = 'https://smliser.local';";
		if ( 1 !== substr_count( $source, $local_host ) ) {
			throw new BuildException( 'Could not find exactly one local UpdateServer::HOST declaration to replace.' );
		}

		$production_host = "public const HOST = 'https://apiv1.callismart.com.ng';";
		if ( false === file_put_contents( $path, str_replace( $local_host, $production_host, $source ) ) ) {
			throw new BuildException( 'Could not write the production UpdateServer::HOST declaration.' );
		}

		$this->console->success( 'Update server URL set to https://apiv1.callismart.com.ng' );
	}

	/*
	|-----------
	| Validation
	|-----------
	*/

	/**
	 * Check sources and the output path before touching anything.
	 *
	 * @param Layout $layout Build layout.
	 * @throws BuildException When a precondition fails.
	 */
	private function validate( Layout $layout ) : void {
		$this->console->step( 'Validating' );

		foreach ( self::SOURCE_DIRS as $dir ) {
			if ( ! is_dir( $this->context->source( $dir ) ) ) {
				throw new BuildException( "Source directory {$dir}/ not found in {$this->context->repo_root}." );
			}
		}

		foreach ( array_keys( $layout->root_files() ) as $file ) {
			if ( ! is_file( $this->context->source( $file ) ) ) {
				throw new BuildException( "Root file {$file} not found." );
			}
		}

		if ( ! is_file( $this->context->source( 'composer.json' ) ) ) {
			throw new BuildException( 'composer.json not found.' );
		}

		$this->guard_output_path();

		// Fail before copying anything when the release would ship keys that
		// cannot verify the next update.
		( new ReleaseKeyGuard( $this->context, $this->console ) )->check( $this->context->source( 'src' ), 'Sources' );

		$this->console->success( 'Sources and output path OK' );
	}

	/**
	 * Refuse output paths that would delete or nest inside the repository sources.
	 *
	 * @throws BuildException When the output path is unsafe.
	 */
	private function guard_output_path() : void {
		$out  = $this->normalize( $this->context->out_dir );
		$root = $this->normalize( $this->context->repo_root );

		if ( $out === $root || str_starts_with( $root . '/', $out . '/' ) ) {
			throw new BuildException( 'Output directory must not be the repository root or one of its parents.' );
		}

		foreach ( self::SOURCE_DIRS as $dir ) {
			$source = $root . '/' . $dir;
			if ( $out === $source || str_starts_with( $out . '/', $source . '/' ) ) {
				throw new BuildException( "Output directory must not be inside {$dir}/." );
			}
		}
	}

	/*
	|----------------
	| Copying sources
	|----------------
	*/

	/**
	 * Reset the output directory.
	 *
	 * @throws BuildException When the directory cannot be created.
	 */
	private function prepare_output() : void {
		$this->console->step( 'Preparing output directory' );

		if ( is_dir( $this->context->out_dir ) ) {
			$this->remove_tree( $this->context->out_dir );
		}

		$this->make_dir( $this->context->out_dir );
		$this->console->success( $this->context->out_dir );
	}

	/**
	 * Copy src/, templates/, assets/, themes/ and languages/ into the runtime directory.
	 *
	 * Theme assets are not minified: a theme ships its files as written.
	 *
	 * @param Layout $layout Build layout.
	 * @throws BuildException When a copy fails.
	 */
	private function copy_sources( Layout $layout ) : void {
		$this->console->step( 'Copying sources' );

		foreach ( $layout->source_dirs() as $source => $destination ) {
			$before = $this->copied;

			$this->copy_tree( $this->context->source( $source ), $this->context->target( $destination ) );

			$this->console->success( sprintf( '%s/ → %s/ (%d files)', $source, $destination, $this->copied - $before ) );
		}
	}


	/**
	 * Copy the root files (licence, changelog, readme, example configurations).
	 *
	 * @param Layout $layout Build layout.
	 * @throws BuildException When a copy fails.
	 */
	private function copy_root_files( Layout $layout ) : void {
		$this->console->step( 'Copying root files' );

		foreach ( $layout->root_files() as $source => $destination ) {
			$this->copy_file( $this->context->source( $source ), $this->context->target( $destination ) );
			$this->console->success( $destination );
		}
	}

	/*
	|----------------------
	| Composer dependencies
	|----------------------
	*/

	/**
	 * Write the rewritten composer.json, copy composer.lock and run composer install.
	 *
	 * @param Layout $layout Build layout.
	 * @throws BuildException When Composer fails.
	 */
	private function install_dependencies( Layout $layout ) : void {
		$this->console->step( 'Installing dependencies' );

		$composer_dir = $this->context->target( $layout->composer_path() );
		$this->make_dir( $composer_dir );

		file_put_contents( $composer_dir . '/composer.json', $this->composer_json() );
		$this->console->success( BuildContext::join( $layout->composer_path(), 'composer.json' ) );

		$lock = $this->context->source( 'composer.lock' );
		if ( is_file( $lock ) ) {
			$this->copy_file( $lock, $composer_dir . '/composer.lock' );
			$this->console->success( BuildContext::join( $layout->composer_path(), 'composer.lock' ) );
		} else {
			$this->console->warn( 'composer.lock not found; Composer will resolve versions fresh.' );
		}

		$staged = $this->stage_path_repositories( $composer_dir );

		$command = [
			$this->context->composer,
			'install',
			'--no-dev',
			'--optimize-autoloader',
			'--no-interaction',
			'--no-progress',
			'--working-dir=' . $composer_dir,
		];

		// Path repositories are copied into vendor/, not symlinked: the release
		// must not point back into the repository.
		$env                               = getenv();
		$env['COMPOSER_MIRROR_PATH_REPOS'] = '1';

		$process = @proc_open( $command, [ 0 => STDIN, 1 => STDOUT, 2 => STDERR ], $pipes, $composer_dir, $env );
		if ( ! is_resource( $process ) ) {
			throw new BuildException( "Could not start Composer ({$this->context->composer}). Pass --composer=<path>." );
		}

		$code = proc_close( $process );

		foreach ( $staged as $dir ) {
			$this->remove_tree( $dir );

			// Drop parents left empty (e.g. packages/), up to the composer directory.
			for ( $parent = dirname( $dir ); $parent !== $composer_dir && str_starts_with( $parent, $composer_dir ); $parent = dirname( $parent ) ) {
				if ( ! @rmdir( $parent ) ) {
					break;
				}
			}
		}

		if ( 0 !== $code ) {
			throw new BuildException( "composer install exited with code {$code}." );
		}

		$this->console->success( BuildContext::join( $layout->composer_path(), 'vendor' ) . '/ installed' );
	}

	/**
	 * Copy the packages of "path" repositories (e.g. packages/mail-client) next
	 * to the build's composer.json, so their relative URLs resolve there.
	 *
	 * Composer mirrors them into vendor/; the copies are removed afterwards.
	 *
	 * @param string $composer_dir Build directory holding composer.json.
	 * @return string[] Directories that were staged.
	 * @throws BuildException When a repository path is not inside the repository.
	 */
	private function stage_path_repositories( string $composer_dir ) : array {
		$data   = json_decode( (string) file_get_contents( $this->context->source( 'composer.json' ) ), true );
		$staged = [];

		foreach ( (array) ( $data['repositories'] ?? [] ) as $repository ) {
			if ( 'path' !== ( $repository['type'] ?? '' ) || ! is_string( $repository['url'] ?? null ) ) {
				continue;
			}

			$url = trim( str_replace( '\\', '/', $repository['url'] ), '/' );

			if ( '' === $url || str_starts_with( $url, '/' ) || preg_match( '#(^|/)\.\.(/|$)|[*?]#', $url ) || ! is_dir( $this->context->source( $url ) ) ) {
				throw new BuildException( "Path repository \"{$repository['url']}\" must be a directory inside the repository." );
			}

			$target = $composer_dir . '/' . $url;
			$this->copy_tree( $this->context->source( $url ), $target, [ 'vendor', 'tests', '.phpunit.cache', 'composer.lock' ] );
			$staged[] = $target;

			$this->console->success( "{$url}/ staged for Composer" );
		}

		return $staged;
	}

	/**
	 * The repository composer.json with psr-4 paths under src/ pointed at the core directory.
	 *
	 * Decoded as objects so empty JSON objects round-trip as {} rather than [].
	 * Only `autoload` changes, which is not part of the lock file's content-hash.
	 *
	 * @return string
	 * @throws BuildException When composer.json is invalid.
	 */
	private function composer_json() : string {
		try {
			$data = json_decode( (string) file_get_contents( $this->context->source( 'composer.json' ) ), false, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			throw new BuildException( 'composer.json is not valid JSON: ' . $e->getMessage() );
		}

		$core = Layout::CORE_DIR;

		if ( 'src' !== $core && isset( $data->autoload->{'psr-4'} ) ) {
			$remap = static fn ( string $path ) : string => ( 'src' === rtrim( $path, '/' ) || str_starts_with( $path, 'src/' ) )
				? $core . '/' . ltrim( substr( $path, 3 ), '/' )
				: $path;

			foreach ( get_object_vars( $data->autoload->{'psr-4'} ) as $namespace => $paths ) {
				$data->autoload->{'psr-4'}->{$namespace} = is_array( $paths ) ? array_map( $remap, $paths ) : $remap( $paths );
				$this->console->info( sprintf( 'psr-4 %s → %s', $namespace, json_encode( $data->autoload->{'psr-4'}->{$namespace}, JSON_UNESCAPED_SLASHES ) ) );
			}
		}

		return json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
	}

	/*
	|----------------
	| Generated files
	|----------------
	*/

	/**
	 * Write the generated files (entry points, server configurations).
	 *
	 * @param Layout $layout Build layout.
	 * @throws BuildException When a file cannot be written.
	 */
	private function write_generated_files( Layout $layout ) : void {
		$this->console->step( 'Generating files' );

		foreach ( $layout->generated_files( $this->context ) as $relative => $file ) {
			$path = $this->context->target( $relative );
			$this->make_dir( dirname( $path ) );

			if ( false === file_put_contents( $path, $file['contents'] ) ) {
				throw new BuildException( "Could not write {$relative}." );
			}

			chmod( $path, $file['mode'] );
			$this->console->success( sprintf( '%s (%o)', $relative, $file['mode'] ) );
		}
	}

	/*
	|-------------------
	| Filesystem helpers
	|-------------------
	*/

	/**
	 * Recursively copy a directory.
	 *
	 * @param string   $source      Source directory.
	 * @param string   $destination Destination directory.
	 * @param string[] $exclude     Source-relative directories to skip.
	 * @throws BuildException When a copy fails.
	 */
	private function copy_tree( string $source, string $destination, array $exclude = [] ) : void {
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $source, \FilesystemIterator::SKIP_DOTS ),
				static function ( \SplFileInfo $item ) use ( $source, $exclude ) : bool {
					$relative = str_replace( '\\', '/', substr( $item->getPathname(), strlen( $source ) + 1 ) );
					return ! in_array( $relative, $exclude, true );
				}
			),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		$this->make_dir( $destination );

		foreach ( $iterator as $item ) {
			$target = $destination . '/' . str_replace( '\\', '/', substr( $item->getPathname(), strlen( $source ) + 1 ) );

			if ( $item->isDir() ) {
				$this->make_dir( $target );
				continue;
			}

			$this->copy_file( $item->getPathname(), $target );
		}
	}

	/**
	 * Copy one file, preserving its permission bits.
	 *
	 * @param string $source      Source file.
	 * @param string $destination Destination file.
	 * @throws BuildException When the copy fails.
	 */
	private function copy_file( string $source, string $destination ) : void {
		$this->make_dir( dirname( $destination ) );

		if ( ! copy( $source, $destination ) ) {
			throw new BuildException( "Could not copy {$source}." );
		}

		@chmod( $destination, fileperms( $source ) & 0777 );
		++$this->copied;
	}

	/**
	 * Create a directory recursively.
	 *
	 * @param string $dir Directory.
	 * @throws BuildException When creation fails.
	 */
	private function make_dir( string $dir ) : void {
		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			throw new BuildException( "Could not create {$dir}." );
		}
	}

	/**
	 * Remove a directory tree without following symlinks.
	 *
	 * @param string $dir Directory.
	 */
	private function remove_tree( string $dir ) : void {
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			( $item->isDir() && ! $item->isLink() ) ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		rmdir( $dir );
	}

	/**
	 * Normalize a path for comparison.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private function normalize( string $path ) : string {
		$real = realpath( $path );
		return rtrim( str_replace( '\\', '/', false !== $real ? $real : $path ), '/' );
	}
}
