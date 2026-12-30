# Advanced guides

Advanced technical guides for implemented extension and deployment capabilities.

```text
Payment providers   Write a custom on-site payment provider
Email providers     Write a custom email provider
Cache adapters      Write a custom cache adapter
Deployment          Production deployment considerations
Security hardening  Secure the installation
Performance         Performance and scaling
```

## Payment providers

A custom on-site payment provider is a class in an extension, registered when the extension boots:

```php
public function boot( Container $container ) : void {
    $container->get( MonetizationRegistry::class )->add( AcmePayProvider::class );
}
```

The container builds it, so its constructor can ask for services (`SalesUrls`, `HttpClient`, …). It never needs routes or controllers of its own: the server owns the checkout page, the purchase page, the confirmation endpoint, and the webhook URL.

### The contract

`Monetization\Providers\OnsiteProviderInterface`:

```php
// Identity and settings (MonetizationProviderInterface)
public static function get_id() : string;      // "acme-pay": lowercase letters, digits, hyphens
public static function get_name() : string;    // "Acme Pay"
public function get_settings_schema() : array; // API keys, edited by the system administrator
public function set_settings( array $settings ) : void;
public function get_offer_schema( HostedAppsInterface $app ) : array;  // per-tier fields, [] for none
public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception;

// How buyers and sellers see it
public function get_icon() : ?URL;              // an image URL, or null for the generic icon
public function get_description() : string;     // "Cards, bank transfer and mobile money"; "" for none

// Selling
public function is_ready() : bool;              // configured and able to take payments
public function get_currencies() : array;       // ISO codes it can charge; [] for any
public function supports_recurring() : bool;    // can it bill every term by itself?
public function start_payment( PaymentRequest $request ) : PaymentStep|Exception;
public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception;
```

| Method | What to do |
|---|---|
| `get_settings_schema()` | Describe the provider-wide settings. Each field: `type` (`text`, `password`, `number`, `url`, `email`, `textarea`, `select`, `checkbox`), `label`, `default`, `description`, `required`; a `select` also has `options`. A field can have `attr`, HTML attributes for the rendered input (for example `['multiple' => true]` on a `select`, whose value is then an array of the chosen options). A field can have `depends_on`, the key of a `checkbox` field in the same schema. |
| `set_settings()` | Receives the saved settings before every use. |
| `get_offer_schema()` / `prepare_offer_data()` | Fields the seller fills for each tier this provider sells. Validate and normalize them; on error return an `Exception` with `status` 400 and `field_id`. Return `[]` / `[]` when the provider needs nothing per tier. |
| `get_icon()` | The provider's icon, shown next to its name at checkout. Ship it in the extension's `assets/` folder and return `URLManager::extensions_url( '<slug>/icon.svg' )`. SVG or PNG, square, readable at 24px. `null` shows the generic payment icon. |
| `get_description()` | One short, translated line under the name. Return `""` for none. |
| `is_ready()` | `false` until configured. A provider that is not ready is not offered at checkout. |
| `get_currencies()` | The currencies the provider can charge. Checkout offers it only for the tier's prices in those currencies. |
| `supports_recurring()` | `true` if the provider can bill every term by itself. |
| `start_payment()` | Start paying and return the step: `redirect`, `widget`, or `review`. Pass `$request->checkout_id` to the platform as metadata. |
| `verify_payment()` | Ask the platform, server to server, about the payment. Return `paid`, `pending`, or `failed`. Report the amount and currency actually paid. `$hint` holds what the browser sent; use it only to find the payment, never as proof. |

Return an `Exception` (with an HTTP `status` in its data) when the provider cannot answer.

### Settings per app

Some settings belong to the seller, not the site or one tier. A provider asks for them once per app by implementing `AppSettingsProviderInterface`:

```php
public function get_app_settings_schema( HostedAppsInterface $app ) : array;
public function prepare_app_settings( array $input, HostedAppsInterface $app ) : array|Exception;
```

The admin and client monetization pages then show a settings form for the provider. Values are saved in the app's meta and passed to the provider as `PaymentRequest::$app_settings`. A provider has up to three levels of settings: site-wide, per app, and per tier.

### Widgets

For `PaymentStep::widget()`, the server loads `$script_url` on the checkout page and calls the handler the script registers under the provider's ID. Ship the script in the extension's `assets/` folder:

```js
window.smliserCheckout.register( 'acme-pay', ( config, checkout ) => {
    AcmeSdk.open( {
        ...config,
        onSuccess: ( result ) => checkout.verify( { transaction_id: result.id } ),
        onClose:   () => checkout.closed(),
    } );
} );
```

`checkout.verify( hint )` sends the hint to the server, which calls `verify_payment()`. `checkout.closed()` tells the buyer they can try again.

### Webhooks

`PaymentWebhookInterface` (optional) is for payment notifications:

```php
public function handle_webhook( Request $request ) : array|Exception; // list<PaymentEvent>
```

The server receives webhooks at `POST /smliser/v1/monetization/webhooks/<provider ID>`. Verify the request came from the platform, then turn it into events:

| Event | Server's action |
|---|---|
| `paid` | Confirm the purchase (all the guarantees apply). |
| `check` | Call `verify_payment()` for that purchase. |
| `failed` | Mark the purchase failed, unless already paid. |
| `renewed` | Extend the license by one term, or to `$paid_until`. |
| `refunded` | Revoke the license of that payment. |
| `cancelled` | The subscription will not renew; the license runs to its end. |

Return `[]` for notifications you don't need. `$event_id` is the platform's ID for the notification: an event already applied is skipped. Answer 200 when every event was applied, 503 when a retry could succeed.

### Stopping a subscription

`SubscriptionProviderInterface` (optional):

```php
public function cancel_subscription( string $subscription_reference ) : true|Exception;
```

With it, buyers can stop automatic renewal from **My licenses**.

## Complete examples

Two complete examples are in `official-extensions/`: `example-pay` (redirect) and `flutterwave` (widget, subscriptions, webhooks).

## Related guides

- [Extensions](../developers/extensions.md)
- [Settings — monetization](../settings/monetization.md)
- [Application owners — publishing](../application-owners/publishing.md)
