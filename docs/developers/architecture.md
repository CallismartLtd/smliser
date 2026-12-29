# Architecture

Smart License Server is a standalone PHP application with a pluggable architecture. It runs as a web app and a CLI tool, and other hosts can plug into it through the `Environment` abstraction.

## The big picture

Every web request goes through `HttpDispatcher`, which registers routes on the core router and dispatches them through middleware pipelines. Routes come in two kinds:

- **Themed pages** — a handler returns a `View` (a template name, data, status, and title), and the active theme renders it into HTML. The admin dashboard, client dashboard, repository, checkout, and auth pages are themed pages.
- **Actions and endpoints** — a handler returns its own `Response` (usually JSON). The theme layer is never built for these requests. Admin JSON actions, client JSON actions, checkout actions, file downloads, and REST API endpoints are actions.

```
request → HttpDispatcher → route → middleware → handler → View or Response → theme (pages only)
```

## Major subsystems

| Subsystem | What it does | Lives in |
|---|---|---|
| **Environment** | Dependency injection container; hosts plug in by extending `Environment` and binding infrastructure. | `src/Environment.php` |
| **HttpDispatcher** | Registers routes, runs middleware, dispatches requests. | `src/Environments/Application/Web/HttpDispatcher.php` |
| **Admin dashboard** | Pages and JSON actions for platform roles; organized into areas (repository, licenses, accounts, broadcasts). | `src/Admin/` |
| **Client dashboard** | Pages and JSON actions for customers and app owners; organized by page registry. | `src/ClientDashboard/` |
| **REST API** | Versioned API (v1) for licenses, hosted apps, releases, downloads, webhooks, and bulk messages. | `src/RESTAPI/` |
| **Monetization** | Pricing tiers, purchases, licenses, providers (manual payment, remote store, extensions). | `src/Monetization/` |
| **Hosted apps** | Application types (software, WordPress plugin, WordPress theme, or registered custom types), releases, assets, artifacts, reviews. | `src/HostedApps/` |
| **Theming** | Theme renderer, template chain (theme → parent → default), theme context. | `src/Environments/Application/Theming/` |
| **Extensions** | Extension registry, lifecycle hooks, schema, slots, assets. | `src/Environments/Application/Extensions/` |
| **Security** | Principal, Guard, roles, capabilities, authentication, sessions, passkeys. | `src/Security/` |
| **Settings** | Site-wide settings and per-user settings, stored in the database. | `src/SettingsAPI/` |
| **Email** | Pluggable providers and templates. | `src/Email/` |
| **Cache** | Pluggable adapters. | `src/Cache/` |
| **Background** | Job queue, scheduler, worker (the `callismart/background` package). | `src/Background/` |
| **i18n** | Gettext translations, extractor, merger, compiler (the `callismart/i18n` package). | `src/I18n/` |

## The container

`Environment` owns the dependency injection container. Core services are registered by `registerCoreDependencies()` and `registerCoreServices()`; a host can replace them in `registerDependencies()`. Most classes the container can autowire need no binding.

Services that need the host's secrets or paths (password reset tokens, app storage directories, etc.) take scalar constructor arguments and must be bound explicitly.

## Extension points

Extensions run in the application's own process with the same access as the core. They can add:

- Routes (JSON, redirect, file)
- Payment providers (monetization)
- App types (hosted apps)
- Email providers
- Cache adapters
- Console commands
- Admin dashboard pages
- Client dashboard pages
- Page-slot content
- Events
- Background jobs

Extensions use the core's APIs, never its tables. They store their own data in their own tables or in settings.

## The theme layer

A page handler never prints; it returns a `View`. The active theme renders it. Templates come from a chain: the active theme, its parent (if any), then the built-in `default` theme. If the active theme fails, the page is re-rendered with the default theme alone — a broken theme never leaves a blank page.

## Extensions run only in normal operation

Extensions load only during normal operation: not while the application is installing, upgrading, or in maintenance. An extension that throws is skipped for that request and logged; the others still load.

## Removed integrations

The WordPress host was removed (last working version: tag `v0.4.9-wordpress-final`). Hosting WordPress plugins and themes as application types is still fully supported — that is separate from the removed WordPress host integration.

## Related guides

- [PHP integration](php-integration.md)
- [REST API](api/index.md)
- [Extensions](extensions.md)
- [Themes](themes.md)
- [Host environments](host-environments.md)
- [Page slots](../slots.md)
- [i18n](i18n.md)
- [CLI](cli.md)
