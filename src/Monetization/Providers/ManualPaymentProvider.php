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
 * The seller gives the payment instructions once per app (app settings);
 * a tier can have its own instead. Apps without instructions use the
 * site-wide default from the provider settings.
 */
class ManualPaymentProvider implements OnsiteProviderInterface, AppSettingsProviderInterface {

	/** The longest payment instructions accepted, in characters. */
	public const MAX_LENGTH = 5000;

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
				'description' => smliser__( 'Used for apps whose seller has not given payment instructions.' ),
				'required'    => false,
			],
		];
	}

	public function set_settings( array $settings ) : void {
		$this->settings = $settings;
	}

	public function get_app_settings_schema( HostedAppsInterface $app ) : array {
		return [
			'instructions' => [
				'type'        => 'textarea',
				'label'       => smliser__( 'Payment instructions' ),
				'default'     => '',
				'description' => smliser__( 'How buyers pay you: bank details, the reference to quote. Every tier uses these unless it has its own.' ),
				'required'    => false,
			],
		];
	}

	public function prepare_app_settings( array $input, HostedAppsInterface $app ) : array|Exception {
		$instructions = $this->clean( $input['instructions'] ?? '' );

		if ( mb_strlen( $instructions ) > self::MAX_LENGTH ) {
			return $this->too_long( 'instructions' );
		}

		return [ 'instructions' => $instructions ];
	}

	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [
			'custom_instructions' => [
				'type'        => 'checkbox',
				'label'       => smliser__( 'Use different payment instructions for this tier' ),
				'default'     => '',
				'description' => '',
				'required'    => false,
			],
			'payment_instructions' => [
				'type'        => 'textarea',
				'label'       => smliser__( 'Payment instructions for this tier' ),
				'default'     => '',
				'description' => smliser__( 'Shown instead of the app\'s payment instructions.' ),
				'required'    => false,
				'depends_on'  => 'custom_instructions',
			],
		];
	}

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		$custom       = ! empty( $input['custom_instructions'] ) && '0' !== (string) $input['custom_instructions'];
		$instructions = $custom ? $this->clean( $input['payment_instructions'] ?? '' ) : '';

		if ( mb_strlen( $instructions ) > self::MAX_LENGTH ) {
			return $this->too_long( 'payment_instructions' );
		}

		if ( $custom && '' === $instructions ) {
			return new Exception( 'instructions_required', smliser__( 'Give this tier\'s payment instructions, or untick "Use different payment instructions for this tier".' ), [ 'status' => 400, 'field_id' => 'payment_instructions' ] );
		}

		return [
			'custom_instructions'  => $custom ? '1' : '0',
			'payment_instructions' => $instructions,
		];
	}

	/**
	 * A saved offer as the tier form shows it. Offers saved before the
	 * "different instructions" box existed count as custom when they have
	 * instructions.
	 *
	 * @param array<string, mixed> $offer
	 * @return array<string, mixed>
	 */
	public static function offer_form_values( array $offer ) : array {
		$offer['custom_instructions'] = self::has_own_instructions( $offer ) ? '1' : '0';

		return $offer;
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
		return PaymentStep::review( $this->instructions( $request->offer, $request->app_settings ) );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		return PaymentResult::pending();
	}

	/**
	 * The instructions a buyer sees: the tier's own, else the app's, else
	 * the site-wide default.
	 *
	 * @param array<string, mixed> $offer        The tier's offer fields.
	 * @param array<string, mixed> $app_settings The app's settings.
	 * @return string
	 */
	public function instructions( array $offer, array $app_settings = [] ) : string {
		$candidates = [
			self::has_own_instructions( $offer ) ? $offer['payment_instructions'] : '',
			$app_settings['instructions'] ?? '',
			$this->settings['instructions'] ?? '',
		];

		foreach ( $candidates as $text ) {
			$text = trim( (string) $text );

			if ( '' !== $text ) {
				return $text;
			}
		}

		return '';
	}

	/**
	 * Whether a tier's offer has instructions of its own.
	 *
	 * @param array<string, mixed> $offer
	 * @return bool
	 */
	protected static function has_own_instructions( array $offer ) : bool {
		$text = trim( (string) ( $offer['payment_instructions'] ?? '' ) );

		if ( '' === $text ) {
			return false;
		}

		// Saved before the box existed: instructions alone mean custom.
		return ! array_key_exists( 'custom_instructions', $offer ) || '1' === (string) $offer['custom_instructions'];
	}

	/**
	 * @param mixed $text
	 * @return string
	 */
	protected function clean( mixed $text ) : string {
		return trim( strip_tags( is_scalar( $text ) ? (string) $text : '' ) );
	}

	/**
	 * @param string $field_id
	 * @return Exception
	 */
	protected function too_long( string $field_id ) : Exception {
		return new Exception( 'instructions_too_long', smliser__( 'The payment instructions must be 5,000 characters or fewer.' ), [ 'status' => 400, 'field_id' => $field_id ] );
	}
}
