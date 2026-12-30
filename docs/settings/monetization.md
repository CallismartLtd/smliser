# Monetization settings

**Settings → Monetization** configures the payment providers that can sell licenses on this site. The server never holds money: a provider takes the payment and proves it, and the server turns that proof into a license.

## Providers

Two kinds of provider exist:

| Kind | Where the buyer pays | Examples |
|---|---|---|
| **On-site** | On this server's checkout page | Manual payment (built in); extensions can add more |
| **Remote** | In another system: a WooCommerce store, a marketplace | Remote store (built in) |

On-site providers come from extensions, except **Manual payment** (`local`), which is built in: the buyer pays outside any system (bank transfer), uploads a receipt, and an administrator confirms it.

There is exactly one remote provider, **Remote store** (`remote`), built in. A remote store needs no code on this server: it authenticates with a service account and calls the REST Licensing API.

## Configuring providers

1. Open **Settings → Monetization**.
2. Each provider card shows its name, icon, and how buyers pay.
3. Click a provider to configure its settings (API keys, webhook secrets, etc.).
4. Save.

Providers that charge in several currencies, such as Flutterwave and Paystack,
let you choose which of their supported currencies buyers can pay in. Providers
only offer a checkout for tiers priced in the chosen currencies.

Provider settings are edited by the system administrator. Keys never reach app owners.

## Manual payment instructions

Manual payment's payment instructions come from three places, the first one given winning:

1. The tier's own instructions (the offer's "Use different payment instructions for this tier" box).
2. The application's instructions (given once in the app's payment settings).
3. The site-wide default in **Settings → Monetization**.

Give the site-wide instructions once here; individual apps and tiers can override them.

## Remote store

A remote store needs no code on this server:

1. Create a service account for the app's owner (**Admin → Accounts → Service accounts**) and give its key to the store. The account must be allowed to work on the app.
2. On a tier, tick **Remote store**, choose that service account, and give the store's product link and price (both only for display on the checkout page).
3. When the store confirms a sale, it calls `POST /smliser/v1/licensing/licenses` with its service account, the tier ID, and its own order reference. The server issues the license from the tier's template.

A store can only see and change the licenses it issued.

## Who manages what

| Where | Who | Can |
|---|---|---|
| Admin → Settings → Monetization | System administrator | Configure providers (API keys, webhook secrets). Keys never reach app owners. |
| Client dashboard → Apps → Monetization | The app's owner, or an organization member whose role allows it | Add, edit, and archive tiers: template, prices, offers; start and stop selling. |
| Client dashboard → App licenses | Same | Issue a license by hand, edit, suspend, revoke, delete it, free a site. |
| Admin dashboard | System administrator, platform roles | Everything above, for every app, plus purchase review. |

## Related guides

- [Application owners — publishing](../application-owners/publishing.md)
- [Developers — REST API — licensing](../developers/api/licensing.md)
- [Advanced — payment providers](../advanced/payment-providers.md)
