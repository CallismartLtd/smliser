# Stripe

An on-site monetization provider for Smart License Server: our own
implementation of the public Stripe API. Buyers pay on the server's checkout
page; the server issues the license once Stripe confirms the payment.

Requires Smart License Server 0.6.2 or later (the on-site provider contract
in [docs/monetization.md](../../docs/monetization.md)).

## Set up

1. Install and enable the extension.
2. In **Admin → Settings → Monetization → Stripe**, enter the secret key and
   the webhook signing secret from your Stripe dashboard. The publishable key
   is optional.
3. In Stripe, send webhooks to the URL shown under the signing secret field.
4. On a pricing tier, give it a price in a currency Stripe charges and tick
   **Stripe** under **Ways to pay**. The offer has no fields of its own:
   Stripe charges the tier's price.

## Checkout

Without a publishable key the buyer is redirected to Stripe Checkout. With
one, Stripe's embedded payment form opens on the checkout page instead; the
browser fetches the client secret on demand, and only the buyer's own open
purchase can obtain it.

## Recurring tiers

When a tier has **Renews automatically** ticked and the buyer pays with
Stripe, the first payment also creates a Stripe subscription for the tier's
amount, currency and term. A paid renewal invoice extends the license by one
term; a full refund revokes the license. Buyers can stop automatic renewal
from **My licenses**, which cancels the subscription at Stripe; the license
keeps working to its end date.

## How it works

- **Start.** The server saves the purchase with the quoted price and calls
  `start_payment()`, which creates a Checkout session tagged with the
  purchase's IDs and returns a redirect step, or the widget step for the
  embedded form.
- **Verify.** The server reads the session's own status and metadata back
  from the API, so what the browser sends only locates the payment.
- **Webhooks.** Signature-checked events report completed and failed
  checkouts, paid renewal invoices, full refunds and cancelled subscriptions
  as `PaymentEvent`s; the server issues, extends, revokes or stops renewing
  the license, once per payment.

## Naming and trademarks

This is an official Smart License Server extension by Callismart: our own
implementation of Stripe's public API, released and supported by us.

"Stripe" names the payment service this extension connects to and is a
trademark of its owner. Callismart is not affiliated with, endorsed by, or
sponsored by Stripe. The service itself is provided under your own Stripe
account and remains governed by Stripe's own terms.

See [../README.md](../README.md) to build and install it.