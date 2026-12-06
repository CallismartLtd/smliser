<?php
/**
 * GitHub release class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Build
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Build;

/**
 * Creates the GitHub release for the newest build in the release folder.
 *
 * Nothing is built here: it takes the files a signed production build
 * already wrote, checks them with tools/release/verify.php (the check the
 * "Publish release" workflow makes), and runs `gh release create` for them
 * unless GitHub already has that release. The tag goes on this checkout's
 * HEAD, which must be pushed and must carry the build's SMLISER_VER, since
 * the workflow checks out the tag and verifies against it.
 *
 * Release notes are the version's section of changelog.md. A version with a
 * pre-release suffix (1.2.0-rc.1) becomes a GitHub pre-release, which the
 * workflow does not publish to the live server.
 */
final class GitHubRelease {

	/**
	 * Constructor.
	 *
	 * @param string       $repo_root   Repository root.
	 * @param string       $release_dir Folder the build wrote its release files to.
	 * @param ProjectInfo  $project     The checkout's name and version.
	 * @param BuildConsole $console     Output.
	 * @param string       $gh          GitHub CLI binary.
	 * @param string       $git         Git binary.
	 * @param bool         $prerelease  Mark the release as a pre-release even without a suffix.
	 */
	public function __construct(
		private readonly string $repo_root,
		private readonly string $release_dir,
		private readonly ProjectInfo $project,
		private readonly BuildConsole $console,
		private readonly string $gh = 'gh',
		private readonly string $git = 'git',
		private readonly bool $prerelease = false
	) {}

	/**
	 * Create the release, or say why not.
	 *
	 * @return void
	 * @throws BuildException When there is no build, it fails a check, or gh/git fail.
	 */
	public function run() : void {
		$version = $this->latest_build();
		$tag     = 'v' . $version;

		$this->console->step( "Releasing {$tag} from {$this->release_dir}" );

		if ( $version !== $this->project->version ) {
			throw new BuildException( sprintf(
				'The newest build is %s, but this checkout is %s (SMLISER_VER). The tag goes on HEAD: check out the commit %s was built from, or build again.',
				$version,
				$this->project->version,
				$version
			) );
		}

		[ $code ] = $this->capture( [ $this->gh, '--version' ] );

		if ( 0 !== $code ) {
			throw new BuildException( "The GitHub CLI ({$this->gh}) is not available. Install it and run `gh auth login`, or pass --gh=<path>." );
		}

		$repo = $this->repository();

		$this->console->info( "GitHub repository: {$repo} (from the origin remote)" );

		[ $code, , $error ] = $this->capture( [ $this->gh, 'release', 'view', $tag, '--repo', $repo, '--json', 'tagName' ] );

		if ( 0 === $code ) {
			$this->console->info( "GitHub already has the release {$tag}: nothing to do." );
			return;
		}

		// Anything but "not found" (not signed in, no access, network) must stop here.
		if ( ! str_contains( strtolower( $error ), 'not found' ) ) {
			throw new BuildException( "Could not check for the release {$tag} on {$repo}: " . trim( $error ) );
		}

		$this->verify( $version );
		$target = $this->pushed_head();
		$notes  = $this->notes_file( $version );
		$pre    = $this->prerelease || str_contains( $version, '-' );

		$command = [ $this->gh, 'release', 'create', $tag, ...$this->files( $version ), '--repo', $repo, '--title', $tag, '--target', $target ];
		$command = [ ...$command, ...( null === $notes ? [ '--generate-notes' ] : [ '--notes-file', $notes ] ) ];

		if ( $pre ) {
			$command[] = '--prerelease';
		}

		try {
			$code = $this->stream( $command );
		} finally {
			if ( null !== $notes ) {
				@unlink( $notes );
			}
		}

		if ( 0 !== $code ) {
			throw new BuildException( "gh release create exited with code {$code}." );
		}

		$this->console->success( "Created the GitHub release {$tag}." );
		$this->console->info(
			$pre
				? 'It is a pre-release: the "Publish release" workflow does not send it to the live server.'
				: 'The "Publish release" workflow now checks it and publishes it to the live server; follow it in the Actions tab.'
		);
	}

