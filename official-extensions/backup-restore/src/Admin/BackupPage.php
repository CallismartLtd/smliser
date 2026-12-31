<?php
/**
 * Backup / Restore admin page.
 *
 * @package Callismart\BackupRestore\Admin
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore\Admin;

use SmartLicenseServer\Admin\Contracts\AdminPageInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Templates\TemplateLocator;

/**
 * Admin page for backups and restores.
 *
 * Renders a simple management UI with links to create, list, download,
 * restore, verify backups and configure storage.
 */
final class BackupPage implements AdminPageInterface {

	public function __construct(
		private TemplateLocator $locator
	) {}

	public function index_page_handler() : callable {
		return [ $this, 'render' ];
	}

	public function get_menu_key() : string {
		return 'backups';
	}

	public function get_menu_data() : array {
		return [
			'title'      => smliser__( 'Backups' ),
			'index_title' => smliser__( 'Backup & restore' ),
			'slug'       => 'backups',
			'handler'    => $this,
			'icon'       => 'ti ti-hard-drive',
			'visibility' => true,
		];
	}

	public function get_submenu() : array {
		return [];
	}

	public function render( Request $request ) : void {
		$url   = $request->server( 'REQUEST_URI', '/' );
		$nonce = bin2hex( random_bytes( 8 ) );

		echo '<div class="smliser-page-wrap">';
		echo '<h1>' . escHtml( smliser__( 'Backup & Restore' ) ) . '</h1>';
		echo '<p>' . escHtml( smliser__( 'Create, download, restore and verify backups of your Smart License Server installation.' ) ) . '</p>';

		echo '<h2>' . escHtml( smliser__( 'Create a backup' ) ) . '</h2>';
		echo '<form id="smliser-backup-create-form">';
		echo '<label>' . escHtml( smliser__( 'Backup type' ) ) . '</label>';
		echo '<select name="type">';
		echo '<option value="full">' . escHtml( smliser__( 'Full installation (files + database)' ) ) . '</option>';
		echo '<option value="files">' . escHtml( smliser__( 'Files only' ) ) . '</option>';
		echo '<option value="database">' . escHtml( smliser__( 'Database only' ) ) . '</option>';
		echo '</select>';
		echo '<label>' . escHtml( smliser__( 'Destination' ) ) . '</label>';
		echo '<input type="text" name="destination" placeholder="' . escHtml( smliser__( 'e.g. /backups/backup-2026.tar.gz or remote://s3/backups/file.tar.gz' ) ) . '" />';
		echo '<label>' . escHtml( smliser__( 'Encrypt backup' ) ) . ' <input type="checkbox" name="encrypt" value="1" /></label>';
		echo '<button type="button" id="smliser-backup-create">' . escHtml( smliser__( 'Create backup' ) ) . '</button>';
		echo '<div id="smliser-backup-create-result"></div>';
		echo '</form>';

		echo '<h2>' . escHtml( smliser__( 'Existing backups' ) ) . '</h2>';
		echo '<div id="smliser-backup-list">' . escHtml( smliser__( 'Loading…' ) ) . '</div>';

		echo '<h2>' . escHtml( smliser__( 'Restore a backup' ) ) . '</h2>';
		echo '<form id="smliser-backup-restore-form">';
		echo '<label>' . escHtml( smliser__( 'Backup source' ) ) . '</label>';
		echo '<input type="text" name="source" placeholder="' . escHtml( smliser__( 'Path to backup archive or remote://provider/path' ) ) . '" />';
		echo '<button type="button" id="smliser-backup-restore">' . escHtml( smliser__( 'Restore' ) ) . '</button>';
		echo '<div id="smliser-backup-restore-result"></div>';
		echo '</form>';

		echo '<script nonce="' . escAttr( $nonce ) . '">';
		echo 'const smliserBackups = { adminUrl: ' . $this->js( $url ) . ' };';
		echo '</script>';

		echo '</div>';
	}

	/**
	 * Escape for safe embedding in JavaScript.
	 *
	 * @param string $s
	 * @return string
	 */
	private function js( string $s ) : string {
		return json_encode( $s, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	}
}
