<?php
/**
 * Content supplied to a named page slot.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Templates;

interface SlotContentInterface {

	/**
	 * Return HTML for the slot. Escape any dynamic values in the appropriate context.
	 *
	 * @param array<string, mixed> $context Data supplied by the page hosting the slot.
	 */
	public function render( array $context ) : string;
}
