# Flutterwave

An on-site monetization provider for Smart License Server. Buyers pay on the
server's checkout page through Flutterwave's inline modal; the server issues
the license once Flutterwave's API confirms the payment.

Requires Smart License Server 0.6.2 or later (the on-site provider contract
in the monetization documentation).

## Set up

1. Install and enable the extension.
2. In **Admin → Settings → Monetization → Flutterwave**, enter the public key,
   secret key and webhook secret hash from your Flutterwave dashboard, and
   choose the currencies buyers can pay in. Leave the currencies unselected to
   allow every currency Flutterwave supports.
3. In Flutterwave, send webhooks to the URL shown under the secret hash field
   and turn on webhook retries.
4. On a pricing tier, give it a price in a currency Flutterwave charges (for
   example NGN or USD) and tick **Flutterwave** under **Ways to pay**. The
   offer has no fields of its own: Flutterwave charges the tier's price.

## Recurring tiers

When a tier has **Renews automatically** ticked and the buyer pays with
Flutterwave, the extension bills them with a Flutterwave payment plan for the
tier's amount, currency and term. It creates the plan through the API the
first time it is needed and remembers it. The license term must be one
Flutterwave can bill: 1 day, 7 days, 1, 3 or 6 months, or 1 year. Other terms
are charged once and renewed by hand. Payment plans charge cards only.

Every later charge arrives as a `charge.completed` webhook; the server
extends the license by one term. Buyers can stop automatic renewal from
**My licenses**, which cancels the subscription at Flutterwave; the license
keeps working to its end date.

## How it works

- **Start.** The server saves the purchase with the quoted price and calls
  `start_payment()`, which returns a widget step: the URL of this
  extension's `checkout.js` and the modal's configuration. The transaction
  reference is `<checkout ID>-<random>`, so every attempt has its own.
  The script and the payment method's icon live in `assets/`; the server
  publishes that folder with the extension, so the extension adds no routes
  (`URLManager::extensions_url( 'flutterwave/checkout.js' )`).
- **Pay.** `checkout.js` loads Flutterwave's SDK and opens the modal. When
  Flutterwave reports back, the script hands the transaction ID to the
  checkout, which asks the server to verify it.
- **Verify.** `verify_payment()` reads the transaction from Flutterwave's API
  (by the reported ID, or by the reference when the buyer returns later),
  checks it belongs to this checkout, and reports the amount paid. The server
  compares it with the quote; a different amount is kept for review instead
  of issuing a license.
- **Webhooks.** Each webhook must carry the `verif-hash`. Charges are read
  back from the API before they count. A charge for a checkout completes it;
  a payment plan's later charge renews its license; a full refund revokes the
  license (partial refunds do not); a cancelled subscription stops automatic
  renewal.

The extension holds no funds and keeps no tables of its own: the server
stores each purchase's payment and subscription references.

## Upgrading to 2.1

Version 2.1 loads `checkout.js` from the published extension assets
(`/extensions/flutterwave/checkout.js`) instead of the `/flutterwave/checkout.js`
route, and shows an icon and a short description on the checkout page. It
needs Smart License Server 0.6.2 or later.

## Upgrading from 1.x

Version 2 uses the server's purchase ledger and no longer reads the
`flutterwave_subscriptions` table (it is dropped when the extension is
uninstalled). Tiers keep selling: the 0.2.12 database migration moves each
tier's Flutterwave amount and currency into the tier's price list and lists
Flutterwave under its ways to pay. Subscriptions started with 1.x are not
linked to a purchase, so their later charges do not renew licenses
automatically; renew those licenses from the admin license page, or ask the
buyers to buy again.

## Testing

Build an installable package with `official-extensions/build`. Test with
Flutterwave's test keys first. Verification needs outbound HTTPS to
`api.flutterwave.com`. Flutterwave cannot deliver webhooks to a private host:
use a public endpoint or a tunnel to test renewals and refunds.

## Naming and trademarks

This is an official Smart License Server extension by Callismart: our own
implementation of Flutterwave's public API, released and supported by us.

"Flutterwave" names the payment service this extension connects to and is a
trademark of its owner. Callismart is not affiliated with, endorsed by, or
sponsored by Flutterwave. The service itself is provided under your own
Flutterwave account and remains governed by Flutterwave's own terms.
