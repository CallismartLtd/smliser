# Official extensions

Installable extensions maintained with Smart License Server. Some are small
extensions that demonstrate the extension lifecycle; the payment providers
are official integrations intended for real installations.

| Extension | What it adds |
|---|---|
| [`dashboard-greeting`](dashboard-greeting) | A time-aware, animated greeting in the admin dashboard's top menu. |
| [`make-it-snow`](make-it-snow) | A reduced-motion-aware snow effect on every themed frontend page. |
| [`example-pay`](example-pay) | A demonstration monetization provider with a hosted checkout and signed webhooks. |
| [`flutterwave`](flutterwave) | An installable provider extension for Flutterwave hosted checkout, recurring plans, and verified payment webhooks. |
| [`paystack`](paystack) | An installable provider extension for Paystack hosted checkout, recurring plans, and verified payment webhooks. |
| [`stripe`](stripe) | An installable provider extension for Stripe Checkout, recurring subscriptions, and verified payment webhooks. |
| [`paypal`](paypal) | An installable provider extension for PayPal Orders, subscriptions, and verified payment webhooks. |
| [`hello-dolly`](hello-dolly) | A rotating quote in the admin and client dashboards. |
| [`markdown`](markdown) | A page at `/markdown/hello` rendered with a Composer library the extension ships, beside one it shares with the app. |

## Naming and trademarks

The payment provider extensions are official Smart License Server
implementations of the providers' public APIs, written, released and
supported by Callismart. They are not affiliated with, endorsed by, or
sponsored by the providers they name. Each provider name refers only to the
payment service that extension connects to, and each one ships the full
disclaimer in its own readme.

## How an extension is laid out

```
dashboard-greeting/
  extension.json   slug, name, version, entry class, PSR-4 namespace, source folder
  src/             PHP classes; the entry class implements ExtensionInterface
  composer.json    optional: libraries the extension needs (see markdown)
  vendor/          optional: built by Composer; the app loads its classes
```

The folder name must equal the slug. The entry class gets two calls on every
request while the extension is enabled: `register()` for every enabled
extension first (bind services), then `boot()` (use them, e.g. add routes to
`SmartLicenseServer\Routing\Router`). Extensions listed in `depends` are
loaded first.

## Build

```sh
official-extensions/build
```

Writes `official-extensions/dist/<slug>/<slug>-1.0.0.zip` for each one. For an
extension with a `composer.json` it first runs `composer install --no-dev`,
so Composer must be installed. A ZIP holds a
single folder named after the slug, which the installer requires. The build
also writes `<slug>-<version>.sha256` beside the ZIP, matching the installer’s
package-verification convention. Builds are unsigned by default;
to sign the checksums, provide a key trusted by the target installation:

```sh
official-extensions/build --sign-key=/path/to/trusted-ed25519-key
```

`SMLISER_SIGNING_KEY` can be set to the key-file path instead. The matching
public key must be listed in the target installation's
`ReleaseSignature::PUBLIC_KEYS`; otherwise, install an unsigned local build
with `--trust-unsigned`. Never commit or distribute the private key.

## Install and try them

Unsigned ZIPs require you to confirm that you trust them: in **Admin →
Extensions** when uploading, or with `--trust-unsigned`:

```sh
smliser extension install official-extensions/dist/dashboard-greeting/dashboard-greeting-1.0.0.zip --trust-unsigned
smliser extension install official-extensions/dist/make-it-snow/make-it-snow-1.0.0.zip --trust-unsigned
smliser extension list
```

Installing does not enable them. Enable the extensions:

```sh
smliser extension enable dashboard-greeting
smliser extension enable make-it-snow
smliser extension enable hello-dolly
```

Open the admin dashboard and any themed frontend page. Then:

```sh
smliser extension disable make-it-snow
smliser extension disable hello-dolly
smliser extension disable dashboard-greeting
smliser extension remove make-it-snow
smliser extension remove hello-dolly
smliser extension remove dashboard-greeting
```

To try an update, raise `version` in an `extension.json`, build again and
install the new ZIP with `--trust-unsigned --replace`.

## Publish them on a marketplace

On a server running the
[Smliser Official Marketplace](https://github.com/CallismartLtd/smliser-marketplace)
extension, add each as a hosted app of the type **Smliser Extensions**, with
its slug as the app slug, and upload its ZIP. The server signs the package
with its `SMLISER_ATTESTATION_SIGNING_KEY`; installations then install them by
slug:

```sh
smliser extension install dashboard-greeting
```

An installation accepts them only when that key is the one it trusts for the
marketplace.
