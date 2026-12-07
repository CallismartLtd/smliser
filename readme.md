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
- [Building and publishing a release](#building-and-publishing-a-release)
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
- **Monetization-ready** — sell licenses with manual payment (local provider) or through any external store, such as WooCommerce, that issues licenses via the REST Licensing API (remote provider). Payment platforms plug in as extension providers with a hosted checkout and webhooks; the server issues, renews and revokes the licenses. See [docs/monetization.md](docs/monetization.md).
- **Extensions and themes** — add features with extensions and restyle the public pages with site themes, installed from a marketplace or a signed package. See [docs/extensions.md](docs/extensions.md) and [docs/themes.md](docs/themes.md).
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

| Requirement | Notes |
|---|---|
| PHP | 8.4 or newer (including 8.5) |
| PHP extensions | `dom`, `filter`, `iconv`, `mbstring`, `openssl`, `sodium`, `zip`. Most hosts enable them by default; `sodium` and `zip` are the ones most often missing. |
| A database extension | Only the one for your database: `mysqli` for MySQL / MariaDB, `pdo_pgsql` for PostgreSQL, or `sqlite3` for SQLite (3.35 or newer recommended). |

**Recommended:** `fileinfo` (checks uploaded files by their contents, not their names), `intl`, `curl`, `gd`, `imagick` (PDF receipt previews), OPcache, and for the command line `posix` and `pcntl`. A persistent cache needs `redis`, `memcached`, `apcu` or `sqlite3`.

`php smliser installer check` (or **Tools → Site Health**) tells you what your server is missing, and what each extension is for.

Smart License Server also depends on the following Callismart Composer packages, which are installed automatically:

- [`callismart/dbprism`](https://packagist.org/packages/callismart/dbprism) — multi-adapter database abstraction layer
- [`callismart/dto`](https://packagist.org/packages/callismart/dto) — data transfer object library
- [`callismart/cache`](https://packagist.org/packages/callismart/cache) — cache with runtime, binary file, APCu, Redis, Memcached and SQLite adapters
- [`callismart/http`](https://packagist.org/packages/callismart/http) — HTTP abstraction layer
- [`callismart/mail`](https://packagist.org/packages/callismart/mail) — email over SMTP, PHP mail() and the major email APIs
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
| Binary File Cache | `binaryfile` | **Default for new installations.** Persistent, one file (`smliser-cache.bin`) in the cache directory; no PHP extension required. Keep the cache directory on a local disk |
| Runtime (in-memory array) | `runtime` | Fallback when no other cache is chosen. Tokens and brute-force counters are lost after each request |
| APCu | `apcu` | Requires the `apcu` extension |
| Memcached | `memcached` | Requires the `memcached` extension |
| Redis | `redis` | Requires the `redis` extension |
| SQLite Cache | `sqlitecache` | Requires the `sqlite3` extension |

The installer makes the binary file cache the default when the cache directory can hold its file; otherwise the in-memory cache stays in use. Choose another cache on the admin cache page or with `php smliser cache use-adapter <identifier>`.

## Installation

Installing takes two steps, whichever way you choose:

1. **Put the files on your server**, with the single-file installer or with the archive.
2. **Run the installer**, in the browser or from the command line. It connects the database, creates the tables and makes your administrator account.

| | **Single file** (`setup.php`) | **Archive** (`.zip` or `.tar.gz`) |
|---|---|---|
| Best for | Shared hosting, or when you only have a file manager or FTP | Servers you reach over SSH, or if you prefer to unpack it yourself |
| You upload | One small file, then open it in the browser; it downloads the rest | The archive, then extract it |
| Then | The installer, in the browser or the command line | The same |

(The WordPress plugin edition ended with `v0.4.9-wordpress-final`. Hosting WordPress plugins and themes is still fully supported.)

**You need:** PHP 8.4 or newer with a few common extensions (see [Requirements](#requirements)), and a database: MySQL/MariaDB, PostgreSQL, or SQLite (SQLite needs no database server).

### Downloads

| File | Link |
|---|---|
| Single-file installer, latest version | [setup.php](https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/setup.php) |
| Archive, latest version | [smart-license-server.zip](https://smliser.callismart.com.ng/downloads/software/smart-license-server.zip) |
| A specific version | `https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/<file>`, see [Release files](#release-files) |

### Option A: the single-file installer

**In the browser** (no SSH needed):

1. Download [`setup.php`](https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/setup.php).
2. Upload it to the folder your domain opens. Hosts usually call it `public_html`, `www` or `public`.
3. Open `https://your-domain/setup.php`. It checks your PHP version and extensions. Click **Download and check**: it downloads the application from `smliser.callismart.com.ng` and checks its signature against the release keys built into `setup.php`, so only an official release is unpacked. Then it asks where to put the application:
   - **One level up** (offered when the folder is called `public`, and recommended): the application goes into the parent folder, and only its `public/` folder is reachable from the web.
   - **Into this folder**: the application goes here, with its own `public/` folder inside.

   Anything already in the way is moved into a `setup-backup-<date>` folder, never deleted. When it's done, `setup.php` deletes itself.
4. Click **Open the installer** and continue with [Run the installer](#run-the-installer).

If the page asks you to change the document root first, do that before opening the installer (see [Web server setup](#web-server-setup)).

**Server can't download?** Some hosts block outgoing connections. Download `smart-license-server-<version>.zip`, `.sha256` and `.sha256.sig` from the [release files](#release-files), upload them next to `setup.php`, and reload the page. They are checked the same way. Any problem (no connection, a damaged download, a signature that doesn't match) is shown on the page, and in the console, with what to do next.

**From the command line:**

```bash
cd /path/to/your-site/public
curl -LO https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/setup.php
php setup.php
```

It downloads and checks the application, then asks the same questions; `php setup.php --target=parent --replace-all --yes` answers them in advance, `--package=<zip>` installs from a copy of the release you already have (its `.sha256` and `.sha256.sig` beside it), and `--help` lists every option. At the end it prints the command that runs the installer.

### Option B: the archive

1. Download [`smart-license-server.zip`](https://smliser.callismart.com.ng/downloads/software/smart-license-server.zip), or a `.tar.gz` from [Release files](#release-files) (it keeps file permissions).
2. Extract it. You get one folder, `smart-license-server/`. Put it where the application should live, for example `/var/www/smart-license-server`.
3. Point your domain's document root at `smart-license-server/public` (see [Web server setup](#web-server-setup)).
4. Continue with [Run the installer](#run-the-installer).

Over SSH:

```bash
cd /var/www
curl -LO https://smliser.callismart.com.ng/downloads/software/smart-license-server.zip
unzip smart-license-server.zip
cd smart-license-server
php smliser installer run
```

### Run the installer

Both installers ask only for what is missing, skip steps that are already done, and can be stopped and run again at any time.

**In the browser**

1. Open `https://your-domain/install` (or `https://your-domain/?install` if that page isn't found).
2. Enter the **setup token**. It proves you have access to the server. Find it in `storage/setup/setup-token.json` in the application folder (open it with your host's file manager), or print it with `php smliser installer token`. Whoever enters it first owns the installer; everyone else sees a "setting things up" page until it's finished.
3. Follow the steps. A language picker is on every page, and your choice becomes the site language.
   1. **Database**: MySQL/MariaDB, PostgreSQL or SQLite. The connection is tested, then saved to `.env`, together with a generated `SMLISER_SECRET` and `SMLISER_SALT`.
   2. **Setup**: saves the site address, creates the storage folders, publishes the public files, and creates the database tables and default roles.
   3. **Administrator**: your system administrator account.
   4. **Finish**: checks the installation and deletes the setup token.

**From the command line**

Run it from the application folder, as the user that owns the files. The console refuses to run as root, because files it created would then belong to root; `--allow-root` (or `SMLISER_ALLOW_ROOT=1`) overrides that, with a warning.

```bash
cd /path/to/smart-license-server
php smliser installer run
```

For a scripted install, answer everything in advance:

```bash
php smliser installer run \
  --app-url=https://licenses.example.com \
  --db-driver=mysql --host=localhost --dbname=smliser --username=smliser --password='…' \
  --admin-name='Jane Doe' --admin-email=jane@example.com --admin-password='…' \
  --lang=en_US
```

The installer checks that the administrator's email domain can receive mail. When the check fails and nobody can answer (a script, a container build), it warns and keeps the address. Add `--skip-email-check` to skip the check on servers that cannot look up DNS.

While no account exists, only the owner of the application folder can create the first administrator from the command line.

| Command | What it does |
|---|---|
| `php smliser installer check` | Checks the server, and checks every application file against the release. |
| `php smliser installer test:db` | Tests the database connection in `.env` (`--manual` to test other settings). |
| `php smliser installer token` | Prints the setup token for the browser installer. |
| `php smliser installer help` | Lists every step (`make:dotenv`, `make:tables`, `make:admin`, …) and option. |

### Web server setup

The application keeps its code, settings (`.env`) and data (`storage/`) **outside** the web root. Only `public/` should be reachable from the web:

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

- **Apache, LiteSpeed** (most shared hosting): set the document root to `public/` if your host lets you (`server/apache.conf`). If not, keep the `.htaccess` file in the application folder: it sends every request into `public/` and blocks everything else.
- **nginx, Caddy:** use `server/nginx.conf` or `server/Caddyfile`, with the document root set to `…/smart-license-server/public`. These servers ignore `.htaccess`, so **set the document root before you run the installer**, or `.env` could be downloaded.
- **Trying it on your computer:** `php smliser server` runs it on PHP's built-in web server.

### After installation

**Background processing.** Emails, notifications, license expiry reminders and clean-up run in the background. Choose one way to run them. **Tools → Background Processing** in the admin dashboard shows the exact lines for your server, and whether they're working:

| Hosting | Set up |
|---|---|
| VPS or dedicated server | A crontab line running `php smliser schedule run` every minute, plus a queue worker (`php smliser queue work`) kept alive by systemd or supervisord. Jobs start at once. |
| Shared hosting with a cron panel (cPanel, Plesk, DirectAdmin) | One cron job every minute (or every 5): `cd /path/to/smart-license-server && php smliser cron` |
| No cron at all | An external cron service (cron-job.org, for example) requesting the cron URL shown on that page every 5–10 minutes. |

**Email.** Pick a provider and fill in its `SMLISER_*` settings in `.env` (see [Email Service Providers](#email-service-providers)). Until then, PHP's `mail()` is used.

**Hosting attestation (optional).** To sign the packages you host, set `SMLISER_ATTESTATION_SIGNING_KEY` in `.env`. **Tools → Signing Key** explains how to create one.

**Health.** **Tools → Site Health** and **Tools → System Diagnostics** check the setup; from a shell, run `php smliser installer check`.

**Tab completion (optional).** `php smliser completion bash` (or `zsh`, `fish`) prints a completion script for your shell; `php smliser completion help` explains how to install it. Inside the interactive shell (`php smliser -i`), Tab completes commands, subcommands and options.

**Updates.** Run `php smliser update check`, then `php smliser update run`. It verifies the release, backs up the current version, and `php smliser update rollback` restores it as long as no database migration has run. For automatic updates, run `php smliser update auto --mode=off|security|all`, or use **Tools → Updates**.

### Release files

Every version is published at `https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/<file>`, where `<version>` is the release number (e.g. `0.5.0`):

| File | What it is |
|---|---|
| `setup.php` | The single-file installer of the latest version. |
| `smart-license-server-<version>-setup.php` | The single-file installer of that version. |
| `smart-license-server-<version>.zip` | The archive. Installations also update from it. |
| `smart-license-server-<version>.tar.gz` | The same files, keeping file permissions. |
| `smart-license-server-<version>.sha256` | SHA-256 checksums of the three files above. |
| `smart-license-server-<version>.sha256.sig` | Ed25519 signature of the checksums file. |

**Check a download.** Put the `.sha256` file next to what you downloaded and run:

```bash
sha256sum -c --ignore-missing smart-license-server-<version>.sha256
```

The checksums list the versioned names. To check the latest-version `smart-license-server.zip`, compare `sha256sum smart-license-server.zip` with the line for `smart-license-server-<version>.zip`. Installed copies check updates themselves: the updater verifies the signature on the checksums, then the downloaded zip against them, before opening anything.

## Building and publishing a release

For maintainers. Releases are built from a checkout with `tools/build/build.php`. It needs PHP CLI with the `zip` and `zlib` extensions, Composer, and Node.js/npm for minifying assets.

```bash
php tools/build/build.php --production --sign-key=/secure/path/release.key
```

It writes the application to `dist/smart-license-server/` (with `server/` configurations and `manifest.json`), and the [release files](#release-files) to `dist/release/`, named after `SMLISER_VER` in `src/constants.php`.

**Publishing.** The releases are hosted by a Smart License Server at smliser.callismart.com.ng, as the hosted app `software/smart-license-server`. The signing key stays on the maintainer's machine; GitHub Actions only uploads what was signed:

1. Bump `SMLISER_VER` in `src/constants.php`, commit, then build with `--production` and the release key. When `changelog.md` has no `## [<version>]` section yet, the build turns its `## [Unreleased]` entries into `## [<version>] - <today>` and adds an empty `## [Unreleased]` above. Review that change, commit it and push.
2. Run `php tools/build/build.php --release`. It checks the newest build the way the workflow does, then creates the GitHub release `v<version>` on the pushed commit, with every file in `dist/release/` attached and the version's changelog section as the notes. It refuses while `changelog.md` has uncommitted changes or the commit isn't pushed. It needs the GitHub CLI, signed in with `gh auth login`.

   Or do steps 1 and 2 in one command: `php tools/build/build.php --publish --sign-key=/secure/path/release.key`. It first checks that `gh` works, that GitHub has no release of this version yet, and that the checkout is clean and in step with its upstream. Then it builds, commits the dated changelog as `Release <version>`, pushes it, and creates the GitHub release.
3. The [Publish release](.github/workflows/publish-release.yml) workflow downloads them and checks them with `tools/release/verify.php`: signed by a key in `ReleaseSignature::PUBLIC_KEYS`, checksums matching, the tag matching `SMLISER_VER`, and a production build. It then uploads every file as an artifact, the installer again as `setup.php` (so the [download link](#downloads) serves the new version), and `smart-license-server-<version>.zip` as the main package, last, so installations see the update only once its files are there.

The workflow needs the repository secret `SMLISER_API_KEY`: the API key of a service account allowed to update the hosted app, with `hosted_apps.edit_assets`. Pre-releases are not published. To publish again, run the workflow from the Actions tab with the tag. Without GitHub, upload the same files by hand in the same order.

| Option | Purpose |
|---|---|
| `--production` | Build with the production update server URL. |
| `--sign-key=<path>` | Ed25519 key that signs the `.sha256` checksums (default: `SMLISER_SIGNING_KEY`). Its public key must be listed in `ReleaseSignature::PUBLIC_KEYS`, so every release can verify the next one. |
| `--generate-key=<path>` | Create a signing key and print its public key (no build). Keep the key outside the repository. |
| `--allow-unsigned` | Build without a signing key, for local testing only; installations refuse the build. |
| `--legacy-package` | Also write the update package under the `-standalone` names that installations of 0.4.9 and older ask for. Only for updating such a test site; not for public releases. |
| `--out=<dir>` | Output directory (default `dist/smart-license-server`). |
| `--no-minify` | Skip the minified `*.min.js` / `*.min.css` assets. |
| `--link` | Development: link the output to this checkout instead of copying it, so edits are live (default `dist/dev`). |
| `--composer=`, `--npm=`, `--node=` | Paths to those binaries. |
| `--release` | Create the GitHub release for the newest build in `dist/release/` (no build). |
| `--publish` | Build for production, commit and push the dated changelog as `Release <version>`, then do `--release`. Checks everything it needs before building. |
| `--gh=<path>`, `--prerelease` | With `--release` or `--publish`: the GitHub CLI binary; mark the release as a pre-release, which the workflow does not publish. |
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
| PHP | `SMLISER_PHP_BINARY` | Full path to the PHP command-line binary used for updates, the queue worker and the dev server. Leave blank to find it automatically; set it when **Tools → Background Processing** or the update page says none was found (e.g. `/usr/local/php84/bin/php` on DirectAdmin). It must be the version the site runs on. Starting it needs `proc_open`, `proc_close`, `proc_get_status` and `proc_terminate` enabled. |

The email provider and cache adapter in `.env` are the startup defaults and the fallback: administrators can choose others under **Settings → Email** and **Settings → Cache**, and the `.env` values are used again if those stop working.

Saving an email provider under **Settings → Email** writes its secrets (password, API key, token, AWS keys) to `.env`, never to the database, so the web server must be able to write `.env`. Its other settings go to the database; until they are first saved, the provider's `.env` entries above are used.

### Admin settings

| Settings tab | What it covers |
|---|---|
| **General** | Repository name; administration, hosting and support emails; license key prefix, default duration and activation limit; API rate limit; log and receipt retention; environment mode; terms and privacy policy links; site language; site favicon. |
| **Monetization** | The monetization providers: manual payment and remote stores. |
| **Email** | The email provider and its settings, default sender, and the email templates. |
| **Cache** | The cache adapter, its settings, and cache statistics. |
| **Routes** | URL prefixes of the admin dashboard, client dashboard, repository, downloads and sign-in pages. |

Background processing, updates, maintenance, health checks and the signing key are under **Tools** (see [After installation](#after-installation)).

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