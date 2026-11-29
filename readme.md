# Smart License Server

**Smart License Server** is a PHP, database-agnostic application for developers, organizations, and freelancers who need to privately host custom software, applications, WordPress plugins, and themes — with full control over updates, distribution, and licensing.

It ships with a UI and tooling to monitor app usage and licensing, monetize your software through any payment platform, and integrate with up to **eight email service providers** and **five cache adapters** out of the box.

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![PHP Version](https://img.shields.io/badge/PHP-%5E8.4-777bb4.svg)](https://www.php.net/)

---

## Table of Contents

- [Features](#features)
- [Requirements](#requirements)
- [Supported Databases](#supported-databases)
- [Email Service Providers](#email-service-providers)
- [Cache Adapters](#cache-adapters)
- [Installation](#installation)
- [Configuration](#configuration)
- [Translations](#translations)
- [License](#license)

---

## Features

- **Database-agnostic** — runs on MySQL, MariaDB, PostgreSQL, or SQLite with no code changes.
- **Standalone and pluggable** — runs as a standalone web app and CLI tool; other hosts can plug it in through the `Environment` abstraction (see [docs/host-environments.md](docs/host-environments.md)).
- **License management** — issue, validate, and revoke licenses for your software, plugins, and themes.
- **Update & distribution control** — privately host and serve updates for your own apps, WP plugins, and themes.
- **Usage monitoring** — a built-in UI to track app usage and licensing activity.
- **Monetization-ready** — sell licenses with manual payment (local provider) or through any external store, such as WooCommerce, that issues licenses via the REST Licensing API (remote provider); other platforms plug in through a provider interface.
- **Client dashboard** — a dedicated portal for your customers and app owners, with its own signup, login, password reset, two-factor authentication and passkeys:
  - **License holders** see their licenses, keys, service IDs, activated sites and activation history, and can deactivate a compromised license.
  - **App owners** manage their hosted apps (versions, manifest, assets, artifacts, stats), manage the licenses sold for them (free sites, suspend, reactivate), and transfer app ownership to another user or organization.
  - **Organizations** switch context to manage organization-owned apps, with members, roles, invitations and an organization avatar.
  - **Account** settings cover profile, email and password changes, sign-out of other sessions, email preferences, data export, account deletion, language and theme.
- **Role-based access control** — fine-grained roles and capabilities govern what admins, organization members, and service accounts can do.
- **Multi-tenant organizations** — group users into organizations with their own members and ownership boundaries.
- **Background job processing** — a queue, worker, and scheduler handle emails, notifications, analytics pruning, and other async work without blocking requests.
- **Versioned REST API** — a dedicated, versioned API layer for licenses, hosted apps, and bulk messaging.
- **Pluggable email delivery** — 8 supported providers out of the box.
- **Pluggable caching layer** — 5 supported cache adapters out of the box.
- **Translatable** — gettext-based translations (PO/MO), per-user and per-site language, right-to-left support, plural rules for every language. See [docs/i18n.md](docs/i18n.md).
- **Modern PHP** — built for PHP 8.4+, including PHP 8.5.

## Requirements

| Requirement | Version |
|---|---|
| PHP | ^8.4 (including 8.5) |
| `ext-pdo_mysql` | Required for MySQL 8.0.45 support |
| `ext-pdo_pgsql` | Required for PostgreSQL support |
| `ext-sqlite3` | Required for SQLite support (v3.35+ recommended for expanded `ALTER TABLE`) |

Smart License Server also depends on the following Callismart Composer packages, which are installed automatically:

- [`callismart/dbprism`](https://packagist.org/packages/callismart/dbprism) — multi-adapter database abstraction layer
- [`callismart/dto`](https://packagist.org/packages/callismart/dto) — data transfer object library
- [`callismart/http`](https://packagist.org/packages/callismart/http) — HTTP abstraction layer
- [`league/commonmark`](https://packagist.org/packages/league/commonmark) — Markdown parsing

## Supported Databases

Smart License Server runs out of the box on:

- MySQL
- MariaDB
- PostgreSQL
- SQLite

No engine-specific code is required in your application — switch databases via configuration.

## Email Service Providers

Choose from any of the following, or fall back to PHP's native mail function:

| Provider | Identifier |
|---|---|
| PHP Mail | `php_mail` |
| SMTP | `smtp` |
| Brevo | `brevo` |
| SendGrid | `sendgrid` |
| Mailgun | `mailgun` |
| Postmark | `postmark` |
| Resend | `resend` |
| Amazon SES | `amazon_ses` |

## Cache Adapters

| Adapter | Identifier | Notes |
|---|---|---|
| Runtime (in-memory array) | `runtime` | **Default adapter** — no external dependency required |
| APCu | `apcu` | |
| Memcached | `memcached` | |
| Redis | `redis` | |
| SQLite Cache | `sqlitecache` | |

## Installation

Smart License Server is a standalone application. (The WordPress plugin edition ended with `v0.4.9-wordpress-final`; hosting WordPress plugins and themes is still fully supported.)

1. Download the installer: `https://apiv1.callismart.com.ng/downloads/software/smliser-installer.zip`
2. Unzip the installer.
3. Run it through the web or via CLI.

> **Note:** Detailed standalone installer instructions (web and CLI flows) are coming in a future update to this document.

## Configuration

Configuration details (database connection, cache adapter selection, email provider setup) will be documented here once the configuration reference is finalized.

## Translations

The interface ships in English, Arabic, Chinese (Simplified), French, German, Italian, Portuguese (Brazil), Russian and Spanish, and can be translated into any other language with standard gettext tools (Poedit, Weblate, Crowdin). Administrators pick the site language under **Settings → General**, and each user can choose their own under **Settings → Language** in the client dashboard. To add a language:

```bash
smliser i18n make-pot
smliser i18n init fr_FR    # translate languages/smliser-fr_FR.po
smliser i18n compile fr_FR
```

See [docs/i18n.md](docs/i18n.md) for the developer and translator guide.

## License

Smart License Server is released under the **MIT License**.
See the [`LICENSE`](LICENSE) file for the full license text.

---

**Author:** Callistus Nwachukwu ([admin@callismart.com.ng](mailto:admin@callismart.com.ng))
**Repository:** [github.com/CallismartLtd/smliser](https://github.com/CallismartLtd/smliser)