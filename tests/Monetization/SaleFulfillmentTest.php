<?php
/**
 * How provider sale events change licenses (SaleFulfillment), without a database.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Callismart\Background\Queue\JobQueue;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Events\EventDispatcher;
use SmartLicenseServer\Events\Monetization\SaleProcessed;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\LicensingService;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Monetization\Sales\SaleFulfillment;

final class SaleFulfillmentTest extends TestCase {

	private const PROVIDER = 'stripe:acct_1';

	/** @var list<SaleProcessed> */
	private array $fired = [];

	protected function setUp() : void {
		$container = new Container();
		$container->set( JobQueue::class, $this->createStub( JobQueue::class ) );
		EventDispatcher::instance( $container )->listen( SaleProcessed::class, function ( SaleProcessed $event ) : void {
			$this->fired[] = $event;
		} );
	}

	protected function tearDown() : void {
		EventDispatcher::instance()->flush( SaleProcessed::class );
	}

	/**
	 * A fulfillment whose tiers, saves and clock are in memory.
	 *
	 * @param LicensingService $licensing
	 * @param PricingTier|null $tier The tier every lookup finds.
	 */
	private function fulfillment( LicensingService $licensing, ?PricingTier $tier = null ) : SaleFulfillment {
		return new class( $licensing, $tier ) extends SaleFulfillment {
			public int $saves = 0;

			public function __construct( LicensingService $licensing, private ?PricingTier $tier ) {
				parent::__construct( $licensing );
			}

			protected function with_locked_sale( SaleEvent $sale, callable $work ) : array {
				return $work();
			}

			protected function find_tier( int $id ) : ?PricingTier {
				return $this->tier;
			}

			protected function persist( License $license ) : true|Exception {
				$this->saves++;

				return true;
			}

			protected function record_purchase( SaleEvent $sale, License $license ) : true|Exception {
				return true;
			}

			protected function validate_sale_checkout( SaleEvent $sale ) : true|Exception {
				return true;
			}

			protected function now() : DateTimeImmutable {
				return new DateTimeImmutable( '2026-06-15 00:00:00', new DateTimeZone( 'UTC' ) );
			}
		};
	}

	/**
	 * @return LicensingService&MockObject
	 */
	private function licensing() : LicensingService {
		return $this->createMock( LicensingService::class );
	}

	private function license( ?string $ends = '2026-07-01 00:00:00' ) : License {
		return ( new License() )->set_id( 9 )->set_tier_id( 4 )->set_end_date( $ends );
	}

	private function yearly_tier() : PricingTier {
		return ( new PricingTier() )->set_id( 4 )->set_term( PricingTier::TERM_YEAR, 1 );
	}

	public function test_a_purchase_issues_a_license_from_the_tier() : void {
		$tier      = $this->yearly_tier();
		$license   = $this->license();
		$licensing = $this->licensing();
		$licensing->method( 'find_by_reference' )->willReturn( null );
		$licensing->expects( $this->once() )->method( 'issue' )
			->with( $tier, 'buyer@example.test', 'Buyer', self::PROVIDER, 'order_1' )
			->willReturn( $license );

		$result = $this->fulfillment( $licensing, $tier )->process( SaleEvent::purchased( self::PROVIDER, 'order_1', 4, 'buyer@example.test', 'Buyer' ) );

		$this->assertSame( [ 'license' => $license, 'outcome' => SaleProcessed::ISSUED ], $result );
		$this->assertCount( 1, $this->fired );
		$this->assertSame( SaleProcessed::ISSUED, $this->fired[0]->outcome );
	}

	public function test_a_repeated_purchase_issues_nothing_and_fires_nothing() : void {
		$license   = $this->license();
		$licensing = $this->licensing();
		$licensing->method( 'find_by_reference' )->willReturn( $license );
		$licensing->expects( $this->never() )->method( 'issue' );

		$result = $this->fulfillment( $licensing, $this->yearly_tier() )->process( SaleEvent::purchased( self::PROVIDER, 'order_1', 4, 'buyer@example.test' ) );

		$this->assertSame( 'unchanged', $result['outcome'] );
		$this->assertSame( [], $this->fired );
	}

	public function test_a_purchase_of_an_unknown_tier_is_not_found() : void {
		$licensing = $this->createStub( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturn( null );

		$result = $this->fulfillment( $licensing, null )->process( SaleEvent::purchased( self::PROVIDER, 'order_1', 77, 'buyer@example.test' ) );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_a_renewal_adds_one_term_past_the_current_end() : void {
		$license   = $this->license( '2026-07-01 00:00:00' );
		$licensing = $this->licensing();
		$licensing->method( 'find_by_reference' )->willReturn( $license );
		$licensing->expects( $this->once() )->method( 'extend' )
			->with( $license, $this->callback( static fn ( ?DateTimeImmutable $end ) : bool => '2027-07-01' === $end?->format( 'Y-m-d' ) ) )
			->willReturn( true );

		$result = $this->fulfillment( $licensing, $this->yearly_tier() )->process( SaleEvent::renewed( self::PROVIDER, 'sub_1' ) );

		$this->assertSame( SaleProcessed::RENEWED, $result['outcome'] );
	}

	public function test_a_late_renewal_counts_from_now() : void {
		$license   = $this->license( '2026-01-01 00:00:00' );
		$licensing = $this->licensing();
		$licensing->method( 'find_by_reference' )->willReturn( $license );
		$licensing->expects( $this->once() )->method( 'extend' )
			->with( $license, $this->callback( static fn ( ?DateTimeImmutable $end ) : bool => '2027-06-15' === $end?->format( 'Y-m-d' ) ) )
			->willReturn( true );

		$this->fulfillment( $licensing, $this->yearly_tier() )->process( SaleEvent::renewed( self::PROVIDER, 'sub_1' ) );
	}

	public function test_a_renewal_with_an_end_date_uses_it() : void {
		$ends      = new DateTimeImmutable( '2030-01-01 00:00:00', new DateTimeZone( 'UTC' ) );
		$license   = $this->license();
		$licensing = $this->licensing();
		$licensing->method( 'find_by_reference' )->willReturn( $license );
		$licensing->expects( $this->once() )->method( 'extend' )->with( $license, $ends )->willReturn( true );

		$this->fulfillment( $licensing, null )->process( SaleEvent::renewed( self::PROVIDER, 'sub_1', $ends ) );
	}

	public function test_an_event_delivered_twice_is_applied_once() : void {
		$license   = $this->license();
		$licensing = $this->licensing();
		$licensing->method( 'find_by_reference' )->willReturn( $license );
		$licensing->expects( $this->once() )->method( 'extend' )->willReturn( true );

		$fulfillment = $this->fulfillment( $licensing, $this->yearly_tier() );
		$event       = SaleEvent::renewed( self::PROVIDER, 'sub_1', event_id: 'evt_1' );

		$this->assertSame( SaleProcessed::RENEWED, $fulfillment->process( $event )['outcome'] );
		$this->assertSame( 'unchanged', $fulfillment->process( $event )['outcome'] );
		$this->assertCount( 1, $this->fired );

		// Stored comma-separated: saved license meta keeps commas, not line breaks.
		$fulfillment->process( SaleEvent::cancelled( self::PROVIDER, 'sub_1', 'evt 2,x' ) );
		$this->assertSame( 'evt_1,evt_2_x', $license->get_meta( SaleFulfillment::META_APPLIED_EVENTS ) );
	}

	public function test_an_event_is_still_deduplicated_after_more_than_twenty_later_events() : void {
		$license   = $this->license();
		$licensing = $this->licensing();
		$licensing->method( 'find_by_reference' )->willReturn( $license );
		$licensing->expects( $this->exactly( 26 ) )->method( 'extend' )->willReturn( true );

		$fulfillment = $this->fulfillment( $licensing, $this->yearly_tier() );
		$first_event = SaleEvent::renewed( self::PROVIDER, 'sub_1', event_id: 'evt_1' );

		$this->assertSame( SaleProcessed::RENEWED, $fulfillment->process( $first_event )['outcome'] );

		for ( $i = 2; $i <= 26; $i++ ) {
			$this->assertSame(
				SaleProcessed::RENEWED,
				$fulfillment->process( SaleEvent::renewed( self::PROVIDER, 'sub_1', event_id: 'evt_' . $i ) )['outcome']
			);
		}

		$this->assertSame( 'unchanged', $fulfillment->process( $first_event )['outcome'] );
	}

	public function test_a_refund_revokes_the_license() : void {
		$license   = $this->license();
		$licensing = $this->licensing();
		$licensing->method( 'find_by_reference' )->willReturn( $license );
		$licensing->expects( $this->once() )->method( 'set_status' )->with( $license, License::STATUS_REVOKED )->willReturn( true );

		$result = $this->fulfillment( $licensing )->process( SaleEvent::refunded( self::PROVIDER, 'order_1' ) );

		$this->assertSame( SaleProcessed::REVOKED, $result['outcome'] );
	}

	public function test_a_cancellation_keeps_the_license_running() : void {
		$license   = $this->license();
		$licensing = $this->licensing();
		$licensing->method( 'find_by_reference' )->willReturn( $license );
		$licensing->expects( $this->never() )->method( 'set_status' );
		$licensing->expects( $this->never() )->method( 'extend' );

		$fulfillment = $this->fulfillment( $licensing );
		$result      = $fulfillment->process( SaleEvent::cancelled( self::PROVIDER, 'sub_1' ) );

		$this->assertSame( SaleProcessed::CANCELLED, $result['outcome'] );
		$this->assertSame( '2026-06-15 00:00:00', $license->get_meta( SaleFulfillment::META_CANCELLED_AT ) );
		$this->assertSame( 1, $fulfillment->saves );
	}

	public function test_an_event_for_an_unknown_sale_is_not_found() : void {
		$licensing = $this->createStub( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturn( null );

		$result = $this->fulfillment( $licensing )->process( SaleEvent::refunded( self::PROVIDER, 'nope' ) );

		$this->assertSame( 404, $result->get_error_data()['status'] );
		$this->assertSame( [], $this->fired );
	}

	public function test_a_sale_event_needs_a_known_type_provider_and_reference() : void {
		$this->expectException( InvalidArgumentException::class );

		new SaleEvent( 'paid', self::PROVIDER, 'order_1' );
	}

	public function test_a_sale_event_needs_a_reference() : void {
		$this->expectException( InvalidArgumentException::class );

		SaleEvent::refunded( self::PROVIDER, ' ' );
	}

	public function test_a_checkout_session_needs_an_absolute_url() : void {
		$this->assertSame( 'https://pay.example.test/c/1', ( new CheckoutSession( 'https://pay.example.test/c/1' ) )->url );

		$this->expectException( InvalidArgumentException::class );

		new CheckoutSession( 'javascript:alert(1)' );
	}
}
