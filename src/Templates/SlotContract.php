<?php
/**
 * Contract for a named page template slot.
 *
 * Each named slot (e.g. 'pages.repository.app.before-content') has a
 * dedicated contract class extending this one. The contract identifies
 * the slot by name and declares the content and context types expected,
 * so the slot API is IDE-friendly: passing SomeSlot::class lets the IDE
 * resolve the slot name and validate content/context types.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Templates;

abstract class SlotContract {

	/**
	 * The dot-notation slot name, e.g. 'pages.repository.app.before-content'.
	 *
	 * @return string
	 */
	public static function name() : string {
		return '';
	}

	/**
	 * The FQCN of the content class expected for this slot.
	 *
	 * @return class-string
	 */
	public static function content_class() : string {
		return '';
	}

	/**
	 * The FQCN of the context array shape expected for this slot.
	 *
	 * @return class-string
	 */
	public static function context_class() : string {
		return '';
	}
}
