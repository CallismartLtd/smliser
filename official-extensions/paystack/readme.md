# Paystack

An on-site monetization provider for Smart License Server: our own
implementation of the public Paystack API. Buyers pay on the server's
checkout page through Paystack's inline checkout; the server issues the
license once Paystack confirms the payment.

Requires Smart License Server 0.6.2 or later (the on-site provider contract
in the monetization documentation).

## Set up

1. Install and enable the extension.
2. In **Admin → Settings → Monetization → Paystack**, enter the live and
   test public and secret keys from your Paystack dashboard, and choose the
   checkout icon, listing description and currencies buyers can pay in. Leave
   the currencies unselected to allow every currency Paystack supports. Keep
   **Test mode** ticked until you are ready for live payments.
3. In Paystack, send webhooks to the URL shown under the secret key fields.
4. On a pricing tier, give it a price in a currency Paystack charges (for
   example NGN, GHS, KES, ZAR or USD) and tick **Paystack** under **Ways to
   pay**. The offer has no fields of its own: Paystack charges the tier's
   price.

## Recurring tiers

When a tier has **Renews automatically** ticked and the buyer pays with
Paystack, the extension bills them with a Paystack plan for the tier's
amount, currency and term. It creates the plan through the API the first
time it is needed and remembers it. The license term must be one Paystack
can bill: daily, weekly, monthly, quarterly, every six months or annually.
Other terms are charged once and renewed by hand. Buyers can stop automatic
renewal from **My licenses**, which disables the subscription at Paystack;
the license keeps working to its end date.

## How it works

- **Start.** The server saves the purchase with the quoted price and calls
  `start_payment()`, which initializes the transaction through the API and
  returns the widget step: this extension's `checkout.js` opens Paystack's
  inline checkout with the access code. The reference is
  `<checkout ID>-<random>`, so every attempt has its own.
- **Verify.** The server verifies the purchase's own reference through the
  API, so what the browser sends only locates the payment.
- **Webhooks.** Signature-checked events (`x-paystack-signature`) are
  verified through the API and reported as `PaymentEvent`s: payments,
  renewals, refunds and cancelled subscriptions. The server issues,
  extends, revokes or stops renewing the license, once per payment.

## Naming and trademarks

This is an official Smart License Server extension by Callismart: our own
implementation of Paystack's public API, released and supported by us.

"Paystack" names the payment service this extension connects to and is a
trademark of its owner. Callismart is not affiliated with, endorsed by, or
sponsored by Paystack. The service itself is provided under your own
Paystack account and remains governed by Paystack's own terms.

