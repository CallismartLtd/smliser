# Requirements

Smart License Server is built for **PHP 8.4 or newer** (including PHP 8.5). It needs a web server, PHP with a few extensions, and a database.

## PHP and extensions

| Requirement | Notes |
|---|---|
| PHP | 8.4 or newer (including 8.5). |
| PHP extensions | `dom`, `filter`, `iconv`, `mbstring`, `openssl`, `sodium`, `zip`. Most hosts enable them by default; `sodium` and `zip` are the ones most often missing. |
| Database extension | Only the one for your database: `mysqli` for MySQL / MariaDB, `pdo_pgsql` for PostgreSQL, or `sqlite3` for SQLite (3.35 or newer recommended). |

**Recommended:** `fileinfo` (checks uploaded files by their contents, not their names), `intl`, `curl`, `gd`, `imagick` (PDF receipt previews), OPcache, and for the command line `posix` and `pcntl`. A persistent cache needs `redis`, `memcached`, `apcu`, or `sqlite3`.

## Supported databases

Smart License Server runs out of the box on:

- MySQL
- MariaDB
- PostgreSQL
- SQLite

No engine-specific code is required — switch databases via configuration. SQLite needs no database server, which makes it convenient for trying the application on your own computer.

## Composer dependencies

Smart License Server depends on the following Callismart Composer packages, which are installed automatically:

- [`callismart/dbprism`](https://packagist.org/packages/callismart/dbprism) — multi-adapter database abstraction layer
- [`callismart/dto`](https://packagist.org/packages/callismart/dto) — data transfer object library
- [`callismart/cache`](https://packagist.org/packages/callismart/cache) — cache with runtime, binary file, APCu, Redis, Memcached, and SQLite adapters
- [`callismart/http`](https://packagist.org/packages/callismart/http) — HTTP abstraction layer
- [`callismart/mail`](https://packagist.org/packages/callismart/mail) — email over SMTP, PHP `mail()`, and the major email APIs
- [`league/commonmark`](https://packagist.org/packages/league/commonmark) — Markdown parsing

## Checking your server

Before you install, run:

```bash
php smliser installer check
```

This checks your PHP version and extensions, and checks every application file against the release. It tells you what your server is missing and what each extension is for.

You can also open **Tools → Site Health** in the admin dashboard after installation.

## Web server

Only the `public/` folder should be reachable from the web. The application's code, settings (`.env`), and data (`storage/`) live outside the web root.

| Server | How to set it up |
|---|---|
| Apache / LiteSpeed | Set the document root to `public/` if your host lets you (`server/apache.conf`). If not, keep the `.htaccess` file in the application folder: it sends every request into `public/` and blocks everything else. |
| nginx / Caddy | Use `server/nginx.conf` or `server/Caddyfile`, with the document root set to `…/smart-license-server/public`. These servers ignore `.htaccess`, so **set the document root before you run the installer**, or `.env` could be downloaded. |
| Trying it on your computer | `php smliser server` runs it on PHP's built-in web server. |

## Shared hosting vs VPS

- **Shared hosting:** Use the single-file installer (`setup.php`) if you only have a file manager or FTP. Set up background processing through your host's cron panel (cPanel, Plesk, DirectAdmin) — one cron job every minute (or every 5): `cd /path/to/smart-license-server && php smliser cron`.
- **VPS or dedicated server:** Use the archive or single-file installer over SSH. Set up a crontab line running `php smliser schedule run` every minute, plus a queue worker (`php smliser queue work`) kept alive by systemd or supervisord.

## What the installer verifies

The installer checks that your server meets the requirements before it creates any tables or accounts. If something is missing, it stops and tells you what to install or enable. You can re-run it after fixing the problem.
