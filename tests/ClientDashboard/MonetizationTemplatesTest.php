<?php
/**
 * The client dashboard's pricing and license pages offer only what the role allows.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\ClientDashboard;

use PHPUnit\Framework\TestCase;

final class MonetizationTemplatesTest extends TestCase {

	private const DIR = __DIR__ . '/../../themes/default/templates/pages/client/';

	public function test_purchase_recovery_and_local_cancellation_are_visible_with_warning() : void {
		$path = self::DIR . 'purchases.php';
		$render = function ( array $purchase ) use ( $path ) : string {
			$purchases = [ $purchase ];
			$pagination = [];
			$cancel_url = 'https://example.test/cancel';
			ob_start();
			require $path;
			return (string) ob_get_clean();
		};
		$theme = new class {
			public function partial( string $name, array $data ) : void {}
		};
		$purchase = [
			'id' => 8, 'product' => 'App', 'status' => 'Pending', 'status_key' => 'pending',
			'price' => '$10', 'submitted' => 'today', 'decided' => '', 'receipt' => '',
			'message' => '', 'notes' => [], 'license_url' => '', 'can_cancel' => true,
			'provider_checkout' => true, 'locally_cancelled' => false,
			'resume_url' => 'https://example.test/checkout/1', 'resume_label' => 'Verify payment',
		];
		$html = $render->call( $theme, $purchase );
		$this->assertStringContainsString( 'https://example.test/checkout/1', $html );
		$this->assertStringContainsString( 'Verify payment', $html );
		$this->assertStringContainsString( 'Cancel locally', $html );
		$this->assertStringContainsString( 'does not cancel, refund or verify a provider payment', $html );
		$purchase['can_cancel'] = false;
		$purchase['locally_cancelled'] = true;
		$html = $render->call( $theme, $purchase );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringContainsString( 'does not cancel, refund or verify a provider payment', $html );
	}

	/**
	 * Render a template with these variables.
	 *
	 * @param string               $template
	 * @param array<string, mixed> $vars
	 */
	private function render( string $template, array $vars ) : string {
		return ( static function () use ( $template, $vars ) : string {
			extract( $vars );
			ob_start();
			require self::DIR . $template . '.php';

			return (string) ob_get_clean();
		} )();
	}

	/**
	 * @param array{status: bool, save: bool, delete: bool} $can
	 * @param string                                       $provider The tier being edited is sold by this provider.
	 */
	private function pricing( array $can, string $provider = 'manual' ) : string {
		return $this->render( 'app-monetization', [
			'app'          => [ 'name' => 'Demo <b>', 'type' => 'wpplugin', 'id' => 3, 'url' => 'A' ],
			'monetization' => [ 'exists' => true, 'enabled' => true ],
			'tiers'        => [ [
				'id' => 4, 'name' => 'Pro <i>', 'term' => '1 year', 'sites' => '5', 'features' => [ 'Support' ],
				'provider' => 'Manual', 'price' => '$10', 'checkout_url' => '', 'edit_url' => 'E',
			] ],
			'form'         => [
				'id' => 4, 'name' => 'Pro <i>', 'term_unit' => 'year', 'term_length' => 1, 'max_sites' => '5',
				'features' => 'Support', 'provider' => $provider, 'provider_data' => [ 'price' => '"10"' ],
			],
			'providers'    => [
				'manual' => [ 'name' => 'Manual', 'fields' => [ 'price' => [ 'label' => 'Price', 'type' => 'text', 'required' => true ] ] ],
				'other'  => [ 'name' => 'Other', 'fields' => [ 'product' => [ 'label' => 'Product', 'type' => 'select', 'options' => [ 'a' => 'A', 'b' => 'B' ], 'default' => 'b' ] ] ],
			],
			'term_units'   => [ 'year' => 'Years', 'lifetime' => 'Lifetime' ],
			'can'          => $can,
			'actions'      => [ 'save' => 'SAVE', 'status' => 'STATUS', 'delete' => 'DELETE' ],
			'new_url'      => 'NEW',
			'back_url'     => 'BACK',
			'sales_url'    => 'SALES',
		] );
	}

	public function test_a_read_only_role_sees_tiers_without_forms() : void {
		$html = $this->pricing( [ 'status' => false, 'save' => false, 'delete' => false ] );

		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringContainsString( 'Pro &lt;i&gt;', $html );
		$this->assertStringNotContainsString( 'Demo <b>', $html );
	}

	public function test_each_capability_shows_its_form() : void {
		$html = $this->pricing( [ 'status' => true, 'save' => false, 'delete' => true ] );

		$this->assertStringContainsString( 'action="STATUS"', $html );
		$this->assertStringContainsString( 'action="DELETE"', $html );
		$this->assertStringNotContainsString( 'action="SAVE"', $html );
	}

	public function test_only_the_chosen_providers_fields_are_posted() : void {
		$html = $this->pricing( [ 'status' => false, 'save' => true, 'delete' => false ] );

		// The edited tier's provider: its saved value, escaped, and enabled.
		$this->assertStringContainsString( 'name="provider_data[manual][price]" value="&quot;10&quot;" required', $html );
		$this->assertMatchesRegularExpression( '/data-fieldset-value="manual">/', $html );

		// Another provider: its default, and disabled so it is not posted.
		$this->assertMatchesRegularExpression( '/data-fieldset-value="other" disabled hidden>/', $html );
		$this->assertStringContainsString( '<option value="b" selected>B</option>', $html );
		$this->assertStringContainsString( 'id="provider_other_product"', $html );
	}

	/**
	 * @param array<string, bool> $allowed
	 */
	private function license( array $allowed ) : string {
		$can = array_merge(
			array_fill_keys( [ 'free_site', 'reactivate', 'suspend', 'unsuspend', 'revoke', 'edit', 'delete' ], false ),
			$allowed
		);

		return $this->render( 'app-license', [
			'license'            => [
				'id' => 9, 'licensee' => 'Ada', 'email' => 'ada@example.test', 'app' => 'Demo', 'tier' => '', 'status' => 'active',
				'status_label' => 'Active', 'sites' => '0 of 1', 'expires' => 'Never', 'url' => 'U', 'partial_key' => 'ab…cd',
				'starts' => '', 'created' => '',
			],
			'sites'              => [],
			'history'            => [],
			'history_pagination' => [ 'page' => 1, 'total_pages' => 0, 'total' => 0, 'previous_url' => '', 'next_url' => '' ],
			'can'                => $can,
			'form'               => [
				'licensee_fullname' => 'Ada', 'licensee_email' => 'ada@example.test', 'max_allowed_domains' => '',
				'start_date' => '', 'end_date' => '2027-01-01', 'features' => '',
			],
			'actions'            => [ 'free_site' => 'FREE', 'status' => 'STATUS', 'save' => 'SAVE', 'delete' => 'DELETE' ],
			'list_url'           => 'LIST',
		] );
	}

	public function test_a_license_holder_view_has_no_forms() : void {
		$this->assertStringNotContainsString( '<form', $this->license( [] ) );
	}

	public function test_license_forms_follow_the_role() : void {
		$html = $this->license( [ 'edit' => true, 'revoke' => true ] );

		$this->assertStringContainsString( 'action="SAVE"', $html );
		$this->assertStringContainsString( 'value="2027-01-01"', $html );
		$this->assertStringContainsString( 'name="license_action" value="revoke"', $html );
		$this->assertStringNotContainsString( 'action="DELETE"', $html );

		$this->assertStringContainsString( 'action="DELETE"', $this->license( [ 'delete' => true ] ) );
	}
}