	/*
	|---------------------------
	| --publish: before and after the build
	|---------------------------
	*/

	/**
	 * Check, before a long build, everything --publish needs at the end.
	 *
	 * The GitHub CLI works and the repository is known, GitHub has no release
	 * of this version yet, the tracked files have no uncommitted changes (the
	 * release commit must hold only the dated changelog), and the branch is
	 * in step with its upstream (so the push adds just that commit).
	 *
	 * @return void
	 * @throws BuildException When one of them does not hold.
	 */
	public function preflight() : void {
		$tag = 'v' . $this->project->version;

		$this->console->step( "Checking that {$tag} can be published" );

		[ $code ] = $this->capture( [ $this->gh, '--version' ] );

		if ( 0 !== $code ) {
			throw new BuildException( "The GitHub CLI ({$this->gh}) is not available. Install it and run `gh auth login`, or pass --gh=<path>." );
		}

		$repo = $this->repository();

		[ $code, , $error ] = $this->capture( [ $this->gh, 'release', 'view', $tag, '--repo', $repo, '--json', 'tagName' ] );

		if ( 0 === $code ) {
			throw new BuildException( "GitHub already has the release {$tag} on {$repo}. Bump SMLISER_VER for a new release, or delete that release and its tag first." );
		}

		if ( ! str_contains( strtolower( $error ), 'not found' ) ) {
			throw new BuildException( "Could not check for the release {$tag} on {$repo}: " . trim( $error ) );
		}

		$this->console->success( "{$repo} has no release {$tag} yet" );

		[ , $status ] = $this->capture( [ $this->git, 'status', '--porcelain', '--untracked-files=no' ] );

		if ( '' !== trim( $status ) ) {
			throw new BuildException( "This checkout has uncommitted changes:\n" . rtrim( $status ) . "\nCommit or stash them first: the release commit holds only the dated changelog." );
		}

		[ $code, $upstream ] = $this->capture( [ $this->git, 'rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{upstream}' ] );

		if ( 0 !== $code || '' === trim( $upstream ) ) {
			throw new BuildException( 'The current branch has no upstream to push the release commit to. Push it once with `git push -u origin <branch>`.' );
		}

		$upstream = trim( $upstream );

		[ $code, , $error ] = $this->capture( [ $this->git, 'fetch', '--quiet' ] );

		if ( 0 !== $code ) {
			throw new BuildException( 'git fetch failed: ' . trim( $error ) );
		}

		[ , $counts ] = $this->capture( [ $this->git, 'rev-list', '--left-right', '--count', $upstream . '...HEAD' ] );
		[ $behind, $ahead ] = array_map( 'intval', preg_split( '/\s+/', trim( $counts ) ) + [ 0, 0 ] );

		if ( $behind > 0 ) {
			throw new BuildException( "This branch is {$behind} commit(s) behind {$upstream}. Pull first, so the release is built from the latest code." );
		}

		if ( $ahead > 0 ) {
			throw new BuildException( "This branch has {$ahead} commit(s) not pushed to {$upstream}. Push them first (or check what they are): --publish pushes only its own release commit." );
		}

		$this->console->success( "Clean checkout, in step with {$upstream}" );
	}

