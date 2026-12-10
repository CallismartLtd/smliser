<?php
/**
 * Named page content slots.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Templates;

use InvalidArgumentException;

/**
 * Collects content registered for page slots during the current request.
 */
final class SlotManager {

	/** @var array<string, array<int, list<SlotContentInterface>>> */
	private array $slots = [];

	/**
	 * Register content for a slot. Lower priorities render first.
	 */
	public function add( string $slot, SlotContentInterface $content, int $priority = 10 ) : static {
		if ( '' === trim( $slot ) ) {
			throw new InvalidArgumentException( 'A slot name cannot be empty.' );
		}

		$this->slots[ $slot ][ $priority ][] = $content;
		return $this;
	}

	/**
	 * Remove all registrations of this content object from the slot.
	 */
	public function remove( string $slot, SlotContentInterface $content ) : bool {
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
	 * @param array<string, mixed> $context Data documented by the page hosting the slot.
	 */
	public function render( string $slot, array $context = [] ) : string {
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
}
