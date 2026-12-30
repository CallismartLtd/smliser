<?php
/**
 * Form input rendering tests: multi-select fields and boolean attributes.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Utils;

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';
require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/html-functions.php';

final class HtmlInputFieldTest extends TestCase {

	public function test_a_multi_select_renders_an_array_name_and_marks_every_selected_option() : void {
		ob_start();
		smliser_render_input_field( [
			'label' => 'Currencies',
			'input' => [
				'type'    => 'select',
				'name'    => 'currencies',
				'value'   => [ 'USD', 'NGN' ],
				'options' => [ 'NGN' => 'NGN', 'USD' => 'USD', 'EUR' => 'EUR' ],
				'attr'    => [
					'multiple' => true,
					'required' => true,
					'disabled' => false,
				],
			],
		] );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="currencies[]"', $html );
		$this->assertMatchesRegularExpression( '/<select[^>]*\bmultiple\b/', $html );
		$this->assertMatchesRegularExpression( '/<select[^>]*\brequired\b/', $html );
		$this->assertStringNotContainsString( 'disabled', $html );
		$this->assertMatchesRegularExpression( '/<option value="NGN"\s+selected=\'selected\'>NGN<\/option>/', $html );
		$this->assertMatchesRegularExpression( '/<option value="USD"\s+selected=\'selected\'>USD<\/option>/', $html );
		$this->assertMatchesRegularExpression( '/<option value="EUR"\s*>EUR<\/option>/', $html );
		$this->assertStringNotContainsString( 'value="EUR" selected', $html );
	}

	public function test_selected_accepts_an_array_of_current_values() : void {
		$this->assertSame( " selected='selected'", selected( 'USD', [ 'NGN', 'USD' ], false ) );
		$this->assertSame( '', selected( 'EUR', [ 'NGN', 'USD' ], false ) );
	}
}
