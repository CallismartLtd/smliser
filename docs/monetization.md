# Monetization

How Smart License Server sells licenses for the apps it hosts, and how to
add a new way of taking payment.

The server sells **licenses**. It never holds money: a **provider** takes
the payment and proves it, and the server turns that proof into a license
and keeps it up to date (renewals, refunds, cancellations).

- [Concepts](#concepts)
- [Pricing tiers](#pricing-tiers)
- [Providers](#providers)
- [How a sale happens](#how-a-sale-happens)
- [What the server guarantees](#what-the-server-guarantees)
- [Subscriptions and renewals](#subscriptions-and-renewals)
- [Free tiers and trials](#free-tiers-and-trials)
- [Reviewing purchases](#reviewing-purchases)
- [Who manages what](#who-manages-what)
- [Writing an on-site provider](#writing-an-on-site-provider)
- [Selling through a remote store](#selling-through-a-remote-store)
- [Listening to sales](#listening-to-sales)
- [Checkout endpoints (for themes)](#checkout-endpoints-for-themes)
- [The tier form](#the-tier-form)
- [Upgrading from 0.6.1 and earlier](#upgrading-from-061-and-earlier)
- [Reference](#reference)

## Concepts

| Term | Meaning |
|---|---|
| **Monetization** | An app's selling switch (on or off) and its pricing tiers. Turning it off stops new sales; licenses already sold keep working. |
| **Pricing tier** | One thing an app sells: the **license template** (term, sites, features, start date) and its **pricing** (free, or prices in one or more currencies). |
| **Offer** | A provider selling a tier. A tier has one offer per provider that sells it, holding that provider's settings for the tier (a plan ID, a store link). |
| **Provider** | Who takes the payment and has the final say on whether it happened. Two kinds: **on-site** and **remote**. |
| **Purchase** | One attempt by one buyer to buy one tier through one on-site provider: what was quoted, who is buying, and what happened. |
| **License** | What the buyer gets. Issued from the tier's template; it records the provider and the reference of the sale that created it. |

A tier is the bridge between the two halves of a sale:

```
            reads the price                         reads the template
 Provider  ─────────────────►  Pricing tier  ◄───────────────────────  Server
 (takes the payment)           (template + pricing)                     (issues the license)
```

A tier is not bound to one provider. Every provider with an offer on the
tier is listed on its checkout page, and the buyer chooses.

## Pricing tiers

| Field | Meaning |
|---|---|
| Name | What buyers see: "Pro", "Agency". |
| Term | How long a license lasts: a number of days, months or years, or lifetime. |
| Sites | How many sites one license activates on (or unlimited). |
| Features | Feature flags copied onto the license; the app reads them. |
| Start date | Optional. Licenses issued before this date start on it instead of when they are issued (a launch date, a pre-sale). Licenses issued after it start when issued. |
| Pricing | **Free**, or **paid** with a price list: one price per currency, e.g. `USD 49.00` and `NGN 75,000.00`. A paid tier with no price is not for sale. |
| Recurring | For a paid tier with a term: bill automatically every term where the provider supports it. See [subscriptions](#subscriptions-and-renewals). |
| Offers | The providers that sell this tier, each with its own fields. |
| Status | Active (for sale) or archived (no new sales; existing licenses keep working). |

Prices are stored in minor units (cents, kobo) with an ISO 4217 currency
code, so `USD 49.00` is `4900 USD`. When a checkout starts, the price the
buyer was shown is saved on the purchase. A later price change never changes
what that buyer owes.

The template is also saved on the purchase when checkout starts, so the
license matches what the buyer was shown, even if the tier is edited before
the payment is confirmed.

## Providers

A provider is whoever has the final say on whether a sale happened. It
reports facts: *this checkout was paid*, *this subscription renewed*, *this
payment was refunded*, *this subscription was cancelled*. The server decides
what each fact means for the license. A provider never creates or changes
licenses itself.

There are two kinds, by where the buyer pays.

| | **On-site** | **Remote** |
|---|---|---|
| Where the buyer pays | On this server's checkout page | In another system: a WooCommerce store, a marketplace |
| Who sets the price | The tier's price list | The remote store |
| How the server learns of a sale | The provider proves the payment (an API lookup, a signed webhook, or an admin's review) | The store calls the [Licensing API](#selling-through-a-remote-store) with its service account |
| Purchase record | Yes, one per checkout | No: the store keeps the order; the license records the store's reference |
| Examples | Manual payment (built in), Flutterwave, Paystack, PayPal, Stripe | Remote store (built in) |

On-site providers come from [extensions](extensions.md), except
**Manual payment** (`local`), which is built in: the buyer pays outside any
system (a bank transfer), uploads a receipt, and an administrator confirms
it. Its payment instructions come from three places, the first one given
winning: the tier's own (the offer's "Use different payment instructions
for this tier" box), the app's (given once in the app's payment settings),
then the site-wide default in **Settings → Monetization**.

There is exactly one remote provider, **Remote store** (`remote`), built in.
A remote store needs no code on this server: it authenticates with a service
account and calls the Licensing API. A service account acts for a person or
an organization; it is not a provider by itself. The tier editors list the
remote store once, and its offer has a required `service_account` field:
an active service account of the app's owner that may work on the app
(`ServiceAccount::may_work_on_app()`). The offer is saved as
`remote:<service account ID>`, and only that account issues licenses from the
tier. A tier has at most one remote offer.

Issuing a license by hand from a dashboard is not a sale and involves no
provider.

## How a sale happens

### On-site

1. **The buyer opens the checkout page**, `/checkout/<tier ID>`. It shows the
   tier, its price, and the ways to pay: each on-site offer whose provider is
   configured and can charge one of the tier's currencies. Remote offers are
   shown as "Buy at <store>" links. Guests enter their name and email.
2. **The buyer chooses a provider (and a currency).** The server creates the
   purchase, with the quoted price and the template, and asks the provider to
   start the payment. The provider answers with one of three **payment
   steps**:

   | Step | What happens |
   |---|---|
   | `redirect` | The buyer is sent to the provider's payment page. The provider sends them back to the purchase page. |
   | `widget` | The provider's script opens its payment widget on the checkout page. When the widget finishes, the script hands the result to the server. |
   | `review` | The buyer pays outside any system following the provider's instructions, then uploads proof (a receipt). An administrator reviews it. |

3. **The server confirms the payment.** When the buyer returns, when the
   widget finishes, when a webhook arrives, or when an administrator asks, the
   server asks the provider what happened to the purchase. The provider looks
   it up with its platform, server to server, and answers:

   | Result | Meaning |
   |---|---|
   | `paid` | Paid, with the payment reference, the amount and currency actually paid, and a subscription reference if it recurs. |
   | `pending` | Not settled yet; the buyer sees that it is still processing. |
   | `failed` | The payment did not go through. |

4. **The server issues the license** and shows the buyer the license
   document and download links, then emails them.

Every purchase has its own page, `/checkout/purchase/<checkout ID>`. It is
where redirect providers return the buyer, where a buyer who closed the
browser comes back to, and where "Check payment" is offered while a payment
is still pending. Signed-in buyers reach their purchases from **My
purchases** in the client dashboard.

### Remote

The buyer buys on the store, at the store's price. When the store confirms
the sale, it calls `POST /smliser/v1/licensing/licenses` with its service
account, the tier ID and its own order reference. The server issues the
license from the tier's template. The store later renews, suspends or
revokes it with the same API.

## What the server guarantees

These hold for every on-site provider. A provider cannot weaken them.

1. **Only the provider's own lookup proves a payment.** Anything coming from
   the browser (a transaction ID, a status) is only a hint for the lookup.
2. **The amount must match.** A `paid` result whose currency or amount
   differs from the quote does not issue a license: the purchase stays
   pending, with a note, for an administrator.
3. **One license per purchase.** Confirming the same purchase again, from any
   path (return page, widget, webhook, admin), returns the license already
   issued.
4. **One purchase per payment.** A payment reference already recorded on
   another purchase is refused.
5. **A purchase is the buyer's alone.** Only its buyer can see it, check it or
   cancel it: the signed-in user who started it (or whose verified email
   matches it), or, for a guest, the browser that started it.
6. **Paid is paid.** A payment confirmed for a purchase that was cancelled or
   marked failed locally still issues its license: the payment is the truth.
7. **The license follows the payment.** Renewals, refunds and cancellations
   are matched to the license through the references saved on its purchase.
8. **Records with money attached are kept.** A purchase that was paid, is
   awaiting review, or has a license is never deleted. Only purchases that
   never reached a payment (started, failed, cancelled, rejected) can be.

## Subscriptions and renewals

A tier with a term (not lifetime) is renewed in one of two ways.

**Automatic renewal (the provider manages the subscription).** If the tier
is *recurring* and the chosen provider supports recurring billing, the
provider sets up a subscription. Each time it charges the buyer, it reports
a renewal, and the server moves the license's end by one term (or to the date
the provider gives). If the subscription is cancelled, the license runs to its
end and does not renew. A provider that can cancel subscriptions lets the
buyer stop automatic renewal from **My licenses**.

**Manual renewal (the server manages it).** If the tier does not recur, or
the buyer chose a provider without recurring billing, the buyer pays one term
at a time. Before or after the license ends, the buyer chooses **Renew** in
**My licenses**: a checkout for the same tier that, once paid, extends the
same license by one term from its end (or from the payment date if it has
already ended) instead of issuing a new one.

On a recurring tier's checkout page, each way to pay says which of the two
it is: "Renews automatically", or "Pay one term at a time; renew from My
licenses".

A refund revokes the license. An administrator can reinstate it.

## Free tiers and trials

A **free** tier has no price and needs no provider. The checkout page offers
**Get it free**: the buyer signs in with a verified email address and the
license is issued at once from the template. Each account gets one license
per free tier, so a free tier with a short term is a **trial** that cannot be
claimed again.

Use the start date for launches and pre-sales: a license issued before the
start date starts on it.

## Reviewing purchases

Administrators see every purchase in **Licenses → Purchases**; app owners
see their apps' purchases in the client dashboard. A pending purchase can be:

| Action | When | Effect |
|---|---|---|
| **Check with provider** | On-site providers with a lookup (not manual payment) | Asks the provider again. Issues the license if it is `paid` and the amount matches. |
| **Confirm payment** | Any pending or started purchase | The reviewer confirms they saw the payment and records how (at least a short note). Issues the license at the quoted price. The note is kept in the purchase's history. If the provider later reports the same payment, it is linked to the same license. |
| **Reject** | Purchases awaiting review | Needs a reason, which is emailed to the buyer. A rejected purchase can still be confirmed later. |
| **Add a note** | Any | Internal, or also emailed to the buyer. |
| **Delete** | Only purchases that never reached a payment | Removes the record. |

Changing a purchase's status here never cancels or refunds anything at the
provider.

## Who manages what

| Where | Who | Can |
|---|---|---|
| Admin → Settings → Monetization | System administrator | Configure providers (API keys, webhook secrets). Keys never reach app owners. |
| Client dashboard → Apps → Monetization | The app's owner, or an organization member whose role allows it | Add, edit and archive tiers: template, prices, offers; start and stop selling. Open **Sales** on an app to see its purchases. |
| Client dashboard → App licenses | Same | Issue a license by hand, edit, suspend, revoke, delete it, free a site. |
| Client dashboard → My purchases, My licenses | Buyers | Check pending payments, cancel unpaid purchases, renew licenses, stop automatic renewal. |
| Admin dashboard | System administrator, platform roles | Everything above, for every app, plus purchase review. |

The capability matrix is in `src/Security/Permission/DefaultRoles.php`.

## Writing an on-site provider

An on-site provider is a class in an [extension](extensions.md), registered
when the extension boots:

```php
public function boot( Container $container ) : void {
    $container->get( MonetizationRegistry::class )->add( AcmePayProvider::class );
}
```

The container builds it, so its constructor can ask for services
(`SalesUrls`, `HttpClient`, ...). It never needs routes or controllers of
its own: the server owns the checkout page, the purchase page, the
confirmation endpoint and the webhook URL. Two complete examples:
[`official-extensions/example-pay`](../official-extensions/example-pay)
(redirect) and [`official-extensions/flutterwave`](../official-extensions/flutterwave)
(widget, subscriptions, webhooks).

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
| `get_settings_schema()` | Describe the provider-wide settings. Each field: `type` (`text`, `password`, `number`, `url`, `email`, `textarea`, `select`, `checkbox`), `label`, `default`, `description`, `required`; a `select` also has `options` (value ⇒ label). A field can have `depends_on`, the key of a `checkbox` field in the same schema: the editors show it only while that box is ticked. |
| `set_settings()` | Receives the saved settings before every use. |
| `get_offer_schema()` / `prepare_offer_data()` | Fields the seller fills for each tier this provider sells, such as a plan ID; same field shape. Validate and normalize them; on error return an `Exception` with `status` 400 and `field_id`. Return `[]` / `[]` when the provider needs nothing per tier: the price comes from the tier. |
| `get_icon()` | The provider's icon, shown next to its name at checkout, in the tier editors and in **Settings → Monetization**. Ship it in the extension's `assets/` folder and return `URLManager::extensions_url( '<slug>/icon.svg' )`. SVG or PNG, square, readable at 24px. A URL to an image, never markup. `null` shows the generic payment icon. |
| `get_description()` | One short, translated line of plain text under the name (what the buyer can pay with). It may depend on the settings. Return `""` for none. |
| `is_ready()` | `false` until the provider is configured. A provider that is not ready is not offered at checkout. |
| `get_currencies()` | The currencies the provider can charge. The checkout page offers it only for the tier's prices in those currencies. |
| `supports_recurring()` | `true` if the provider can charge the buyer every term by itself. |
| `start_payment()` | Start paying for `$request` and return the step: `PaymentStep::redirect( $url, $reference )`, `PaymentStep::widget( $script_url, $config, $reference )` or `PaymentStep::review( $instructions )`. Pass `$request->checkout_id` to the platform (as metadata), so later lookups and webhooks can name the purchase. `$reference` is the provider's own ID for this payment, if it has one now; the server saves it. |
| `verify_payment()` | Ask the platform, server to server, about the payment for `$request` and return `PaymentResult::paid( $reference, $amount_minor, $currency, $subscription_reference )`, `PaymentResult::pending()` or `PaymentResult::failed()`. Report the amount and currency **actually paid**, as the platform has them. `$hint` holds what the browser sent (e.g. a transaction ID); use it only to find the payment, never as proof. |

Return an `Exception` (with an HTTP `status` in its data) when the provider
cannot answer: a network error, a bad configuration. The buyer sees a
generic message and can try again; the error is logged.

`PaymentRequest` is what the provider knows about the purchase:

| Property | Meaning |
|---|---|
| `checkout_id` | The server's ID for the purchase (32 hex characters). Send it to the platform. |
| `amount_minor`, `currency` | What to charge. |
| `recurring` | Whether to set up a subscription (only when the tier recurs and `supports_recurring()` is true). |
| `term_unit`, `term_length` | The billing interval for a subscription. |
| `tier_id`, `tier_name`, `app_name` | For the payment page's title. |
| `buyer_email`, `buyer_name` | Who is paying. |
| `offer` | This provider's fields for the tier (from `prepare_offer_data()`). |
| `return_url` | Where a redirect provider sends the buyer back: the purchase page. |
| `payment_reference`, `subscription_reference` | What the server saved so far (empty at start). |
| `renews_license_id` | Set when the buyer is renewing a license by hand; the provider needs nothing special. |
| `app_settings` | The app's settings for this provider (see below); `[]` unless it implements `AppSettingsProviderInterface`. |

### Settings per app

Some settings belong to the seller, not to the site or to one tier: payment
instructions, an account number. A provider asks for them once per app by
also implementing `Monetization\Providers\AppSettingsProviderInterface`:

```php
public function get_app_settings_schema( HostedAppsInterface $app ) : array;  // same field shape
public function prepare_app_settings( array $input, HostedAppsInterface $app ) : array|Exception;
```

The admin and client monetization pages then show a settings form for the
provider. The values are saved in the app's meta (`ProviderAppSettings`)
and passed to the provider as `PaymentRequest::$app_settings`. So a
provider has up to three levels of settings: site-wide (`set_settings()`),
per app (`$request->app_settings`) and per tier (`$request->offer`).
Manual payment uses all three for its instructions.

### Widgets

For `PaymentStep::widget()`, the server loads `$script_url` on the checkout
page and calls the handler the script registers under the provider's ID.
Ship the script in the extension's `assets/` folder: the server publishes it
with the extension, and `URLManager::extensions_url( 'acme-pay/checkout.js',
[ 'version' => '1.0.0' ] )` is its URL. Don't add a route to serve it.

```js
window.smliserCheckout.register( 'acme-pay', ( config, checkout ) => {
    AcmeSdk.open( {
        ...config,                       // what start_payment() returned
        onSuccess: ( result ) => checkout.verify( { transaction_id: result.id } ),
        onClose:   () => checkout.closed(),
    } );
} );
```

`checkout.verify( hint )` sends the hint to the server, which calls
`verify_payment()` and shows the buyer the result. `checkout.closed()` tells
the buyer they can try again. The script never calls an endpoint of its own.

### Webhooks

`Monetization\Providers\PaymentWebhookInterface` (optional) is for payment
notifications only. An extension that receives other webhooks, without
selling anything, registers its own route with `Router::post()` instead.

```php
public function handle_webhook( Request $request ) : array|Exception; // list<PaymentEvent>
```

The server receives the provider's webhooks at
`POST /smliser/v1/monetization/webhooks/<provider ID>` (`SalesUrls::webhook_url()`).
Verify the request came from the platform (a signature over
`$request->getContent()` with a secret from the settings; answer an
`Exception` with status 401 if not), then turn it into events:

| Event | Server's action |
|---|---|
| `PaymentEvent::paid( $checkout_id, $reference, $amount_minor, $currency, $subscription_reference, $event_id )` | Confirm the purchase, exactly as a `paid` result (all the guarantees apply). |
| `PaymentEvent::check( $checkout_id )` | Call `verify_payment()` for that purchase. Use it when the webhook only says "something changed". |
| `PaymentEvent::failed( $checkout_id, $event_id )` | Mark the purchase failed, unless it is already paid. |
| `PaymentEvent::renewed( $subscription_reference, $reference, $amount_minor, $currency, $event_id, $paid_until )` | Extend the license by one term, or to `$paid_until`. |
| `PaymentEvent::refunded( $reference, $event_id )` | Revoke the license of that payment. |
| `PaymentEvent::cancelled( $subscription_reference, $event_id )` | The subscription will not renew; the license runs to its end. |

Return `[]` for notifications you don't need. `$event_id` is the platform's
ID for the notification: an event already applied is skipped, so a webhook
delivered twice changes the license once. The server answers 200 when every
event was applied, or failed for a reason a retry cannot fix; 503 when a
retry could succeed, so the platform sends it again.

### Stopping a subscription

`Monetization\Providers\SubscriptionProviderInterface` (optional):

```php
public function cancel_subscription( string $subscription_reference ) : true|Exception;
```

With it, buyers can stop automatic renewal from **My licenses**. The license
keeps working to its end. The provider's own `cancelled` webhook, if it sends
one, is then skipped as already applied.

## Selling through a remote store

A store outside this server (WooCommerce, a custom shop) sells a tier at its
own price, then issues the license here.

1. Create a service account for the app's owner (Admin → Accounts → Service
   accounts) and give its key to the store.
   The account must be allowed to work on the app.
2. On the tier, tick **Remote store**, choose that service account, and give
   the store's product link and the price as the store shows it (both only
   for display on the checkout page).
3. When the store confirms a sale, it calls the Licensing API:

| Call | Purpose |
|---|---|
| `GET /smliser/v1/licensing/tiers` | The tiers this store can issue from: those with an offer for its service account. |
| `POST /smliser/v1/licensing/licenses` | Issue a license: `tier_id`, `external_ref` (the store's order reference), `licensee_email`, `licensee_name`. Issuing again with the same `external_ref` returns the same license. |
| `GET`, `PATCH /smliser/v1/licensing/licenses/<id>` | Read the license; renew it (`end_date`), suspend or revoke it (`status`). |

A store can only see and change the licenses it issued. Browse
`GET /smliser/v1?category=licensing` for every argument.

## Listening to sales

Every license change made by a sale fires `Events\Monetization\SaleProcessed`,
after the license is saved:

```php
smliser_events()->listen( SaleProcessed::class, function ( SaleProcessed $event ) : void {
    // $event->outcome: SaleProcessed::ISSUED, RENEWED, REVOKED or CANCELLED
    // $event->license, $event->purchase (null for remote sales), $event->provider_id
} );
```

Use it to notify the seller or sync another system. Any extension can listen.

## Checkout endpoints (for themes)

The checkout page and the purchase page are rendered by the site theme's
`pages/checkout.php` template (see [themes](themes.md)); the default theme's
`assets/js/checkout.js` drives them. A theme that replaces the template keeps
the same endpoints. Every `POST` goes through the CSRF middleware: send the
page's token in the `X-CSRF-Token` header or a `_token` field, from the same
origin (the default theme's `smliserFetch()` sends the header).

| Route | Purpose |
|---|---|
| `GET /checkout/<tier ID>` | The tier's checkout page. 410 when the tier cannot be bought (no price, no ready provider, selling off, archived). `/purchase/<tier ID>` redirects here. |
| `GET /checkout/purchase/<checkout ID>` | The purchase page. 404 for anyone but its buyer. |
| `POST /checkout/<tier ID>/start` | Start a purchase. Body: `provider_id`, `currency`, and for guests `buyer_name`, `buyer_email`; `renew` (a license ID) to renew a license by hand. |
| `POST /checkout/<tier ID>/claim` | Claim a free tier (signed-in, verified email). |
| `POST /checkout/purchase/<checkout ID>/pay` | Start the payment again for a purchase that is still open (the buyer closed the widget or left the payment page). |
| `POST /checkout/purchase/<checkout ID>/verify` | Ask the provider about the payment. JSON body: `hint` (an object, what the widget got). |
| `POST /checkout/purchase/<checkout ID>/receipt` | Manual payment: multipart `receipt` (JPEG, PNG, WEBP or PDF, up to 5 MB), `payment_reference`, `note`. |
| `POST /checkout/purchase/<checkout ID>/cancel` | Cancel a purchase that was not paid. Never cancels or refunds a payment. |

`start` and `pay` answer:

```json
{
  "success": true,
  "purchase_url": "https://example.com/checkout/purchase/<checkout ID>/",
  "step": { "type": "redirect", "url": "https://pay.example/..." }
}
```

`step.type` is `redirect` (send the buyer to `step.url`), `widget`
(`step.script_url`, `step.provider`, `step.config`, `step.verify_url`: load
the script and call the handler it registers, see [widgets](#widgets)) or
`review` (go to `purchase_url`, which shows the instructions and the receipt
form).

`verify` answers `{ success, status, status_label, completed, message }`;
`claim`, `receipt` and `cancel` answer `{ success, message, redirect }`.
Errors answer `{ success: false, message, field_id }` with the HTTP status
of the problem (400 bad input, 401 sign-in needed, 403 not allowed, 404 not
found, 409 conflict, 410 not for sale, 503 provider unavailable).

## The tier form

The admin and client dashboards edit tiers with the same form,
`Monetization\TierEditor`. A custom editor posts these fields to the
dashboard's save action:

| Field | Meaning |
|---|---|
| `tier_name` | Required. |
| `term_unit`, `term_length` | `day`, `month`, `year` or `lifetime`; a number for the first three. |
| `max_sites` | A number, or empty for unlimited. |
| `features` | One per line, or comma separated. |
| `starts_at` | Optional date, `YYYY-MM-DD`. |
| `pricing` | `paid` or `free`. |
| `prices[n][currency]`, `prices[n][amount]` | A paid tier's prices: an ISO 4217 code and an amount in major units (`49.00`). At least one. |
| `recurring` | `1` to renew automatically through providers that support it. Ignored for free and lifetime tiers. |
| `offers[<provider ID>][enabled]` | `1` to sell through that provider. On-site offers on a free tier are ignored. |
| `offers[<provider ID>][<field>]` | The provider's offer fields (`get_offer_schema()`). |
| `offers[remote][service_account]` | The remote store's service account; the offer is saved as `remote:<that ID>`. |
| `offers[local][custom_instructions]`, `offers[local][payment_instructions]` | `1` and the text to give the tier its own payment instructions; `0` to use the app's. |

The app's provider settings post separately: `provider_id` and
`settings[<field>]`, with the app's `app_type` and `app_id` (admin action
`save-monetization-app-settings`, client action
`json/apps/monetization/app-settings`). They need `monetization.create` or
`monetization.update` on the app.

An invalid field is refused with status 400 and its `field_id`, so the form
can point at it.

## Upgrading from 0.6.1 and earlier

The `RedesignMonetization` migration (database version 0.2.12) moves
existing tiers to this model:

- Each tier's provider becomes its first offer, keeping its fields.
- The price is read from the old provider fields (an `amount` and
  `currency`, or a text such as `USD 49` or `$49.00`). **A price that cannot
  be read is left out, and the tier is not for sale until its owner adds a
  price.** Check every tier after updating.
- A tier whose old provider fields said `subscription` becomes recurring.
- Purchase statuses `approved` and `fulfilled` become `completed`,
  `processing` becomes `pending`, `expired` becomes `failed`.

The migration is reversible; going down keeps only each tier's first offer.

Provider extensions written for the earlier contract must be updated to
`OnsiteProviderInterface`. The Flutterwave sample extension 2.0.0 is: its
1.x subscriptions keep their licenses but are not renewed automatically by
the new version.

Updating to 0.6.2: `WebhookProviderInterface` is renamed
`PaymentWebhookInterface`, and every on-site provider must implement
`get_icon()` and `get_description()`. Flutterwave 2.1.0 and Example Pay
1.1.0 do. A remote store's service account must be allowed to work on the
app. Manual payment instructions saved on a tier stay as that tier's own;
give the app's instructions once in its payment settings and untick the
tier's box to use them.

## Reference

| Class | Purpose |
|---|---|
| `Monetization\Monetization` | An app's selling switch and its tiers. |
| `Monetization\PricingTier` | A tier: template, pricing, offers. |
| `Monetization\Price` | An amount in minor units and a currency; formats itself. |
| `Monetization\TierOffer` | A provider selling a tier, with its fields. |
| `Monetization\Purchase` | One on-site checkout and its history (`PurchaseEvent`). |
| `Monetization\License`, `LicensingService` | Licenses, and the only API that issues and changes them. |
| `Monetization\MonetizationRegistry` | Registers providers. |
| `Monetization\Providers\MonetizationProviderInterface` | Identity, settings and offer fields: every provider. |
| `Monetization\Providers\OnsiteProviderInterface` | On-site providers. |
| `Monetization\Providers\PaymentWebhookInterface` | Optional: webhooks. |
| `Monetization\Providers\AppSettingsProviderInterface` | Optional: settings the seller gives once per app. |
| `Monetization\ProviderAppSettings` | Reads and saves an app's provider settings. |
| `Monetization\Providers\SubscriptionProviderInterface` | Optional: buyers can stop automatic renewal. |
| `Monetization\Providers\ManualPaymentProvider` | Built in: manual payment with receipt review (`local`). |
| `Monetization\Providers\RemoteProvider` | Built in: remote stores (`remote:<service account>`). |
| `Monetization\Sales\PaymentRequest`, `PaymentStep`, `PaymentResult`, `PaymentEvent` | What passes between the server and an on-site provider. |
| `Monetization\Sales\SalesService` | Starts checkouts, confirms payments, applies events: where the guarantees are enforced. |
| `Monetization\Sales\SalesUrls` | `checkout_url( $tier )`, `purchase_url( $purchase )`, `webhook_url( $provider_id )`. |
| `Events\Monetization\SaleProcessed` | Fired after each license change made by a sale. |
