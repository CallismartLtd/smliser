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
 * account. Each service account is a seller of its own, so a remote offer's
 * provider ID is "remote:<service account ID>" (its channel), and only that
 * account can issue licenses from the tier. A tier can be offered only
 * through service accounts of the app's owner (any active account, for an
 * app without an owner).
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

	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [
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
		$price        = trim( strip_tags( (string) ( $input['price'] ?? '' ) ) );
		$checkout_url = trim( (string) ( $input['checkout_url'] ?? '' ) );

		if ( '' !== $checkout_url && ! static::is_http_url( $checkout_url ) ) {
			return new Exception( 'invalid_checkout_url', smliser__( 'The store link must be an http or https URL.' ), [ 'status' => 400, 'field_id' => 'checkout_url' ] );
		}

		return [
			'price'        => mb_substr( $price, 0, 100 ),
			'checkout_url' => $checkout_url,
		];
	}

	/**
	 * The service accounts that can sell an app's tiers.
	 *
	 * @param HostedAppsInterface $app
	 * @return array<string, ServiceAccount> Identifier => account.
	 */
	public function get_channels( HostedAppsInterface $app ) : array {
		$owner_id = (int) $app->get_owner_id();
		$accounts = [];

		foreach ( ServiceAccount::get_active( $owner_id ?: null ) as $account ) {
			$accounts[ $account->get_identifier() ] = $account;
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
