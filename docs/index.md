# Smart License Server documentation

Smart License Server is a self-hosted PHP application that lets developers, organizations, and freelancers privately host any kind of software — custom applications, WordPress plugins, WordPress themes, and more — with full control over updates, distribution, and licensing.

WordPress plugins and themes are just two of the supported **application types** (alongside generic "software"). The platform is highly extensible: developers can register additional custom app types through extensions by implementing the relevant contracts, so you are not limited to WordPress.

It issues and manages license keys, serves private updates and downloads, sells licenses through built-in or external payment providers, and provides a client dashboard where your customers manage their licenses, activations, and downloads.

![Smart License Server home page](../assets/images/smart-license-server.png)

## Who the documentation is for

| Audience | What they do | Start here |
|---|---|---|
| **System Administrators** | Install, configure, secure, and maintain the server. | [Getting Started › Installation](getting-started/installation.md) |
| **Application Owners** | Register applications, publish releases, distribute packages, and manage licenses. | [Application Owners › Registering Applications](application-owners/registering-applications.md) |
| **License Holders** | Customers who manage their accounts, licenses, activations, and downloads. | [License Holders › Account](license-holders/account.md) |
| **Developers and Integrators** | Integrate with the REST API, build extensions and themes, or write custom providers. | [Developers › Architecture](developers/architecture.md) |

## What Smart License Server does

- **Host any software privately** — Publish your own applications, WordPress plugins, WordPress themes, or any other package type as downloadable packages and artifacts. Custom app types can be added through extensions.
- **Issue and manage licenses** — Generate license keys, set activation limits and expiry dates, and track activations per site.
- **Control updates** — Serve release packages and download tokens only to activated licenses.
- **Monetize software** — Sell licenses through manual payment (bank transfer, receipt review) or through a remote store such as WooCommerce that calls the REST Licensing API.
- **Client dashboard** — A dedicated portal for customers and app owners with signup, login, two-factor authentication, and passkeys.
- **Extend and theme** — Add payment providers, email providers, cache adapters, console commands, dashboard pages, and site themes through extensions.

## Documentation map

```text
getting-started/        Install, set up, and verify your first application and license
administration/         Operate the platform: users, repository, email, cache, background jobs
settings/               Configure every settings page: general, branding, email, cache, routes, monetization
application-owners/     Register apps, publish releases, create licenses, view analytics
license-holders/        Customer workflow: account, licenses, activation, downloads
developers/             Architecture, REST API, PHP integration, extensions, themes, host environments
advanced/               Custom providers, deployment, security hardening, performance
reference/              Environment variables, CLI commands, errors, troubleshooting, glossary
```

## Keeping the documentation accurate

Every page describes a feature that exists in the application. Where behaviour is controlled by a setting, environment variable, or capability, the page names it so you can verify it against your installation. Nothing here is hypothetical: if a page mentions a command, endpoint, or setting, it is implemented.

## Version

This documentation describes Smart License Server **1.0.0** (database schema `0.2.13`). Check `src/constants.php` in your installation for the exact version and schema version.
