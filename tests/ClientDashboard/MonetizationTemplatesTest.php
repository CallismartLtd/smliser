<?php
/**
 * The client dashboard's pricing and license pages offer only what the role allows.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\ClientDashboard;

use PHPUnit\Framework\TestCase;

final class MonetizationTemplatesTest extends TestCase {

	private const DIR = __DIR__ . '/../../themes/default/templates/pages/client/';

	public function test_purchase_rows_link_to_the_purchase_page_and_show_sent_notes() : void {
		$path   = self::DIR . 'purchases.php';
		$render = function ( array $purchase ) use ( $path ) : string {
			$purchases  = [ $purchase ];
			$pagination = [];
			$verified   = true;
			ob_start();
			require $path;
			return (string) ob_get_clean();
		};
		$theme = new class {
			public function partial( string $name, array $data ) : void {}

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
		$purchase = [
			'id' => 8, 'product' => 'App <b>', 'price' => '$10', 'method' => 'Test Pay', 'status' => 'Started', 'status_key' => 'started',
			'awaits_review' => false, 'renewal' => false, 'started' => 'today', 'reason' => '',
			'url' => 'https://example.test/checkout/purchase/abc', 'license_url' => '',
			'notes' => [ [ 'date' => 'today', 'body' => 'We <b>saw</b> it' ] ],
		];

		$html = $render->call( $theme, $purchase );

		$this->assertStringContainsString( 'href="https://example.test/checkout/purchase/abc"', $html );
		$this->assertStringContainsString( 'App &lt;b&gt;', $html );
		$this->assertStringContainsString( 'We &lt;b&gt;saw&lt;/b&gt; it', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	/**
	 * Render a template with these variables.
	 *
	 * @param string               $template
	 * @param array<string, mixed> $vars
	 */
	private function render( string $template, array $vars ) : string {
		$path = self::DIR . $template . '.php';
		$theme = new class {
			public function partial( string $name, array $data ) : void {}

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

		return ( function () use ( $path, $vars ) : string {
			extract( $vars );
			ob_start();
			require $path;

			return (string) ob_get_clean();
		} )->call( $theme );
	}

	/**
	 * @param array{status: bool, save: bool, delete: bool, settings?: bool} $can
	 */
	private function pricing( array $can ) : string {
		$can += [ 'settings' => false ];

		return $this->render( 'app-monetization', [
			'app'          => [ 'name' => 'Demo <b>', 'type' => 'wpplugin', 'id' => 3, 'url' => 'A' ],
			'monetization' => [ 'exists' => true, 'enabled' => true ],
			'tiers'        => [ [
				'id' => 4, 'name' => 'Pro <i>', 'term' => '1 year', 'sites' => '5', 'features' => [ 'Support' ],
				'price' => '$10.00', 'recurring' => false, 'starts_at' => '', 'offered_by' => [ 'Manual payment' ],
				'ways' => [ [ 'name' => 'Manual payment', 'icon' => 'https://example.test/bank.svg' ] ],
				'for_sale' => true, 'archived' => false, 'checkout_url' => 'CHECKOUT', 'edit_url' => 'E',
			] ],
			'form'         => [
				'id' => 4, 'name' => 'Pro <i>', 'term_unit' => 'year', 'term_length' => 1, 'max_sites' => '5',
				'features' => 'Support', 'starts_at' => '', 'pricing' => 'paid',
				'prices' => [ [ 'currency' => 'USD', 'amount' => '10.00' ], [ 'currency' => '', 'amount' => '' ] ],
				'recurring' => false, 'offers' => [ 'local' => [ 'note' => '"10"' ] ],
			],
			'choices'      => [
				[ 'provider_id' => 'local', 'name' => 'Manual payment', 'description' => 'Bank <b>transfer</b>', 'icon' => 'https://example.test/bank.svg', 'kind' => 'onsite', 'ready' => true, 'note' => '', 'currencies' => [], 'recurring' => false,
					'schema' => [ 'note' => [ 'label' => 'Note', 'type' => 'text', 'required' => true ] ] ],
				[ 'provider_id' => 'other', 'name' => 'Other', 'description' => '', 'icon' => '', 'kind' => 'onsite', 'ready' => false, 'note' => 'Not set up yet', 'currencies' => [ 'USD' ], 'recurring' => true,
					'schema' => [ 'product' => [ 'label' => 'Product', 'type' => 'select', 'options' => [ 'a' => 'A', 'b' => 'B' ], 'default' => 'b', 'required' => true ] ] ],
				[ 'provider_id' => 'remote', 'name' => 'Remote store', 'description' => '', 'icon' => '', 'kind' => 'remote', 'ready' => false, 'note' => 'Needs a service account', 'currencies' => [], 'recurring' => false,
					'schema' => [ 'service_account' => [ 'label' => 'Service account', 'type' => 'select', 'options' => [], 'required' => true ] ] ],
			],
			'app_settings' => [ [
				'provider_id' => 'local', 'name' => 'Manual payment', 'icon' => '',
				'schema' => [ 'instructions' => [ 'label' => 'Payment instructions', 'type' => 'textarea' ] ],
				'values' => [ 'instructions' => 'Pay <Acme>' ],
			] ],
			'term_units'   => [ 'year' => 'Years', 'lifetime' => 'Lifetime' ],
			'can'          => $can,
			'actions'      => [ 'save' => 'SAVE', 'status' => 'STATUS', 'delete' => 'DELETE', 'settings' => 'SETTINGS' ],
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

	public function test_every_way_to_pay_is_offered_with_its_saved_fields() : void {
		$html = $this->pricing( [ 'status' => false, 'save' => true, 'delete' => false ] );

		// The tier's offer: ticked, with its saved value, escaped.
		$this->assertMatchesRegularExpression( '/name="offers\[local\]\[enabled\]" value="1" checked>/', $html );
		$this->assertStringContainsString( 'name="offers[local][note]" value="&quot;10&quot;" aria-required="true"', $html );

		// Another way to pay: unticked, with its default; its required field does not block saving.
		$this->assertMatchesRegularExpression( '/name="offers\[other\]\[enabled\]" value="1">/', $html );
		$this->assertStringContainsString( '<option value="b" selected>B</option>', $html );
		$this->assertStringContainsString( 'id="offers_other_product"', $html );
		$this->assertStringNotContainsString( 'id="offers_other_product" name="offers[other][product]" required', $html );
		$this->assertStringContainsString( 'Not set up yet', $html );

		// The remote store cannot be ticked without a service account.
		$this->assertMatchesRegularExpression( '/name="offers\[remote\]\[enabled\]" value="1" disabled>/', $html );
		$this->assertStringContainsString( 'Needs a service account', $html );

		// Each way to pay shows its icon and description, escaped; none when empty.
		$this->assertStringContainsString( '<img class="choice-icon" src="https://example.test/bank.svg"', $html );
		$this->assertStringContainsString( 'Bank &lt;b&gt;transfer&lt;/b&gt;', $html );
		$form = substr( $html, (int) strpos( $html, 'action="SAVE"' ) );
		$this->assertSame( 1, substr_count( $form, 'class="choice-icon"' ) );

		// Offer fields show only while their way to pay is ticked.
		$this->assertStringContainsString( 'data-shown-by="offers_other_enabled" disabled hidden', $html );

		// Prices: the saved one and an empty row to add another.
		$this->assertStringContainsString( 'value="10.00"', $html );
		$this->assertStringContainsString( 'data-fieldset-switch', $html );
		$this->assertStringContainsString( 'data-add-row="price-rows"', $html );
	}

	public function test_payment_settings_are_given_once_and_follow_the_role() : void {
		$html = $this->pricing( [ 'status' => false, 'save' => false, 'delete' => false, 'settings' => true ] );

		$this->assertStringContainsString( 'action="SETTINGS"', $html );
		$this->assertStringContainsString( 'Pay &lt;Acme&gt;', $html );
		$this->assertStringContainsString( 'Save payment settings', $html );

		$read_only = $this->pricing( [ 'status' => false, 'save' => false, 'delete' => false ] );

		$this->assertStringNotContainsString( 'Save payment settings', $read_only );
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
