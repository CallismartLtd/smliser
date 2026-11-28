<?php
/**
 * WordPress CSRF middleware class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\WordPress
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Environments\WordPress;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Environments\Application\Middlewares\CSRFMiddleware;

/**
 * The CSRF middleware under WordPress.
 *
 * WordPress owns the sessions, so the token scripts send is a WordPress
 * nonce (ScriptManager and Dispatcher print it as smliser_var.csrf_token),
 * bound to the signed-in WordPress user and session like the standalone
 * token is bound to the Smart License Server session. Everything else is
 * the standalone CSRFMiddleware: safe methods pass, the request must come
 * from this site, and the token is read from the same header or field.
 *
 * Bound in place of CSRFMiddleware (WordPressEnvironment), so every route
 * that names CSRFMiddleware gets these checks.
 */
class WPCSRFMiddleware extends CSRFMiddleware {

	/**
	 * The nonce action of the tokens printed for scripts.
	 */
	public const NONCE_ACTION = 'smliser_nonce';

	/**
	 * Methods that never change state.
	 */
	private const SAFE_METHODS = [ Request::GET, Request::HEAD, Request::OPTIONS ];

	/**
	 * {@inheritdoc}
	 */
	public function handle( Request $request, callable $next ) : mixed {
		if ( in_array( $request->method(), self::SAFE_METHODS, true ) ) {
			return $next( $request );
		}

		if ( ! $this->csrf->same_origin( $request, $this->urlmanager->url()->url() ) ) {
			return $this->reject( $request, 'CROSS_SITE_REQUEST', smliser__( 'This request did not come from this site.' ) );
		}

		if ( ! static::verify_token( $this->csrf->token_from( $request ) ) ) {
			return $this->reject( $request, 'INVALID_CSRF_TOKEN', smliser__( 'Your session security token is missing or has expired. Reload the page and try again.' ) );
		}

		return $next( $request );
	}

	/**
	 * The token scripts send with state-changing requests.
	 *
	 * @return string
	 */
	public static function token() : string {
		return \wp_create_nonce( self::NONCE_ACTION );
	}

	/**
	 * Whether a token is a valid nonce for the current WordPress user.
	 *
	 * @param string|null $token
	 * @return bool
	 */
	public static function verify_token( ?string $token ) : bool {
		return null !== $token && '' !== $token && false !== \wp_verify_nonce( $token, self::NONCE_ACTION );
	}
}
