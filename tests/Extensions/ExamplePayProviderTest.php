<?php
/**
 * The Example Pay sample extension against the on-site provider contract.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Extensions;

use Callismart\Http\HttpAdapterInterface;
use Callismart\Http\HttpClient;
use ExamplePay\ExamplePayProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\SalesUrls;

require_once __DIR__ . '/../../official-extensions/example-pay/src/ExamplePayProvider.php';

final class ExamplePayProviderTest extends TestCase {

	private function provider() : ExamplePayProvider {
		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'url' )->willReturnCallback( static fn ( string $path = '' ) : URL => new URL( 'https://example.test/' . ltrim( $path, '/' ) ) );
		$urls->method( 'extensions_url' )->willReturnCallback( static fn ( string $path = '', array $query = [] ) : URL => ( new URL( 'https://example.test/extensions/' ) )->append_path( $path )->add_query_params( $query ) );
		$urlmanager = new URLManager( $urls );
		$provider   = new ExamplePayProvider( new SalesUrls( $urlmanager ), new HttpClient( $this->createStub( HttpAdapterInterface::class ) ), $urlmanager );
		$provider->set_settings( [ 'checkout_base_url' => 'https://pay.example.com/checkout', 'api_key' => 'key', 'webhook_secret' => 's3cret' ] );

		return $provider;
	}

	private function webhook( string $body, string $secret = 's3cret' ) : Request {
		$request = new Request( [], [ 'X-Example-Signature' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ) ], 'POST', '/' );
		( new ReflectionProperty( Request::class, 'raw_content' ) )->setValue( $request, $body );

		return $request;
	}

	public function test_its_icon_is_a_published_asset() : void {
		$this->assertSame( 'https://example.test/extensions/example-pay/icon.svg?version=1.1.0', $this->provider()->get_icon()?->url() );
		$this->assertFileExists( dirname( __DIR__, 2 ) . '/official-extensions/example-pay/assets/icon.svg' );
		$this->assertNotSame( '', $this->provider()->get_description() );
	}

	public function test_start_redirects_with_the_quoted_amount() : void {
		$request = new PaymentRequest( str_repeat( 'a', 32 ), 4900, 'USD', false, 'year', 1, 4, 'Annual', 'App', 'ada@example.test', 'Ada', [], 'https://example.test/back' );

		$step = $this->provider()->start_payment( $request );

		$this->assertInstanceOf( PaymentStep::class, $step );
		$this->assertSame( PaymentStep::REDIRECT, $step->type );
		$this->assertStringContainsString( 'amount=4900', $step->url );
		$this->assertStringContainsString( 'currency=USD', $step->url );
		$this->assertStringContainsString( 'checkout_id=' . str_repeat( 'a', 32 ), $step->url );
	}

	public function test_signed_webhooks_become_payment_events() : void {
		$body   = json_encode( [ 'id' => 'evt_1', 'type' => 'payment.succeeded', 'checkout_id' => str_repeat( 'a', 32 ), 'payment' => 'pay_1', 'amount_minor' => 4900, 'currency' => 'USD' ] );
		$events = $this->provider()->handle_webhook( $this->webhook( $body ) );

		$this->assertCount( 1, $events );
		$this->assertSame( PaymentEvent::PAID, $events[0]->type );
		$this->assertSame( 4900, $events[0]->amount_minor );
		$this->assertSame( 'evt_1', $events[0]->event_id );

		$refused = $this->provider()->handle_webhook( $this->webhook( $body, 'wrong' ) );
		$this->assertInstanceOf( Exception::class, $refused );
		$this->assertSame( 401, $refused->get_error_data()['status'] );

		$this->assertSame( [], $this->provider()->handle_webhook( $this->webhook( '{"type":"customer.updated"}' ) ) );
	}

	public function test_offer_fields_are_checked() : void {
		$app = $this->createStub( \SmartLicenseServer\HostedApps\HostedAppsInterface::class );

		$this->assertSame( [ 'descriptor' => 'ACME' ], $this->provider()->prepare_offer_data( [ 'descriptor' => ' ACME ' ], $app ) );
		$this->assertInstanceOf( Exception::class, $this->provider()->prepare_offer_data( [ 'descriptor' => str_repeat( 'x', 23 ) ], $app ) );
	}
}
