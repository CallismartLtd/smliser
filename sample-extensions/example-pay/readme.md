# Example Pay

An example on-site monetization provider: a starting point for a real one,
not a payment method. It shows the provider contracts an extension uses to
take payments on the server's checkout page:

- `OnsiteProviderInterface` (through `PaymentWebhookInterface`): the buyer
  picks "Example Pay" on `/checkout/<tier ID>`. The server quotes the tier's
  price, saves the purchase and calls `start_payment()`, which sends the
  buyer to the platform's payment page (a redirect step). When the buyer
  returns, or presses "Check payment", the server calls `verify_payment()`,
  which looks the payment up through the platform's API. `get_icon()` and
  `get_description()` label the option at checkout: the icon is
  `assets/icon.svg`, which the server publishes with the extension, so
  `URLManager::extensions_url( 'example-pay/icon.svg' )` serves it without a
  route.
- `PaymentWebhookInterface`: the platform's signed webhooks, posted to
  `/smliser/v1/monetization/webhooks/example-pay`, become `PaymentEvent`s.
  The server checks the amount against the quote and issues, renews or
  revokes the license, once per payment.
- `SubscriptionProviderInterface`: recurring tiers are billed by the
  platform; buyers can stop automatic renewal from **My licenses**.

The provider never decides the price and never issues a license: it
charges what the request says and reports what was paid. Replace the
marked platform calls in `ExamplePayProvider` with a real platform's API.
See [docs/monetization.md](../../docs/monetization.md).

Try a webhook (with the secret set to `s3cret` in **Admin → Settings →
Monetization**, and `<checkout ID>` taken from a purchase started with
Example Pay):

```sh
body='{"id":"evt_1","type":"payment.succeeded","checkout_id":"<checkout ID>","payment":"pay_1","amount_minor":4900,"currency":"USD"}'
sig=$(printf '%s' "$body" | openssl dgst -sha256 -hmac s3cret | sed 's/^.* //')
curl -X POST https://your-site/smliser/v1/monetization/webhooks/example-pay \
  -H 'Content-Type: application/json' -H "X-Example-Signature: sha256=$sig" -d "$body"
```