	/**
	 * Commit the changelog the build dated as "Release <version>", and push it.
	 *
	 * Nothing happens when the build left changelog.md unchanged (the
	 * version already had its section).
	 *
	 * @return void
	 * @throws BuildException When git fails.
	 */
	public function commit_release() : void {
		$version = $this->project->version;

		$this->console->step( "Committing release {$version}" );

		[ , $changed ] = $this->capture( [ $this->git, 'status', '--porcelain', '--', 'changelog.md' ] );

		if ( '' === trim( $changed ) ) {
			$this->console->info( 'changelog.md is unchanged: nothing to commit.' );
			return;
		}

		foreach ( [
			[ $this->git, 'add', '--', 'changelog.md' ],
			[ $this->git, 'commit', '--quiet', '-m', "Release {$version}", '--', 'changelog.md' ],
		] as $command ) {
			[ $code, , $error ] = $this->capture( $command );

			if ( 0 !== $code ) {
				throw new BuildException( sprintf( '`%s` failed: %s', implode( ' ', array_slice( $command, 0, 3 ) ), trim( $error ) ) );
			}
		}

		[ , $head ] = $this->capture( [ $this->git, 'rev-parse', '--short', 'HEAD' ] );

		$this->console->success( sprintf( 'Committed changelog.md as "Release %s" (%s)', $version, trim( $head ) ) );

		$code = $this->stream( [ $this->git, 'push', '--quiet' ] );

		if ( 0 !== $code ) {
			throw new BuildException( "git push exited with code {$code}. The release commit is in this checkout: push it, then run --release." );
		}

		$this->console->success( 'Pushed' );
	}

	/**
	 * The GitHub repository ("owner/name") of the origin remote.
	 *
	 * Passed to every gh call, so gh never has to guess it (gh asks for
	 * `gh repo set-default` when a checkout has no default repository).
	 *
	 * @return string
	 * @throws BuildException When there is no origin remote or it is not on GitHub.
	 */
	private function repository() : string {
		[ $code, $url ] = $this->capture( [ $this->git, 'remote', 'get-url', 'origin' ] );
		$url            = trim( $url );

		// https://github.com/owner/name(.git), git@github.com:owner/name(.git), ssh://git@github.com/owner/name(.git)
		if ( 0 !== $code || 1 !== preg_match( '#github\.com[:/]+([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?/?$#', $url, $m ) ) {
			throw new BuildException( '' === $url
				? 'This checkout has no "origin" remote, so the GitHub repository is unknown.'
				: "The origin remote ({$url}) is not a GitHub repository." );
		}

		return $m[1] . '/' . $m[2];
	}

