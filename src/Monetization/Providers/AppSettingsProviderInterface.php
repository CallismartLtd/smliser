<?php
/**
 * App settings provider interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;

/**
 * Optional: settings the seller of an app gives once, for every tier of
 * that app (manual payment's bank details, say).
 *
 * Three levels, most specific first: the tier's offer fields
 * (get_offer_schema()), the app's settings (this interface), the
 * provider-wide settings the system administrator gives
 * (get_settings_schema()). The provider decides how they combine.
 *
 * The server stores the app's settings (Monetization\ProviderAppSettings)
 * and passes them in PaymentRequest::$app_settings.
 */
interface AppSettingsProviderInterface extends MonetizationProviderInterface {

	/**
	 * The fields the app's seller fills once. Same shape as
	 * get_settings_schema(); a field may have "depends_on" naming a checkbox
	 * field of the same schema, and is shown only when that box is ticked.
	 *
	 * @param HostedAppsInterface $app
	 * @return array<string, array<string, mixed>>
	 */
	public function get_app_settings_schema( HostedAppsInterface $app ) : array;

	/**
	 * Validate and normalize the submitted app settings.
	 *
	 * @param array<string, mixed> $input
	 * @param HostedAppsInterface  $app
	 * @return array<string, mixed>|Exception The settings to store, or why they are refused
	 *                                        (status 400 and the field_id).
	 */
	public function prepare_app_settings( array $input, HostedAppsInterface $app ) : array|Exception;
}
