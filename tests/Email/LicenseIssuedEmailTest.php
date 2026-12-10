<?php
/**
 * License delivery email contract tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Email;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Email\Templates\Apps\NewAppVersionNotificationEmail;
use SmartLicenseServer\Email\Templates\Licenses\LicenseActivatedEmail;
use SmartLicenseServer\Email\Templates\Licenses\LicenseDeactivatedEmail;
use SmartLicenseServer\Email\Templates\Licenses\LicenseExpiredEmail;
use SmartLicenseServer\Email\Templates\Licenses\LicenseExpiryReminderEmail;
use SmartLicenseServer\Email\Templates\Licenses\LicenseIssuedEmail;
use SmartLicenseServer\Email\Templates\Licenses\LicenseRenewedEmail;
use SmartLicenseServer\Email\Templates\Licenses\LicenseSuspendedEmail;
use SmartLicenseServer\Email\Templates\Purchases\PurchaseRequestApprovedEmail;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\PurchaseRequest;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

final class LicenseIssuedEmailTest extends TestCase {

	private SettingsStorageInterface $previous_adapter;
	private ?string $custom_template = null;

	protected function setUp() : void {
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';
		defined( 'SMLISER_APP_NAME' ) || define( 'SMLISER_APP_NAME', 'Smart License Server' );
		$adapter = $this->createStub( SettingsStorageInterface::class );
		$adapter->method( 'get' )->willReturnCallback(
			fn ( string $key, mixed $default = null ) => str_starts_with( $key, 'email_template_' ) ? $this->custom_template : $default
		);
		$settings = Settings::instance( $adapter );
		$this->previous_adapter = $settings->get_adapter();
		( new \ReflectionProperty( Settings::class, 'adapter' ) )->setValue( $settings, $adapter );
	}

	protected function tearDown() : void {
		( new \ReflectionProperty( Settings::class, 'adapter' ) )->setValue( Settings::instance(), $this->previous_adapter );
	}

	public function test_other_license_notifications_do_not_expose_credentials() : void {
		$registry = new \ReflectionProperty( HostedAppsRegistry::class, 'instance' );
		$previous_registry = $registry->getValue();
		HostedAppsRegistry::instance( new Container() );
		try {
			$license = ( new License() )
				->set_licensee_fullname( 'Ada Buyer' )
				->set_license_key( 'LICENSE-KEY-PRIVATE' )
				->set_service_id( 'svc_private_123' )
				->set_end_date( '2027-01-02' );
			$app = $this->createStub( HostedAppsInterface::class );
			$app->method( 'get_name' )->willReturn( 'Example App' );
			$app->method( 'get_version' )->willReturn( '2.5.0' );
			$app->method( 'get_type' )->willReturn( 'software' );
			$to = 'buyer@example.test';
			$emails = [
				[ new LicenseActivatedEmail( $license, $to, 'customer.example' ), 'customer.example' ],
				[ new LicenseDeactivatedEmail( $license, $to, 'customer.example' ), 'customer.example' ],
				[ new LicenseExpiredEmail( $license, $to ), 'expired' ],
				[ new LicenseExpiryReminderEmail( $license, $to, 7 ), '7' ],
				[ new LicenseRenewedEmail( $license, $to ), 'renewed' ],
				[ new LicenseSuspendedEmail( $license, $to, 'Review required' ), 'Review required' ],
				[ new NewAppVersionNotificationEmail( $app, $license, $to ), '2.5.0' ],
			];
			foreach ( $emails as [ $email, $expected ] ) {
				$this->custom_template = null;
				$blocks = $email->get_blocks();
				$this->assertStringNotContainsString( '{{license_key}}', json_encode( $blocks, JSON_THROW_ON_ERROR ) );
				foreach ( [ $email->render(), $email->text(), $email->render_from_blocks( $blocks ) ] as $body ) {
					$this->assertStringContainsString( $expected, $body );
					$this->assertStringNotContainsString( 'LICENSE-KEY-PRIVATE', $body );
					$this->assertStringNotContainsString( 'svc_private_123', $body );
				}
				$this->custom_template = '<p>{{license_key}} {{service_id}} {{licensee_name}}</p>';
				$this->assertSame( '<p>  Ada Buyer</p>', $email->render() );
			}
		} finally {
			$registry->setValue( null, $previous_registry );
		}
	}

	public function test_sale_and_approval_messages_keep_delivery_without_credentials_in_bodies() : void {
		$license = ( new class extends License {
			public function is_issued() : bool {
				return false;
			}
		} )
			->set_id( 17 )
			->set_licensee_fullname( 'Ada Buyer' )
			->set_licensee_email( 'buyer@example.test' )
			->set_license_key( 'LICENSE-KEY-PRIVATE' )
			->set_service_id( 'svc_private_123' )
			->set_start_date( '2026-01-01' )
			->set_max_allowed_domains( 2 );
		$delivery = [
			'license_document_url' => 'https://example.test/license.txt',
			'app_download_url'     => 'https://example.test/premium.zip',
			'account_signup_url'   => 'https://example.test/signup',
		];
		$request = PurchaseRequest::from_array( [ 'id' => 42, 'buyer_name' => 'Ada Buyer', 'review_note' => 'Thank you' ] );
		$sale = new class( $license, 'buyer@example.test', $delivery ) extends LicenseIssuedEmail {
			public ?string $custom = null;
			public function is_enabled() : bool {
				return true;
			}
			protected function resolve_custom_template() : ?string {
				return $this->custom;
			}
		};
		$approval = new class( $request, 'buyer@example.test', 'Example product', $license, $delivery['account_signup_url'], $delivery ) extends PurchaseRequestApprovedEmail {
			public ?string $custom = null;
			public function is_enabled() : bool {
				return true;
			}
			protected function resolve_custom_template() : ?string {
				return $this->custom;
			}
		};

		foreach ( [ $sale, $approval ] as $email ) {
			$message = $email->to_message();
			$this->assertNotNull( $message );
			$blocks = json_encode( $email->get_blocks(), JSON_THROW_ON_ERROR );
			$this->assertStringNotContainsString( '{{license_key}}', $blocks );
			$this->assertStringNotContainsString( '{{service_id}}', $blocks );
			foreach ( [ $message->get( 'body' ), $message->get( 'text' ), $email->render_from_blocks( $email->get_blocks() ) ] as $body ) {
				$this->assertStringNotContainsString( 'LICENSE-KEY-PRIVATE', $body );
				$this->assertStringNotContainsString( 'svc_private_123', $body );
			}
			foreach ( $delivery as $url ) {
				$this->assertStringContainsString( $url, $message->get( 'body' ) );
			}
			$this->assertStringContainsString( 'Start Date', $message->get( 'body' ) );
			$attachments = $message->get( 'attachments' );
			$this->assertSame( 'license-document-17.txt', $attachments[0]['filename'] );
			$this->assertSame( 'base64', $attachments[0]['type'] );
			$this->assertStringContainsString( 'LICENSE-KEY-PRIVATE', base64_decode( $attachments[0]['content'], true ) );
			$this->assertStringContainsString( 'svc_private_123', base64_decode( $attachments[0]['content'], true ) );

			$email->custom = '<p>{{license_key}} {{service_id}} {{license_document_url}}</p>';
			$custom = $email->render();
			$this->assertStringNotContainsString( 'LICENSE-KEY-PRIVATE', $custom );
			$this->assertStringNotContainsString( 'svc_private_123', $custom );
			$this->assertStringNotContainsString( '{{license_key}}', $custom );
			$this->assertStringNotContainsString( '{{service_id}}', $custom );
			$this->assertStringContainsString( $delivery['license_document_url'], $custom );
		}

		$attachments = [ [
			'type' => 'base64',
			'content' => base64_encode( 'provided document' ),
			'filename' => 'provided.txt',
			'mime' => 'text/plain',
		] ];
		$sale_class = $sale::class;
		$approval_class = $approval::class;
		$sale = new $sale_class( $license, 'buyer@example.test', [ 'attachments' => $attachments ] );
		$approval = new $approval_class( $request, 'buyer@example.test', 'Example product', $license, '', [ 'attachments' => $attachments ] );
		foreach ( [ $sale, $approval ] as $email ) {
			$message = $email->to_message();
			$this->assertNotNull( $message );
			$this->assertSame( $attachments, $message->get( 'attachments' ) );
			$this->assertStringNotContainsString( 'Download links expire after 7 days.', $message->get( 'body' ) );
		}
	}
}
