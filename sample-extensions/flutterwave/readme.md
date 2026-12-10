# Flutterwave

An installable monetization provider extension for Smart License Server. It
opens Flutterwave's inline payment modal and reports server-verified payments
to the core licensing API.

## Set up the provider

1. Install and enable the extension.
2. In **Admin → Settings → Monetization → Flutterwave**, enter the Flutterwave
   public key, secret key and webhook secret hash.
3. Configure Flutterwave to send webhooks to the URL shown in those settings
   and enable webhook retries.
4. In an app's monetization tiers, set the amount and currency and choose a
   one-time payment or recurring payment plan.

For a recurring tier, create an active payment plan in Flutterwave first. Its
amount and currency must match the tier. Enter its plan ID on the tier. The
license term must match the plan interval (daily, weekly, monthly, quarterly
or yearly). Flutterwave payment plans charge cards only.

Flutterwave requires a customer email, so the checkout page asks guest buyers
for one; signing in is not required. After a successful modal payment, the
extension verifies the transaction with Flutterwave's API before issuing the
license. The result dialog offers document downloads and the core queues
the License Issued email. A background worker must be running to send queued
emails. Payments are deposited to the merchant account configured by the site
administrator. Connected seller accounts are not included.

## How it works

The checkout uses the active site theme's standard checkout page. The
extension adds its modal script and public configuration through the theme
asset API; it does not build a standalone HTML document. It creates a unique
Flutterwave transaction reference and sends the tier ID and payment type as
transaction metadata. The browser callback
only identifies the transaction; the server verifies its status, reference,
tier, amount, currency and customer with Flutterwave before reporting it to
the core. Subscription IDs are stored in an extension-owned table so multiple
subscriptions for the same customer and plan remain distinct.

Buyers can verify an interrupted payment from checkout or My purchases.
Verification uses the existing reference and does not reopen an abandoned
Flutterwave modal or create another payment. If the result is still uncertain,
the buyer should contact the seller rather than pay again.

Administrators can also ask Flutterwave to verify an unresolved checkout from
its saved reference; no transaction ID is entered. The extension paginates the
provider's transaction listing, verifies every matching transaction directly,
and only returns a purchase when exactly one successful payment matches the
checkout, tier, amount and currency. The listing uses a bounded date range
around the saved purchase date, as required by Flutterwave. Missing dates,
pages or multiple successful transactions fail closed.

For eligible one-time checkouts, administrators may instead use the separate
attestation action after independently confirming settlement. It does not ask
for provider transaction IDs, records the reviewer's evidence, and is not
provider verification. Recurring purchases are excluded because their saved
checkout record alone cannot establish the stable subscription mapping.

The Flutterwave webhook is public and authenticated with the configured
`verif-hash`. The extension also re-verifies completed transactions through
the API. Webhooks are still needed for renewals, cancellations and refunds. A
browser callback can confirm an initial payment on a local development
installation, but Flutterwave cannot deliver webhooks to a private `.local`
host; use a public endpoint or a secure tunnel to test webhook events.
Cancellation notifications are reconciled against Flutterwave's subscription
list. Full refunds revoke the license; partial refunds do not.

The extension does not process orders from other providers, hold funds,
split settlements or manage Flutterwave accounts. Flutterwave handles
recurring charges and retries.

## Testing

Build an installable package with:

```sh
sample-extensions/build
```

Test with Flutterwave's test keys and a test payment plan before using live
credentials. Webhook verification and transaction verification require
outbound HTTPS access to `api.flutterwave.com`.
