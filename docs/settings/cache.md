# Cache settings

**Settings → Cache** chooses the cache adapter and shows live cache statistics.

## Cache adapters

| Adapter | Identifier | Notes |
|---|---|---|
| Binary File Cache | `binaryfile` | **Default for new installations.** Persistent, one file (`smliser-cache.bin`) in the cache directory; no PHP extension required. Keep the cache directory on a local disk. |
| Runtime (in-memory array) | `runtime` | Fallback when no other cache is chosen. Tokens and brute-force counters are lost after each request. |
| APCu | `apcu` | Requires the `apcu` extension. |
| Memcached | `memcached` | Requires a running Memcached instance and the `memcached` extension. |
| Redis | `redis` | Requires a running Redis instance and the `redis` extension. |
| SQLite Cache | `sqlitecache` | Requires the `sqlite3` extension. Survives restarts without a separate cache server. |

## Choosing an adapter

1. Open **Settings → Cache**.
2. Choose an adapter from the grid. Each card shows the adapter's name and whether it is supported on this server.
3. Click an adapter card to configure its settings (host, port, credentials, etc.).
4. Save.

The default adapter is set in `.env` (`SMLISER_CACHE_ADAPTER`, default `runtime`) and is the fallback if the configured adapter is invalid or unavailable.

## Cache statistics

Open **Settings → Cache → Cache statistics** to view live statistics for the active adapter: hits, misses, memory usage, and item counts (where the adapter reports them).

## Flushing the cache

From **Settings → Cache**:

- **Flush all cache** — clear every cached item.
- **Flush expired cache** — remove only expired items.

Flushing is safe: caches are rebuilt on demand. It may briefly slow the site while items are recalculated.

## Related guides

- [Administration — cache](../administration/cache.md)
- [Reference — environment variables](../reference/environment-variables.md)
