<?php
/**
 * The client dashboard's app page offers only what the user's role allows.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\ClientDashboard;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\HostedApps\OwnerAppScope;

final class AppTemplateTest extends TestCase {

	private const TEMPLATE = __DIR__ . '/../../themes/default/templates/pages/client/app.php';

	/**
	 * Render the app page with these actions allowed.
	 *
	 * @param list<string>              $allowed
	 * @param string                    $status
	 * @param array<string, mixed>|null $pending The app's pending transfer.
	 */
	private function render( array $allowed, string $status = 'active', ?array $pending = null ) : string {
		$can = array_fill_keys( array_keys( OwnerAppScope::ACTIONS ), false );

		foreach ( $allowed as $action ) {
			$can[ $action ] = true;
		}

		$vars = [
			'app'       => [
				'id' => 3, 'type' => 'wpplugin', 'type_label' => 'WordPress Plugin', 'name' => 'Demo <b>', 'slug' => 'demo',
				'version' => '1.0.0', 'status' => $status, 'status_label' => ucfirst( $status ), 'created' => 'today',
				'updated' => 'today', 'public_url' => 'https://example.test/repo/demo',
				'download_url' => $can['download'] ? 'https://example.test/download/app/wpplugin/3' : '',
			],
			'info'      => [ [ 'label' => 'License', 'value' => 'GPL', 'copy' => false ] ],
			'fields'    => [ [ 'name' => 'app_name', 'label' => 'Name', 'value' => 'Demo', 'type' => 'text', 'required' => true, 'hint' => '' ] ],
			'manifest'  => '{"name":"</textarea><script>"}',
			'can'       => $can,
			'statuses'  => [ 'active' => 'Active', 'inactive' => 'Inactive' ],
			'assets'    => [ [ 'type' => 'icon', 'label' => 'Icons', 'hint' => '', 'items' => [ [ 'name' => 'icon-128x128.png', 'url' => 'https://example.test/i.png' ] ] ] ],
			'artifacts' => [
				[ 'filename' => 'demo.zip', 'main' => true, 'size' => '1 KB', 'mime_type' => 'application/zip', 'updated' => 'today', 'download_url' => $can['download'] ? 'https://example.test/main' : '' ],
				[ 'filename' => 'demo.zip.sha256', 'main' => false, 'size' => '64 B', 'mime_type' => 'text/plain', 'updated' => 'today', 'download_url' => $can['download'] ? 'https://example.test/sha' : '' ],
			],
			'stats'     => $can['view_stats'] ? [ [ 'icon' => 'ti ti-download', 'label' => 'Total Downloads', 'value' => '7', 'color' => '#000' ] ] : [],
			'reviews'   => [
				'summary'    => [ 'total' => 2, 'average' => 4.5, 'ratings' => [ 5 => 1, 4 => 1, 3 => 0, 2 => 0, 1 => 0 ], 'pending' => 1, 'replied' => 1 ],
				'items'      => [
					[ 'id' => 8, 'author' => 'Ada <b>', 'rating' => 5, 'title' => 'Great', 'content' => 'Works', 'status' => 'approved', 'status_label' => 'Published', 'created' => 'today', 'reply' => 'Thanks!', 'reply_date' => 'today' ],
					[ 'id' => 9, 'author' => 'Alan', 'rating' => 3, 'title' => '', 'content' => 'Mixed', 'status' => 'pending', 'status_label' => 'Pending approval', 'created' => 'today', 'reply' => '', 'reply_date' => '' ],
				],
				'can_manage' => $can['manage_reviews'],
			],
			'max_size'  => 1024,
			'list_url'  => 'https://example.test/apps',
			'ownership' => [
				'owner'        => 'Owner <i>',
				'can_transfer' => $can['transfer'],
				'problem'      => 'active' === $status ? '' : 'Not now.',
				'days'         => 14,
				'pending'      => $pending,
			],
			'actions'   => [
				'save' => 'S', 'status' => 'ST', 'delete' => 'D', 'asset_upload' => 'AU', 'asset_delete' => 'AD',
				'artifact_upload' => 'ARU', 'artifact_update' => 'ARE', 'artifact_delete' => 'ARD',
				'review_reply' => 'REVR', 'review_delete' => 'REVDEL',
				'transfer_request' => 'TR', 'transfer_cancel' => 'TC', 'health' => 'H',
			],
		];

		$template = self::TEMPLATE;
		$theme = new class {
			/** @param array<string, mixed> $context */
			public function slot( string $name, array $context = [] ) : void {}

			public function view() : object {
				return new class {
					/** @return array<string, mixed> */
					public function get_data() : array {
						return [];
					}
				};
			}
		};

		return ( function () use ( $template, $vars ) : string {
			extract( $vars );
			ob_start();
			require $template;

			return (string) ob_get_clean();
		} )->call( $theme );
	}

	public function test_a_read_only_role_gets_no_forms() : void {
		$html = $this->render( [ 'view' ] );

		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'Download package', $html );
		$this->assertStringNotContainsString( 'Total Downloads', $html );
		$this->assertStringContainsString( 'data-smliser-app-health data-button-class="btn" data-url="H"', $html, 'read-only roles still see the health report' );
	}

	public function test_artifact_forms_follow_their_actions() : void {
		$html = $this->render( [ 'view', 'upload_artifacts' ] );

		$this->assertStringContainsString( 'action="ARU"', $html );
		$this->assertStringNotContainsString( 'action="ARE"', $html );
		$this->assertStringNotContainsString( 'action="ARD"', $html );

		$html = $this->render( [ 'view', 'edit_artifacts', 'delete_artifacts' ] );

		$this->assertStringContainsString( 'action="ARE"', $html );
		$this->assertStringContainsString( 'data-method="PUT"', $html );
		// The main package is never renamed, replaced or deleted as an artifact.
		$this->assertSame( 1, substr_count( $html, 'action="ARD"' ) );
		$this->assertStringNotContainsString( 'value="demo.zip"', $html );
	}

	public function test_trash_needs_the_trash_action() : void {
		$this->assertStringNotContainsString( 'value="trash"', $this->render( [ 'view', 'change_status' ] ) );
		$this->assertStringContainsString( 'value="trash"', $this->render( [ 'view', 'change_status', 'trash' ] ) );
	}

	public function test_a_suspended_app_offers_no_status_change() : void {
		$html = $this->render( [ 'view', 'change_status', 'trash', 'delete' ], 'suspended' );

		$this->assertStringNotContainsString( 'action="ST"', $html );
		$this->assertStringNotContainsString( 'action="D"', $html );
	}

	public function test_downloads_and_stats_follow_their_actions() : void {
		$html = $this->render( [ 'view', 'download', 'view_stats' ] );

		$this->assertStringContainsString( 'https://example.test/download/app/wpplugin/3', $html );
		$this->assertStringContainsString( 'Total Downloads', $html );
	}

	public function test_output_is_escaped() : void {
		$html = $this->render( [ 'view', 'update' ] );

		$this->assertStringNotContainsString( 'Demo <b>', $html );
		$this->assertStringNotContainsString( '</textarea><script>', $html );
		$this->assertStringContainsString( 'data-smliser-json-editor', $html );
	}

	public function test_the_transfer_form_needs_the_transfer_action() : void {
		$this->assertStringNotContainsString( 'action="TR"', $this->render( [ 'view', 'update' ] ) );

		$html = $this->render( [ 'view', 'transfer' ] );

		$this->assertStringContainsString( 'action="TR"', $html );
		$this->assertStringContainsString( 'name="password"', $html );
		$this->assertStringContainsString( 'name="recipient_type"', $html );
		$this->assertStringNotContainsString( 'Owner <i>', $html );
	}

	public function test_a_suspended_app_offers_no_transfer() : void {
		$html = $this->render( [ 'view', 'transfer' ], 'suspended' );

		$this->assertStringNotContainsString( 'action="TR"', $html );
		$this->assertStringContainsString( 'Not now.', $html );
	}

	public function test_review_forms_follow_their_action() : void {
		// The reviews themselves show for every role that can see the app.
		$html = $this->render( [ 'view' ] );

		$this->assertStringContainsString( 'Ada &lt;b&gt;', $html );
		$this->assertStringContainsString( 'Pending approval', $html );
		$this->assertStringNotContainsString( 'action="REVR"', $html );
		$this->assertStringNotContainsString( 'action="REVDEL"', $html );

		$html = $this->render( [ 'view', 'manage_reviews' ] );

		$this->assertStringContainsString( 'action="REVR"', $html );
		$this->assertStringContainsString( 'action="REVDEL"', $html );
		// A review already answered offers removing its reply, not another.
		$this->assertSame( 1, substr_count( $html, 'name="owner_reply" value=""' ) );
	}

	public function test_a_pending_transfer_replaces_the_form() : void {
		$pending = [ 'id' => 12, 'to' => 'Acme <b>', 'expires' => 'soon', 'can_cancel' => true ];
		$html    = $this->render( [ 'view', 'transfer' ], 'active', $pending );

		$this->assertStringNotContainsString( 'action="TR"', $html );
		$this->assertStringContainsString( 'action="TC"', $html );
		$this->assertStringContainsString( 'name="transfer_id" value="12"', $html );
		$this->assertStringNotContainsString( 'Acme <b>', $html );

		$html = $this->render( [ 'view' ], 'active', [ 'can_cancel' => false ] + $pending );

		$this->assertStringNotContainsString( 'action="TC"', $html );
	}
}
