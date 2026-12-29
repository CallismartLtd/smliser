<?php
/**
 * Typed data-processing pipeline, like WordPress filter hooks but IDE-friendly.
 *
 * Handlers are registered with a priority and process the value in sequence,
 * each returning the (possibly transformed) result for the next handler.
 * Method-level generics preserve the value type through the pipeline so
 * the IDE knows the type at every call site.
 *
 * Handlers are resolved through the DI container, so they may declare their
 * own dependencies in their constructors.
 *
 * Usage:
 *     $pipeline = $container->get( Pipeline::class );
 *     $pipeline->add( SanitizeHtml::class );
 *     $pipeline->add( TruncateText::class, 20 );
 *     $html = $pipeline->process( $rawHtml, [ 'max_length' => 200 ] );
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Templates;

use InvalidArgumentException;
use SmartLicenseServer\Core\Container\Container;

final class Pipeline {

	/**
	 * @var list<array{handler: string, priority: int}>
	 */
	private array $handlers = [];

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container, used to resolve handler classes.
	 */
	public function __construct(
		private readonly Container $container,
	) {}

	/**
	 * Register a handler class. Handlers run in ascending priority order.
	 *
	 * @param class-string<PipelineHandlerInterface> $handlerClass  Handler class ::class constant.
	 * @param int                                    $priority      Lower runs first. Default 10.
	 * @return $this
	 */
	public function add( string $handlerClass, int $priority = 10 ) : static {
		if ( ! is_a( $handlerClass, PipelineHandlerInterface::class, true ) ) {
			throw new InvalidArgumentException(
				'Handler must implement ' . PipelineHandlerInterface::class . ', got: ' . $handlerClass
			);
		}

		$this->handlers[] = [ 'handler' => $handlerClass, 'priority' => $priority ];

		uasort(
			$this->handlers,
			static fn ( array $a, array $b ) : int => $a['priority'] <=> $b['priority']
		);

		return $this;
	}

	/**
	 * Register an already-instantiated handler.
	 *
	 * @param PipelineHandlerInterface $handler
	 * @param int                      $priority
	 * @return $this
	 */
	public function addInstance( PipelineHandlerInterface $handler, int $priority = 10 ) : static {
		$this->handlers[] = [ 'handler' => $handler, 'priority' => $priority ];

		uasort(
			$this->handlers,
			static fn ( array $a, array $b ) : int => $a['priority'] <=> $b['priority']
		);

		return $this;
	}

	/**
	 * Run the value through every registered handler in priority order.
	 *
	 * @template T
	 * @param T                  $value     The pipeline value.
	 * @param array<string, mixed> $context Additional data shared across handlers.
	 * @return T
	 */
	public function process( mixed $value, array $context = [] ) : mixed {
		foreach ( $this->handlers as $entry ) {
			$handler = $entry['handler'];

			if ( is_string( $handler ) ) {
				/** @var PipelineHandlerInterface $handler */
				$handler = $this->container->get( $handler );
			}

			$value = $handler->handle( $value, $context );
		}

		return $value;
	}
}
