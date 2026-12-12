<?php
/**
 * Remote provider class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Security\Actors\ServiceAccount;

/**
 * Stores that sell elsewhere (a WooCommerce site, a marketplace) at their
 * own price, and issue licenses here through the Licensing API.
 *
 * A store needs no code on this server: it authenticates with a service
 * account. A service account is not a provider by itself: it acts for its
 * owner, and the seller picks the one the store uses on the tier's remote
 * offer. The offer is saved as "remote:<service account ID>" (its channel),
 * and only that account can issue licenses from the tier. The account must
 * be active, belong to the app's owner (any owner, for an app without one)
 * and be allowed to work on the app.
 *
 * The offer's price and link are only shown on the checkout page: the
 * store charges its own price.
 */
class RemoteProvider implements MonetizationProviderInterface {

	public static function get_id() : string {
		return 'remote';
	}

	public static function get_name() : string {
		return smliser__( 'Remote store' );
	}

	/**
	 * The full provider ID of a store's offers.
	 *
	 * @param string $service_account_id The service account's identifier.
	 * @return string "remote:<service account ID>"
	 */
	public static function provider_id_for( string $service_account_id ) : string {
		return MonetizationRegistry::make_provider_id( static::get_id(), $service_account_id );
	}

	/**
	 * No provider-wide settings.
	 *
	 * @return array{}
	 */
	public function get_settings_schema() : array {
		return [];
	}

	public function set_settings( array $settings ) : void {}

	/**
	 * What the tier editor says about the remote store.
	 *
	 * @return string
	 */
	public function get_description() : string {
		return smliser__( 'Sell on your own store; it issues licenses here with a service account' );
	}

	public function get_offer_schema( HostedAppsInterface $app ) : array {
		$accounts = array_map( static fn ( ServiceAccount $account ) : string => $account->get_display_name(), $this->get_channels( $app ) );

		return [
			'service_account' => [
				'type'        => 'select',
				'label'       => smliser__( 'Service account' ),
				'default'     => 1 === count( $accounts ) ? (string) array_key_first( $accounts ) : '',
				'options'     => $accounts,
				'description' => smliser__( 'The account the store signs in with to issue this tier\'s licenses.' ),
				'required'    => true,
			],
			'price' => [
				'type'        => 'text',
				'label'       => smliser__( 'Price shown' ),
				'default'     => '',
				'description' => smliser__( 'The store\'s price as buyers read it, e.g. "$49 / year". Shown on the checkout page only.' ),
				'required'    => false,
			],
			'checkout_url' => [
				'type'        => 'url',
				'label'       => smliser__( 'Store link' ),
				'default'     => '',
				'description' => smliser__( 'Where buyers buy this tier on the store.' ),
				'required'    => false,
			],
		];
	}

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		$account = trim( (string) ( $input['service_account'] ?? '' ) );

		if ( '' === $account || ! array_key_exists( $account, $this->get_channels( $app ) ) ) {
			return new Exception( 'invalid_service_account', smliser__( 'Choose the service account the store uses.' ), [ 'status' => 400, 'field_id' => 'service_account' ] );
		}

		$price        = trim( strip_tags( (string) ( $input['price'] ?? '' ) ) );
		$checkout_url = trim( (string) ( $input['checkout_url'] ?? '' ) );

		if ( '' !== $checkout_url && ! static::is_http_url( $checkout_url ) ) {
			return new Exception( 'invalid_checkout_url', smliser__( 'The store link must be an http or https URL.' ), [ 'status' => 400, 'field_id' => 'checkout_url' ] );
		}

		return [
			'service_account' => $account,
			'price'        => mb_substr( $price, 0, 100 ),
			'checkout_url' => $checkout_url,
		];
	}

	/**
	 * The service accounts that can sell an app's tiers: active, the app
	 * owner's, and allowed to work on the app.
	 *
	 * @param HostedAppsInterface $app
	 * @return array<string, ServiceAccount> Identifier => account.
	 */
	public function get_channels( HostedAppsInterface $app ) : array {
		$owner_id = (int) $app->get_owner_id();
		$accounts = [];

		foreach ( ServiceAccount::get_active( $owner_id ?: null ) as $account ) {
			if ( $account->may_work_on_app( (int) $app->get_id() ) ) {
				$accounts[ $account->get_identifier() ] = $account;
			}
		}

		return $accounts;
	}

	/**
	 * Whether a URL is an absolute http or https URL.
	 *
	 * @param string $url
	 * @return bool
	 */
	protected static function is_http_url( string $url ) : bool {
		return false !== filter_var( $url, FILTER_VALIDATE_URL )
			&& in_array( strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) ), [ 'http', 'https' ], true );
	}
}
