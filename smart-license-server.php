<?php
/*
* Plugin Name:         Smart License Server
* Plugin URI:          https://callismart.com.ng/smart-license-server
* Description:         Private plugin, themes and software repository with licensing and monetization feature.
* Author:              Callistus Nwachukwu
* Author URI:          https://callismart.com.ng/callistus
* Version:             0.4.9
* Requires at least:   6.8
* Requires PHP:        8.4
*/

use SmartLicenseServer\Environments\WordPress\WordPressEnvironment;

defined( 'ABSPATH' ) || exit;
if ( defined( 'SMLISER_ROOT' ) ) return;

$config = [
	'app_root'        => ABSPATH,
	'runtime_dir'     => __DIR__,
	'storage_dir'     => dirname( ABSPATH ) . '/smliser-storage',
	'index_file'      => __FILE__,
	'debug_mode'      => defined( 'WP_DEBUG' ) && WP_DEBUG,
	'display_errors'  => defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY,
	'log_errors'      => defined( 'WP_DEBUG' ) && WP_DEBUG,
	'secret'          => SECURE_AUTH_KEY,
	'salt'            => SECURE_AUTH_SALT,
	'db_table_prefix' => rtrim( $GLOBALS['wpdb']->prefix, '_' ) . '_smliser_',
	'error_log_path'  => dirname( ABSPATH ) . '/smliser-storage/logs/error.log',
];

$smliser_runtime 	= require_once __DIR__ . '/src/bootstrap.php';

WordPressEnvironment::create( $smliser_runtime )->boot();
