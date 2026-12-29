# Publishing

**Publishing** means making an application available for download or purchase: setting its status to active, adding pricing tiers, and choosing which providers sell them.

## Pricing tiers

A pricing tier is one thing an application sells: the license template (term, sites, features, start date) and its pricing (free or paid, in one or more currencies).

### Tier fields

| Field | Meaning |
|---|---|
| **Name** | What buyers see: "Pro", "Agency". |
| **Term** | How long a license lasts: days, months, years, or lifetime. |
| **Sites** | How many sites one license activates on (or unlimited). |
| **Features** | Feature flags copied onto the license; your application reads them. |
| **Start date** | Optional. Licenses issued before this date start on it instead of when issued (a launch date, a pre-sale). Licenses issued after it start when issued. |
| **Pricing** | Free, or paid with a price list: one price per currency (for example `USD 49.00`). A paid tier with no price is not for sale. |
| **Recurring** | For a paid tier with a term: bill automatically every term where the provider supports it. |
| **Offers** | The providers that sell this tier, each with its own fields. |
| **Status** | Active (for sale) or archived (no new sales; existing licenses keep working). |

Prices are stored in minor units (cents, kobo) with an ISO 4217 currency code, so `USD 49.00` is `4900 USD`. When checkout starts, the price the buyer was shown is saved on the purchase; a later price change never changes what that buyer owes.

### Providers on a tier

A tier is not bound to one provider. Every provider with an offer on the tier is listed on its checkout page, and the buyer chooses.

| Provider | How the buyer pays |
|---|---|
| **Manual payment** (on-site, built in) | Pays outside the system (bank transfer), uploads a receipt; an administrator confirms it. |
| **Remote store** (remote, built in) | Buys on an external store; the store calls the REST Licensing API to issue the license. |
| Extension providers | Added by extensions; appear on checkout when configured and ready. |

### Free tiers

A free tier has no price and needs no provider. The checkout page offers **Get it free**: the buyer signs in with a verified email address and the license is issued at once. Each account gets one license per free tier, so a free tier with a short term is a **trial** that cannot be claimed again.

## Creating a tier

1. Open the application's page in the client dashboard (**Apps → your app → Monetization**).
2. Click **Add tier**.
3. Fill in the fields above.
4. Choose the providers that sell this tier.
5. Set the tier to **Active**.
6. Save.

## The checkout page

The checkout page for a tier is at `/checkout/<tier ID>`. It shows:

- The tier, its price, and the ways to pay (each on-site offer whose provider is configured and can charge one of the tier's currencies; remote offers shown as "Buy at <store>" links).
- For guests: name and email fields.

When the buyer chooses a provider and currency, the server creates a purchase with the quoted price and template, and asks the provider to start the payment. The provider answers with one of three payment steps:

| Step | What happens |
|---|---|
| `redirect` | The buyer is sent to the provider's payment page and returns to the purchase page. |
| `widget` | The provider's script opens its payment widget on the checkout page. |
| `review` | The buyer pays outside the system and uploads proof (a receipt); an administrator reviews it. |

## Purchase review

Administrators review pending purchases from **Admin → Licenses → Purchases**. App owners see their apps' purchases in the client dashboard.

| Action | When | Effect |
|---|---|---|
| Check with provider | On-site providers with a lookup | Asks the provider again; issues the license if paid and the amount matches. |
| Confirm payment | Any pending or started purchase | The reviewer confirms the payment; issues the license at the quoted price. |
| Reject | Purchases awaiting review | Needs a reason, emailed to the buyer. Can still be confirmed later. |
| Add a note | Any | Internal, or also emailed to the buyer. |
| Delete | Only purchases that never reached a payment | Removes the record. |

## Subscriptions and renewals

A tier with a term (not lifetime) is renewed in one of two ways:

- **Automatic renewal** — the provider manages the subscription. Each time it charges the buyer, it reports a renewal, and the server moves the license's end by one term.
- **Manual renewal** — the buyer pays one term at a time. Before or after the license ends, the buyer chooses **Renew** in **My licenses**: a checkout for the same tier that extends the same license by one term.

On a recurring tier's checkout page, each way to pay says which of the two it is.

A refund revokes the license. An administrator can reinstate it.

## Who manages what

| Where | Who | Can |
|---|---|---|
| Admin → Settings → Monetization | System administrator | Configure providers (API keys, webhook secrets). Keys never reach app owners. |
| Client dashboard → Apps → Monetization | The app's owner, or an organization member whose role allows it | Add, edit, and archive tiers: template, prices, offers; start and stop selling. |
| Client dashboard → My purchases / My licenses | Buyers | Check pending payments, cancel unpaid purchases, renew licenses, stop automatic renewal. |

## Related guides

- [Releases](releases.md)
- [Licenses](licenses.md)
- [Settings — monetization](../settings/monetization.md)
- [Advanced — payment providers](../advanced/payment-providers.md)
