# Example Pay

An example monetization provider. It shows the two optional provider
contracts an extension uses to sell license tiers:

- `CheckoutProviderInterface`: buyers following a tier's "buy" link
  (`/checkout/<tier ID>`) are sent to the provider's checkout page.
- `WebhookProviderInterface`: the platform's signed webhooks, posted to
  `/smliser/v1/monetization/webhooks/example-pay`, become sale events. The
  core issues, renews, revokes or marks the license, once per sale.

It takes no payment: its checkout page is a placeholder URL from its
settings. Replace the two marked parts of `ExamplePayProvider` with a real
platform's API. See [docs/monetization.md](../../docs/monetization.md).

Try a webhook (with the secret set to `s3cret` in **Admin → Monetization**):

```sh
body='{"id":"evt_1","type":"order.paid","order":"ord_1","tier_id":4,"email":"buyer@example.com","name":"Ada"}'
sig=$(printf '%s' "$body" | openssl dgst -sha256 -hmac s3cret | sed 's/^.* //')
curl -X POST https://your-site/smliser/v1/monetization/webhooks/example-pay \
  -H 'Content-Type: application/json' -H "X-Example-Signature: sha256=$sig" -d "$body"
```
