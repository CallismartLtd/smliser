<?php
/**
 * Purchase lifecycle contract tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Monetization\PurchaseRequest;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Sales\CheckoutStatusEvent;
use SmartLicenseServer\Monetization\Sales\SaleEvent;

final class PurchaseLedgerContractTest extends TestCase {

	public function test_provider_pending_purchases_cannot_be_manually_approved_or_rejected() : void {
		$purchase = ( new PurchaseRequest() )->set_purchase_method( 'provider' )->set_purchase_status( PurchaseRequest::STATUS_PENDING );

		$this->assertFalse( $purchase->can_approve() );
		$this->assertFalse( $purchase->can_reject() );
	}

	public function test_only_unfulfilled_provider_checkouts_with_a_core_id_are_confirmable() : void {
		$purchase = Purchase::from_array( [
			'id' => 7,
			'purchase_method' => 'provider',
			'provider_id' => 'example',
			'checkout_id' => 'checkout-7',
			'status' => Purchase::STATUS_PROCESSING,
		] );
		$this->assertTrue( $purchase->can_confirm_provider_payment() );

		$this->assertFalse( Purchase::from_array( [
			'id' => 8,
			'purchase_method' => 'provider',
			'checkout_id' => '',
			'status' => Purchase::STATUS_PENDING,
		] )->can_confirm_provider_payment() );
		$this->assertFalse( Purchase::from_array( [
			'id' => 9,
			'purchase_method' => 'provider',
			'checkout_id' => 'checkout-9',
			'status' => Purchase::STATUS_FULFILLED,
			'license_id' => 10,
		] )->can_confirm_provider_payment() );
		$this->assertFalse( Purchase::from_array( [
			'id' => 10,
			'purchase_method' => 'manual',
			'checkout_id' => 'checkout-10',
			'status' => Purchase::STATUS_PENDING,
		] )->can_confirm_provider_payment() );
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
