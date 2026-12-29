# Advanced — Custom cache adapters

A custom cache adapter is a class in an extension, registered when the extension boots:

```php
CacheAdapterRegistry::instance()->add( AcmeCache::class );
```

It lives in `src/Cache/` and follows the `CacheAdapterInterface` contract from the `callismart/cache` package. The container builds it, so its constructor can ask for services.

## What an adapter does

A cache adapter stores and retrieves cached items. Smart License Server uses the cache for tokens, brute-force counters, and other short-lived data. The active adapter is chosen under **Settings → Cache** or set in `.env` (`SMLISER_CACHE_ADAPTER`).

## Registering an adapter

From the extension's `boot()`:

```php
use SmartLicenseServer\Cache\CacheAdapterRegistry;

public function boot( Container $container ) : void {
    CacheAdapterRegistry::instance()->add( AcmeCache::class );
}
```

Core entries win: an extension can add but never replace a core adapter.

## Built-in adapters

| Adapter | Identifier | Notes |
|---|---|---|
| Binary File Cache | `binaryfile` | Default for new installations. Persistent, one file; no PHP extension required. |
| Runtime | `runtime` | In-memory; lost after each request. |
| APCu | `apcu` | Requires the `apcu` extension. |
| Memcached | `memcached` | Requires Memcached and the `memcached` extension. |
| Redis | `redis` | Requires Redis and the `redis` extension. |
| SQLite Cache | `sqlitecache` | Requires `sqlite3`. Survives restarts. |

## Related guides

- [Extensions](../developers/extensions.md)
- [Settings — cache](../settings/cache.md)
- [Administration — cache](../administration/cache.md)
