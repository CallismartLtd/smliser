# PayPal

An on-site monetization provider for Smart License Server: our own
implementation of the public PayPal REST API. Buyers pay on the server's
checkout page; the server issues the license once PayPal confirms the
payment.

Requires Smart License Server 0.6.2 or later (the on-site provider contract
in [docs/monetization.md](../../docs/monetization.md)).

## Set up

1. Install and enable the extension.
2. In **Admin → Settings → Monetization → PayPal**, enter the client ID and
   secret of a REST app from your PayPal developer dashboard, and the ID of
   a webhook for the URL the settings show.
3. Keep **Sandbox** ticked to trade against PayPal's sandbox; untick it for
   live payments.
4. On a pricing tier, give it a price in a currency PayPal charges and tick
   **PayPal** under **Ways to pay**. The offer has no fields of its own:
   PayPal charges the tier's price.

## Checkout

A one-time order renders PayPal's Buttons on the checkout page through this
extension's `checkout.js`, and the order is captured when the server
verifies it. A subscription goes to PayPal's approval URL instead, and so
does a one-time order when the SDK cannot load or there is no panel, so the
buyer still pays.

## Recurring tiers

When a tier has **Renews automatically** ticked and the buyer pays with
PayPal, the extension subscribes them to a PayPal billing plan for the
tier's amount, currency and term. It creates the plan through the API the
first time it is needed and remembers it. Each recurring payment arrives as
a webhook and extends the license by one term; a cancelled, suspended or
expired subscription stops automatic renewal. Buyers can stop renewal from
**My licenses**.

## How it works

- **Start.** The server saves the purchase with the quoted price and calls
  `start_payment()`, which creates the PayPal order, tagged with the
  purchase's IDs, and returns the widget step for its Buttons, or the
  approval URL for a subscription.
- **Verify.** The server reads the order or capture back from the API and
  checks its amount, so what the browser sends only locates the payment.
- **Webhooks.** Events for approved orders, completed captures, recurring
  sale payments and cancelled subscriptions are verified through the API and
  reported as `PaymentEvent`s; the server issues, extends or stops renewing
  the license, once per payment.

## Naming and trademarks

This is an official Smart License Server extension by Callismart: our own
implementation of PayPal's public API, released and supported by us.

"PayPal" names the payment service this extension connects to and is a
trademark of its owner. Callismart is not affiliated with, endorsed by, or
sponsored by PayPal. The service itself is provided under your own PayPal
account and remains governed by PayPal's own terms.

See [../README.md](../README.md) to build and install it.