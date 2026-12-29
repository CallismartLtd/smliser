<?php
/**
 * Named page content slots.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Templates;

use InvalidArgumentException;

/**
 * Collects content registered for page slots during the current request.
 *
 * IDE-friendly: slot contracts may be passed as ::class constants, so the IDE
 * resolves the slot name and can validate content/context types against the
 * contract's declared types. Raw slot name strings still work for backward
 * compatibility.
 *
 * @template T of SlotContentInterface
 * @template C of array<string, mixed>
 */
final class SlotManager {

	/** @var array<string, array<int, list<SlotContentInterface>>> */
	private array $slots = [];

	/**
	 * Register content for a slot. Lower priorities render first.
	 *
	 * @param string                           $slotContract  Slot name string or SlotContract ::class constant.
	 * @param T                                $content       Slot content implementation.
	 * @param int                              $priority      Lower runs first. Default 10.
	 * @return $this
	 */
	public function add( string $slotContract, SlotContentInterface $content, int $priority = 10 ) : static {
		$slot = $this->resolve_slot_name( $slotContract );

		if ( '' === trim( $slot ) ) {
			throw new InvalidArgumentException( 'A slot name cannot be empty.' );
		}

		$this->slots[ $slot ][ $priority ][] = $content;
		return $this;
	}

	/**
	 * Remove all registrations of this content object from the slot.
	 *
	 * @param string $slotContract Slot name string or SlotContract ::class constant.
	 */
	public function remove( string $slotContract, SlotContentInterface $content ) : bool {
		$slot = $this->resolve_slot_name( $slotContract );

		if ( ! isset( $this->slots[ $slot ] ) ) {
			return false;
		}

		$removed = false;
		foreach ( $this->slots[ $slot ] as $priority => $entries ) {
			$remaining = [];
			foreach ( $entries as $entry ) {
				if ( $entry === $content ) {
					$removed = true;
				} else {
					$remaining[] = $entry;
				}
			}
			if ( [] === $remaining ) {
				unset( $this->slots[ $slot ][ $priority ] );
			} else {
				$this->slots[ $slot ][ $priority ] = $remaining;
			}
		}
		if ( [] === $this->slots[ $slot ] ) {
			unset( $this->slots[ $slot ] );
		}
		return $removed;
	}

	/**
	 * Render a snapshot of the slot's registered content.
	 *
	 * @param string $slotContract Slot name string or SlotContract ::class constant.
	 * @param C                    $context       Data documented by the slot contract.
	 * @return string
	 */
	public function render( string $slotContract, array $context = [] ) : string {
		$slot = $this->resolve_slot_name( $slotContract );
		$entries = $this->slots[ $slot ] ?? [];
		ksort( $entries, SORT_NUMERIC );
		$html = '';
		foreach ( $entries as $bucket ) {
			foreach ( $bucket as $content ) {
				$html .= $content->render( $context );
			}
		}
		return $html;
	}

	/**
	 * Resolve a slot identifier: either a SlotContract ::class constant or a raw name.
	 *
	 * @param string $identifier
	 * @return string
	 */
	private function resolve_slot_name( string $identifier ) : string {
		if ( is_a( $identifier, SlotContract::class, true ) ) {
			return $identifier::name();
		}

		return $identifier;
	}
}
