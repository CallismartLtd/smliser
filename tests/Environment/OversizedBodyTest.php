<?php
/**
 * A request body larger than PHP accepts is answered before routing.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Boot\WebBootstrapper;
use SmartLicenseServer\Environments\Application\Web\HttpDispatcher;

final class OversizedBodyTest extends TestCase {

	private array $server;

	protected function setUp() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		$this->server = $_SERVER;
	}

	protected function tearDown() : void {
		$_SERVER = $this->server;
	}

	/**
	 * A request as PHP would build it.
	 *
	 * @param string   $method
	 * @param int|null $content_length
	 * @param array    $headers
	 * @return Request
	 */
	private function request( string $method, ?int $content_length, array $headers = [] ) : Request {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI']    = '/client-dashboard/json/apps/save';
		unset( $_SERVER['CONTENT_LENGTH'] );

		if ( null !== $content_length ) {
			$_SERVER['CONTENT_LENGTH'] = (string) $content_length;
		}

		foreach ( $headers as $name => $value ) {
			$_SERVER[ 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ) ] = $value;
		}

		return new Request();
	}

	private function post_max_size() : int {
		$limit = (int) ini_get( 'post_max_size' );
		$this->assertGreaterThan( 0, $limit, 'the test needs a post_max_size limit' );

		return \SmartLicenseServer\Utils\Format::parse_bytes( (string) ini_get( 'post_max_size' ) );
	}

	public function test_the_size_check_compares_content_length_with_the_limit() : void {
		$this->assertNull( Request::oversized_body( null, '8M' ), 'no Content-Length' );
		$this->assertNull( Request::oversized_body( '8388608', '8M' ), 'exactly the limit' );
		$this->assertNull( Request::oversized_body( '999999999', '0' ), 'no limit' );
		$this->assertNull( Request::oversized_body( '999999999', '-1' ), 'no limit' );
		$this->assertSame( 'post_max_size_exceeded', Request::oversized_body( '8388609', '8M' )['code'] ?? null );
	}

	public function test_a_post_within_the_limit_has_no_body_error() : void {
		$this->assertNull( $this->request( 'POST', 100 )->body_error() );
		$this->assertNull( $this->request( 'GET', null )->body_error() );
	}

	public function test_an_oversized_post_is_answered_413_before_routing() : void {
		$limit   = $this->post_max_size();
		$request = $this->request( 'POST', $limit + 1, [ 'Accept' => 'application/json' ] );

		$this->assertSame( 'post_max_size_exceeded', $request->body_error()['code'] ?? null );

		$container = new Container();
		( new WebBootstrapper() )->register( $container );
		$response = $container->get( HttpDispatcher::class )->dispatch( $request );

		$this->assertSame( 413, $response->get_status_code() );
		$this->assertStringContainsString( 'application/json', (string) $response->get_header( 'Content-Type' ) );
		$this->assertStringContainsString( 'The upload is too large', (string) $response->get_error_message() );
	}

	public function test_a_browser_form_post_gets_an_error_page() : void {
		$request = $this->request( 'POST', $this->post_max_size() + 1, [ 'Accept' => 'text/html' ] );

		$container = new Container();
		( new WebBootstrapper() )->register( $container );

		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'url' )->willReturn( new URL( 'https://example.test/' ) );
		$container->set( URLManager::class, new URLManager( $urls ) );
		$response = $container->get( HttpDispatcher::class )->dispatch( $request );

		$this->assertSame( 413, $response->get_status_code() );
		$this->assertStringNotContainsString( 'application/json', (string) $response->get_header( 'Content-Type' ) );
	}

	public function test_the_message_names_the_limit() : void {
		$limit = $this->post_max_size();

		$this->assertStringContainsString(
			\SmartLicenseServer\Utils\Format::bytes( $limit ),
			HttpDispatcher::body_error_message( [ 'code' => 'post_max_size_exceeded', 'message' => 'raw' ] )
		);
		$this->assertSame( 'raw', HttpDispatcher::body_error_message( [ 'code' => 'invalid_json', 'message' => 'raw' ] ) );
	}
}