	/**
	 * The highest version with a checksum file in the release folder.
	 *
	 * @return string
	 * @throws BuildException When the folder holds no build.
	 */
	private function latest_build() : string {
		$prefix   = $this->project->name . '-';
		$versions = [];

		foreach ( glob( $this->release_dir . '/' . $prefix . '*.sha256' ) ?: [] as $file ) {
			$version = substr( basename( $file, '.sha256' ), strlen( $prefix ) );

			// The legacy update package sits beside the release files; it is not one.
			if ( str_ends_with( $version, '-standalone' ) ) {
				continue;
			}

			if ( 1 === preg_match( '/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version ) ) {
				$versions[] = $version;
			}
		}

		if ( [] === $versions ) {
			throw new BuildException( "No build in {$this->release_dir}. Build one first: php tools/build/build.php --production --sign-key=<key>" );
		}

		usort( $versions, 'version_compare' );

		return (string) end( $versions );
	}

	/**
	 * The five files the workflow downloads.
	 *
	 * @param string $version Version.
	 * @return string[]
	 */
	private function files( string $version ) : array {
		$base = $this->release_dir . '/' . $this->project->name . '-' . $version;

		return [ $base . '.zip', $base . '.tar.gz', $base . '-setup.php', $base . '.sha256', $base . '.sha256.sig' ];
	}

	/**
	 * Run the workflow's own check on the files, so a bad build fails here and not after it is public.
	 *
	 * @param string $version Version.
	 * @return void
	 * @throws BuildException When a check fails.
	 */
	private function verify( string $version ) : void {
		$code = $this->stream( [ PHP_BINARY, $this->repo_root . '/tools/release/verify.php', $this->release_dir, $version ] );

		if ( 0 !== $code ) {
			throw new BuildException( 'The build failed the release checks above; nothing was sent to GitHub.' );
		}
	}

	/**
	 * HEAD's commit, once it is known to be on a remote branch.
	 *
	 * @return string
	 * @throws BuildException When git fails or HEAD is not pushed.
	 */
	private function pushed_head() : string {
		[ $code, $head ] = $this->capture( [ $this->git, 'rev-parse', 'HEAD' ] );

		if ( 0 !== $code || 1 !== preg_match( '/^[0-9a-f]{40}$/', trim( $head ) ) ) {
			throw new BuildException( 'Could not read the current commit with git.' );
		}

		$head = trim( $head );

		$this->capture( [ $this->git, 'fetch', '--quiet' ] );
		[ , $branches ] = $this->capture( [ $this->git, 'branch', '--remotes', '--contains', $head ] );

		if ( '' === trim( $branches ) ) {
			throw new BuildException( "The commit {$head} is not pushed. Push it, then run --release again: the tag is created on GitHub at this commit." );
		}

		// The notes come from the changelog in this checkout, the tag from HEAD: they must agree.
		[ , $changelog ] = $this->capture( [ $this->git, 'status', '--porcelain', '--', 'changelog.md' ] );

		if ( '' !== trim( $changelog ) ) {
			throw new BuildException( 'changelog.md has uncommitted changes (the build may have dated its [Unreleased] section). Commit and push it, then run --release again, so the tagged commit has the same release notes.' );
		}

		[ , $status ] = $this->capture( [ $this->git, 'status', '--porcelain', '--untracked-files=no' ] );

		if ( '' !== trim( $status ) ) {
			$this->console->warn( 'This checkout has uncommitted changes. The tag goes on the last commit, without them.' );
		}

		return $head;
	}

	/**
	 * Write the version's changelog section to a temporary file.
	 *
	 * @param string $version Version.
	 * @return string|null The file, or null when changelog.md has no section for the version.
	 */
	private function notes_file( string $version ) : ?string {
		$changelog = (string) @file_get_contents( $this->repo_root . '/changelog.md' );
		$heading   = '/^## \[' . preg_quote( $version, '/' ) . '\][^\n]*\n(.*?)(?=^## \[|\z)/ms';

		if ( 1 !== preg_match( $heading, $changelog, $match ) || '' === trim( $match[1] ) ) {
			$this->console->warn( "changelog.md has no \"## [{$version}]\" section: GitHub writes the notes from the commits instead." );
			return null;
		}

		$file = tempnam( sys_get_temp_dir(), 'smliser-notes-' );

		if ( false === $file || false === file_put_contents( $file, trim( $match[1] ) . "\n" ) ) {
			throw new BuildException( 'Could not write the release notes to a temporary file.' );
		}

		return $file;
	}

	/**
	 * Run a command and return its exit code, output and error output.
	 *
	 * @param string[] $command Command and arguments.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function capture( array $command ) : array {
		$process = @proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $this->repo_root );

		if ( ! is_resource( $process ) ) {
			return [ 127, '', "Could not start {$command[0]}." ];
		}

		fclose( $pipes[0] );
		$output = (string) stream_get_contents( $pipes[1] );
		$error  = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );

		return [ proc_close( $process ), $output, $error ];
	}

	/**
	 * Run a command with its output shown, and return its exit code.
	 *
	 * @param string[] $command Command and arguments.
	 * @return int
	 * @throws BuildException When it cannot start.
	 */
	private function stream( array $command ) : int {
		$process = @proc_open( $command, [ 0 => STDIN, 1 => STDOUT, 2 => STDERR ], $pipes, $this->repo_root );

		if ( ! is_resource( $process ) ) {
			throw new BuildException( "Could not start {$command[0]}." );
		}

		return proc_close( $process );
	}
}
