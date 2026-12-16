<?php
/**
 * Monetization support class file.
 * 
 * @author Callistus Nwachukwu
 * @package SmliserPaystack
 */
declare( strict_types=1 );
namespace SmliserPaystack;

use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\Providers\OnsiteProviderInterface;

/**
 * The monetization contracts paystack supports.
 */
abstract class MonetizationSupport implements OnsiteProviderInterface {
    
    protected string $public_key    = '';
    protected string $secret_key    = '';

    protected string $test_public_key   = '';
    protected string $test_secret_key   = '';

    protected $description  = '';

    protected bool $test_mode   = false;

    /** The user configure icon */
    protected $icon         = '';

    protected const CONFIG_URL      = 'https://dashboard.paystack.com/v2/developers/api-configuration';
    protected const API_URL         = 'https://api.paystack.co';
    protected const INLINE_JS_URL   = 'https://js.paystack.co/v2/inline.js';
    protected const ICONS       = [
        'icon-default.png',
        'icon-gh.svg',
        'icon-ke-all.png',
        'icon-ke.png',
        'icon-ng.png',
        'icon-sa.png',
    ];

    protected const DEFAULT_ICON = 'icon-default.png';

    protected const CURRENCIES = [ 'NGN', 'USD', 'GHS', 'ZAR', 'KES', 'XOF'];

    protected function __construct(
        protected URLManager $urlmanager,
        protected SalesUrls $urls
    ) {}

	public static function get_id() : string {
		return 'paystack';
	}

	public static function get_name() : string {
		return 'Paystack';
	}

	public function get_description() : string {
		return smliser__( 'Cards, bank transfer and mobile money' );
	}
	

	public function is_ready() : bool {
		$credentials = $this->get_credentials();

		return '' !== $credentials['public_key'] && '' !== $credentials['secret_key'];
	}

	public function supports_recurring() : bool {
		return true;
	}

	public function get_icon() : ?URL {
        if ( ! \in_array( $this->icon, static::ICONS ) ) {
            $this->icon = static::DEFAULT_ICON;
        }

		return $this->urlmanager->extensions_url( "{$this->get_id()}/{$this->icon}" );
	}

	public function get_currencies() : array {
		return static::CURRENCIES;
	}

	public function get_settings_schema() : array {
        $icons_titles   = [
            smliser__( 'Default Icon' ),
            smliser__( 'Icon(GH)' ),
            smliser__( 'Icon(KE)' ),
            smliser__( 'Icon(KE) Minimal' ),
            smliser__( 'Icon(NG)' ),
            smliser__( 'Icon(SA)' ),
        ];
        
		return [
            'description'   => [
                'type'      => 'text',
                'label'     => smliser__( 'Provider Description' ),
                'default'   => 'Cards, bank transfer and mobile money',
                'required'  => false,
                'description'   => smliser__( 'Description shown on the provider listing.' ),
            ],
            'icon'  => [
                'type'      => 'select',
                'label'     => smliser__( 'Provider Description' ),
                'default'   => static::DEFAULT_ICON,
                'required'  => false,
                'description'   => smliser__( 'Description shown on the provider listing.' ),
                'options'   => \array_combine( static::ICONS, $icons_titles )
            ],
            'public_key'    => [
                'type'      => 'text',
                'label'     => smliser__( 'Live Public Key' ),
                'default'   => '',
                'required'  => true,
                // translators: %s Paystack api configuration url.
                'description'   => sprintf( smliser__( 'The Paystack live public key, get it at %s' ), static::CONFIG_URL ),
            ],
            'secret_key'        => [
                'type'      => 'password',
                'label'     => smliser__( 'Live Secret Key' ),
                'default'   => '', 
                'required'  => true,
                // translators: %s Paystack api configuration url.
                'description'   => sprintf(
                    // translators: 1: Paystack api configuration url, 2: webhook URL.
                    smliser__( 'The Paystack live secret key, get it at %1$s. Set this webhook URL there for live and test mode: %2$s' ),
                    static::CONFIG_URL,
                    $this->urls->webhook_url( static::get_id() )->url()
                ),
            ],

            'test_public_key'   => [
                'type'      => 'text',
                'label'     => smliser__( 'Test Public Key' ),
                'default'   => '',
                // translators: %s Paystack api configuration url.
                'description'   => sprintf( smliser__( 'The Paystack test public key, get it at %s' ), static::CONFIG_URL )

            ],

            'test_secret_key'   => [
                'type'      => 'password',
                'label'     => smliser__( 'Test Secret Key' ),
                'default'   => '',
                // translators: %s Paystack api configuration url.
                'description'   => sprintf( smliser__( 'The Paystack test secret key, get it at %s' ), static::CONFIG_URL )

            ],

            'test_mode'   => [
                'type'          => 'checkbox',
                'label'         => smliser__( 'Test mode' ),
                'description'   =>  smliser__( 'When test mode is on, buyers will not be charged.' )

            ],
        ];
	}

	public function set_settings( array $settings ) : void {
        $this->public_key       = (string) ( $settings['public_key'] ?? '' );
        $this->secret_key       = (string) ( $settings['secret_key'] ?? '' );
        $this->test_public_key  = (string) ( $settings['test_public_key'] ?? '' );
        $this->test_secret_key  = (string) ( $settings['test_secret_key'] ?? '' );
        $this->icon             = (string) ( $settings['icon'] ?? '' );
        $this->test_mode        = (bool) ( $settings['test_mode'] ?? true );
    }

	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [];
	}

    /**
     * Get credentials based test mode settings.
     * 
     * @return array{public_key: string,secret_key: string}
     */
    protected function get_credentials() : array {
        if ( $this->test_mode ) {
            return [
                'public_key'    => $this->test_public_key,
                'secret_key'    => $this->test_secret_key
            ];
        }

        return [
            'public_key'    => $this->public_key,
            'secret_key'    => $this->secret_key
        ];
    }

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		return [];
	}

	protected function error( string $code, string $message, int $status ) : Exception {
		return new Exception( $code, $message, [ 'status' => $status ] );
	}

	protected function text( mixed $value ) : string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}