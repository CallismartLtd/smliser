# Example extensions

Small extensions that show how a Smart License Server extension is built,
and let you try installing, enabling, depending on, disabling and removing
one. The greeters change no data; Example Notes creates a table when enabled
and drops it when removed; Example Pay issues licenses from the
webhooks you send it.

| Extension | What it adds |
|---|---|
| [`example-greeter`](example-greeter) | A public text page at `/example-greeter/hello`. |
| [`example-greeter-addon`](example-greeter-addon) | A page at `/example-greeter/addon` that uses a class from `example-greeter`, which it declares in `depends`. |
| [`example-pay`](example-pay) | A monetization provider with a hosted checkout and signed webhooks: how an extension sells license tiers. |
| [`flutterwave`](flutterwave) | An installable provider extension for Flutterwave hosted checkout, recurring plans, and verified payment webhooks. |
| [`example-notes`](example-notes) | A table of its own and the lifecycle hooks: created on activation, dropped on removal, queried with the query builder; lists notes at `/example-notes`. |
| [`example-markdown`](example-markdown) | A page at `/example-markdown/hello` rendered with a Composer library the extension ships, beside one it shares with the app. |

## How an extension is laid out

```
example-greeter/
  extension.json   slug, name, version, entry class, PSR-4 namespace, source folder
  src/             PHP classes; the entry class implements ExtensionInterface
  composer.json    optional: libraries the extension needs (see example-markdown)
  vendor/          optional: built by Composer; the app loads its classes
```

The folder name must equal the slug. The entry class gets two calls on every
request while the extension is enabled: `register()` for every enabled
extension first (bind services), then `boot()` (use them, e.g. add routes to
`SmartLicenseServer\Routing\Router`). Extensions listed in `depends` are
loaded first.

## Build

```sh
sample-extensions/build
```

Writes `sample-extensions/dist/<slug>/<slug>-1.0.0.zip` for each one. For an
extension with a `composer.json` it first runs `composer install --no-dev`,
so Composer must be installed. A ZIP holds a
single folder named after the slug, which the installer requires. The build
also writes `<slug>-<version>.sha256` beside the ZIP, matching the installer’s
package-verification convention. Builds are unsigned by default;
to sign the checksums, provide a key trusted by the target installation:

```sh
sample-extensions/build --sign-key=/path/to/trusted-ed25519-key
```

`SMLISER_SIGNING_KEY` can be set to the key-file path instead. The matching
public key must be listed in the target installation's
`ReleaseSignature::PUBLIC_KEYS`; otherwise, install an unsigned local build
with `--trust-unsigned`. Never commit or distribute the private key.

## Install and try them

Unsigned ZIPs require you to confirm that you trust them: in **Admin →
Extensions** when uploading, or with `--trust-unsigned`:

```sh
smliser extension install sample-extensions/dist/example-greeter/example-greeter-1.0.0.zip --trust-unsigned
smliser extension install sample-extensions/dist/example-greeter-addon/example-greeter-addon-1.0.0.zip --trust-unsigned
smliser extension list
```

Installing does not enable them. Enable the add-on first to see it refused,
then enable both:

```sh
smliser extension enable example-greeter-addon   # refused: needs example-greeter
smliser extension enable example-greeter
smliser extension enable example-greeter-addon
```

Open `/example-greeter/hello` and `/example-greeter/addon`. Then:

```sh
smliser extension disable example-greeter        # refused: the add-on needs it
smliser extension disable example-greeter-addon
smliser extension disable example-greeter
smliser extension remove example-greeter-addon
smliser extension remove example-greeter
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
smliser extension install example-greeter
```

An installation accepts them only when that key is the one it trusts for the
marketplace.
