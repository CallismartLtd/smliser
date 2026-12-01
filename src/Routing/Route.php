<?php
/**
 * Route class file.
 *
 * @package SmartLicenseServer\Routing
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Routing;

/**
 * A single registered route: pattern, HTTP method(s), and a handler.
 *
 * Routes are dispatched by (method, path) directly; every web request
 * goes through HttpDispatcher.
 */
final class Route {

	private ?string $name = null;

	/**
	 * Sitemap listing, or null when the route is not in the sitemap.
	 *
	 * @var array{group: string, source: mixed}|null
	 */
	private ?array $sitemap = null;

	/**
	 * @param string[] $methods    Uppercase HTTP methods this route responds to.
	 * @param array<int,mixed> $middleware Resolved middleware stack for this route —
	 *                          group middleware (outer to inner) followed by any
	 *                          route-specific middleware, in the order they should run.
	 *                          Data only: Router never calls these, just carries them
	 *                          through to DispatchResult for the environment to execute.
	 *                          Read-only from outside; middleware() appends to it.
	 */
	public function __construct(
		public readonly string $pattern,
		public readonly array $methods,
		public readonly mixed $handler,
		public readonly bool $optionalTrailingSlash,
		public readonly CompiledPattern $compiled,
		public private(set) array $middleware = []
	) {}

	/**
	 * Appends one or more middleware items directly to this route instance.
	 *
	 * @param mixed ...$middleware Middleware items to append.
	 * @return self
	 */
	public function middleware( mixed ...$middleware ) : self {
		$this->middleware = array_merge( $this->middleware, $middleware );

		return $this;
	}

	/**
	 * Attaches a name to this route for later lookup via Router::url().
	 *
	 * @throws InvalidRouteException If the route is already named.
	 */
	public function name( string $name ) : self {
		if ( null !== $this->name ) {
			throw new InvalidRouteException(
				sprintf( 'Route already named "%s"; cannot rename to "%s".', $this->name, $name )
			);
		}

		$this->name = $name;

		return $this;
	}

	public function getName() : ?string {
		return $this->name;
	}

	/**
	 * Lists this route in the sitemap.
	 *
	 * A route without parameters is listed as its own URL. A route with
	 * parameters needs a source that yields the parameter sets to list;
	 * the router only carries it (data, like the handler), the sitemap
	 * resolves and calls it.
	 *
	 * @param string $group  Sitemap the URLs go in, as a slug ("pages", "apps").
	 * @param mixed  $source Parameter source, for a route with parameters.
	 * @return self
	 * @throws InvalidRouteException On a bad group, or a route with parameters and no source.
	 */
	public function sitemap( string $group = 'pages', mixed $source = null ) : self {
		if ( ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $group ) || preg_match( '/-\d+$/', $group ) ) {
			throw new InvalidRouteException( sprintf( 'Invalid sitemap group "%s".', $group ) );
		}

		if ( null === $source && [] !== $this->compiled->paramNames ) {
			throw new InvalidRouteException(
				sprintf( 'Route "%s" has parameters, so its sitemap listing needs a source.', $this->pattern )
			);
		}

		$this->sitemap = [ 'group' => $group, 'source' => $source ];

		return $this;
	}

	/**
	 * The sitemap listing, or null when the route is not in the sitemap.
	 *
	 * @return array{group: string, source: mixed}|null
	 */
	public function getSitemap() : ?array {
		return $this->sitemap;
	}

	/**
	 * Tests a request path against this route's compiled regex (via its
	 * named-group form, since dispatch reads params by name) and returns the
	 * named params if it matches, regardless of HTTP method — method
	 * matching is Router::dispatch()'s job, not this method's, so that a
	 * path match with a method mismatch can be reported as 405 rather than
	 * a plain miss.
	 *
	 * @return array<string,string>|null Named params, or null if the path doesn't match.
	 */
	public function match( string $path ) : ?array {
		$regex = $this->compiled->namedRegex() . ( $this->optionalTrailingSlash ? '/?' : '' );

		if ( ! preg_match( '#^' . $regex . '$#', trim( $path, '/' ), $matches ) ) {
			return null;
		}

		$params = [];

		foreach ( $this->compiled->paramNames as $paramName ) {
			if ( isset( $matches[ $paramName ] ) ) {
				$params[ $paramName ] = $matches[ $paramName ];
			}
		}

		return $params;
	}
}
