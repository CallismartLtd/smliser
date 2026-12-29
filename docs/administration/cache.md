# Cache

Smart License Server caches data to speed up requests. You choose the cache adapter and can inspect live statistics.

## Cache adapters

| Adapter | Identifier | Notes |
|---|---|---|
| Binary File Cache | `binaryfile` | **Default for new installations.** Persistent, one file (`smliser-cache.bin`) in the cache directory; no PHP extension required. Keep the cache directory on a local disk. |
| Runtime (in-memory array) | `runtime` | Fallback when no other cache is chosen. Tokens and brute-force counters are lost after each request. |
| APCu | `apcu` | Requires the `apcu` extension. |
| Memcached | `memcached` | Requires a running Memcached instance and the `memcached` extension. |
| Redis | `redis` | Requires a running Redis instance and the `redis` extension. |
| SQLite Cache | `sqlitecache` | Requires the `sqlite3` extension. Survives restarts without a separate cache server. |

The installer makes the binary file cache the default when the cache directory can hold its file; otherwise the in-memory cache stays in use. Choose another cache on the admin cache page or with `php smliser cache use-adapter <identifier>`.

## Where cache is configured

| Place | What it sets | Stored in |
|---|---|---|
| `.env` | Startup default adapter: `SMLISER_CACHE_ADAPTER` (default `runtime`). | `.env` |
| **Settings → Cache** | The active adapter and its settings. | Database |

The `.env` adapter is the startup default and the fallback: administrators can choose others under **Settings → Cache**, and the `.env` value is used again if the configured adapter stops working.

## Configuring a cache adapter

1. Open **Settings → Cache**.
2. Choose an adapter from the grid.
3. Click an adapter card to configure its settings (host, port, credentials, etc.).
4. Save. Secrets are written to `.env` where applicable.

## Cache statistics

From **Settings → Cache → Cache statistics**, view live statistics for the active adapter: hits, misses, memory usage, and item counts (where the adapter reports them).

## Flushing the cache

From **Settings → Cache**, you can:

- **Flush all cache** — clear every cached item.
- **Flush expired cache** — remove only expired items.

Flushing is safe: caches are rebuilt on demand. It may briefly slow the site while items are recalculated.

## Related guides

- [Settings — cache](../settings/cache.md)
- [Reference — environment variables](../reference/environment-variables.md)
