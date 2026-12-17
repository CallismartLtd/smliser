<?php
/**
 * Softwae edit file prepares the variables that will be used by the uploader.php
 * 
 * @author Callistus Nwachukwu
 * @var SmartLicenseServer\HostedApps\Software $app Also any custom app type whose class extends Software.
 * @var string|null $type_title The app type's label.
 */

defined( 'SMLISER_ROOT' ) || exit;

// Also the editor of custom app types built on Software: title them by their type.
$this->slot( 'admin.contents.repository.edit-software.before-content', $data );
$title = isset( $type_title )
	/* translators: 1: app type, e.g. Software. 2: app name. */
	? sprintf( smliser__( 'Edit %s: %s' ), $type_title, $app->get_name() )
	: sprintf( smliser__( 'Edit Software: %s' ), $app->get_name() );

$other_fields = [
	[
		'label' => __( 'Support URL', 'smliser' ),
		'input' => [
			'type'  => 'text',
			'name'  => 'app_support_url',
			'value' => $app->get_support_url(),
			'class' => 'app-uploader-form-row',
			'attr'  => [
				'spellcheck'  => 'off',
				'placeholder' => smliser__( 'Optional – link to support page' )
			]
		]
	],
	[
		'label' => __( 'Download URL', 'smliser' ),
		'input' => [
			'type'  => 'text',
			'name'  => 'app_download_url',
			'value' => $app->get_download_url(),
			'class' => 'app-uploader-form-row',
			'attr'  => [
				'spellcheck'  => 'off',
				'placeholder' => smliser__( 'Optional – leave empty to use server download' )
			]
		]
	],
	[
		'label' => __( 'Homepage URL', 'smliser' ),
		'input' => [
			'type'  => 'text',
			'name'  => 'app_homepage_url',
			'value' => $app->get_homepage(),
			'class' => 'app-uploader-form-row',
			'attr'  => [
				'spellcheck'  => 'off',
				'placeholder' => smliser__( 'Optional – link to software homepage' )
			]
		]
	],
	[
		'label' => __( 'Documentation URL', 'smliser' ),
		'input' => [
			'type'  => 'text',
			'name'  => 'app_documentation_url',
			'value' => $app->get_meta( 'documentation_url' ),
			'class' => 'app-uploader-form-row',
			'attr'  => [
				'spellcheck'  => 'off',
				'placeholder' => smliser__( 'Optional – link to software documentation' )
			]
		]
	],
	[
		'label' => __( 'App.json File', 'smliser' ),
		'input' => [
			'type'  => 'textarea',
			'name'  => 'app_json_content',
			'value' => smliser_safe_json_encode(
				$app->get_manifest(),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			),
			'class' => 'app-uploader-form-row',
			'attr'  => [
				'class'    => 'smliser-json-textarea',
				'readonly' => true
			]
		]
	],
];


$screenshots = $app->get_screenshots();

$assets = [
	'icon' => [
		'title'  => smliser__( 'Icons' ),
		'images' => $app->get_icons(),
		'total'  => count( array_filter( $app->get_icons() ) )
	],
	'cover' => [
		'title'  => smliser__( 'Cover' ),
		'images' => [$app->get_cover()],
		'total'  => count( array_filter( (array) $app->get_cover() ) )
	],
	'screenshot' => [
		'title'  => smliser__( 'Screenshots' ),
		'images' => $screenshots,
		'total'  => count( array_filter( $screenshots ) )
	],
];

include __DIR__ . '/uploader.php';
$this->slot( 'admin.contents.repository.edit-software.after-content', $data );
