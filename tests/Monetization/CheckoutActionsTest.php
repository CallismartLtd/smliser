<?php
/**
 * The themed checkout route tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Monetization\ActionHandlers\CheckoutActions;

final class CheckoutActionsTest extends TestCase {

	public static function setUpBeforeClass() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
	}

	public function test_provider_failure_uses_the_themed_checkout_page_and_status() : void {
		$actions = ( new ReflectionClass( CheckoutActions::class ) )->newInstanceWithoutConstructor();
		$request = new Request( [], [], 'GET', '/checkout/42' );
		$request->set(
			'_smliser_checkout_error',
			[
				'message' => 'The checkout could not be started. Please contact us for help.',
				'status'  => 503,
				'data'    => [
					'app_name'  => 'Premium App',
					'tier_name' => 'Annual',
				],
			]
		);

		$view = $actions->unavailable_page( $request );

		$this->assertInstanceOf( View::class, $view );
		$this->assertSame( 'checkout', $view->get_template() );
		$this->assertSame( 503, $view->get_status_code() );
		$this->assertSame( 'The checkout could not be started. Please contact us for help.', $view->get( 'unavailable' ) );
		$this->assertSame( 'Premium App', $view->get( 'app_name' ) );
		$this->assertSame( 'no-store', $view->get_headers()['Cache-Control'] ?? null );
	}

	public function test_inline_provider_fields_render_escaped_on_the_shared_page() : void {
		$data = [
			'unavailable'    => '',
			'app_name'       => 'Premium App',
			'tier_name'      => 'Annual',
			'term'           => 'One year',
			'max_sites'      => 1,
			'features'       => [],
			'price'          => '$49',
			'buyer_name'     => '',
			'buyer_email'    => '',
			'provider_name'  => 'Acme Pay',
			'provider_fields' => [
				[
					'id'       => 'tax_id',
					'type'     => 'text',
					'label'    => 'Tax ID',
					'value'    => '"<value>',
					'required' => true,
				],
			],
			'manual_payment' => false,
			'instructions'   => '',
			'action'         => '',
			'accept'         => '',
			'max_bytes'      => 0,
		];

		ob_start();
		( static function () use ( $data ) : void {
			extract( $data, EXTR_SKIP );
			require dirname( __DIR__, 2 ) . '/themes/default/templates/pages/checkout.php';
		} )();
		$html = ob_get_clean();

		$this->assertIsString( $html );
		$this->assertStringContainsString( 'name="provider_fields[tax_id]"', $html );
		$this->assertStringContainsString( 'value="&quot;&lt;value&gt;"', $html );
		$this->assertStringContainsString( 'required>', $html );
	}
}
