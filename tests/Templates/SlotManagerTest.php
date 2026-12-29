<?php
/**
 * Page slot registration and rendering.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Templates;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\Theme;
use SmartLicenseServer\Environments\Application\Theming\ThemeContext;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Templates\SlotContentInterface;
use SmartLicenseServer\Templates\SlotManager;
use SmartLicenseServer\Templates\SlotContract;
use SmartLicenseServer\Templates\TemplateLocator;

final class SlotManagerTest extends TestCase {

	public function test_content_renders_in_priority_and_registration_order_with_context() : void {
		$slots = new SlotManager();
		$first = $this->content( 'first' );
		$second = $this->content( 'second' );
		$last = $this->content( 'last' );

		$slots->add( 'client.example', $last, 20 )
			->add( 'client.example', $first, 5 )
			->add( 'client.example', $second, 5 )
			->add( 'other', $this->content( 'other' ) );

		$this->assertSame( 'first:42;second:42;last:42;', $slots->render( 'client.example', [ 'id' => 42 ] ) );
		$this->assertSame( '', $slots->render( 'missing' ) );
	}

	public function test_removal_is_by_object_and_scoped_to_the_slot() : void {
		$slots = new SlotManager();
		$content = $this->content( 'one' );
		$other = $this->content( 'two' );
		$slots->add( 'a', $content )->add( 'a', $content, 20 )->add( 'a', $other )->add( 'b', $content );

		$this->assertTrue( $slots->remove( 'a', $content ) );
		$this->assertFalse( $slots->remove( 'a', $content ) );
		$this->assertSame( 'two:1;', $slots->render( 'a', [ 'id' => 1 ] ) );
		$this->assertSame( 'one:1;', $slots->render( 'b', [ 'id' => 1 ] ) );
	}

	public function test_empty_slot_name_is_rejected() : void {
		$this->expectException( InvalidArgumentException::class );
		( new SlotManager() )->add( '  ', $this->content( 'one' ) );
	}

	public function test_accepts_slot_contract_class_constant() : void {
		$slots = new SlotManager();
		$slots->add( TestSlotManagerContract::class, $this->content( 'contract' ) );

		$this->assertSame( 'contract:42;', $slots->render( TestSlotManagerContract::class, [ 'id' => 42 ] ) );
	}

	public function test_treats_non_contract_class_as_raw_slot_name() : void {
		$slots = new SlotManager();
		$slots->add( NotASlotContract::class, $this->content( 'raw' ) );

		// The class name string is used as the raw slot name.
		$this->assertSame( 'raw:42;', $slots->render( NotASlotContract::class, [ 'id' => 42 ] ) );
	}

	public function test_render_with_unknown_contract_returns_empty() : void {
		$slots = new SlotManager();
		$this->assertSame( '', $slots->render( TestSlotManagerContract::class ) );
	}

	public function test_remove_with_slot_contract_class() : void {
		$slots = new SlotManager();
		$content = $this->content( 'one' );
		$slots->add( TestSlotManagerContract::class, $content );

		$this->assertTrue( $slots->remove( TestSlotManagerContract::class, $content ) );
		$this->assertSame( '', $slots->render( TestSlotManagerContract::class ) );
	}

	public function test_admin_template_locator_uses_the_supplied_slot_manager() : void {
		$slots = new SlotManager();
		$slots->add( 'example.card', $this->content( 'admin' ) );
		$locator = new TemplateLocator( $slots );

		ob_start();
		$locator->render_file( __DIR__ . '/fixtures/theme/templates/partials/slot.php', [ 'id' => 7 ] );
		$this->assertSame( 'admin:7;', ob_get_clean() );
	}

	public function test_theme_context_uses_the_supplied_slot_manager() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		$slots = new SlotManager();
		$slots->add( 'example.card', $this->content( 'theme' ) );
		$theme = ( new ReflectionClass( Theme::class ) )->newInstanceWithoutConstructor();
		( new ReflectionClass( Theme::class ) )->getProperty( 'path' )->setValue( $theme, __DIR__ . '/fixtures/theme' );
		$filesystem = new ReflectionClass( FileSystem::class );
		$fs = $filesystem->newInstanceWithoutConstructor();
		$filesystem->getProperty( 'adapter' )->setValue( $fs, new DirectFileSystem() );
		$context = new ThemeContext(
			[ $theme ],
			View::make( 'home' ),
			( new ReflectionClass( Request::class ) )->newInstanceWithoutConstructor(),
			$this->createStub( URLManager::class ),
			( new ReflectionClass( Guard::class ) )->newInstanceWithoutConstructor(),
			( new ReflectionClass( AssetsManager::class ) )->newInstanceWithoutConstructor(),
			$fs,
			slots: $slots
		);

		ob_start();
		$context->partial( 'slot', [ 'id' => 8 ] );
		$this->assertSame( 'theme:8;', ob_get_clean() );
	}

	private function content( string $name ) : SlotContentInterface {
		return new class( $name ) implements SlotContentInterface {
			public function __construct( private string $name ) {}

			public function render( array $context ) : string {
				return $this->name . ':' . $context['id'] . ';';
			}
		};
	}
}

/**
 * A non-slot-contract class for rejection testing.
 */
final class NotASlotContract {}

/**
 * A concrete slot contract for testing.
 */
final class TestSlotManagerContract extends SlotContract {

	public static function name() : string {
		return 'pages.example.test-manager';
	}

	public static function content_class() : string {
		return TestSlotManagerContent::class;
	}
}

/**
 * A concrete slot content implementation for testing.
 */
final class TestSlotManagerContent implements SlotContentInterface {

	public function render( array $context ) : string {
		return 'test-manager-content';
	}
}
