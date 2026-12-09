# Monetization

How Smart License Server sells licenses, and how an extension adds a way to
sell them. The server never collects money and never keeps orders or
subscriptions: a **provider** sells, and the server issues and manages the
**license** the buyer gets.

- [The model](#the-model)
- [Built-in providers](#built-in-providers)
- [Who manages what](#who-manages-what)
- [Writing a provider](#writing-a-provider)
  - [The provider contract](#the-provider-contract)
  - [Hosted checkout](#hosted-checkout-checkoutproviderinterface)
  - [Webhooks and sale events](#webhooks-and-sale-events-webhookproviderinterface)
  - [What the core does with a sale](#what-the-core-does-with-a-sale)
  - [Listening to sales](#listening-to-sales)
  - [Channels](#channels)
- [Other ways to issue licenses](#other-ways-to-issue-licenses)
- [Reference](#reference)

## The model

| Thing | What it is | Class |
|---|---|---|
| Monetization | An app's selling switch: on or off, plus its tiers. Turning it off stops new sales; licenses already sold keep working. | `Monetization\Monetization` |
| Pricing tier | What a buyer gets: term (days, months, years or lifetime), sites per license, features. Each tier is sold by **one** provider, which keeps its own data on the tier (a price, a product ID...). | `Monetization\PricingTier` |
| Provider | How a tier is sold. Registered in `MonetizationRegistry`. | `Monetization\Providers\MonetizationProviderInterface` |
| License | What the buyer gets: a key, the app, the tier's terms copied onto it, and where it came from (provider ID + the provider's sale reference). | `Monetization\License` |
| Licensing API | The only way licenses are issued and changed: issue, extend, set status, change terms, free a site. | `Monetization\LicensingService` |

A provider ID and a sale reference identify **one** license. Issuing again
with the same pair returns the license already issued, so a repeated
notification never issues twice.

## Built-in providers

| ID | Name | How it sells |
|---|---|---|
| `local` | Manual payment | A purchase page (`/purchase/<tier ID>`) shows the price and payment instructions; the buyer uploads a receipt; an admin approves the purchase request and the license is issued. |
| `remote` | Remote store | A store you run elsewhere (WooCommerce, a custom shop) sells, then calls the [REST Licensing API](#other-ways-to-issue-licenses) with a service account. Each service account is a [channel](#channels). |

Every other provider (Stripe, Paddle, Paystack, ...) comes from an extension.

## Who manages what

Provider-wide settings (API keys, webhook secrets) belong to the platform:
only the system administrator edits them, in **Admin → Settings →
Monetization**. Keys never reach app owners.

App owners sell their own apps through the providers the platform set up:

| Where | Who | Can |
|---|---|---|
| Client dashboard → Apps → Monetization | The app's owner, or an organization member whose role allows it | Add, edit and delete tiers (`monetization.pricing.*`), choose each tier's provider, start and stop selling (`monetization.change_status`). |
| Client dashboard → App licenses | Same | Issue a license by hand, edit, suspend, revoke, delete it, free a site (`monetization.license.*`). |
| Admin dashboard | System administrator, platform roles | Everything, for every app. |

A License Manager prices apps and issues, edits and revokes licenses, but
cannot turn selling on or off or delete licenses. Viewers and Analysts only
look. The full matrix is in `src/Security/Permission/DefaultRoles.php`.

## Writing a provider

A provider is a class in an [extension](extensions.md), registered when the
extension boots:

```php
public function boot( Container $container ) : void {
    MonetizationRegistry::instance()->add( AcmePayProvider::class );
}
```

The container builds it, so its constructor can ask for any service (for
example `SalesUrls`, `URLManager`, `Guard`). A complete, working example is
[`sample-extensions/example-pay`](../sample-extensions/example-pay).

### The provider contract

`MonetizationProviderInterface` (required):

| Method | Purpose |
|---|---|
| `static get_id() : string` | A unique slug, e.g. `acme-pay`. Lowercase letters, digits and hyphens: it appears in URLs. |
| `static get_name() : string` | The name admins and owners see. |
| `get_settings_schema() : array` | Provider-wide settings (API keys, webhook secret), edited by the admin. Field shape: `type`, `label`, `default`, `description`, `required`. |
| `set_settings( array $settings )` | Receives the saved settings before every use. |
| `get_tier_schema( HostedAppsInterface $app ) : array` | Fields this provider keeps on a tier (a price, a product ID), edited with the tier. Same shape; a `select` also has `options` (value ⇒ label). |
| `prepare_tier_data( array $input, HostedAppsInterface $app ) : array\|Exception` | Validate and normalize those fields. Return an `Exception` with `status` 400 and `field_id` (the field key) to point at the field. |
| `get_channel( array $data ) : string` | The [channel](#channels) a tier with this data sells through; `''` for none. |
| `get_offer( PricingTier $tier ) : array` | What buyers see: `['price' => '$49 / year', 'checkout_url' => '...']`. Only this is public, never the tier's provider data. |

Field types the dashboards render: `text`, `number`, `url`, `email`,
`textarea`, `select`, `checkbox`.

On top of it, two optional contracts give the provider a full sales flow
without writing routes of its own.

### Hosted checkout (`CheckoutProviderInterface`)

```php
public function create_checkout( CheckoutRequest $request ) : CheckoutSession|Exception;
```

The core serves a "buy" URL per tier: `GET /checkout/<tier ID>`. Return it
from `get_offer()`:

```php
public function get_offer( PricingTier $tier ) : array {
    return [
        'price'        => (string) ( $tier->get_provider_data()['price'] ?? '' ),
        'checkout_url' => $this->urls->checkout_url( $tier )->url(), // SalesUrls
    ];
}
```

When a buyer follows it, the core checks the tier is active and its app is
on sale and active (otherwise the buyer sees why), then calls
`create_checkout()` with a `CheckoutRequest`:

| Property | |
|---|---|
| `tier`, `app` | What is bought. |
| `provider_id` | The tier's full provider ID. Report the sale with it. |
| `licensee_email`, `licensee_name` | The signed-in buyer; empty for a guest (your checkout asks). |
| `success_url`, `cancel_url` | Where to send the buyer back (their licenses page; the app's page). |

Create the payment on your platform, passing the tier ID and provider ID
along (as metadata), and return `new CheckoutSession( $payment_page_url )`.
The buyer is redirected there (303). Return an `Exception` when the platform
fails; the buyer sees "The checkout could not be started" and the error is
logged.

The checkout issues nothing. The license is issued when your webhook reports
the payment.

### Webhooks and sale events (`WebhookProviderInterface`)

```php
public function handle_webhook( Request $request ) : array|Exception; // list<SaleEvent>
```

The core receives your platform's webhooks at one fixed URL per provider:

```
POST /smliser/v1/monetization/webhooks/<provider ID>
```

`SalesUrls::webhook_url( 'acme-pay' )` builds it; show it on your settings
page so the admin can paste it into the platform.

The route is public. **Your provider authenticates the request**: verify the
platform's signature over the raw body (`$request->getContent()`) with the
secret from your settings, using `hash_equals()`. Return an `Exception` with
status 401 when it does not match, 400 when the body cannot be read.

Then translate the notification into zero or more `SaleEvent`s:

| Event | Build it with | The core |
|---|---|---|
| A payment for a new sale | `SaleEvent::purchased( $provider_id, $reference, $tier_id, $email, $name, $event_id )` | Issues a license from the tier, to that email. |
| A subscription renewed | `SaleEvent::renewed( $provider_id, $reference, $ends_at, $event_id )` | Moves the license's end to `$ends_at`, or, when `null`, one term of its tier past the later of now and its current end. |
| A refund or chargeback | `SaleEvent::refunded( $provider_id, $reference, $event_id )` | Revokes the license (it stops working everywhere, for good). |
| A subscription cancelled | `SaleEvent::cancelled( $provider_id, $reference, $event_id )` | Records that it will not renew; the license runs to its end. |

- `$provider_id` is yours, with the channel if you use one (it must match
  the tier's provider ID). Events naming another provider are refused.
- `$reference` identifies the **sale** for its whole life: an order or
  subscription ID, not a payment ID. Renewals, refunds and cancellations
  find the license by it.
- `$event_id` is the platform's stable ID for the notification. Pass it: the
  core retains applied event IDs on the license, so a repeated notification
  is skipped. Without an event ID, the core cannot deduplicate that event.
- Notifications you do not care about: return `[]`.

What the platform gets back:

| Status | When | Platform should |
|---|---|---|
| 200 | Every event applied, or failed in a way a retry cannot fix (unknown tier, unknown sale; listed in `errors` and logged) | Stop. |
| 400 / 401 | Your provider rejected the request | Fix the configuration. |
| 404 | No such provider, or it does not implement `WebhookProviderInterface` | Fix the URL. |
| 503 | An event failed in a way a retry may fix (the database) | Deliver it again. |

```json
{ "success": true, "processed": [ { "reference": "ord_1", "type": "purchased", "outcome": "issued", "license_id": 12 } ], "errors": [] }
```

### What the core does with a sale

`Monetization\Sales\SaleFulfillment::process( SaleEvent )` applies an event
through the Licensing API. You can call it yourself, for example from a
background job that polls a platform without webhooks:

```php
$result = $container->get( SaleFulfillment::class )->process(
    SaleEvent::renewed( 'acme-pay', $subscription_id, $new_end, $event_id )
);
// [ 'license' => License, 'outcome' => 'renewed' ] or an Exception with an HTTP "status".
```

Outcomes: `issued`, `renewed`, `revoked`, `cancelled`, or `unchanged` for a
repeated purchase or an event already applied.

### Listening to sales

Every change fires `Events\Monetization\SaleProcessed`, after the license is
saved (not for `unchanged`):

```php
EventDispatcher::instance()->listen( SaleProcessed::class, function ( SaleProcessed $event ) : void {
    // $event->sale (the SaleEvent), $event->license, $event->outcome (SaleProcessed::ISSUED, ...)
} );
```

Use it to email the buyer their key, notify the seller, or sync a CRM. Any
extension can listen, not only the provider's.

### Channels

One provider may sell through several separate sellers: the remote provider
sells through each store's service account. A tier's provider ID is then
`<provider>:<channel>` (`get_channel()` decides it from the tier's data),
and licenses issued from it carry that full ID, so each channel's sale
references are its own. Most providers have one seller and return `''`.

## Other ways to issue licenses

| Way | For |
|---|---|
| REST Licensing API: `GET /smliser/v1/licensing/tiers`, `POST /smliser/v1/licensing/licenses`, `GET`/`PATCH /smliser/v1/licensing/licenses/<id>` | A remote store with a service account (the `remote` provider). `external_ref` makes issuing idempotent. Browse `GET /smliser/v1?category=licensing` for the arguments. |
| `LicensingService` in PHP | An extension that issues outside a sale (a giveaway, a migration): `issue( $tier, $email, $name, $provider_id, $reference )`, `extend()`, `set_status()`, `update_contract()`, `free_site()`. |
| Dashboards | Admins, and app owners in the client dashboard, issue licenses by hand. |

## Reference

| Class | Purpose |
|---|---|
| `Monetization\Providers\MonetizationProviderInterface` | Required provider contract. |
| `Monetization\Providers\CheckoutProviderInterface` | Optional: hosted checkout. |
| `Monetization\Providers\WebhookProviderInterface` | Optional: webhooks. |
| `Monetization\Sales\SaleEvent` | A sale event: purchased, renewed, refunded, cancelled. |
| `Monetization\Sales\CheckoutRequest`, `CheckoutSession` | Checkout input and output. |
| `Monetization\Sales\SaleFulfillment` | Applies sale events to licenses. |
| `Monetization\Sales\SalesUrls` | `checkout_url( $tier )`, `webhook_url( $provider_id )`. |
| `Events\Monetization\SaleProcessed` | Fired after each license change. |
| `Monetization\MonetizationRegistry` | Registers providers; `parse_provider_id()`, `make_provider_id()`. |
| `Monetization\LicensingService` | The Licensing API. |
