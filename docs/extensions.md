# Extensions

An extension adds features to Smart License Server without changing its
code: routes, payment providers, app types, email providers, cache
adapters, console commands, dashboard pages, event listeners. Extensions
run in the app's own process, with the same access as the core, so install
only ones you trust.

- [Layout](#layout)
- [The entry class](#the-entry-class)
- [What an extension can add](#what-an-extension-can-add)
- [Assets](#assets)
- [Install, enable, update](#install-enable-update)
- [Publish on a marketplace](#publish-on-a-marketplace)
- [Rules](#rules)

Working examples are in [`sample-extensions/`](../sample-extensions):
`example-greeter` (a route), `example-greeter-addon` (a dependency) and
`example-pay` (a payment provider).

## Layout

```
acme-invoices/          The folder name is the slug.
  extension.json        Manifest.
  src/                  PHP source, PSR-4 mapped to "namespace".
  assets/               Optional public files (CSS, JS, images); no PHP.
```

`extension.json`:

```json
{
  "slug": "acme-invoices",
  "name": "Acme Invoices",
  "version": "1.0.0",
  "entry": "Acme\\Invoices\\Extension",
  "namespace": "Acme\\Invoices\\",
  "source": "src",
  "requires": "0.6.0",
  "depends": [ "acme-core" ],
  "description": "Sends invoices for license sales.",
  "author": "Acme"
}
```

| Key | Required | |
|---|---|---|
| `slug` | yes | Lowercase letters, digits, hyphens. Equals the folder name. |
| `name`, `version` | yes | |
| `entry` | yes | The class implementing `ExtensionInterface`, inside `namespace`. |
| `namespace` | yes | PSR-4 prefix, ending with `\\`. Cannot be inside `SmartLicenseServer\`. |
| `source` | no | Source folder, default `src`. |
| `requires` | no | Lowest app version supported. |
| `depends` | no | Slugs of extensions that must be enabled; they load first. |
| `description`, `author` | no | Shown in **Admin → Modules → Extensions**. |

The app adds the namespace to its class loader; an extension needs no
Composer autoloader of its own. Bundle any library it needs under its own
namespace.

## The entry class

```php
namespace Acme\Invoices;

use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;

final class Extension implements ExtensionInterface {

    public function register( Container $container ) : void {
        // Bind services only. The database, the cache and other extensions are not ready.
        $container->singleton( InvoiceMailer::class, fn () => new InvoiceMailer() );
    }

    public function boot( Container $container ) : void {
        // Everything is ready: add routes, providers, listeners.
    }
}
```

On every request while the extension is enabled, `register()` runs for every
enabled extension first, then `boot()`, in dependency order. The container
builds the entry class, so its constructor may take core services.

Extensions load only in normal operation: not while the app is installing,
upgrading or in maintenance. An extension that throws is skipped for that
request and logged; the others still load.

## What an extension can add

All from `boot()`.

| To add | Use |
|---|---|
| A route (JSON, a redirect, a file) | `$container->get( Router::class )->get( '/acme/hello', fn ( Request $r ) : Response => ... )`; also `post()`, `group()` with middleware. Routes an extension adds return a `Response`; the theme layer never runs for them. |
| A payment provider | `MonetizationRegistry::instance()->add( AcmePay::class )`. See [monetization.md](monetization.md). |
| A reaction to a sale | `EventDispatcher::instance()->listen( SaleProcessed::class, $listener )`. See [monetization.md](monetization.md#listening-to-sales). |
| An app type | `HostedAppsRegistry::instance()->add( AcmeApp::class )` (see `src/HostedApps/HostedAppsRegistry.php`). |
| An email provider | `EmailProvidersRegistry::instance()->add( AcmeMail::class )` (`src/Email/`). |
| A cache adapter | `CacheAdapterRegistry::instance()->add( AcmeCache::class )` (`src/Cache/`). |
| A console command | `CommandRegistry::instance()->add( AcmeCommand::class )` (`src/Console/`). |
| An admin page | `$container->get( AdminDashboardRegistry::class )->register()` / `add_submenu()`; gate it with a capability. |
| A client dashboard page | `$container->get( ClientDashboardRegistry::class )->register()` / `add_submenu()`, with a `visibility` callback. |
| Your own events | Extend `Events\AbstractEvent`, dispatch with `smliser_dispatch_event()` (or `_async()` for the job queue). |
| Background work | A job class run by the `callismart/background` queue. |

In the registries built on `AbstractRegistry` (monetization and email
providers, cache adapters, app types) core entries win: an extension can add
but never replace a core one.

## Assets

Files in `assets/` are published to `public/extensions/<slug>/` when the
extension is installed (`smliser extension publish` publishes them again),
so they are served at `/extensions/<slug>/...`. Register them on the
`AssetsManager` to load them on themed pages.

## Install, enable, update

From **Admin → Modules → Extensions**, or the console:

```sh
smliser extension install acme-invoices                         # from the marketplace
smliser extension install ./acme-invoices-1.0.0.zip             # needs .sha256 and .sha256.sig beside it
smliser extension install ./acme-invoices-1.0.0.zip --trust-unsigned
smliser extension enable acme-invoices                          # loads on the next request
smliser extension disable acme-invoices                         # refused while an enabled extension depends on it
smliser extension update --all
smliser extension remove acme-invoices
```

A package is a ZIP holding one folder named after the slug
(`sample-extensions/build` makes them). Installing never enables. Installed
extensions live in `storage/extensions/`; the enabled list in
`storage/extensions.json`.

## Publish on a marketplace

A server running the Smliser Official Marketplace extension hosts
extensions as apps of the type **Smliser Extensions**, with the extension
slug as the app slug. It signs each uploaded package with its
`SMLISER_ATTESTATION_SIGNING_KEY`; installations that trust that key install
by slug and get updates with `smliser extension update`.

## Rules

- Use the core's APIs, never its tables: the schema changes between
  versions. Store your own data in your own tables (create them on boot when
  missing, with your own version) or in settings.
- Check permissions in every route and action that changes data
  (`Guard`, `Principal::can()`), and protect browser forms with the CSRF
  middleware, as the core does.
- Escape output with `escHtml()`, `escAttr()`, `escUrl()`.
- The `smliser` text domain and its catalogs are the core's: ship your own
  translations for your strings.
- Do not branch on the host environment; read configuration from settings.
