<?php
/**
 * Monetization provider interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Contracts\ServiceProviderInterface;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;

/**
 * Who takes the payment for a sale and has the final say on whether it
 * happened.
 *
 * A provider reports facts (this checkout was paid, this subscription
 * renewed, this payment was refunded); the server decides what each means
 * for the license. A provider never creates or changes licenses itself.
 *
 * Every provider has an identity, provider-wide settings (edited by the
 * system administrator) and per-tier offer fields (edited by the app's
 * owner). There are two kinds:
 *
 *  - On-site providers (OnsiteProviderInterface) take the payment on this
 *    server's checkout page: Manual payment (built in) and extensions.
 *  - The remote provider (RemoteProvider, built in) stands for stores
 *    elsewhere that sell at their own price and issue licenses through the
 *    Licensing API with a service account.
 *
 * Register a provider with MonetizationRegistry::instance()->add( Class::class )
 * when an extension boots. The container builds it, so its constructor can
 * ask for services. See docs/monetization.md.
 */
interface MonetizationProviderInterface extends ServiceProviderInterface {

	/**
	 * The provider-wide settings, edited by the system administrator
	 * (Admin → Settings → Monetization): API keys, webhook secrets.
	 *
	 * @return array<string, array{type: string, label: string, default?: mixed, description?: string, required?: bool, options?: array<string, string>, attr?: array<string, mixed>}>
	 *         Field ID => field. Types: text, password, number, url, email, textarea, select, checkbox.
	 *         A select field can set attr to HTML attributes, for example
	 *         ['multiple' => true] for a multi-select (its value is then an array).
	 */
	public function get_settings_schema() : array;

	/**
	 * Receive the saved settings. Called before every use.
	 *
	 * @param array<string, mixed> $settings Field ID => value, for every field of the schema.
	 * @return void
	 */
	public function set_settings( array $settings ) : void;

	/**
	 * The fields the seller fills for each tier this provider sells (a plan
	 * ID, a store link). Same shape as get_settings_schema(); [] for none.
	 *
	 * @param HostedAppsInterface $app The app the tier belongs to.
	 * @return array<string, array<string, mixed>>
	 */
	public function get_offer_schema( HostedAppsInterface $app ) : array;

	/**
	 * Validate and normalize the offer fields the seller sent.
	 *
	 * @param array<string, mixed> $input The submitted fields.
	 * @param HostedAppsInterface  $app   The app the tier belongs to.
	 * @return array<string, mixed>|Exception The fields to save, or why they are refused
	 *                                        (status 400, and a "field_id").
	 */
	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception;
}
