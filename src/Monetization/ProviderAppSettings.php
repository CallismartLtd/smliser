<?php
/**
 * Provider app settings class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use Throwable;

/**
 * Stores each app's settings for the providers that have them
 * (Providers\AppSettingsProviderInterface), in one app meta entry:
 * provider ID => settings.
 */
final class ProviderAppSettings {

	/** The app meta key. */
	public const META_KEY = 'payment_provider_settings';

	/**
	 * An app's settings for a provider.
	 *
	 * @param HostedAppsInterface $app
	 * @param string              $provider_id
	 * @return array<string, mixed> [] when none are saved.
	 */
	public static function get( HostedAppsInterface $app, string $provider_id ) : array {
		$all = $app->get_meta( self::META_KEY, [] );

		return is_array( $all ) && is_array( $all[ $provider_id ] ?? null ) ? $all[ $provider_id ] : [];
	}

	/**
	 * Save an app's settings for a provider.
	 *
	 * @param AbstractHostedApp    $app
	 * @param string               $provider_id
	 * @param array<string, mixed> $settings Already checked by the provider.
	 * @return bool
	 */
	public static function save( AbstractHostedApp $app, string $provider_id, array $settings ) : bool {
		$all = $app->get_meta( self::META_KEY, [] );
		$all = is_array( $all ) ? $all : [];

		$all[ $provider_id ] = $settings;

		return $app->update_meta( self::META_KEY, $all );
	}

	/**
	 * The settings of the app a tier belongs to.
	 *
	 * @param PricingTier $tier
	 * @param string      $provider_id
	 * @return array<string, mixed> [] when the app cannot be found.
	 */
	public static function for_tier( PricingTier $tier, string $provider_id ) : array {
		try {
			$app = Monetization::get_by_id( (int) $tier->get_monetization_id() )?->get_app();
		} catch ( Throwable ) {
			return [];
		}

		return $app instanceof HostedAppsInterface ? self::get( $app, $provider_id ) : [];
	}
}
