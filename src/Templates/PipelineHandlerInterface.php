<?php
/**
 * A handler in a data-processing pipeline.
 *
 * Each handler receives a value, may transform it, and passes the result
 * to the next handler. Modeled after WordPress filter hooks but typed with
 * PHP generics so the IDE preserves the value type through the pipeline.
 *
 * @template T
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Templates;

interface PipelineHandlerInterface {

	/**
	 * Process the pipeline value and return the (possibly transformed)
	 * result for the next handler.
	 *
	 * @param T          $value     The current pipeline value.
	 * @param array<string, mixed> $context Additional data shared across handlers.
	 * @return T
	 */
	public function handle( mixed $value, array $context = [] ) : mixed;
}
