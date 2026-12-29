# Advanced — Performance and scaling

Improve Smart License Server's performance and prepare it for growth.

## Cache

Choose a persistent cache adapter for production:

| Adapter | When to use |
|---|---|
| Binary File Cache (`binaryfile`) | Default. Good for single-server installs; no PHP extension required. |
| APCu (`apcu`) | Fast, shared memory; requires the `apcu` extension. |
| Redis (`redis`) | Best for multiple servers; requires Redis and the `redis` extension. |
| Memcached (`memcached`) | Distributed memory cache; requires Memcached and the `memcached` extension. |
| SQLite Cache (`sqlitecache`) | Persistent, survives restarts; requires `sqlite3`. |
| Runtime (`runtime`) | In-memory only; lost after each request. Not for production. |

Configure the adapter under **Settings → Cache** or set `SMLISER_CACHE_ADAPTER` in `.env`.

## PHP

- Enable OPcache.
- Use PHP 8.4 or newer.
- Enable `fileinfo`, `intl`, `curl`, `gd`, and `imagick` where useful (PDF receipt previews need `imagick`).

## Background processing

Run the queue worker (`php smliser queue work`) continuously with systemd or supervisord so jobs start at once. Run the schedule (`php smliser schedule run`) every minute via cron. Without them, emails and cleanup are delayed.

## Database

- Use `127.0.0.1` rather than `localhost` to force TCP.
- Add indexes where your workload benefits (query through the core's models and services; extensions should not read core tables directly).
- For high traffic, use a dedicated database server.

## Assets

- Keep `SMLISER_SCRIPT_DEBUG` off in production so minified JS/CSS are served.
- Set `SMLISER_CLI_LOGO` to `none` in automated scripts to reduce output.

## Monitoring

- **Tools → Site Health** reports missing extensions and configuration problems.
- **Tools → Cache statistics** shows the active adapter's hit/miss ratio.
- `storage/logs/error.log` captures PHP errors.

## Related guides

- [Administration — cache](../administration/cache.md)
- [Administration — background processing](../administration/background-processing.md)
- [Advanced — production deployment](deployment.md)
- [Reference — environment variables](../reference/environment-variables.md)
