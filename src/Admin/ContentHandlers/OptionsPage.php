<?php
/**
 * The admin options page handler class
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Admin\ContentHandlers;

use SmartLicenseServer\Admin\Contracts\AdminPageInterface;
use SmartLicenseServer\Assets\AssetsManager;
use Callismart\Cache\Cache;
use SmartLicenseServer\Cache\CacheAdapterRegistry;
use SmartLicenseServer\Cache\CacheProviderIcons;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\SiteFavicon;
use SmartLicenseServer\Core\SiteImage;
use SmartLicenseServer\Core\SiteLogo;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Email\EmailProviderIcons;
use SmartLicenseServer\Email\EmailProvidersRegistry;
use SmartLicenseServer\Email\Templates\EmailTemplateRegistry;
use Callismart\I18n\I18n;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Providers\OnsiteProviderInterface;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\Templates\TemplateLocator;
use DateTimeImmutable;
use SmartLicenseServer\Utils\DateTimeDisplay;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\SettingsAPI\UserSettings;

use function compact;

class OptionsPage implements AdminPageInterface {

	public function __construct(
		protected TemplateLocator $locator,
		protected MonetizationRegistry $monetization_registry,
		protected EmailProvidersRegistry $email_providers_registry,
		protected Cache $cache,
		protected Settings $settings,
		protected URLManager $urlmanager,
		protected EmailProviderIcons $email_icons_provider,
		protected CacheProviderIcons $cache_provider_icons,
		protected AssetsManager $assets_manager,
		protected SiteFavicon $favicon,
		protected Guard $guard,
		protected SiteLogo $logo
	) {
		$this->register_scripts();
	}

	protected function register_scripts() : void {
		$this->assets_manager->set_script_category( 'cache-stats', AssetsManager::CATEGORY_ADMIN_DASHBOARD );
	}

	/*
	|---------
	| ROUTING
	|---------
	*/

	/**
	 * General settings page.
	 */
	public function general_settings( Request $request ) : void {
		$page_handler    = $this;
		$urlmanager      = $this->urlmanager;
		$user            = $this->guard->get_principal()?->get_actor();
		$theme           = 'auto';
		$preferences_url = $this->urlmanager->client_dashboard_url( 'json/preferences' )->url();

		if ( $user instanceof User ) {
			try {
				$saved = (string) UserSettings::for( $user )->get( UserSettings::DASHBOARD_THEME_NAME, 'auto' );
				$theme = in_array( $saved, [ 'auto', 'light', 'dark' ], true ) ? $saved : 'auto';
			} catch ( \Throwable ) {
				$theme = 'auto';
			}
		}

		$themes = [
			'auto'  => smliser_x( 'System', 'color scheme' ),
			'light' => smliser_x( 'Light', 'color scheme' ),
			'dark'  => smliser_x( 'Dark', 'color scheme' ),
		];

		// The theme choice saves as soon as it is picked.
		$this->assets_manager->set_script_category( 'dashboard-settings', AssetsManager::CATEGORY_ADMIN_DASHBOARD );

		$vars = compact( 'request', 'urlmanager', 'page_handler', 'theme', 'themes', 'preferences_url' );
		$this->locator->render( 'admin.contents.options.index', $vars );
	}

	/**
	 * Permalink/routes settings page.
	 */
	public function routes_setting( Request $request ) : void {
		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$vars         = compact( 'request', 'urlmanager', 'page_handler' );
		$this->locator->render( 'admin.contents.options.routing', $vars );
	}

	/**
	 * The Routes settings page URL, under the admin prefix saved now.
	 *
	 * @return string
	 */
	public function routes_page_url() : string {
		return $this->urlmanager->admin_options_url( 'routes' )->url();
	}

	/**
	 * Monetization providers settings page.
	 */
	public function monetization_options( Request $request ) : void {
		if ( $request->has( 'provider' ) ) {
			self::monetization_provider_settings( $request );
			return;
		}
		
		$providers    = $this->monetization_registry->all( true, true );
		$sales_urls   = new SalesUrls( $this->urlmanager );
		$icons        = [];
		$descriptions = [];

		// On-site providers show their icon and how buyers pay; the remote provider has neither.
		foreach ( $providers as $id => $provider ) {
			if ( $provider instanceof OnsiteProviderInterface ) {
				$icons[ $id ]        = $sales_urls->provider_icon_url( $provider );
				$descriptions[ $id ] = $provider->get_description();
			}
		}

		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$vars         = compact(
			'request', 'urlmanager', 'page_handler', 'providers', 'icons', 'descriptions',
		);

		$this->locator->render( 'admin.contents.options.monetization.monetization-providers', $vars );
	}

	/**
	 * Settings page for an individual monetization provider.
	 */
	private function monetization_provider_settings( Request $request ) : void {
		$provider_key = $request->get( 'provider' );
		$provider     = $this->monetization_registry->get_provider( $provider_key );
		$name         = $provider?->get_name() ?? '';
		$id           = $provider?->get_id() ?? '';
		$schema       = $provider?->get_settings_schema();
		$settings     = [];

		foreach ( $schema as $key => $data ) {
			$type	= $data['type'] ?? 'text';
			$attr	= is_array( $data['attr'] ?? null ) ? $data['attr'] : [];
			$attr	= array_merge( [ 'autocomplete' => $key ], $attr );
			$config	= [
				'label' => $data['label'] ?? '',
				'help'  => $data['description'] ?? '',
				'input' => [
					'type'  => $type,
					'name'  => $key,
					'value' => MonetizationRegistry::get_option( $id, $key ) ?? $data['default'] ?? '',
					'attr'	=> $attr,
				]
			];

			if ( 'select' === $type ) {
				$config['input']['options'] = $data['options'] ?? [];
				$config['input']['class']	= 'smliser-auto-select2';
			}

			if ( ! empty( $data['required'] ) ) {
				$config['input']['attr']['required']	= true;
			}

			$settings[] = $config;
		}

		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$vars         = compact( 'request', 'provider', 'name', 'settings', 'id','page_handler',
			'urlmanager'
		);
		$this->locator->render( 'admin.contents.options.monetization.form', $vars );
	}

	/**
	 * Email settings page dispatcher.
	 *
	 * Routes to individual provider settings when a provider query param
	 * is present, to the template list when section=templates, to an
	 * individual template when section=templates&template=key,
	 * otherwise renders the provider list with global email settings.
	 */
	public function email_options( Request $request ) : void {
		if ( $request->has( 'provider' ) ) {
			self::email_provider_settings( $request );
			return;
		}

		if ( 'templates' === $request->get( 'section' ) ) {
			self::email_template_options( $request );
			return;
		}

		$registry         = $this->email_providers_registry;
		$providers        = $registry->all( true, true );
		$default_provider = EmailProvidersRegistry::get_default_provider_id();
		$email_fields     = static::email_settings_fields();

		$page_handler   = $this;
		$urlmanager     = $this->urlmanager;
		$icons_provider = $this->email_icons_provider;
		
		$vars = compact( 'registry', 'request', 'email_fields', 'providers', 'default_provider',
			'urlmanager', 'page_handler', 'icons_provider'
		);

		$this->locator->render( 'admin.contents.options.email.index', $vars );
	}

	/**
	 * Whether the signed-in user keeps the email editor in full screen.
	 *
	 * The admin shell reads the same preference to put the full-screen class
	 * on <html> (templates/admin/index.php); the editor shows its button in
	 * that state from the start.
	 *
	 * @return bool
	 */
	private function editor_fullscreen() : bool {
		$actor = $this->guard->get_principal()?->get_actor();

		return $actor instanceof User
			&& '1' === (string) UserSettings::for( $actor )->get( UserSettings::EMAIL_EDITOR_FULLSCREEN_NAME, '0' );
	}

	/**
	 * Email template list or individual template view.
	 *
	 * Dispatches to the single template view when a template key
	 * is present, otherwise renders the full template list.
	 */
	private function email_template_options( Request $request ) : void {
		if ( $request->has( 'template' ) ) {
			self::email_template_editor( $request );
			return;
		}

		$templates    = EmailTemplateRegistry::all();
		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$vars         = compact( 'request', 'templates', 'urlmanager', 'page_handler' );
		$this->locator->render( 'admin.contents.options.email.templates', $vars );
	}

	/**
	 * Individual email template view.
	 *
	 * Provides the preview render and enable/disable/reset controls
	 * for a single template type.
	 */
	private function email_template_editor( Request $request ) : void {
		$key   = $request->get( 'template' );
		$entry = EmailTemplateRegistry::entry( $key );

		$preview        = EmailTemplateRegistry::preview( $key );
		$preview_html   = $preview?->render();
		$current_url    = smliser_get_current_url()->remove_query_param( 'message' );
		$page_handler   = $this;
		$urlmanager     = $this->urlmanager;
		$assets_manager = $this->assets_manager;
		$fullscreen     = $this->editor_fullscreen();
		$vars           = compact( 'entry', 'current_url', 'preview', 'preview_html', 'page_handler',
			'urlmanager', 'assets_manager', 'fullscreen'
		);

		$this->locator->render( 'admin.contents.options.email.editor', $vars );
	}

	/**
	 * Settings page for an individual email provider.
	 */
	private function email_provider_settings( Request $request ) : void {
		$provider_key = $request->get( 'provider' );
		$registry     = $this->email_providers_registry;
		$provider     = $registry->get( $provider_key );

		$provider_name = $provider ? $provider::get_name() : '';
		$provider_id   = $provider ? $provider::get_id() : '';
		$schema        = $provider ? $provider::get_settings_schema() : [];
		$is_default    = EmailProvidersRegistry::get_default_provider_id() === $provider_id;

		// Pre-populate each field with persisted value.
		$saved_settings = [];
		foreach ( $schema as $key => $_ ) {
			$saved_settings[ $key ] = EmailProvidersRegistry::get_option( $provider_id, $key );
		}

		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$vars         = compact( 'request', 'saved_settings', 'provider', 'provider_id', 'provider_key',
			'provider_name', 'schema', 'is_default', 'urlmanager', 'page_handler'
		);
		$this->locator->render( 'admin.contents.options.email.form', $vars );
	}

	/**
	 * Cache options page dispatcher.
	 *
	 * Routes to:
	 *   - section=stats  → live cache statistics dashboard
	 *   - adapter=<id>   → individual adapter settings
	 *   - (default)      → adapter selection grid
	 */
	public function cache_options( Request $request ) : void {
		if ( 'stats' === $request->get( 'section' ) ) {
			self::cache_stats( $request );
			return;
		}

		if ( $request->has( 'adapter' ) ) {
			self::cache_adapter_settings( $request );
			return;
		}

		$cache_registry   = CacheAdapterRegistry::instance();
		$providers        = $cache_registry->all( true, true );
		$default_provider = CacheAdapterRegistry::get_default_adapter_id();

		$page_handler         = $this;
		$urlmanager           = $this->urlmanager;
		$cache_provider_icons = $this->cache_provider_icons;
		$vars                 = compact( 'page_handler', 'urlmanager', 'request', 'cache_registry', 'providers',
			'default_provider', 'cache_provider_icons'
		);

		$this->locator->render( 'admin.contents.options.cache.index', $vars );
	}

	/**
	 * Live cache statistics dashboard.
	 *
	 * Pulls stats from the active adapter via the smliser_cache() singleton
	 * so no second adapter instance is created (which would open a second
	 * connection on network-backed adapters such as Memcached or Redis).
	 */
	private function cache_stats( Request $request ) : void {
		$cache                = $this->cache;
		$stats                = $cache->get_stats();
		$adapter_id           = $cache->get_id();
		$adapter_name         = $cache->get_name();
		$is_supported         = $cache->is_supported();
		$page_handler         = $this;
		$urlmanager           = $this->urlmanager;
		$cache_provider_icons = $this->cache_provider_icons;
		$vars                 = compact( 'request', 'cache', 'stats', 'adapter_id', 'adapter_name',
			'is_supported', 'page_handler', 'urlmanager', 'cache_provider_icons'
		);
		$this->locator->render( 'admin.contents.options.cache.stats', $vars );
	}

	/**
	 * Settings page for an individual cache adapter.
	 */
	private function cache_adapter_settings( Request $request ) : void {
		$adapter_key = $request->get( 'adapter' );
		$collection  = CacheAdapterRegistry::instance();
		$adapter     = $collection->get_adapter( $adapter_key );

		$adapter_name = $adapter?->get_name() ?? '';
		$adapter_id   = $adapter?->get_id() ?? '';
		$schema       = $adapter?->get_settings_schema() ?? [];
		$is_default   = CacheAdapterRegistry::get_default_adapter_id() === $adapter_id;

		// Pre-populate each field with persisted value.
		$saved_settings = [];
		foreach ( $schema as $key => $_ ) {
			$saved_settings[ $key ] = CacheAdapterRegistry::get_option( $adapter_id, $key );
		}

		$page_handler = $this;
		$urlmanager   = $this->urlmanager;
		$settings     = $this->settings;
		$vars         = compact( 'request', 'adapter', 'adapter_name', 'adapter_key', 'schema',
			'is_default', 'adapter_id', 'saved_settings', 'page_handler', 'urlmanager', 'settings' );
		$this->locator->render( 'admin.contents.options.cache.form', $vars );
	}

	/*
	|--------
	| FIELDS
	|--------
	*/

	/**
	 * Global email settings fields.
	 *
	 * These are provider-agnostic settings that apply regardless of
	 * which provider is active — default sender identity, fallback
	 * behaviour, and provider selection.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function email_settings_fields() : array {
		return [
			[
				'label' => smliser__( 'Default Email Provider' ),
				'help'  => smliser__( 'The email provider used for all outgoing system emails. Configure individual providers using the cards below.' ),
				'input' => [
					'type'    => 'select',
					'name'    => EmailProvidersRegistry::DEFAULT_PROVIDER_KEY,
					'value'   => EmailProvidersRegistry::get_default_provider_id() ?? '',
					'class'   => 'smliser-form-label-row smliser-auto-select2',
					'options' => array_map(
						static fn( string $p ) => $p::get_name(),
						$this->email_providers_registry->all()
					),
				],
			],

			[
				'label' => smliser__( 'Default From Name' ),
				'help'  => smliser__( 'Sender name used in outgoing emails when the active provider does not have a From Name configured.' ),
				'input' => [
					'type'  => 'text',
					'name'  => EmailProvidersRegistry::DEFAULT_SENDER_NAME_KEY,
					'value' => $this->email_providers_registry->get_default_sender_name(),
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
					],
				],
			],

			[
				'label' => smliser__( 'Default From Address' ),
				'help'  => smliser__( 'Sender email address used in outgoing emails when the active provider does not have a From Email configured.' ),
				'input' => [
					'type'  => 'text',
					'name'  => EmailProvidersRegistry::DEFAULT_SENDER_EMAIL_KEY,
					'value' => $this->email_providers_registry->get_default_sender_email(),
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
					],
				],
			],
			[
				'label' => smliser__( 'Default Reply-To Address' ),
				'help'  => smliser__( 'Replies are sent here. Leave blank to use the sender address.' ),
				'input' => [
					'type'  => 'email',
					'name'  => EmailProvidersRegistry::DEFAULT_REPLY_TO_KEY,
					'value' => $this->email_providers_registry->get_default_reply_to(),
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
					],
				],
			],
		];
	}

	/**
	 * The general settings, in sections: what each section is about and its
	 * fields. The "site" section also shows the favicon and logo fields.
	 *
	 * @return array<string, array{title: string, description: string, icon: string, fields: array<int, array<string, mixed>>}>
	 */
	public function general_settings_sections() : array {
		$settings = $this->settings;
		$now      = new DateTimeImmutable( 'now', smliser_display_timezone() );

		return [
			'site' => [
				'title'       => smliser__( 'Site' ),
				'description' => smliser__( 'How this repository is named and presented.' ),
				'icon'        => 'ti ti-world',
				'fields'      => [
					$this->text_field(
						smliser__( 'Repository Name' ),
						smliser__( 'Public name of this license repository. This may appear in system emails, API responses, and administrative interfaces.' ),
						Settings::REPOSITORY_NAME,
						$settings->get( Settings::REPOSITORY_NAME, SMLISER_APP_NAME )
					),
					...$this->site_language_fields(),
					[
						'label' => smliser__( 'Environment Mode' ),
						'help'  => smliser__( 'Defines whether this repository operates in production, staging, or development mode.' ),
						'input' => [
							'type'    => 'select',
							'name'    => Settings::ENVIRONMENT_MODE,
							'value'   => $settings->get( Settings::ENVIRONMENT_MODE, 'production' ),
							'options' => [
								'production'  => smliser__( 'Production' ),
								'staging'     => smliser__( 'Staging' ),
								'development' => smliser__( 'Development' ),
							],
						],
					],
				],
			],
			'datetime' => [
				'title'       => smliser__( 'Date and time' ),
				'description' => smliser__( 'Dates are stored in UTC and shown in this timezone and format across the dashboards, emails and the command line.' ),
				'icon'        => 'ti ti-clock',
				'fields'      => [
					[
						'label' => smliser__( 'Timezone' ),
						'help'  => smliser__( 'The timezone dates and times are shown in.' ),
						'input' => [
							'type'    => 'select',
							'name'    => Settings::TIMEZONE,
							// Searchable: about 400 timezones (core.js initAutoSelect2).
							'class'   => 'smliser-form-label-row smliser-auto-select2',
							'value'   => smliser_display_timezone()->getName(),
							'options' => DateTimeDisplay::timezone_options(),
						],
					],
					$this->datetime_format_field(
						smliser__( 'Date format' ),
						smliser__( 'How dates are written. Pick one, or write your own with PHP date() characters.' ),
						Settings::DATE_FORMAT,
						smliser_locale_date_format()[0],
						DateTimeDisplay::DATE_FORMATS,
						$now
					),
					$this->datetime_format_field(
						smliser__( 'Time format' ),
						smliser__( 'How times are written. Pick one, or write your own with PHP date() characters.' ),
						Settings::TIME_FORMAT,
						smliser_locale_date_format()[1],
						DateTimeDisplay::TIME_FORMATS,
						$now
					),
				],
			],
			'contacts' => [
				'title'       => smliser__( 'Contact emails' ),
				'description' => smliser__( 'Where notifications go, and the address customers see.' ),
				'icon'        => 'ti ti-mail',
				'fields'      => [
					$this->text_field(
						smliser__( 'Administration Email' ),
						smliser__( 'Primary email address for receiving system notifications, error reports, and administrative alerts.' ),
						Settings::ADMIN_EMAIL,
						$settings->get( Settings::ADMIN_EMAIL, '' )
					),
					$this->text_field(
						smliser__( 'Hosting Email' ),
						smliser__( 'Designated contact email for server, infrastructure, or application hosting-related issues and notifications.' ),
						Settings::HOSTING_EMAIL,
						$settings->get( Settings::HOSTING_EMAIL, '' )
					),
					$this->text_field(
						smliser__( 'Support Email' ),
						smliser__( 'Customer-facing support email address used in license communications and support responses.' ),
						Settings::SUPPORT_EMAIL,
						$settings->get( Settings::SUPPORT_EMAIL, '' )
					),
				],
			],
			'licenses' => [
				'title'       => smliser__( 'License defaults' ),
				'description' => smliser__( 'Used when a license is created without its own values.' ),
				'icon'        => 'ti ti-license',
				'fields'      => [
					$this->text_field(
						smliser__( 'License Key Prefix' ),
						smliser__( 'Prefix automatically added to generated license keys (e.g., SMLISER-XXXX-XXXX). Helps identify the issuing system.' ),
						Settings::LICENSE_KEY_PREFIX,
						$settings->get( Settings::LICENSE_KEY_PREFIX, 'SMLISER' )
					),
					$this->number_field(
						smliser__( 'Default License Duration (Days)' ),
						smliser__( 'Default number of days a newly generated license remains valid when no expiration date is specified.' ),
						Settings::DEFAULT_LICENSE_DURATION,
						$settings->get( Settings::DEFAULT_LICENSE_DURATION, 365 ),
						1
					),
					$this->number_field(
						smliser__( 'Default License Activation Limit' ),
						smliser__( 'Default number of activations allowed per license key.' ),
						Settings::DEFAULT_ACTIVATION_LIMIT,
						$settings->get( Settings::DEFAULT_ACTIVATION_LIMIT, 1 ),
						1
					),
				],
			],
			'limits' => [
				'title'       => smliser__( 'API and retention' ),
				'description' => smliser__( 'Request limits, and how long logs and receipts are kept.' ),
				'icon'        => 'ti ti-database-cog',
				'fields'      => [
					$this->number_field(
						smliser__( 'API Rate Limit (Per Minute)' ),
						smliser__( 'Maximum number of API requests allowed per client within a one-minute window.' ),
						Settings::API_RATE_LIMIT,
						$settings->get( Settings::API_RATE_LIMIT, 60 ),
						1
					),
					$this->number_field(
						smliser__( 'Log Retention (Days)' ),
						smliser__( 'Number of days system logs are retained before automatic cleanup.' ),
						Settings::LOG_RETENTION_DAYS,
						$settings->get( Settings::LOG_RETENTION_DAYS, 30 ),
						1
					),
					$this->number_field(
						smliser__( 'Receipt Retention (Days)' ),
						smliser__( 'Days a payment receipt is kept after its purchase request is approved or rejected. The receipt file is then deleted; the request stays as a record. 0 keeps receipts forever.' ),
						Settings::RECEIPT_RETENTION_DAYS,
						$settings->get( Settings::RECEIPT_RETENTION_DAYS, 90 ),
						0
					),
				],
			],
			'reviews' => [
				'title'       => smliser__( 'Reviews and ratings' ),
				'description' => smliser__( 'How people rate and review the apps hosted here.' ),
				'icon'        => 'ti ti-star',
				'fields'      => [
					$this->checkbox_field(
						smliser__( 'Allow Guest Reviews' ),
						smliser__( 'Let visitors without an account rate and review apps. Guests give their name and email address; only a keyed hash of the address is stored, and each address can review an app once.' ),
						Settings::ALLOW_GUEST_REVIEWS,
						$settings->get( Settings::ALLOW_GUEST_REVIEWS, '0' )
					),
					$this->checkbox_field(
						smliser__( 'Moderate Reviews' ),
						smliser__( 'Hold new and changed reviews until an administrator approves them. Only approved reviews are shown publicly and counted in an app\'s rating.' ),
						Settings::REVIEW_MODERATION,
						$settings->get( Settings::REVIEW_MODERATION, '0' )
					),
				],
			],
			'accounts' => [
				'title'       => smliser__( 'Accounts and checkout' ),
				'description' => smliser__( 'Who can create accounts and buy licenses on this site.' ),
				'icon'        => 'ti ti-users',
				'fields'      => [
					$this->checkbox_field(
						smliser__( 'Disable Account Registration' ),
						smliser__( 'Prevent visitors from creating new accounts. The sign-up page redirects to sign-in and no new accounts can be created.' ),
						Settings::DISABLE_REGISTRATION,
						$settings->get( Settings::DISABLE_REGISTRATION, '0' )
					),
					$this->checkbox_field(
						smliser__( 'Disable Guest Checkout' ),
						smliser__( 'Require buyers to sign in before purchasing a license. Guests without an account cannot start a checkout.' ),
						Settings::DISABLE_GUEST_CHECKOUT,
						$settings->get( Settings::DISABLE_GUEST_CHECKOUT, '0' )
					),
				],
			],
			'legal' => [
				'title'       => smliser__( 'Legal pages' ),
				'description' => smliser__( 'Linked from sign-up, checkout and the public pages.' ),
				'icon'        => 'ti ti-file-certificate',
				'fields'      => [
					$this->text_field(
						smliser__( 'Terms URL' ),
						smliser__( 'Full URL to your Terms of Service or license agreement page.' ),
						Settings::TERMS_URL,
						$settings->get( Settings::TERMS_URL, '' )
					),
					$this->text_field(
						smliser__( 'Privacy Policy URL' ),
						smliser__( 'Full URL to your privacy policy page.' ),
						Settings::PRIVACY_POLICY_URL,
						$settings->get( Settings::PRIVACY_POLICY_URL, '' )
					),
				],
			],
		];
	}

	/**
	 * Every general settings field, in section order.
	 *
	 * Every field is saved by SettingsController::save_general_settings()
	 * under its input name. The site favicon is not one of them: it is an
	 * upload, see favicon_field().
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function general_settings_fields() : array {
		return array_merge( ...array_values( array_column( $this->general_settings_sections(), 'fields' ) ) );
	}

	/**
	 * A date or time format field: its presets, each shown as it writes now,
	 * and a custom format. Rendered by the
	 * admin.contents.options.datetime-format-field template; the format
	 * itself is posted as the text input named $name, so the presets only
	 * fill it in.
	 *
	 * @param string            $label   Field label.
	 * @param string            $help    Field help.
	 * @param string            $name    Setting key.
	 * @param string            $value   Saved format.
	 * @param list<string>      $presets Formats to pick from.
	 * @param DateTimeImmutable $now     Moment the presets are shown at.
	 * @return array{
	 *     label: string,
	 *     help: string,
	 *     template: string,
	 *     input: array{type: string, name: string, value: string},
	 *     presets: array<string, string>,
	 *     is_custom: bool,
	 *     max_length: int,
	 *     preview: string
	 * }
	 */
	private function datetime_format_field( string $label, string $help, string $name, string $value, array $presets, DateTimeImmutable $now ) : array {
		$examples = [];

		foreach ( $presets as $format ) {
			$examples[ $format ] = $now->format( $format );
		}

		return [
			'label'      => $label,
			'help'       => $help,
			'template'   => 'admin.contents.options.datetime-format-field',
			'input'      => [
				'type'  => 'text',
				'name'  => $name,
				'value' => $value,
			],
			'presets'    => $examples,
			'is_custom'  => ! in_array( $value, $presets, true ),
			'max_length' => DateTimeDisplay::MAX_FORMAT_LENGTH,
			'preview'    => $now->format( $value ),
		];
	}

	/**
	 * The site favicon field, rendered by the
	 * admin.contents.options.site-image-field template and saved by
	 * SettingsController::save_general_settings() through SiteFavicon.
	 *
	 * @return array<string, mixed> See the template for the keys.
	 */
	public function favicon_field() : array {
		return $this->site_image_field( $this->favicon, [
			'kind'         => 'favicon',
			'label'        => smliser__( 'Site Favicon' ),
			'help'         => sprintf(
				/* translators: 1: largest file size in kilobytes, 2: smallest size, 3: largest size (in pixels). */
				smliser__( 'Icon shown in browser tabs and bookmarks for the admin dashboard, the client dashboard and public pages. Upload a square PNG or ICO file of %1$d KB or less, between %2$d and %3$d pixels per side.' ),
				SiteFavicon::MAX_BYTES / 1024,
				SiteFavicon::MIN_SIDE,
				SiteFavicon::MAX_SIDE
			),
			'url'          => $this->favicon->url()->url(),
			'default_url'  => $this->favicon->default_url()->url(),
			'response_key' => 'favicon_url',
			'upload_label' => smliser__( 'Upload Favicon' ),
			'reset_label'  => smliser__( 'Use Default Favicon' ),
			'reset_icon'   => 'ti-restore',
			'empty_label'  => smliser__( 'No favicon' ),
			'messages'     => [
				'chosen' => smliser__( 'Save to use this favicon.' ),
				'reset'  => smliser__( 'Save to use the default favicon.' ),
				'type'   => smliser__( 'Please choose a PNG or ICO file.' ),
				/* translators: %d: largest file size, in kilobytes. */
				'size'   => sprintf( smliser__( 'The favicon must be %d KB or smaller.' ), SiteFavicon::MAX_BYTES / 1024 ),
			],
		] );
	}

	/**
	 * The site logo field, rendered like the favicon field and saved through SiteLogo.
	 *
	 * @return array<string, mixed> See the admin.contents.options.site-image-field template.
	 */
	public function logo_field() : array {
		return $this->site_image_field( $this->logo, [
			'kind'         => 'logo',
			'label'        => smliser__( 'Site Logo' ),
			'help'         => sprintf(
				/* translators: 1: largest file size in kilobytes, 2: smallest size, 3: largest size (in pixels). */
				smliser__( 'Image that stands for this site outside its own pages, such as in authenticator apps beside its sign-in codes. Without a logo, those apps choose their own picture. Upload a PNG or JPEG file of %1$d KB or less, between %2$d and %3$d pixels per side; a square image works best.' ),
				SiteLogo::MAX_BYTES / 1024,
				SiteLogo::MIN_SIDE,
				SiteLogo::MAX_SIDE
			),
			'url'          => $this->logo->url()?->url() ?? '',
			'default_url'  => '',
			'response_key' => 'logo_url',
			'upload_label' => smliser__( 'Upload Logo' ),
			'reset_label'  => smliser__( 'Remove Logo' ),
			'reset_icon'   => 'ti-trash',
			'empty_label'  => smliser__( 'No logo' ),
			'messages'     => [
				'chosen' => smliser__( 'Save to use this logo.' ),
				'reset'  => smliser__( 'Save to remove the logo.' ),
				'type'   => smliser__( 'Please choose a PNG or JPEG file.' ),
				/* translators: %d: largest file size, in kilobytes. */
				'size'   => sprintf( smliser__( 'The logo must be %d KB or smaller.' ), SiteLogo::MAX_BYTES / 1024 ),
			],
		] );
	}

	/**
	 * The parts of a site image field that come from the image itself.
	 *
	 * @param SiteImage            $image The image.
	 * @param array<string, mixed> $text  Labels, URLs and messages of this field.
	 * @return array<string, mixed>
	 */
	private function site_image_field( SiteImage $image, array $text ) : array {
		return $text + [
			'upload_name' => $image->upload_field(),
			'remove_name' => $image->remove_field(),
			'is_custom'   => $image->is_custom(),
			'accept'      => $image->accept(),
			'types'       => array_keys( $image->types() ),
			'extensions'  => array_values( array_unique( $image->types() ) ),
			'max_bytes'   => $image->max_bytes(),
		];
	}

	/**
	 * A single-line text field (browser autocomplete and spellcheck off).
	 *
	 * @param string $label Translated label.
	 * @param string $help  Translated help text.
	 * @param string $name  Input name: the setting key.
	 * @param mixed  $value Current value.
	 * @return array<string, mixed>
	 */
	private function text_field( string $label, string $help, string $name, mixed $value ) : array {
		return [
			'label' => $label,
			'help'  => $help,
			'input' => [
				'type'  => 'text',
				'name'  => $name,
				'value' => $value,
				'attr'  => [
					'autocomplete' => 'off',
					'spellcheck'   => 'off',
				],
			],
		];
	}

	/**
	 * A boolean field, shown as a toggle switch.
	 *
	 * An unchecked box posts nothing, so SettingsController::save_general_settings()
	 * saves "0" for a checkbox field the request does not carry.
	 *
	 * @param string $label Translated label.
	 * @param string $help  Translated help text.
	 * @param string $name  Input name: the setting key.
	 * @param mixed  $value Current value; truthy when on.
	 * @return array<string, mixed>
	 */
	private function checkbox_field( string $label, string $help, string $name, mixed $value ) : array {
		return [
			'label' => $label,
			'help'  => $help,
			'input' => [
				'type'  => 'checkbox',
				'name'  => $name,
				'value' => in_array( (string) $value, [ '1', 'true', 'yes', 'on' ], true ) ? 1 : 0,
			],
		];
	}

	/**
	 * A number field with a lower bound.
	 *
	 * @param string $label Translated label.
	 * @param string $help  Translated help text.
	 * @param string $name  Input name: the setting key.
	 * @param mixed  $value Current value.
	 * @param int    $min   Smallest value allowed.
	 * @return array<string, mixed>
	 */
	private function number_field( string $label, string $help, string $name, mixed $value, int $min ) : array {
		return [
			'label' => $label,
			'help'  => $help,
			'input' => [
				'type'  => 'number',
				'name'  => $name,
				'value' => $value,
				'attr'  => [ 'min' => $min ],
			],
		];
	}

	/**
	 * The site language field.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function site_language_fields() : array {
		return [
			[
				'label' => smliser__( 'Site Language' ),
				'help'  => smliser__( 'Language of the admin and client dashboards, emails and public pages. Users can still choose their own language in their preferences. "Automatic" follows each visitor\'s browser language when a translation is installed.' ),
				'input' => [
					'type'    => 'select',
					'name'    => Settings::SITE_LOCALE,
					'value'   => $this->settings->get( Settings::SITE_LOCALE, '' ),
					'options' => [ '' => smliser__( 'Automatic (browser language)' ) ] + I18n::language_options(),
				],
			],
		];
	}

	/**
	 * Get routing settings form fields.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_routing_fields() : array {
		return [
			[
				'label' => smliser__( 'Admin URL Prefix' ),
				'help'  => smliser__( 'The URL segment that appears before the admin url. For example: https://example.com/smliser-admin/' ),
				'input' => [
					'type'  => 'text',
					'name'  => URLManagerInterface::ADMIN_URL_PREFIX_KEY,
					'value' => $this->urlmanager->admin_url_prefix(),
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
					],
				],
			],
			[
				'label' => smliser__( 'Client Dashboard URL Prefix' ),
				'help'  => smliser__( 'The URL segment that appears before the client dashboard page. For example: https://example.com/dashboard/' ),
				'input' => [
					'type'  => 'text',
					'name'  => URLManagerInterface::CLIENT_DASHBOARD_URL_PREFIX_KEY,
					'value' => $this->urlmanager->client_dashboard_url_prefix(),
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
					],
				],
			],
			[
				'label' => smliser__( 'Repository URL Prefix' ),
				'help'  => smliser__( 'The URL segment that appears before repository pages. For example: https://example.com/repository/' ),
				'input' => [
					'type'  => 'text',
					'name'  => URLManagerInterface::REPOSITORY_URL_PREFIX_KEY,
					'value' => $this->urlmanager->repository_url_prefix(),
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
					],
				],
			],

			[
				'label' => smliser__( 'Downloads URL Prefix' ),
				'help'  => smliser__( 'The URL segment that appears before download pages. For example: https://example.com/downloads/' ),
				'input' => [
					'type'  => 'text',
					'name'  => URLManagerInterface::DOWNLOADS_URL_PREFIX_KEY,
					'value' => $this->urlmanager->downloads_url_prefix(),
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off',
					],
				],
			],
			[
				'label' => smliser__( 'Authentication URL prefix' ),
				'help'  => smliser__( 'The URL segment the appears before authentication pages. For example https://example.com/auth' ),
				'input' => [
					'type'  => 'text',
					'name'  => URLManagerInterface::LOGIN_URL_PREFIX_KEY,
					'value' => $this->urlmanager->login_url_prefix(),
					'attr'  => [
						'autocomplete' => 'off',
						'spellcheck'   => 'off'
					]
				]
			]
		];
	}

	/*
	|------
	| MENU
	|------
	*/

	/**
	 * Get menu args.
	 *
	 * @return array<string, mixed>
	 */
	public function get_menu_args( Request $request ) : array {
		$tab     = $request->get( 'tab' ) ?? $request->route_param( 'tab' );
		$section = $request->get( 'section' );

		$title = match ( true ) {
			'routes' === $tab                            => smliser__( 'Page Routing' ),
			'monetization' === $tab                      => smliser__( 'Monetization Providers' ),
			'email' === $tab && 'templates' === $section => smliser__( 'Email Templates' ),
			'email' === $tab                             => smliser__( 'Email Providers' ),
			'cache' === $tab && 'stats' === $section     => smliser__( 'Cache Statistics' ),
			'cache' === $tab                             => smliser__( 'Cache Adapters' ),
			default                                      => smliser__( 'General Settings' ),
		};

		// The sidebar lists the settings pages; the header only switches
		// between the sections of the current one.
		$actions = match ( $tab ) {
			'email' => [
				[
					'title'  => smliser__( 'Email Providers' ),
					'label'  => smliser__( 'Email Providers' ),
					'url'    => $this->urlmanager->admin_options_url( 'email' ),
					'icon'   => 'ti ti-mail',
					'active' => 'templates' !== $section,
				],
				[
					'title'  => smliser__( 'Email Templates' ),
					'label'  => smliser__( 'Email Templates' ),
					'url'    => $this->urlmanager->admin_options_url( 'email' )->add_query_param( 'section', 'templates' ),
					'icon'   => 'ti ti-template',
					'active' => 'templates' === $section,
				],
			],
			'cache' => [
				[
					'title'  => smliser__( 'Cache Adapters' ),
					'label'  => smliser__( 'Cache Adapters' ),
					'url'    => $this->urlmanager->admin_options_url( 'cache' ),
					'icon'   => 'ti ti-database-search',
					'active' => 'stats' !== $section,
				],
				[
					'title'  => smliser__( 'Cache Statistics' ),
					'label'  => smliser__( 'Cache Statistics' ),
					'url'    => $this->urlmanager->admin_options_url( 'cache' )->add_query_param( 'section', 'stats' ),
					'icon'   => 'ti ti-chart-bar',
					'active' => 'stats' === $section,
				],
			],
			default => [],
		};

		return [
			'breadcrumbs' => [
				[
					'label' => smliser__( 'Settings' ),
					'url'   => $this->urlmanager->admin_options_url(),
					'icon'  => 'ti ti-home',
				],
				[
					'label' => $title,
				],
			],
			'actions' => $actions,
		];
	}

	/*
	|---------------------------
	| INTERFACE IMPLEMENTATION
	|---------------------------
	*/

	public function index_page_handler() : callable {
		return [$this, 'general_settings'];
	}

	/**
	 * @inheritdoc
	 */
	public function get_submenu() : array {
		return [
			[
				'title'      => smliser__( 'Monetization' ),
				'slug'       => 'monetization',
				'callback'   => [$this, 'monetization_options'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Email' ),
				'slug'       => 'email',
				'callback'   => [$this, 'email_options'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Cache' ),
				'slug'       => 'cache',
				'callback'   => [$this, 'cache_options'],
				'visibility' => true,
			],
			[
				'title'      => smliser__( 'Routes' ),
				'slug'       => 'routes',
				'callback'   => [$this, 'routes_setting'],
				'visibility' => true,
			]
		];
	}
	
	public function get_menu_key() : string {
		return 'settings';
	}

	public function get_menu_data() : array {
		return [
			'title'      => smliser__( 'Settings' ),
			'index_title' => smliser__( 'General' ),
			'slug'       => 'settings',
			'handler'    => $this,
			'icon'       => 'ti ti-settings',
			'visibility' => true
		];
	}
}
