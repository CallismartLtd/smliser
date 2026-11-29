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
- [Building a release](#building-a-release)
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

Installation has two stages: **put the files on the server**, then **run the installer**, which writes the configuration, creates the database tables and the first administrator.

### 1. Download a release

**Latest release:** [smart-license-server.zip](https://smliser.callismart.com.ng/downloads/smart-license-server.zip) (`https://smliser.callismart.com.ng/downloads/smart-license-server.zip`).

Each release is also published as versioned artifacts at `https://smliser.callismart.com.ng/downloads/smart-license-server/artifacts/<file>`. The build names them `smart-license-server-<version>-standalone<suffix>`, where `<version>` is the release number (e.g. `0.4.9`):

| File | Use it when |
|---|---|
| `smart-license-server-<version>-standalone-setup.php` | You only have a file manager or FTP: one file that unpacks itself on the server. |
| `smart-license-server-<version>-standalone.zip` | You prefer to unzip yourself (file manager, Windows). Same contents as the latest-release zip. |
| `smart-license-server-<version>-standalone.tar.gz` | You have a shell; keeps file permissions. |
| `smart-license-server-<version>-standalone.sha256` | SHA-256 checksums of the three files above. |
| `smart-license-server-<version>-standalone.sha256.sig` | Ed25519 signature of the checksums file (signed releases). |

For example, the single-file installer of 0.4.9 is `https://smliser.callismart.com.ng/downloads/smart-license-server/artifacts/smart-license-server-0.4.9-standalone-setup.php`.

**Check a download.** Download the `.sha256` file next to the versioned artifacts and run:

```bash
sha256sum -c --ignore-missing smart-license-server-<version>-standalone.sha256
```

The checksums list the versioned names, so to check the latest-release zip compare its hash by hand: `sha256sum smart-license-server.zip` must match the line for `smart-license-server-<version>-standalone.zip`. Installed copies verify updates themselves: the updater checks the signature on the checksums, then the downloaded zip against them, before opening anything.

### 2. Put the files on the server

The application keeps its code, settings (`.env`) and data (`storage/`) **outside** the web root. Only its `public/` folder should be reachable from the web:

```
smart-license-server/
├── public/        ← the web server's document root
├── system/        application code
├── storage/       uploads, hosted apps, logs, cache (created by the installer)
├── server/        ready-made nginx, Caddy and Apache configurations
├── .env           settings (created by the installer)
├── .htaccess      sends every request into public/ (Apache, LiteSpeed)
└── smliser        command-line tool
```

**With the single-file installer** (`…-setup.php`):

1. Upload it to the folder your domain serves, then open it in the browser (`https://your-domain/…-setup.php`), or run it with `php …-setup.php`.
2. It checks the PHP version and extensions, and offers where to unpack:
   - **One level up** (offered when the file is in a folder named `public`, recommended): the application goes into the parent folder and this folder becomes its `public/` folder, so nothing but `public/` is served.
   - **Into this folder**: the application goes here, with its own `public/` inside.
3. Anything already in the way is moved into a `setup-backup-<date>` folder, never deleted. Placeholder pages such as `index.html` are moved aside so they don't hide the app.
4. The file deletes itself when it's done (delete it yourself if it says it couldn't).

From a shell, without questions: `php …-setup.php --target=parent --replace-all --yes` (`--help` lists every option).

**With the archive:** extract it, and move the `smart-license-server` folder where you want the application to live.

**Point the web server at `public/`:**

- **nginx, Caddy:** use `server/nginx.conf` or `server/Caddyfile` and set the document root to `…/smart-license-server/public`. These servers don't read `.htaccess`, so **don't run the installer until the document root is `public/`**: otherwise `.env` could be downloaded.
- **Apache, LiteSpeed:** set the document root to `public/` when you can (`server/apache.conf`). If you can't, keep the shipped `.htaccess` in the application folder: it sends every request into `public/` and blocks everything else.
- **Local development:** `php smliser server` runs the app on PHP's built-in web server.

### 3. Run the installer

Both installers ask only for what is missing, skip steps that are already done, and can be stopped and run again at any time. Use whichever suits you.

**In the browser**

1. Open `https://your-domain/install` (or `https://your-domain/?install` before rewrites work).
2. Enter the **setup token**. It proves you have access to the server: read it from `storage/setup/setup-token.json`, or print it with `php smliser installer token`. Whoever claims the installer first owns it; everyone else sees a "setting things up" page until the installation is finished.
3. Follow the steps (a language picker is on every page; the choice becomes the site language):
   1. **Database**: MySQL/MariaDB, PostgreSQL or SQLite. The connection is tested, then saved to `.env` together with a generated `SMLISER_SECRET` and `SMLISER_SALT`.
   2. **Setup**: saves the site address, creates the storage folders, publishes the public assets, creates the database tables and the default roles, and writes `.htaccess`.
   3. **Administrator**: the first system administrator account.
   4. **Finish**: verifies the installation and deletes the setup token.

**From the command line**

Run it from the application folder, as the user that owns the files:

```bash
cd /path/to/smart-license-server
php smliser installer run
```

Everything can be answered in advance, for scripted installs:

```bash
php smliser installer run \
  --app-url=https://licenses.example.com \
  --db-driver=mysql --host=localhost --dbname=smliser --username=smliser --password='…' \
  --admin-name='Jane Doe' --admin-email=jane@example.com --admin-password='…' \
  --lang=en_US
```

While no account exists, only the owner of the application folder can create the first administrator from the console. Other useful commands:

| Command | What it does |
|---|---|
| `php smliser installer check` | Checks the server and verifies the files against the release manifest. |
| `php smliser installer test:db` | Tests the database connection in `.env` (`--manual` to test options instead). |
| `php smliser installer token` | Prints the setup token for the web installer. |
| `php smliser installer help` | Lists every step (`make:dotenv`, `make:tables`, `make:admin`, …) and option. |

### 4. After installation

**Background processing.** Emails, notifications, license expiry reminders and clean-up run in the background. Choose one way to run them; **Tools → Background Processing** in the admin dashboard shows the exact lines for your server and whether they are working:

| Hosting | Set up |
|---|---|
| VPS or dedicated server | A crontab line running `php smliser schedule run` every minute, plus a queue worker (`php smliser queue work`) kept alive by systemd or supervisord. Jobs start at once. |
| Shared hosting with a cron panel (cPanel, Plesk, DirectAdmin) | One cron job every minute (or every 5): `cd /path/to/smart-license-server && php smliser cron` |
| No cron at all | An external cron service (cron-job.org, for example) requesting the cron URL shown on that page every 5–10 minutes. |

**Email.** Pick a provider and fill in its `SMLISER_*` settings in `.env` (see [Email Service Providers](#email-service-providers)); until then, PHP's `mail()` is used.

**Hosting attestation (optional).** To sign the packages you host, set `SMLISER_ATTESTATION_SIGNING_KEY` in `.env`; **Tools → Signing Key** explains how to create one.

**Health.** **Tools → Site Health** and **Tools → System Diagnostics** check the setup; from a shell, `php smliser installer check`.

**Updates.** `php smliser update check`, then `php smliser update run` (it verifies the release, backs up the previous version, and `php smliser update rollback` restores it while no database migration has run). Automatic updates: `php smliser update auto --mode=off|security|all`, or **Tools → Updates**.

## Building a release

Releases are built from a checkout with `tools/build/build.php` (PHP CLI with the `zip` and `zlib` extensions; Composer, and Node.js/npm for minifying assets):

```bash
php tools/build/build.php standalone --production --sign-key=/secure/path/release.key
```

It writes the application to `dist/standalone/` (with `server/` configurations and `manifest.json`) and the artifacts listed in [Download a release](#1-download-a-release) to `dist/release/`.

| Option | Purpose |
|---|---|
| `--production` | Build with the production update server URL. |
| `--sign-key=<path>` | Ed25519 key that signs the `.sha256` checksums (default: `SMLISER_SIGNING_KEY`). Its public key must be listed in `ReleaseSignature::PUBLIC_KEYS`, so every release can verify the next one. |
| `--generate-key=<path>` | Create a signing key and print its public key (no build). Keep the key outside the repository. |
| `--allow-unsigned` | Build without a signing key, for local testing only; installations refuse the build. |
| `--out=<dir>` | Output directory (default `dist/standalone`). |
| `--no-minify` | Skip the minified `*.min.js` / `*.min.css` assets. |
| `--link` | Development: link the output to this checkout instead of copying it, so edits are live (default `dist/dev`). |
| `--composer=`, `--npm=`, `--node=` | Paths to those binaries. |
| `--help` | All options. |

## Configuration

Settings live in two places:

- **`.env`** in the application folder: what the server needs before anything else loads (site address, database, secrets, default email and cache). The installer writes it; edit it by hand afterwards. [`.env.example`](.env.example) is the full, commented reference.
- **Admin dashboard → Settings**: everything else, stored in the database.

Keep `.env` out of version control and readable only by the user that runs the application.

### `.env`

| Group | Variables | Notes |
|---|---|---|
| Application | `SMLISER_APP_URL` | **Required.** Public URL, without a trailing slash, e.g. `https://licenses.example.com`. |
| Database | `SMLISER_DB_DRIVER` | **Required:** `mysql` (also MariaDB), `pgsql` or `sqlite`. |
| | `SMLISER_DB_HOST`, `SMLISER_DB_PORT`, `SMLISER_DB_NAME`, `SMLISER_DB_USER`, `SMLISER_DB_PASSWORD` | Required for `mysql` and `pgsql`. Use `127.0.0.1` rather than `localhost` to force TCP. |
| | `SMLISER_DB_CHARSET`, `SMLISER_DB_PREFIX` | Defaults: `utf8mb4` (MySQL) or `UTF8` (PostgreSQL); table prefix `smliser_`. |
| | `SMLISER_DB_PATH`, `SMLISER_DB_NAME`, `SMLISER_SQLITE_ENCRYPTION_KEY` | For `sqlite`: the **directory** of the database file, and its file name (`.db` is added when there's no extension). The encryption key is optional. |
| Security | `SMLISER_SECRET`, `SMLISER_SALT` | Generated by the installer when empty. Never reuse them across installations or change them on a live site: sessions, tokens, license activations and other stored secrets depend on them. |
| | `SMLISER_CLI_API_KEY` | Secret for authenticating CLI API requests. Generate it like the others, e.g. `openssl rand -base64 48`. |
| | `SMLISER_ATTESTATION_SIGNING_KEY` | Optional Ed25519 key that signs every hosted app's package (hosting attestation); see **Tools → Signing Key**. App types that require attestation refuse new packages without it. |
| Email | `SMLISER_EMAIL_PROVIDER` | Default `php_mail`. One of the [providers](#email-service-providers), plus that provider's block: `SMLISER_SMTP_*` (port `587`, `tls` by default), `SMLISER_BREVO_API_KEY`, `SMLISER_SENDGRID_API_KEY`, `SMLISER_MAILGUN_API_KEY` + `SMLISER_MAILGUN_DOMAIN`, `SMLISER_POSTMARK_SERVER_TOKEN`, `SMLISER_RESEND_API_KEY`, or `SMLISER_AWS_*` for Amazon SES. |
| Cache | `SMLISER_CACHE_ADAPTER` | Default `runtime`. One of the [cache adapters](#cache-adapters). |
| Storage | `SMLISER_REPO_PATH`, `SMLISER_UPLOADS_DIR` | Where hosted packages and uploads are kept; leave blank for the defaults inside the installation. |
| Errors | `SMLISER_DEBUG`, `SMLISER_DISPLAY_ERRORS`, `SMLISER_ERROR_LOG_PATH` | Keep debug and displayed errors off in production. The log defaults to `storage/logs/error.log`. |
| | `SMLISER_SCRIPT_DEBUG` | Serves the readable JS/CSS instead of the minified copies. Set it to `true` when running from an unbuilt source checkout, where the minified files don't exist. |
| CLI | `SMLISER_CLI_LOGO` | Banner logo: `auto` (default), `large`, `monospaced`, `short` or `none`. |

The email provider and cache adapter in `.env` are the startup defaults and the fallback: administrators can choose others under **Settings → Email** and **Settings → Cache**, and the `.env` values are used again if those stop working.

### Admin settings

| Settings tab | What it covers |
|---|---|
| **General** | Repository name; administration, hosting and support emails; license key prefix, default duration and activation limit; API rate limit; log and receipt retention; environment mode; terms and privacy policy links; site language; site favicon. |
| **Monetization** | The monetization providers: manual payment and remote stores. |
| **Email** | The email provider and its settings, default sender, and the email templates. |
| **Cache** | The cache adapter, its settings, and cache statistics. |
| **Routes** | URL prefixes of the admin dashboard, client dashboard, repository, downloads and sign-in pages. |

Background processing, updates, maintenance, health checks and the signing key are under **Tools** (see [After installation](#4-after-installation)).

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