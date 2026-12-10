# Monetization

How Smart License Server sells licenses, and how an extension adds a way to
sell them. A **provider** collects payment; the server records purchase
attempts and sales, and issues and manages the buyer's **license**. The
purchase ledger supports administration and reconciliation, but it does not
replace the provider's authoritative payment or subscription records.

- [The model](#the-model)
- [Built-in providers](#built-in-providers)
- [Who manages what](#who-manages-what)
- [Writing a provider](#writing-a-provider)
  - [The provider contract](#the-provider-contract)
  - [Hosted checkout](#hosted-checkout-checkoutproviderinterface)
  - [Inline checkout](#inline-checkout-inlinecheckoutproviderinterface)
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
| Purchase | The local record of a manual request or provider checkout and its events, including its fulfillment status. | `Monetization\Purchase` |
| License | What the buyer gets: a key, the app, the tier's terms copied onto it, and where it came from (provider ID + the provider's sale reference). | `Monetization\License` |
| Licensing API | The only way licenses are issued and changed: issue, extend, set status, change terms, free a site. | `Monetization\LicensingService` |

A provider ID and a sale reference identify **one** license. Issuing again
with the same pair returns the license already issued, so a repeated
notification never issues twice.

For signed-in buyers, checkout refuses a new attempt for the same tier while
an earlier attempt is unresolved, including failed, cancelled, or expired
attempts whose provider status may be uncertain. Verified email addresses also
match guest records made with that email. Contact the seller to reconcile an
unresolved payment; a local status change is not proof of a refund or provider
cancellation. Initialization errors are recorded as processing because the
provider may have received the request.

New guest checkouts are bound to the browser's HTTP-only CSRF cookie
using an action-specific server-signed token. Refreshing checkout on that
browser detects the attempt; other browsers cannot recover it from an email
address or checkout ID. Clearing the cookie, closing the browser, signing in,
or changing the server secret can lose that association. Use HTTPS to protect
browser cookies. Older anonymous attempts have no browser binding.

Inline checkout saves the guest's entered name and email to that exact
browser-bound purchase before opening the provider modal. The details cannot
be changed after fulfillment. For an older eligible purchase that has no saved
email, an administrator must enter the delivery email when recording a payment
attestation; the entered address is saved with the audited issuance.

Flutterwave buyers can verify the existing attempt from checkout or, for
signed-in buyers, My purchases. The provider verifies the payment before the
license is issued. This verifies an existing attempt; it does not reopen a
closed Flutterwave payment session or start another payment. If a payment
cannot be confirmed, buyers should contact the seller. Hosted providers that
implement `RecoverableHostedCheckoutProviderInterface` can verify an existing
checkout and return its provider-controlled continuation URL. Signed-in buyers
can resume their own checkouts on another device; guest recovery remains
bound to the original browser.

 An administrator with license-issuance permission can request server-side
 verification of an unresolved provider checkout from **Licenses → Purchase
 Requests** when that provider implements `AdminPurchaseVerificationInterface`
 or the recoverable hosted-checkout contract. The core passes the saved checkout
 and provider reference to the adapter; it issues only after the provider returns
 one authoritative settled payment matching the checkout, tier and verified
 amount/currency. No administrator-entered transaction ID or assertion is
 payment proof. A provider reference such as Flutterwave `tx_ref` alone is not
 proof of a unique transaction: if a provider listing is ambiguous, its
 verification must fail closed. Providers without this server-side verification
 contract must complete payment through their verified webhook or be reconciled
 with the provider before a license is issued. The normalized provider result,
 reviewer and issuance are recorded atomically. The core checkout ID links later
 provider events to the issued license even if the provider reports a different
 sale reference; such references are retained for later refunds and subscription
 events.

 For providers that implement `AdminPurchaseAttestationInterface`, an authorized
 reviewer also has a separate **Confirm payment and issue the license** action.
 This is an explicit human attestation after independently confirming settlement,
 not an alternative claim of provider verification. The reviewer must record how
 they confirmed payment; no transaction IDs are required. Providers opt in only
 when saved checkout data safely identifies the purchase and its later lifecycle
 events. For example, Flutterwave currently permits this only for one-time
 checkouts; recurring purchases remain blocked when a stable subscription mapping
 cannot be established.

Manual requests await seller review rather than indicating a completed payment.
Signed-in buyers can withdraw a pending request from My purchases, including a
guest request associated with their verified email. A guest can see and withdraw
their pending request from the checkout page in the browser that submitted it.
Withdrawal only stops the review; it does not cancel or refund any payment.

Permanently deleting a provider purchase keeps its license and retains hashed
replay guards. Matching callbacks are rejected rather than recreating the
purchase; verified renewals and refunds continue to update the existing license
without recreating the purchase. Sale-reference aliases remain mapped to the
linked license so later lifecycle events still resolve after the purchase is
deleted. This mapping is preserved for purchases deleted after the update;
older deleted aliases that were only retained as hashed replay guards cannot be
retroactively associated with a license when their reference differs from the
license's own provider reference. Deletion does not cancel or refund a payment.
Deleting an unresolved purchase also retains retry blocks and the purchase and
payment references needed to reconcile them. After checking every represented
payment directly with its provider, an authorized administrator can record
evidence and clear the corresponding blocks under **Licenses → Purchase
requests → Deleted purchase retry blocks**. Guest email and browser blocks
must be reviewed separately. Clearing a block does not verify, cancel or refund
a payment, issue a license, or remove provider replay guards. Older anonymous
blocks require extra attestation because their original purchase details cannot
be recovered.

## Built-in providers

| ID | Name | How it sells |
|---|---|---|
| `local` | Manual payment | The shared themed checkout (`/checkout/<tier ID>`) shows payment instructions and collects the buyer details and receipt; an admin approves the purchase request before the license is issued. The former `/purchase/<tier ID>` URL remains an alias. |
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

Optional checkout and webhook contracts give the provider a full sales flow
without writing routes of its own. Checkout can be hosted or inline.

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
| `checkout_id` | Opaque core purchase ID; retain it in provider metadata and return it in verified events. |
| `user_id`, `price` | Signed-in buyer ID (zero for a guest) and the displayed price. |

Create the payment on your platform, passing the tier ID, provider ID and checkout ID
along (as metadata), and return `new CheckoutSession( $payment_page_url )`.
The buyer is redirected there (303). Return an `Exception` when the platform
fails; the buyer sees "The checkout could not be started" and the error is
logged.

The checkout issues nothing. The license is issued when your webhook reports
the payment.

#### Recoverable hosted checkout

Hosted providers can opt into completion and recovery by
implementing `RecoverableHostedCheckoutProviderInterface`. Existing hosted
providers keep their redirect and webhook behavior without opting in.

`expected_hosted_payment()` returns the tier's exact expected amount in minor
units and ISO currency before the checkout starts. The core snapshots these
values. `create_checkout()` must return a stable, nonempty provider reference
and send the core checkout ID to the provider. Use the same reference for
webhooks, and return buyers to the supplied success or cancellation URL.

`verify_hosted_checkout()` must query the provider from the server and verify
the checkout ID, provider, tier, actual paid amount and currency against the
original snapshot. Return a purchased `SaleEvent` only after confirmed payment;
include its checkout ID, stable reference, verified amount and currency. Return
a `CheckoutSession` only when the existing unpaid checkout can safely resume,
or an `Exception` when it cannot be verified. Never trust a browser callback or
the expected amount alone as proof of payment. The core checks the event again
under its purchase lock before issuing a license.

The shared checkout shows verification and, where safe, a continuation link.
Guests must use the original browser; signed-in buyers can use another device
when the record belongs to their account or their verified email address.
A confirmed sale opens the same result dialog used by
inline providers. Browser data or cookies may be lost, so merchants should use
the purchase ledger and provider records to reconcile interrupted payments.
`sample-extensions/example-pay` demonstrates the contract using a fictional
provider API; it must be adapted and verified against a real platform.

### Inline checkout (`InlineCheckoutProviderInterface`)

Use this optional contract when the buyer should stay on Smliser while paying
in a provider's modal or embedded flow:

```php
public function prepare_inline_checkout( CheckoutRequest $request, View $view ) : ?Exception;
```

`InlineCheckoutProviderInterface` extends `CheckoutProviderInterface`, so
`get_offer()` still points to `/checkout/<tier ID>`. The core validates the
tier and app, builds the shared checkout `View` and passes it to the provider.
The provider adds its public configuration and scripts with `View`'s asset
methods; the active theme renders `templates/pages/checkout.php` around the
standard buyer form and tier summary.

For verification after interruption, implement
`RecoverableInlineCheckoutProviderInterface::checkout_recovery()`. Return the
same-origin verification endpoint and the existing checkout identifiers in
`url` and `payload`. The endpoint must use CSRF protection, authorize the
buyer or bound guest browser, independently verify payment with the provider,
and fulfill idempotently; it must not trust the browser's payment status.
This contract verifies existing payments, not a guarantee that an abandoned
provider session can safely be reopened.

To add provider-specific buyer fields, set `provider_fields` on the `View`:

```php
$view->set( 'provider_fields', [
    [
        'id'          => 'tax_id',
        'type'        => 'text',
        'label'       => 'Tax ID',
        'required'    => true,
        'description' => 'Enter the tax ID for your receipt.',
    ],
    [
        'id'      => 'country',
        'type'    => 'select',
        'label'   => 'Country',
        'options' => [ 'us' => 'United States', 'gb' => 'United Kingdom' ],
    ],
] );
```

Field IDs use lowercase letters, digits, `_` or `-`; supported types are
`text`, `email`, `number`, `url`, `textarea`, `select` and `checkbox`.
Labels, option labels and descriptions should be translated by the provider.
The form names fields `provider_fields[<id>]`, so provider scripts can read
them from the shared form. Hosted providers collect provider-specific fields
on their own checkout page; the manual-payment provider uses the common
receipt and payment-reference fields.

When the provider generates a checkout reference during preparation, call
`$view->set( 'provider_reference', $reference )`. The core records it before
rendering the form so an interrupted checkout can be investigated. Do not put
secrets or raw payment data in this field.

The default page exposes
`[data-smliser-inline-checkout]`, `#smliser-checkout-email`,
`#smliser-checkout-name`, `[data-smliser-checkout-status]`,
`[data-smliser-checkout-verify]`, `[data-smliser-checkout-result]`,
`[data-smliser-license-document]`, `[data-smliser-app-download]` and
`[data-smliser-create-account]` and `[data-smliser-create-account-message]`
for provider scripts. The result element has `data-title` and
`data-downloads-url`, the purchased app's downloads page. The core enqueues
the `modal` script and style for inline pages. After verifying and fulfilling a
purchase, providers can use `LicenseDelivery::prepare( $license )` to obtain
temporary download URLs; expose only those URLs, not its license key, service
ID or attachments, in checkout responses. Return `expires_at` as
`download_links_expires` and only offer its optional signup URL to signed-out
buyers. The default result markup uses `[data-smliser-download-expiry]` with a
`time` element for the expiry and `[data-smliser-checkout-footer]` for the
download buttons. The links expire after seven days.

The Flutterwave example moves the result into a `SmliserModal` that cannot
close via backdrop or Escape; its close button redirects to `data-downloads-url`.
The status element exposes the translated progress message in
`data-verifying-message` and `data-verifying-title`. Themes may restyle or replace the page while
preserving these hooks, so a failed server verification can be retried without
starting another payment.

An inline page must not treat a browser callback as proof of payment. Use the
callback's transaction identifier to verify the payment directly with the
provider's API, validate the tier, amount, currency and payment from that
verified response, and only then pass `SaleEvent`s to `SaleFulfillment`.
Keep webhooks for renewals, refunds and other server-to-server events. The
themed page sets `Cache-Control: no-store`. If an existing tier's provider
is missing or cannot start checkout, the same theme displays a clear
unavailable message; a missing provider returns 503, and provider errors
retain a valid HTTP error status. Only an unknown tier returns 404.

### Webhooks and sale events (`WebhookProviderInterface`)

```php
public function handle_webhook( Request $request ) : array|Exception; // list<SaleEvent|CheckoutStatusEvent>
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
| A payment for a new sale | `SaleEvent::purchased( $provider_id, $reference, $tier_id, $email, $name, $event_id )` | Issues a license from the tier, using the purchase's buyer details when a purchase exists. |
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
- Pass the verified core `checkout_id` to `SaleEvent::purchased()` using its
  named argument, and optionally `amount_minor` and `currency` when verified.
  The checkout must belong to the same provider and tier. An empty checkout ID
  remains supported for sales initiated outside this server.
- For an existing purchase, the saved buyer email and name determine license
  ownership, delivery and account signup, even when provider customer details
  differ. A purchase without a valid saved email cannot issue a license; it
  requires reconciliation. Provider details are used only when no purchase
  exists, such as a sale initiated outside this server.
- Guest hosted checkouts collect the buyer's name and email on the core
  checkout page before redirecting to the provider. Custom themes replacing
  that page must submit `buyer_name` and `buyer_email` with the start form.
- For a verified pending, processing, failed, cancelled or expired checkout,
  return `new CheckoutStatusEvent( $provider_id, $checkout_id, $status,
  $reference, $event_id )`. These events record status without changing a
  license. A pending attempt alone does not establish whether a buyer was
  charged: reconcile it with the payment platform.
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

Call `process()` outside any transaction opened by the extension. Fulfillment
commits the license and purchase together before dispatching its notification;
the database API cannot defer that notification until an enclosing transaction
commits.

When a provider sale issues a license, the core queues the **License Issued**
email to the licensee. Manual-payment approvals use the same delivery contract.
Both emails attach the license document, which contains the license key and
service ID, and provide temporary download buttons for the document and app
package when one is stored. Neither credential appears in the email body.
A local app ZIP up to 10 MiB is attached too;
larger or remotely stored packages remain available through the temporary
download button. The buyer can create an account after the sale by following
the optional sign-up link and verifying their email, or ignore it and keep
using the license anonymously. No account is created automatically. The email
template must be enabled and a background worker must be running.

The download-token exchange endpoint requires **both** license credentials:

```
POST /smliser/v1/download-token/<app type>/<app slug>
```

Send `license_key` and `service_id` in the request body, never in the URL.
`artifact` is optional; when omitted, the endpoint redirects to the app ZIP.
The response is a short-lived download redirect (or a JSON URL when JSON is
requested). The attached license document includes both required values.

### Listening to sales

Every change fires `Events\Monetization\SaleProcessed`, after the license is
saved (not for `unchanged`):

```php
EventDispatcher::instance()->listen( SaleProcessed::class, function ( SaleProcessed $event ) : void {
    // $event->sale (the SaleEvent), $event->license, $event->outcome (SaleProcessed::ISSUED, ...)
} );
```

Use it to notify the seller or sync a CRM. Any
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
| `Monetization\Providers\RecoverableHostedCheckoutProviderInterface` | Optional: server-verified hosted completion and recovery. |
| `Monetization\Providers\AdminPurchaseVerificationInterface` | Optional: authoritative server-side verification for administrator-reviewed checkouts. |
| `Monetization\Providers\AdminPurchaseAttestationInterface` | Optional: explicit, audited administrator attestation when saved checkout and lifecycle references can be safely correlated. |
| `Monetization\Providers\InlineCheckoutProviderInterface` | Optional: app-hosted inline checkout. |
| `Monetization\Providers\RecoverableInlineCheckoutProviderInterface` | Optional: verification of an interrupted inline checkout. |
| `Monetization\Providers\WebhookProviderInterface` | Optional: webhooks. |
| `Monetization\Sales\SaleEvent` | A sale event: purchased, renewed, refunded, cancelled. |
| `Monetization\Sales\CheckoutRequest`, `CheckoutSession` | Checkout input and output. |
| `Monetization\Sales\SaleFulfillment` | Applies sale events to licenses. |
| `Monetization\Sales\SalesUrls` | `checkout_url( $tier )`, `webhook_url( $provider_id )`. |
| `Events\Monetization\SaleProcessed` | Fired after each license change. |
| `Monetization\MonetizationRegistry` | Registers providers; `parse_provider_id()`, `make_provider_id()`. |
| `Monetization\LicensingService` | The Licensing API. |
