<?php
/**
 * Purchase lifecycle contract tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Monetization\PurchaseRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutStatusEvent;
use SmartLicenseServer\Monetization\Sales\SaleEvent;

final class PurchaseLedgerContractTest extends TestCase {

	public function test_provider_pending_purchases_cannot_be_manually_approved_or_rejected() : void {
		$purchase = ( new PurchaseRequest() )->set_purchase_method( 'provider' )->set_purchase_status( PurchaseRequest::STATUS_PENDING );

		$this->assertFalse( $purchase->can_approve() );
		$this->assertFalse( $purchase->can_reject() );
	}

	public function test_sale_events_preserve_checkout_correlation_and_verified_amount() : void {
		$event = SaleEvent::purchased( 'example', 'order-1', 42, 'buyer@example.test', checkout_id: 'checkout-1', amount_minor: 1250, currency: 'USD' );

		$this->assertSame( 'checkout-1', $event->to_array()['checkout_id'] );
		$this->assertSame( 1250, $event->to_array()['amount_minor'] );
		$this->assertSame( 'USD', $event->to_array()['currency'] );
	}

	public function test_checkout_status_rejects_an_unknown_state() : void {
		$this->expectException( InvalidArgumentException::class );

		new CheckoutStatusEvent( 'example', 'checkout-1', 'paid' );
	}
}
