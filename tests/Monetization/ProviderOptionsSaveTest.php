<?php
/**
 * Saving provider settings: multi-select arrays, falsy values and schema limits.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\Controller;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Providers\MonetizationProviderInterface;
use SmartLicenseServer\Security\Actors\ActorInterface;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

final class MultiSelectSettingsProvider implements MonetizationProviderInterface {

	public static function get_id() : string {
		return 'multi-select';
	}

	public static function get_name() : string {
		return 'Multi Select';
	}

	public function get_settings_schema() : array {
		return [
			'currencies' => [
				'type'    => 'select',
				'label'   => 'Currencies',
				'options' => [ 'NGN' => 'NGN', 'USD' => 'USD' ],
				'attr'    => [ 'multiple' => true ],
			],
			'zero'       => [
				'type'  => 'text',
				'label' => 'Zero',
			],
			'unchecked'  => [
				'type'  => 'checkbox',
				'label' => 'Unchecked',
			],
		];
	}

	public function set_settings( array $settings ) : void {}

	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [];
	}

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		return [];
	}
}

#[RunTestsInSeparateProcesses]
final class ProviderOptionsSaveTest extends TestCase {

	public function test_saving_handles_multi_select_arrays_and_falsy_values() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );

		$stored  = [];
		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static function ( string $key, mixed $default = null ) use ( &$stored ) : mixed {
			return $stored[ $key ] ?? $default;
		} );
		$storage->method( 'set' )->willReturnCallback( static function ( string $key, mixed $value ) use ( &$stored ) : bool {
			$stored[ $key ] = $value;
			return true;
		} );

		$container = new Container();
		$container->set( Settings::class, Settings::instance( $storage ) );
		$registry = MonetizationRegistry::instance( $container );
		$registry->add( MultiSelectSettingsProvider::class );

		$guard = new Guard();
		$guard->set_principal( new Principal( $this->createStub( ActorInterface::class ), ( new Role() )->set_slug( 'system_admin' ) ) );

		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		( new ReflectionProperty( Controller::class, 'registry' ) )->setValue( $controller, $registry );
		( new ReflectionProperty( Controller::class, 'guard' ) )->setValue( $controller, $guard );

		$request = new Request( [ 'provider_id' => MultiSelectSettingsProvider::get_id() ], [], 'POST' );
		( new ReflectionProperty( Request::class, 'post' ) )->setValue( $request, [
			'currencies' => [ ' USD ', '', [ 'nested' ], 'NGN' ],
			'zero'       => '0',
		] );

		$response = $controller->save_provider_options( $request );

		$this->assertSame( 200, $response->get_status_code() );
		$this->assertSame( [ 'USD', 'NGN' ], MonetizationRegistry::get_option( MultiSelectSettingsProvider::get_id(), 'currencies' ) );
		$this->assertSame( '0', MonetizationRegistry::get_option( MultiSelectSettingsProvider::get_id(), 'zero' ) );
		$this->assertSame( '', MonetizationRegistry::get_option( MultiSelectSettingsProvider::get_id(), 'unchecked' ) );
	}
}
