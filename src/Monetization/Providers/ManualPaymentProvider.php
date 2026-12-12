<?php
/**
 * Manual payment provider class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;

/**
 * Payment outside any system, confirmed by a person.
 *
 * The buyer follows the payment instructions (a bank transfer, say), then
 * uploads a receipt on the purchase page. An administrator reviews it and
 * confirms or rejects the payment (Licenses → Purchases). Nothing is looked
 * up automatically: verify_payment() always answers pending.
 *
 * The instructions come from the tier's offer, or from the provider-wide
 * default when the offer has none.
 */
class ManualPaymentProvider implements OnsiteProviderInterface {

	/** @var array<string, mixed> */
	protected array $settings = [];

	/**
	 * @param URLManager $urlmanager For the icon.
	 */
	public function __construct( protected URLManager $urlmanager ) {}

	/**
	 * The ID is "local" for licenses and purchases made before it was renamed.
	 *
	 * @return string
	 */
	public static function get_id() : string {
		return 'local';
	}

	public static function get_name() : string {
		return smliser__( 'Manual payment' );
	}

	public function get_settings_schema() : array {
		return [
			'instructions' => [
				'type'        => 'textarea',
				'label'       => smliser__( 'Default payment instructions' ),
				'default'     => '',
				'description' => smliser__( 'How buyers pay: bank details, the reference to quote. Used when a tier gives no instructions of its own.' ),
				'required'    => false,
			],
		];
	}

	public function set_settings( array $settings ) : void {
		$this->settings = $settings;
	}

	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [
			'payment_instructions' => [
				'type'        => 'textarea',
				'label'       => smliser__( 'Payment instructions' ),
				'default'     => '',
				'description' => smliser__( 'Shown to buyers before they upload their receipt. Leave empty to use the default instructions.' ),
				'required'    => false,
			],
		];
	}

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		$instructions = trim( strip_tags( (string) ( $input['payment_instructions'] ?? '' ) ) );

		if ( mb_strlen( $instructions ) > 5000 ) {
			return new Exception( 'instructions_too_long', smliser__( 'The payment instructions must be 5,000 characters or fewer.' ), [ 'status' => 400, 'field_id' => 'payment_instructions' ] );
		}

		return [ 'payment_instructions' => $instructions ];
	}

	public function get_icon() : ?URL {
		return $this->urlmanager->assets_url( 'images/payment-providers/manual-payment.svg' );
	}

	public function get_description() : string {
		return smliser__( 'Pay by bank transfer, then upload your receipt for review' );
	}

	public function is_ready() : bool {
		return true;
	}

	public function get_currencies() : array {
		return [];
	}

	public function supports_recurring() : bool {
		return false;
	}

	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception {
		return PaymentStep::review( $this->instructions( $request->offer ) );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		return PaymentResult::pending();
	}

	/**
	 * The instructions for a tier's offer.
	 *
	 * @param array<string, mixed> $offer
	 * @return string
	 */
	public function instructions( array $offer ) : string {
		$own = trim( (string) ( $offer['payment_instructions'] ?? '' ) );

		return '' !== $own ? $own : trim( (string) ( $this->settings['instructions'] ?? '' ) );
	}
}
