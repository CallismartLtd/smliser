<?php
/**
 * Pipeline data-processing behavior.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Templates;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Templates\Pipeline;
use SmartLicenseServer\Templates\PipelineHandlerInterface;

final class PipelineTest extends TestCase {

	private function pipeline() : Pipeline {
		return new Pipeline( new Container() );
	}

	public function test_process_passes_value_through_unchanged_when_no_handlers() : void {
		$pipeline = $this->pipeline();
		$value    = 'original';

		$this->assertSame( 'original', $pipeline->process( $value ) );
	}

	public function test_handlers_run_in_priority_order() : void {
		$pipeline = $this->pipeline();

		$pipeline->add( LowPriorityHandler::class, 20 );
		$pipeline->add( HighPriorityHandler::class, 5 );
		$pipeline->add( DefaultPriorityHandler::class, 10 );

		$result = $pipeline->process( '', [] );

		$this->assertSame( 'high:5;default:10;low:20;', $result );
	}

	public function test_context_is_shared_across_handlers() : void {
		$pipeline = $this->pipeline();
		$pipeline->add( ContextReaderHandler::class );

		$result = $pipeline->process( 'value', [ 'key' => 'expected' ] );

		$this->assertSame( 'value:expected', $result );
	}

	public function test_add_throws_on_non_handler_class() : void {
		$pipeline = $this->pipeline();

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Handler must implement ' );
		$pipeline->add( NotAHandler::class );
	}

	public function test_add_instance_works() : void {
		$pipeline = $this->pipeline();
		$handler  = new PrefixHandler( 'prefix:' );

		$pipeline->addInstance( $handler );
		$result = $pipeline->process( 'value' );

		$this->assertSame( 'prefix:value', $result );
	}

	public function test_chainable_add_returns_self() : void {
		$pipeline = $this->pipeline();

		$this->assertSame( $pipeline, $pipeline->add( PrefixHandler::class, 5 ) );
	}

	public function test_pipeline_transforms_value_step_by_step() : void {
		$pipeline = $this->pipeline();
		$pipeline->addInstance( new AppendHandler( '_step2' ), 5 );
		$pipeline->addInstance( new AppendHandler( '' ), 10 );
		$pipeline->add( UppercaseHandler::class, 1 );

		$result = $pipeline->process( 'hello' );

		$this->assertSame( 'HELLO_step2', $result );
	}
}

/**
 * Handler that prepends a prefix.
 */
final class PrefixHandler implements PipelineHandlerInterface {

	public function __construct( private string $prefix = '' ) {}

	public function handle( mixed $value, array $context = [] ) : mixed {
		return $this->prefix . $value;
	}
}

/**
 * Handler that appends a suffix.
 */
final class AppendHandler implements PipelineHandlerInterface {

	public function __construct( private string $suffix = '' ) {}

	public function handle( mixed $value, array $context = [] ) : mixed {
		return $value . $this->suffix;
	}
}

/**
 * Handler that uppercases the value.
 */
final class UppercaseHandler implements PipelineHandlerInterface {

	public function handle( mixed $value, array $context = [] ) : mixed {
		return strtoupper( (string) $value );
	}
}

/**
 * Handler that records priority order.
 */
final class HighPriorityHandler implements PipelineHandlerInterface {

	public function handle( mixed $value, array $context = [] ) : mixed {
		return $value . 'high:5;';
	}
}

final class DefaultPriorityHandler implements PipelineHandlerInterface {

	public function handle( mixed $value, array $context = [] ) : mixed {
		return $value . 'default:10;';
	}
}

final class LowPriorityHandler implements PipelineHandlerInterface {

	public function handle( mixed $value, array $context = [] ) : mixed {
		return $value . 'low:20;';
	}
}

/**
 * Handler that reads a context key.
 */
final class ContextReaderHandler implements PipelineHandlerInterface {

	public function handle( mixed $value, array $context = [] ) : mixed {
		return $value . ':' . ( $context['key'] ?? 'missing' );
	}
}

/**
 * A class that does not implement PipelineHandlerInterface.
 */
final class NotAHandler {}
