# Installation

Installing Smart License Server takes two steps, whichever way you choose:

1. **Put the files on your server** — with the single-file installer or with the archive.
2. **Run the installer** — in the browser or from the command line. It connects the database, creates the tables, and creates your administrator account.

| | **Single file** (`setup.php`) | **Archive** (`.zip` or `.tar.gz`) |
|---|---|---|
| Best for | Shared hosting, or when you only have a file manager or FTP | Servers you reach over SSH, or if you prefer to unpack it yourself |
| You upload | One small file, then open it in the browser; it downloads the rest | The archive, then extract it |
| Then | The installer, in the browser or the command line | The same |

You need PHP 8.4 or newer with a few common extensions (see [Requirements](requirements.md)), and a database: MySQL/MariaDB, PostgreSQL, or SQLite (SQLite needs no database server).

> The WordPress plugin edition ended with `v0.4.9-wordpress-final`. Hosting WordPress plugins and themes as app types is still fully supported.

## Downloads

| File | Link |
|---|---|
| Single-file installer, latest version | [setup.php](https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/setup.php) |
| Archive, latest version | [smart-license-server.zip](https://smliser.callismart.com.ng/downloads/software/smart-license-server.zip) |
| A specific version | `https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/<file>`, see [Release files](#release-files) |

## Option A: the single-file installer

### In the browser (no SSH needed)

1. Download [`setup.php`](https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/setup.php).
2. Upload it to the folder your domain opens. Hosts usually call it `public_html`, `www`, or `public`.
3. Open `https://your-domain/setup.php`. It checks your PHP version and extensions. Click **Download and check**: it downloads the application from `smliser.callismart.com.ng` and checks its signature against the release keys built into `setup.php`, so only an official release is unpacked. Then it asks where to put the application:
   - **One level up** (offered when the folder is called `public`, and recommended): the application goes into the parent folder, and only its `public/` folder is reachable from the web.
   - **Into this folder**: the application goes here, with its own `public/` folder inside.

   Anything already in the way is moved into a `setup-backup-<date>` folder, never deleted. When it is done, `setup.php` deletes itself.
4. Click **Open the installer** and continue with [Run the installer](#run-the-installer).

If the page asks you to change the document root first, do that before opening the installer (see [Web server setup](#web-server-setup)).

### Server can't download?

Some hosts block outgoing connections. Download `smart-license-server-<version>.zip`, `.sha256`, and `.sha256.sig` from the [release files](#release-files), upload them next to `setup.php`, and reload the page. They are checked the same way. Any problem (no connection, a damaged download, a signature that doesn't match) is shown on the page, and in the console, with what to do next.

### From the command line

```bash
cd /path/to/your-site/public
curl -LO https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/setup.php
php setup.php
```

It downloads and checks the application, then asks the same questions. `php setup.php --target=parent --replace-all --yes` answers them in advance; `--package=<zip>` installs from a copy of the release you already have (its `.sha256` and `.sha256.sig` beside it); and `--help` lists every option. At the end it prints the command that runs the installer.

## Option B: the archive

1. Download [`smart-license-server.zip`](https://smliser.callismart.com.ng/downloads/software/smart-license-server.zip), or a `.tar.gz` from [Release files](#release-files) (it keeps file permissions).
2. Extract it. You get one folder, `smart-license-server/`. Put it where the application should live, for example `/var/www/smart-license-server`.
3. Point your domain's document root at `smart-license-server/public` (see [Web server setup](#web-server-setup)).
4. Continue with [Run the installer](#run-the-installer).

### Over SSH

```bash
cd /var/www
curl -LO https://smliser.callismart.com.ng/downloads/software/smart-license-server.zip
unzip smart-license-server.zip
cd smart-license-server
php smliser installer run
```

## Run the installer

Both installers ask only for what is missing, skip steps that are already done, and can be stopped and run again at any time.

### In the browser

1. Open `https://your-domain/install` (or `https://your-domain/?install` if that page isn't found).
2. Enter the **setup token**. It proves you have access to the server. Find it in `storage/setup/setup-token.json` in the application folder (open it with your host's file manager), or print it with `php smliser installer token`. Whoever enters it first owns the installer; everyone else sees a "setting things up" page until it's finished.
3. Follow the steps. A language picker is on every page, and your choice becomes the site language.
   1. **Database**: MySQL/MariaDB, PostgreSQL, or SQLite. The connection is tested, then saved to `.env`, together with a generated `SMLISER_SECRET` and `SMLISER_SALT`.
   2. **Setup**: saves the site address, creates the storage folders, publishes the public files, and creates the database tables and default roles.
   3. **Administrator**: your system administrator account.
   4. **Finish**: checks the installation and deletes the setup token.

### From the command line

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

## Web server setup

The application keeps its code, settings (`.env`), and data (`storage/`) **outside** the web root. Only `public/` should be reachable from the web:

```
smart-license-server/
├── public/        ← the web server's document root
├── system/        application code
├── storage/       uploads, hosted apps, logs, cache (created by the installer)
├── server/        ready-made nginx, Caddy, and Apache configurations
├── .env           settings (created by the installer)
├── .htaccess      sends every request into public/ (Apache, LiteSpeed)
└── smliser        command-line tool
```

- **Apache, LiteSpeed** (most shared hosting): set the document root to `public/` if your host lets you (`server/apache.conf`). If not, keep the `.htaccess` file in the application folder: it sends every request into `public/` and blocks everything else.
- **nginx, Caddy:** use `server/nginx.conf` or `server/Caddyfile`, with the document root set to `…/smart-license-server/public`. These servers ignore `.htaccess`, so **set the document root before you run the installer**, or `.env` could be downloaded.
- **Trying it on your computer:** `php smliser server` runs it on PHP's built-in web server.

## After installation

### Background processing

Emails, notifications, license expiry reminders, and cleanup run in the background. Choose one way to run them. **Tools → Background Processing** in the admin dashboard shows the exact lines for your server, and whether they're working:

| Hosting | Set up |
|---|---|
| VPS or dedicated server | A crontab line running `php smliser schedule run` every minute, plus a queue worker (`php smliser queue work`) kept alive by systemd or supervisord. Jobs start at once. |
| Shared hosting with a cron panel (cPanel, Plesk, DirectAdmin) | One cron job every minute (or every 5): `cd /path/to/smart-license-server && php smliser cron` |
| No cron at all | An external cron service (cron-job.org, for example) requesting the cron URL shown on that page every 5–10 minutes. |

### Email

Pick a provider and fill in its `SMLISER_*` settings in `.env` (see [Settings › Email](../settings/email.md)). Until then, PHP's `mail()` is used.

### Hosting attestation (optional)

To sign the packages you host, set `SMLISER_ATTESTATION_SIGNING_KEY` in `.env`. **Tools → Signing Key** explains how to create one.

### Health

**Tools → Site Health** and **Tools → System Diagnostics** check the setup; from a shell, run `php smliser installer check`.

### Tab completion (optional)

`php smliser completion bash` (or `zsh`, `fish`) prints a completion script for your shell; `php smliser completion help` explains how to install it. Inside the interactive shell (`php smliser -i`), Tab completes commands, subcommands, and options.

### Updates

Run `php smliser update check`, then `php smliser update run`. It verifies the release, backs up the current version, and `php smliser update rollback` restores it as long as no database migration has run. For automatic updates, run `php smliser update auto --mode=off|security|all`, or use **Tools → Updates**.

## Release files

Every version is published at `https://smliser.callismart.com.ng/downloads/software/smart-license-server/artifacts/<file>`, where `<version>` is the release number (for example `0.5.0`):

| File | What it is |
|---|---|
| `setup.php` | The single-file installer of the latest version. |
| `smart-license-server-<version>-setup.php` | The single-file installer of that version. |
| `smart-license-server-<version>.zip` | The archive. Installations also update from it. |
| `smart-license-server-<version>.tar.gz` | The same files, keeping file permissions. |
| `smart-license-server-<version>.sha256` | SHA-256 checksums of the three files above. |
| `smart-license-server-<version>.sha256.sig` | Ed25519 signature of the checksums file. |

### Check a download

Put the `.sha256` file next to what you downloaded and run:

```bash
sha256sum -c --ignore-missing smart-license-server-<version>.sha256
```

The checksums list the versioned names. To check the latest-version `smart-license-server.zip`, compare `sha256sum smart-license-server.zip` with the line for `smart-license-server-<version>.zip`. Installed copies check updates themselves: the updater verifies the signature on the checksums, then the downloaded zip against them, before opening anything.
