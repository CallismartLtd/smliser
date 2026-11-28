<?php
/**
 * WordPress-specific functions.
 */
namespace SmartLicenseServer\Environments\WordPress;

/**
 * Load authentication template.
 *
 * @param  string $template
 * @return string
 */
function load_auth_template( string $template ) : string {
	global $wp_query;

	if ( isset( $wp_query->query_vars['smliser_auth'] ) ) {
		// The bundled auth templates were removed; a theme may still provide them.
		$theme_template = get_template_directory() . '/smliser/auth/auth-controller.php';

		if ( file_exists( $theme_template ) ) {
			$template = $theme_template;
		}
	}

	return $template;
}

/**
 * Load app authentication page header
 */
function load_auth_header() {
	$theme_template_dir = get_template_directory() . '/smliser/auth/auth-header.php';

	if ( file_exists( $theme_template_dir ) ) {
		include_once $theme_template_dir;
	}
}

/**
 * Load app authentication page footer
 */
function load_auth_footer() {
	$theme_template_dir = get_template_directory() . '/smliser/auth/auth-footer.php';

	if ( file_exists( $theme_template_dir ) ) {
		include_once $theme_template_dir;
	}
}

function set_early_theme_attribute() {
	echo '<script>document.documentElement.setAttribute( \'data-theme\', \'light\');</script>';
}
