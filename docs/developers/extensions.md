# Extensions

An extension adds features to Smart License Server without changing its code: routes, payment providers, app types, email providers, cache adapters, console commands, dashboard pages, event listeners. Extensions run in the app's own process, with the same access as the core, so install only ones you trust.

- [Layout](#layout)
- [Libraries](#libraries)
- [The entry class](#the-entry-class)
- [Lifecycle hooks](#lifecycle-hooks)
- [Database](#database)
- [What an extension can add](#what-an-extension-can-add)
- [Page slots](#page-slots)
- [Assets](#assets)
- [Install, enable, update](#install-enable-update)
- [Publish on a marketplace](#publish-on-a-marketplace)
- [Rules](#rules)

Official extensions and demonstrations are in [`official-extensions/`](https://github.com/CallismartLtd/smliser/tree/main/official-extensions): `dashboard-greeting` and `hello-dolly` (dashboard menus), `make-it-snow` (frontend assets), `example-pay` (a payment provider) and `markdown` (Composer libraries).

## Layout

```
acme-invoices/          The folder name is the slug.
  extension.json        Manifest.
  src/                  PHP source, PSR-4 mapped to "namespace".
  assets/               Optional public files (CSS, JS, images); no PHP.
  composer.json         Optional: the libraries it needs (see Libraries).
  vendor/               Optional: built by Composer; never load its autoload.php.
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

The app adds the namespace to its class loader; an extension needs no Composer autoloader of its own.

## Libraries

An extension that needs Composer libraries ships them, and the app loads them. There is one class loader, the app's.

```
acme-invoices/
  extension.json
  composer.json    "require": the libraries and the versions it accepts
  src/
  vendor/          built by `composer install --no-dev`; ship it in the package
```

**Never load `vendor/autoload.php`.** The app reads `vendor/composer/installed.json` and `composer.json` and compiles one class map for all enabled extensions. An extension that registers a class loader of its own is refused. One that still loads its own `vendor/autoload.php` is tolerated: the loader is removed after `register()` and a notice is logged.

PHP holds one class of each name per request, so each library loads once:

| The library is | What loads |
|---|---|
| shipped only by this extension | this extension's copy |
| shipped by the app | the app's copy, when its version fits what the extension asks for; otherwise the extension is refused |
| shipped by an extension that loads earlier | that extension's copy, when its version fits; otherwise this extension is refused |

"What the extension asks for" is the `require` of its `composer.json` and of the libraries it keeps. Without a `composer.json`, the shipped version's major version must match (`^` that version), so ship a `composer.json`. Extensions load in dependency order, then in the order they were enabled.

The check runs when an extension is installed (against the app), updated and enabled (against the app and the enabled extensions). A conflict is a clear message then, not a fatal error on a later request. An app update or a change to another extension can still break an enabled extension's libraries: it is then left out of each request, with the reason logged.

Also refused: a library outside `vendor/`, a path outside the extension folder, a class the app already loads (a renamed copy of a core library), a class inside another extension's namespace, and an extension namespace that overlaps one the app uses.

`composer.json` "autoload" is read too, relative to the extension folder: `psr-4` (namespaces), `classmap` and `files`.

**When versions conflict,** prefix the library into your namespace with [PHP-Scoper](https://github.com/humbug/php-scoper) or [Strauss](https://github.com/BrianHenryIE/strauss), and map the result with `classmap` in `composer.json`:

```json
{
    "autoload": { "classmap": [ "vendor-prefixed/" ] }
}
```

The app's libraries are listed in its `composer.lock`; prefer the versions it ships. `official-extensions/markdown` ships one library and shares another with the app.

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

On every request while the extension is enabled, `register()` runs for every enabled extension first, then `boot()`, in dependency order. The container builds the entry class, so its constructor may take core services.

Extensions load only in normal operation: never while the app is installing or upgrading. An extension that must also run while the site is in maintenance (for example a backup and restore extension) adds `"maintenance": true` to its manifest; it then loads in Maintenance mode too. Its dependencies must opt in as well, or it is skipped. An extension that throws is skipped for that request and logged; the others still load.

## Lifecycle hooks

Code that must run once, when the extension is enabled, disabled or removed, goes in optional hooks. Implement their interfaces on the entry class, beside `ExtensionInterface`:

```php
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Extensions\{
    ExtensionInterface, ExtensionActivationInterface,
    ExtensionDeactivationInterface, ExtensionUninstallInterface
};
use SmartLicenseServer\Schema\SchemaInstaller;

final class Extension implements ExtensionInterface, ExtensionActivationInterface,
    ExtensionDeactivationInterface, ExtensionUninstallInterface {

    public function register( Container $container ) : void {
        SchemaRegistry::instance()->add( InvoicesSchema::class );
    }

    public function boot( Container $container ) : void {}

    public function before_activation( Container $container ) : void {
        if ( ! extension_loaded( 'bcmath' ) ) {
            throw new \RuntimeException( 'Acme Invoices needs the PHP bcmath extension.' );
        }
    }

    public function after_activation( Container $container ) : void {
        $container->get( SchemaInstaller::class )->create( InvoicesSchema::class );
    }

    public function after_deactivation( Container $container ) : void {
        // Stop what you started; keep the data, the admin may enable it again.
    }

    public function uninstall( Container $container ) : void {
        $container->get( SchemaInstaller::class )->drop( InvoicesSchema::class );
        $container->get( Settings::class )->delete( 'acme_invoices_settings' );
    }
}
```

| Hook | Runs | If it throws |
|---|---|---|
| `before_activation()` | When the extension is enabled, after the app's own checks, before it is recorded as enabled. | The extension is not enabled; the admin sees the message. Use it to refuse. |
| `after_activation()` | Once it is recorded as enabled. Create tables, seed settings. | It is disabled again; the admin sees the message. |
| `after_deactivation()` | Once it is recorded as disabled. Cancel its jobs, clear its cache. | It stays disabled; the admin sees a warning. |
| `uninstall()` | When it is removed (disabled first), before its files are deleted. Drop its tables, delete its settings and files it wrote outside its folder. | Nothing is removed; the admin sees the message. |

The hooks run once, in the request that enables, disables or removes the extension, from the dashboard or the console. Enabling an enabled extension, disabling a disabled one and updating an extension run none. The app is booted and the database is ready; the extension's classes and libraries, and those of the extensions it depends on, can be loaded, but `register()` and `boot()` have not run for it in that request: get what a hook needs from the container. Make every hook safe to run twice; an admin can retry.

An extension that cannot be loaded when it is removed (a broken manifest, a dependency that was removed) is removed without its uninstall hook, with a warning.

## Database

Keep an extension's data in its own tables, created through the app's schema and query APIs, so it works on every database the app supports (MySQL, MariaDB, PostgreSQL, SQLite).

1. **Describe each table** with a class implementing `SmartLicenseServer\Schema\DatabaseSchemaInterface` (columns and constraints with `Callismart\DBPrism\Utils\Column` and `Constraint`; see `src/Schema/Definitions/` for the core's). Name tables after the extension (`acme_invoices`): lowercase letters, digits and underscores. The app adds its table prefix.
2. **Register it** with `SchemaRegistry::instance()->add( InvoicesSchema::class )` in `register()`. The app then knows the table: system health reports it when it is missing, and `TableName`-style lookups work through `SchemaRegistry::instance()->table_name( 'acme_invoices' )`. A core table name is refused.
3. **Create it** in `after_activation()` with `SchemaInstaller::create()`, and **drop it** in `uninstall()` with `SchemaInstaller::drop()`. Both skip what is already done and refuse core tables. To change a table in a later version, compare a version you store in your settings in `after_activation()` or `boot()`, and alter it with the query builder (`alter_table()`).
4. **Query it with the query builder** and the `Database` service, never with hand-written SQL:

   ```php
   $db    = $container->get( Database::class );
   $table = SchemaRegistry::instance()->table_name( 'acme_invoices' );
   $query = smliserQueryBuilder( $db->get_driver() )
       ->select( 'id', 'number', 'total' )
       ->from( $table )
       ->where( 'customer_id', '=', $customer_id )
       ->order_by( 'id', 'DESC' )
       ->limit( 20 );

   $rows = $db->get_results( $query->build(), $query->get_bindings() );
   $db->insert( $table, [ 'number' => 'INV-1', 'total' => 1250 ] );
   ```

   The builder writes the SQL of the database in use and binds every value. Engine-specific SQL (backticks, `AUTO_INCREMENT`, `ON DUPLICATE KEY`, `LIMIT x, y`) breaks on the others; values concatenated into SQL are an injection risk. Use `$db->transactional()` for several writes that belong together.

Never read or write the core's tables: their layout changes between versions. Use the core's models and services instead.

## What an extension can add

All from `boot()`.

| To add | Use |
|---|---|
| A route (JSON, a redirect, a file) | `$container->get( Router::class )->get( '/acme/hello', fn ( Request $r ) : Response => ... )`; also `post()`, `group()` with middleware. Routes an extension adds return a `Response`; the theme layer never runs for them. |
| A payment provider | `MonetizationRegistry::instance()->add( AcmePay::class )`. See [Monetization](../settings/monetization.md) and [Advanced — payment providers](../advanced/payment-providers.md). |
| A reaction to a sale | `EventDispatcher::instance()->listen( SaleProcessed::class, $listener )`. See [Monetization → Listening to sales](#). |
| An app type | `HostedAppsRegistry::instance()->add( AcmeApp::class )` (see `src/HostedApps/HostedAppsRegistry.php`). |
| An email provider | `EmailProvidersRegistry::instance()->add( AcmeMail::class )` (`src/Email/`). |
| A cache adapter | `CacheAdapterRegistry::instance()->add( AcmeCache::class )` (`src/Cache/`). |
| A console command | `CommandRegistry::instance()->add( AcmeCommand::class )` (`src/Console/`). |
| An admin page | `$container->get( AdminDashboardRegistry::class )->register()` / `add_submenu()`; register its capability with `AdminAreas::register_page()` (see [Permissions](#permissions)). |
| A client dashboard page | `$container->get( ClientDashboardRegistry::class )->register()` / `add_submenu()`, with a `visibility` callback. |
| Content in a declared page slot | `$container->get( SlotManager::class )->add()` with a `SlotContentInterface` object; see [Page slots](../slots.md). |
| Your own events | Extend `Events\AbstractEvent`, dispatch with `smliser_dispatch_event()` (or `_async()` for the job queue). |
| Background work | A job class run by the `callismart/background` queue. |
| A scheduled task | `$container->get( ScheduleRegistry::class )->add( static function ( Scheduler $scheduler ) : void { $scheduler->dispatch( MyJob::class )->daily_at( '03:00' ); } )` in `boot()`; tasks run on the app's cron, and their history is removed if the extension stops registering them. |

In the registries built on `AbstractRegistry` (monetization and email providers, cache adapters, app types) core entries win: an extension can add but never replace a core one.

## Permissions

An extension that adds an admin page or admin JSON action needs a capability of its own, registered in `boot()` (or `register()`) before it is used:

```php
use SmartLicenseServer\Admin\AdminAreas;
use SmartLicenseServer\Security\Permission\Capability;

Capability::register( 'backups', 'backups.manage', smliser__( 'Create and restore backups.' ) );
AdminAreas::register_page( 'backups', 'backups.manage' );
AdminAreas::register_actions( [ 'backups-*', 'backup-*' ], 'backups.manage' );
```

- `Capability::register( $domain, $capability, $description )` adds the capability to the app's list. The name must start with `$domain . '.'`, use lowercase letters, digits and underscores, and not redefine a built-in capability. `system_admin` receives every registered capability automatically; other roles can be granted it like any other capability.
- `AdminAreas::register_page( $page, $capability )` maps an admin menu key (the key passed to `AdminDashboardRegistry`) to its capability. A core page cannot be changed.
- `AdminAreas::register_action( $pattern, $capability )` / `register_actions( $patterns, $capability )` map admin JSON action paths (the part after `admin/json/`, with `*` wildcards, `fnmatch()`, `FNM_PATHNAME`) to the capability. A core action/pattern or an overlapping registered pattern is refused; the first matching registered pattern is used.

Anything not registered stays the system administrator's alone, and the permission is checked on every page and every admin JSON request.

## Maintenance

An extension with `"maintenance": true` loads while the site is in Maintenance mode, including the console and cron requests, so an administrator can use it when normal pages are unavailable. Keep it maintenance-safe: only opt in extensions that must work while other extensions and normal routing are unavailable, and expect core tables to be up to date only after an upgrade finishes. Extensions are never loaded in Installation mode.

## Page slots

Slots let extensions contribute HTML at explicitly declared locations in admin, client-dashboard, and public templates. They are separate from events: the page chooses the location and supplies the context. Built-in slot locations follow the template path dot notation plus a position name, such as `admin.contents.license.index.before-content` or `pages.repository.app.after-content`; the full list, with each location and its context, is in [Page slots reference](../slots.md).

Implement `SmartLicenseServer\Templates\SlotContentInterface` and register an instance during the extension's `boot()`:

```php
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Templates\SlotContentInterface;
use SmartLicenseServer\Templates\SlotManager;

final class AppNotice implements SlotContentInterface {
    public function render( array $context ) : string {
        return '<p>' . escHtml( $context['card']['name'] ) . '</p>';
    }
}

// Inside the extension's boot(Container $container):
$container->get( SlotManager::class )->add(
    'pages.repository.app.after-content',
    $container->get( AppNotice::class ),
    10
);
```

An admin or themed PHP template declares its location with:

```php
<?php $this->slot( 'admin.contents.index.after-content', $data ); ?>
```

Use the naming pattern for new slots (`<template dot path>.<position>` with `before-content` and `after-content` for ordinary templates), and document each slot's location and context in [docs/slots.md](../slots.md). An unregistered slot prints nothing. Multiple contents render in ascending priority and, for equal priorities, registration order. `SlotManager::render()` returns the HTML instead of printing it; `remove( $name, $content )` removes that object's registrations from a slot. The manager is shared for the request, so extensions and templates use the same registrations.

Extensions run trusted PHP, and the slot prints the HTML they return without escaping it again. Content implementations must translate their own strings, escape dynamic values for their output context, and check any permissions needed for their content or actions. Pages should pass only the context appropriate for their audience. Renderers should avoid side effects: a themed page may be rendered again if the active theme fails. Exceptions from slot content propagate to the template renderer.

## Assets

Files in `assets/` are published to `public/extensions/<slug>/` when the extension is installed (`smliser extension publish` publishes them again), so they are served at `/extensions/<slug>/...`. Build their URLs with `URLManager::extensions_url()`, never by hand, so a host that serves them elsewhere keeps working:

```php
$url = $urlmanager->extensions_url( 'acme-invoices/js/invoice.js', [ 'version' => '1.2.0' ] );
```

Register them on the `AssetsManager` to load them on themed pages, or hand the URL to the API that asks for one (a payment provider's widget script or icon, for example). Don't add a route that reads a file from `assets/` and returns it: the published copy is already served without PHP.

### Extension card image

The installed extension card in **Admin → Modules → Extensions** looks for a preview image in the extension's `assets/` directory, in this order:

```text
screenshot.png
screenshot.jpg
screenshot.webp
screenshot.svg
```

The first file found is shown and published at `/extensions/<slug>/screenshot.<ext>`. If none is present, the card uses the extension name's initial. This preview convention is separate from icons returned by payment providers or other extension APIs.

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

A package is a ZIP holding one folder named after the slug. `official-extensions/build` writes its `.sha256` checksum; it writes the `.sha256.sig` signature only when given a trusted signing key. Without a valid signature, use `--trust-unsigned` only for packages you trust. Installing never enables. Installed extensions live in `storage/extensions/`; the enabled list in `storage/extensions.json`.

## Publish on a marketplace

A server running the Smliser Official Marketplace extension hosts extensions as apps of the type **Smliser Extensions**, with the extension slug as the app slug. It signs each uploaded package with its `SMLISER_ATTESTATION_SIGNING_KEY`; installations that trust that key install by slug and get updates with `smliser extension update`.

## Rules

- Use the core's APIs, never its tables: the schema changes between versions. Store your own data in your own tables or in settings.
- Register your tables with `SchemaRegistry`, create them on activation and drop them on uninstall (`SchemaInstaller`), and run every query through the query builder and the `Database` service ([Database](#database)).
- Clean up after yourself in the uninstall hook: tables, settings, files outside your folder, scheduled jobs.
- Check permissions in every route and action that changes data (`Guard`, `Principal::can()`), and protect browser forms with the CSRF middleware, as the core does.
- Escape output with `escHtml()`, `escAttr()`, `escUrl()`.
- The `smliser` text domain and its catalogs are the core's: ship your own translations for your strings.
- Do not branch on the host environment; read configuration from settings.
