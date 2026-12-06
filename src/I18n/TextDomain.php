<?php
/**
 * Smart License Server text domain class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\I18n
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\I18n;

use Callismart\I18n\I18n;
use Callismart\I18n\Locale;
use Callismart\I18n\LocaleResolver;
use Callismart\I18n\Tools\CatalogCompiler;
use Callismart\I18n\Tools\StringExtractor;
use Callismart\I18n\Translator;
use Callismart\I18n\TranslatorInterface;
use SmartLicenseServer\Core\Request;
use Throwable;

/**
 * How Smart License Server sets up the `callismart/i18n` package: its text
 * domain, language cookie, `smliser_*` helper names and error logging.
 *
 * Build translators, resolvers, extractors and compilers through this class
 * so they all agree on these settings.
 */
final class TextDomain {

	/**
	 * The application's text domain.
	 */
	public const DOMAIN = 'smliser';

	/**
	 * Cookie that remembers a guest's language.
	 */
	public const COOKIE = 'smliser_lang';

	/**
	 * Query parameter that overrides the language for one request.
	 */
	public const QUERY_PARAM = LocaleResolver::QUERY_PARAM;

	/**
	 * Name written into compiled `.l10n.php` files.
	 */
	public const COMPILER = 'smliser i18n compile';

	/**
	 * Prefix of the global helpers (`smliser__()`, `smliser_x()`, ...).
	 */
	public const HELPER_PREFIX = 'smliser';

	/**
	 * Directory names the string extractor never scans.
	 */
	public const SKIP_DIRS = [ 'vendor', 'node_modules', '.git', 'dist', 'tinymce', 'jQuery', 'Select2', 'Chartjs', 'tests' ];

	/**
	 * Files that define the helpers; they pass variables through by design.
	 */
	public const SKIP_PATHS = [ 'src/Utils/functions/i18n-functions.php' ];

	/**
	 * Static class.
	 */
	private function __construct() {}

	/**
	 * A translator whose default domain is `smliser` and which logs
	 * catalogs that cannot be read.
	 */
	public static function translator( Locale|string $locale = Locale::DEFAULT ) : Translator {
		$translator = new Translator( $locale, null, self::DOMAIN );
		$translator->on_error( static function ( Throwable $e ) : void {
			self::log( $e );
		} );

		return $translator;
	}

	/**
	 * Install a translator for the global helpers, logging errors the
	 * facade recovers from.
	 */
	public static function install( ?TranslatorInterface $translator ) : void {
		I18n::set_translator( $translator );
		I18n::on_error( static function ( Throwable $e ) : void {
			self::log( $e );
		} );
	}

	/**
	 * A locale resolver that reads the application's cookie.
	 *
	 * @param array<int, string> $available Locale codes with translations installed.
	 */
	public static function resolver( array $available ) : LocaleResolver {
		return new LocaleResolver( $available, self::COOKIE, self::QUERY_PARAM );
	}

	/**
	 * Resolve the language of a request.
	 *
	 * @param array<int, string> $available   Locale codes with translations installed.
	 * @param Request            $request     The request.
	 * @param string|null        $user_locale The signed-in user's preference, if any.
	 * @param string|null        $site_locale The site language setting.
	 */
	public static function resolve_request( array $available, Request $request, ?string $user_locale = null, ?string $site_locale = null ) : Locale {
		$query  = $request->query( self::QUERY_PARAM );
		$cookie = $request->cookie( self::COOKIE );

		return self::resolver( $available )->resolve(
			is_string( $query ) ? $query : null,
			$user_locale,
			is_string( $cookie ) ? $cookie : null,
			$site_locale,
			$request->get_header( 'Accept-Language' ),
		);
	}

	/**
	 * A string extractor that knows the `smliser_*` helpers.
	 *
	 * Calls without a domain belong to `smliser`, also when extracting an
	 * extension's domain.
	 *
	 * @param string $domain   Text domain to extract.
	 * @param string $base_dir Directory references are made relative to.
	 */
	public static function extractor( string $domain = self::DOMAIN, string $base_dir = '' ) : StringExtractor {
		return new StringExtractor(
			$domain,
			$base_dir,
			default_domain: self::DOMAIN,
			php_functions: StringExtractor::prefixed_functions( self::HELPER_PREFIX ) + StringExtractor::PHP_FUNCTIONS,
			skip_dirs: self::SKIP_DIRS,
			skip_paths: self::SKIP_PATHS,
		);
	}

	/**
	 * A catalog compiler that labels its files as `smliser i18n compile`.
	 */
	public static function compiler() : CatalogCompiler {
		return new CatalogCompiler( self::COMPILER );
	}

	/**
	 * Log an error when the application's logger is loaded.
	 */
	private static function log( Throwable $e ) : void {
		if ( function_exists( 'smliser_log_error' ) ) {
			smliser_log_error( $e );
		}
	}
}
