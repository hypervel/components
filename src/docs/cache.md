# Cache

- [Introduction](#introduction)
- [Configuration](#configuration)
    - [Coordination Store](#coordination-store)
    - [Array Cache Stores](#array-cache-stores)
    - [Serializable Cached Objects](#serializable-cached-objects)
    - [Driver Prerequisites](#driver-prerequisites)
    - [Swoole Table Cache](#swoole-table-cache)
    - [Building Cache Stacks](#building-cache-stacks)
    - [Session Cache](#session-cache)
- [Cache Usage](#cache-usage)
    - [Obtaining a Cache Instance](#obtaining-a-cache-instance)
    - [Retrieving Items From the Cache](#retrieving-items-from-the-cache)
    - [Read From a Replica](#replica-reads)
    - [Storing Items in the Cache](#storing-items-in-the-cache)
    - [Extending Item Lifetime](#extending-item-lifetime)
    - [Removing Items From the Cache](#removing-items-from-the-cache)
    - [Cache Memoization](#cache-memoization)
- [Cache Tags](#cache-tags)
    - [Enable Redis Tag Indexing](#redis-tag-index)
    - [Tagged Cache Stacks](#tagged-cache-stacks)
    - [Pruning Stale Tag Entries](#pruning-stale-tag-entries)
- [Atomic Locks](#atomic-locks)
    - [Managing Locks](#managing-locks)
    - [Managing Locks Across Processes](#managing-locks-across-processes)
    - [Refreshing Locks](#refreshing-locks)
    - [Flushing Locks](#flushing-locks)
    - [Concurrency Limiting](#concurrency-limiting)
- [Adding Custom Cache Drivers](#adding-custom-cache-drivers)
    - [Writing the Driver](#writing-the-driver)
    - [Registering the Driver](#registering-the-driver)
- [Console Commands](#console-commands)
- [Events](#events)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

Inject `Hypervel\Cache\CacheManager` and call `store()` for the default repository or `store('catalog')` for a named one. A key identifies one value in a store. Add [tags](#cache-tags) when a change can invalidate several keys. Use [replica reads](#replica-reads) only when an old value or a false miss is acceptable.

Give each application a [distinct Redis prefix](/docs/{{version}}/redis#key-prefixes) to isolate cached data and locks. Use the same prefix and serialization settings on all workers that share those entries.

> [!NOTE]
> Redis reserves `_lock:` after the cache prefix for locks, and `_tagged:` for indexed cache entries. Keep application keys outside these namespaces. With native serialization, Hypervel wraps `false` and arrays whose only key is `__hypervel_cache_native_value`. To share those values with clients using PHP serialization directly, set `options.serializer` to `none` and disable native serialization on the other client.

<a name="configuration"></a>
## Configuration

Choose the default store in `config/cache.php`. Hypervel supports Redis, relational databases, local files, Swoole tables, sessions, cache stacks, `array`, `worker-array` and `null`. Configure replication and failover within the backing service so all clients share the same data and locks.

Hypervel uses the `database` cache driver by default. Omit the store name or pass `null` to `store()` or `memo()` to use the configured default. An empty name is invalid. Store and table names are literal, including dots, `'0'` and `'null'`. Match driver names exactly, including `worker-array`. A custom creator registered for a driver takes precedence.

Set `cache.default` and configure named stores during boot before first use. Workers reuse each named repository. Use `Cache::store($name)` to select one for an operation or `Cache::build($config)` to build a separate repository. Repositories that point to the same backend and prefix can still share data.

<a name="coordination-store"></a>
### Coordination Store

The coordination store holds worker and scheduler signals, job locks and debounce tokens, exception counts, command locks, cache-based maintenance state and Telescope controls. All participating processes must share it.

`CACHE_COORDINATION_STORE` defaults to `database-coordination` and requires the cache tables. Changing `CACHE_STORE` alone leaves worker polling on SQL. To use Redis for both, set both names in `.env`.

```ini
CACHE_STORE=redis
CACHE_COORDINATION_STORE=redis-coordination
```

The two coordination stores reuse the corresponding database or Redis settings. Their prefix starts with `_coordination:` followed by the application cache prefix. Keep prefixes nonempty and ensure neither starts with the other on shared storage. Otherwise clearing the application cache can erase control state.

Before changing coordination stores or prefixes, stop producers, drain queued work and stop workers. Account for active locks, pause and maintenance signals and unexpired replay windows. Processes using different stores cannot see each other’s state.

Database cache stores use their configured connection or `database.default`, even inside `DB::usingConnection()`. The shipped database stores read `DB_CACHE_CONNECTION`. Include the tenant or database identity in keys when records can share an ID, or select separate stores. See [custom user cache keys](/docs/{{version}}/authentication#user-lookup-cache-custom-keys).

If you dispatch unique or debounced jobs inside long transactions, use `redis-coordination` or set `DB_CACHE_CONNECTION` to a separate connection so these writes stay outside the transaction. With SQLite, use a separate database file to avoid competing for the same write lock.

- On one host, all processes can use the same file cache directory or a database store backed by the same SQLite file.
- Across hosts, use one shared Redis or database store. Read from the primary so replica lag cannot hide a signal. Match the prefix, connections and lock settings on every server. Clearing coordination data erases pause and maintenance signals, resets job exception counts and can stop workers that saw a restart timestamp at startup.
- For single-process tests only, explicitly select `worker-array`. It shares state across coroutines in one application.

Inject `Hypervel\Cache\CacheManager` and call `coordinationStore()` for shared control signals. The manager validates the store on first use. A custom driver must return a repository over a shared `Hypervel\Contracts\Cache\CoordinationStore` with working locks and atomic timed adds. An empty store name, a stack, or a tenant, session, Swoole, `array` or `null` store cannot coordinate processes.

<a name="array-cache-stores"></a>
### Array Cache Stores

Hypervel provides two in-memory array cache stores.

The `array` store is per-request. Values written to this store are visible only during the current HTTP request, queued job, scheduled task, or other unit of work. When that work finishes, the values are discarded.

Hypervel implements this with coroutine context. Child coroutines start with a fresh context by default. If you intentionally copy parent context with APIs such as `parallel(..., copyContext: true)` or `Coroutine::fork()`, the child receives the parent array cache's current values as a starting point. Later cache writes remain isolated to that child coroutine. If serialization is disabled and a cached value is an object, normal PHP object-reference behavior still applies to that object.

The `worker-array` store keeps values for the lifetime of the current worker process. Values are shared by all requests, jobs, tasks, and coroutines handled by that worker. They are not shared across worker processes, servers, or restarts.

The same boundary applies to `worker-array` locks: they coordinate work only within one worker. When a lock must span workers, use a store shared by those workers, such as Swoole for the workers of one server, or Redis across independently started processes and servers.

Expired values and locks are removed when accessed, and later mutations also reclaim expired records that are no longer accessed. Values stored forever and locks without an expiration remain until they are explicitly removed, flushed, or the worker exits.

Use `array` for request-local test and scratch data. Use `worker-array` only when worker-local persistence is the intended behavior:

```php
'stores' => [
    'array' => [
        'driver' => 'array',
        'serialize' => false,
    ],

    'worker-array' => [
        'driver' => 'worker-array',
        'serialize' => false,
    ],
],
```

<a name="serializable-cached-objects"></a>
### Serializable Cached Objects

Hypervel applies one global class policy to PHP-serialized cache values. By default, `serializable_classes` is `false`, so PHP may instantiate only classes contributed by framework, package, and application providers. When their caching is enabled, Auth and Sanctum contribute their configured root models and the standard Eloquent collection and pivot classes they use.

Set this option to an array to add application-owned classes, or to `null` / `true` to allow every class:

```php
'serializable_classes' => [
    App\Data\UserProfile::class,
],
```

You should generally list only the application-owned classes your cached values require. Allowing every class permits any class named in a cached value to be instantiated when the value is read. Even with an allowlist, only trusted code should be able to write to your cache.

Packages and applications may contribute classes lazily from a service provider's `boot` method. Contributions are combined with the configured array in registration order, and duplicates are removed:

```php
use App\Models\Organization;
use App\Models\Team;
use Hypervel\Support\Facades\Cache;

public function boot(): void
{
    Cache::allowSerializableClassesUsing(fn (): array => [
        Organization::class,
        Team::class,
    ]);
}
```

The resolver is evaluated after all providers have run their `boot` methods. Configure any values it reads, such as model classes, in `boot` as well. Declare application relation models, morph targets, custom collections and pivots, and any other nested objects that may be cached. Unknown class names may be declared without loading them immediately.

The policy applies to serializing array and worker-array stores, database, file, Redis with `options.serializer` set to `none`, and Swoole. A stack applies the same policy through each serializing layer. Array stores with serialization disabled keep live values, while the session cache follows the separate serializer selected in `config/session.php`.

When a denied root object is read, PHP returns an `__PHP_Incomplete_Class`. Nested denied objects follow normal PHP behavior: using the object directly raises an error containing `The script tried to` and names the denied class. Eloquent's `toArray` and `toJson` omit an incomplete relation instead of returning it as `null`. Add the named class to the configured array or a boot-time resolver. If the class was removed from the application, clear the stale cache entry instead.

You may register an optional boot-time callback for top-level incomplete objects. Without a callback, Hypervel leaves PHP's incomplete object unchanged:

```php
use Hypervel\Support\Facades\Cache;

Cache::handleUnserializableClassUsing(function (string $key, ?string $class) {
    // ...
});
```

Native [PhpRedis serializers](/docs/{{version}}/redis#phpredis-serialization) restore values before Hypervel can enforce the class policy. For model caches choose `none`, `php`, `igbinary` or `msgpack` with `msgpack.php_only=1`. Set that flag in `php.ini` before workers start. JSON and Msgpack without PHP-only mode can turn models into arrays.

Igbinary maintains a table of repeated strings and class names, which can suit Eloquent graphs with repeated attribute keys. Msgpack provides a compact binary encoding but repeats string and class names. Benchmark your own values and access patterns before choosing a serializer.

<a name="driver-prerequisites"></a>
### Driver Prerequisites

<a name="prerequisites-database"></a>
#### Database

When using the `database` cache driver, you will need database tables to contain cache data and cache locks. Hypervel's application skeleton includes default `cache` and `cache_locks` table migrations. If your application does not contain these migrations, you may use the `make:cache-table` Artisan command to create them:

```shell
php artisan make:cache-table

php artisan migrate
```

Keys, lock names and owners are case-sensitive and preserve trailing spaces. Include the store prefix when sizing keys and lock names.

- MySQL and MariaDB allow 1,020 bytes per identifier and 16,777,215 bytes per serialized value. Oversized writes throw `InvalidArgumentException`, even with strict SQL mode off.
- PostgreSQL stores identifiers as text. Keys and lock names must fit a primary index entry. Use a fixed-length digest for long inputs such as full URLs.

The scheduler removes expired database cache entries at 11 minutes past each hour. Configure `pruning.database.schedule` or disable the task with `pruning.database.enabled` in `config/cache.php`. By default, it prunes built-in database stores backing the default cache, including stack layers, and the database coordination store. To prune specific stores instead, list their names in `pruning.database.stores`. Running `php artisan cache:prune-db-expired` uses the same selection even when scheduling is disabled. Pass one or more store names to override it.

<a name="redis"></a>
#### Redis

[Install PhpRedis and check the server requirements](/docs/{{version}}/redis#requirements). Leave indexing off unless you need [tag invalidation](#redis-tag-index). Use primary routing for both data and locks.

```php
'redis' => [
    'driver' => 'redis',
    'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
    'tags' => false,
    'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'cache'),
],
```

Run [`php artisan doctor`](/docs/{{version}}/doctor) to check active Redis connections and feature support.

Cache operations, locks, and funnels need replies from Redis as they run, so they cannot use a Redis connection while it is queuing a pipeline or transaction. Calling them inside a `pipeline` or `transaction` callback on the connection they use throws a `LogicException`, so make those calls before or after the pipeline.

<a name="swoole-table-cache"></a>
### Swoole Table Cache

The `swoole` cache driver stores cache values in a Swoole table. This can be useful for very hot cache values that should be served from memory without a Redis or database round trip. Swoole tables are stored in memory and are cleared when the server restarts. The table is shared by the workers forked from one server, so forgetting a key in one worker removes it for all of them. It is not shared with independently started processes, such as `queue:work`, other server instances, or other machines.

Resolving a Swoole cache store, directly or inside a stack, leaves its table unallocated in a standalone command until the store needs it. Servers allocate their configured tables before forking workers.

Swoole tables have a fixed row count and column size. Configure how the store frees space when it approaches capacity.

```php
use Hypervel\Cache\SwooleStore;

'swoole' => [
    'driver' => 'swoole',
    'table' => 'default',
    'memory_limit_buffer' => 0.05,
    'eviction_policy' => SwooleStore::EVICTION_POLICY_LRU,
    'eviction_proportion' => 0.05,
    'eviction_interval' => 10000, // milliseconds
    'interval_refresh_interval' => 1000, // milliseconds
],
```

`EVICTION_POLICY_LRU` evicts the least recently used entries first. Reads, successful writes and counter changes update recency. `EVICTION_POLICY_NOEVICTION` removes only expired entries and skips recency tracking.

With either policy, writing a new key throws if the table has no room for another row. Size the table for bursts between eviction passes.

The `eviction_interval` option controls how often stale records are pruned and memory-pressure eviction runs. The `interval_refresh_interval` option controls how often registered interval caches are checked and refreshed by the first Swoole worker.

The table itself is configured in the `swoole_tables` section of your `config/cache.php` file:

```php
'swoole_tables' => [
    'default' => [
        'rows' => 1024,
        'bytes' => 10240,
        'conflict_proportion' => 0.2,
    ],
],
```

When a Swoole store is used in a cache stack, `bytes` must be large enough for the serialized stack record, including its value and expiration data. Hypervel throws an exception when a record is too large instead of silently skipping the Swoole layer.

An existing key makes `add()` return `false`. A held lock makes `get()` on that lock return `false`. A full Swoole table can reject a write, lock or counter update.

When flushing a large Swoole table with `flush` or `flushLocks`, choose a time when traffic is low. If another worker waits more than one second to write to the table or remove an expired item during a read, it throws an exception.

<a name="cache-intervals"></a>
#### Cache Intervals

For [demand-driven refresh](#swr), use `staleWhileRevalidate()`. To refresh a Swoole table on a fixed interval, register the resolver once at boot on the underlying `SwooleStore`.

```php
use Hypervel\Cache\SwooleStore;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\DB;

$store = Cache::store('swoole')->getStore();
if (! $store instanceof SwooleStore) {
    throw new LogicException('Configure the swoole cache store with the swoole driver.');
}

$store->interval('order-count', static fn () => DB::table('orders')->count(), seconds: 60);
```

The closure is serialized and run by the first server worker, so it may only capture serializable values.

<a name="building-cache-stacks"></a>
### Building Cache Stacks

Hypervel provides a multi-tier caching architecture. The `stack` driver allows you to combine multiple cache layers for high-performance reads. To illustrate how to use cache stacks, let's take a look at an example configuration that you might see in a production application:

```php
'stack' => [
    'driver' => 'stack',
    'stores' => [
        'swoole' => [
            'ttl' => 3, // seconds
        ],
        'redis',
    ],
],
```

This stack writes to Swoole and Redis in sequence. Set a layer's `ttl` to a positive number of seconds to cap its lifetime, or omit it to inherit the item's lifetime.

Give each layer distinct storage, including within nested stacks. Hypervel rejects a repeated store object when it builds a stack. If two Redis stores use the same database and key layout, give them different prefixes so clearing one cannot delete the other's entries. Separate stacks can share a bottom store.

Reads stop at the first hit and copy it to the layers that missed, subject to the [tagged backfill rules](#tagged-cache-stacks). If it expires before a copy, the read still returns that value and leaves the destination untouched. A concurrent update can race a live copy and leave stale data indefinitely for permanent entries without a layer TTL.

If a later layer rejects a write or throws an exception, Hypervel removes the value from the earlier layers that were already written. A failed backfill does not hide a valid value from a lower layer. However, exceptions raised while backfilling are still thrown so configuration and service failures remain visible.

Locks and lock-backed helpers, such as `Cache::lock`, `Cache::funnel`, and `Cache::withoutOverlapping`, are delegated to the bottom layer of the stack. Use a lock-capable bottom store, such as Redis, when a stack is your default cache store.

> [!WARNING]
> Each application server has its own Swoole table. When one server updates or forgets a key, another server can keep serving its local copy until it expires. Keep the local layer's `ttl` short enough for the data you cache. In the example above, another server can serve its existing copy for up to three seconds. Without a layer cap, the item's full lifetime applies.

`staleWhileRevalidate()` checks the bottom layer before refreshing a stale local entry.

<a name="session-cache"></a>
### Session Cache

Use `$cache->store('session')` on the injected cache factory for short-lived values scoped to one browser session. [Session caching](/docs/{{version}}/session#session-cache) shares the session’s storage and serialization settings.

<a name="cache-usage"></a>
## Cache Usage

<a name="obtaining-a-cache-instance"></a>
### Obtaining a Cache Instance

To obtain a cache store instance, you may use the `Cache` facade, which is what we will use throughout this documentation. The `Cache` facade provides convenient, terse access to the underlying implementations of the Hypervel cache contracts:

```php
<?php

namespace App\Http\Controllers;

use Hypervel\Support\Facades\Cache;

class UserController
{
    /**
     * Show a list of all users of the application.
     */
    public function index(): array
    {
        $value = Cache::get('key');

        return [
            // ...
        ];
    }
}
```

<a name="accessing-multiple-cache-stores"></a>
#### Accessing Multiple Cache Stores

Using the `Cache` facade, you may access various cache stores via the `store` method. The key passed to the `store` method should correspond to one of the stores listed in the `stores` configuration array in your `cache` configuration file:

```php
$value = Cache::store('file')->get('foo');

Cache::store('redis')->put('bar', 'baz', 600); // 10 Minutes
```

You may also pass an enum case as the store name. Backed enums use their values, while unit enums use their case names:

```php
use App\Enums\CacheStore;

$value = Cache::store(CacheStore::Redis)->get('foo');
```

<a name="retrieving-items-from-the-cache"></a>
### Retrieving Items From the Cache

The `Cache` facade's `get` method is used to retrieve items from the cache. If the item does not exist in the cache, `null` will be returned. If you wish, you may pass a second argument to the `get` method specifying the default value you wish to be returned if the item doesn't exist:

```php
$value = Cache::get('key');

$value = Cache::get('key', 'default');
```

You may even pass a closure as the default value. The result of the closure will be returned if the specified item does not exist in the cache. Passing a closure allows you to defer the retrieval of default values from a database or other external service:

```php
$value = Cache::get('key', function () {
    return DB::table(/* ... */)->get();
});
```

You may also use enums as cache keys. Backed enums use their values, while unit enums use their case names:

```php
use App\Enums\CacheKey;

Cache::put(CacheKey::Visits, 10, 600);

$visits = Cache::get(CacheKey::Visits);
```

<a name="reading-and-writing-batches"></a>
#### Reading and Writing Batches

For several keys, use `getMany()` and `putMany()` on an injected `Hypervel\Contracts\Cache\Repository`. This lets drivers with native batch support avoid a round trip per key.

```php
$cache->putMany(['stock:7' => 12, 'stock:9' => 4], 60);
$stock = $cache->getMany(['stock:7', 'stock:9', 'stock:11'], default: 0);
// ['stock:7' => 12, 'stock:9' => 4, 'stock:11' => 0]
```

`getMany()` reads each distinct key from the iterable's values once and returns a keyed array in first-seen order. Missing and null values use the default, which is `null` when omitted.

<a name="retrieving-typed-values"></a>
#### Retrieving Typed Values

You may use the `string`, `integer`, `float`, `boolean`, and `array` methods to retrieve a cache item as a specific type:

```php
$name = Cache::string('user:display_name', 'Guest');
$attempts = Cache::integer('login:attempts', 0);
$rating = Cache::float('product:rating', 0.0);
$active = Cache::boolean('user:active', false);
$settings = Cache::array('user:settings', []);
```

Supply a default or a closure for a miss. An incompatible value or a miss without a suitable default throws `InvalidArgumentException`. `integer()` and `float()` accept numeric strings of the requested type and reject booleans.

Use `integer()` for counters. With the default Redis serializer, `get()` can return `'1'` for a stored integer `1`. Redis keeps the number in a form it can increment atomically.

<a name="determining-item-existence"></a>
#### Determining Item Existence

The `has` method may be used to determine if an item exists in the cache. This method will also return `false` if the item exists but its value is `null`:

```php
if (Cache::has('key')) {
    // ...
}
```

Pass an array of keys to check that every item exists and has a non-null value:

```php
Cache::has(['first', 'second']);
```

<a name="incrementing-decrementing-values"></a>
#### Change a counter with increment()

Pass a signed integer. The result is the new integer, including zero. A rejected update throws. Use a single atomic store for shared counters. Stacks and the null store reject counters.

```php
$cache->add('tickets', 0, 3600);
$total = $cache->increment('tickets', 5);
$remaining = $cache->increment('tickets', -2);
```

A missing or expired counter starts at zero with the store's permanent lifetime. Use `add()` with an integer to set an initial deadline. Updates keep that deadline. Invalid values and overflow leave the original entry unchanged.

For Redis counters enable `pack_ignore_numbers` or disable both [native serialization and compression](/docs/{{version}}/redis#phpredis-serialization). The option leaves integers unencoded. Native serializers and compression can still encode numeric strings such as `'0'` or `'-12'`, which prevents Redis from incrementing them.

<a name="retrieve-store"></a>
#### Retrieve and Store

Sometimes you may wish to retrieve an item from the cache, but also store a default value if the requested item doesn't exist. For example, you may wish to retrieve all users from the cache or, if they don't exist, retrieve them from the database and add them to the cache. You may do this using the `Cache::remember` method:

```php
$value = Cache::remember('users', $seconds, function () {
    return DB::table('users')->get();
});
```

Pass a TTL closure to `remember()`, `rememberWithWarmth()` or [`rememberNullable()`](#negative-caching) to set expiry from the loader result. Cache hits skip the closure. Only `rememberNullable()` passes it a null result.

If you need to know whether the item was retrieved from the cache instead of by executing the given closure, you may use the `rememberWithWarmth` method. This method returns an array containing the cached value and a boolean indicating whether the item was "warm", meaning it was retrieved from the cache and not resolved from the closure:

```php
[$value, $warm] = Cache::rememberWithWarmth('users', $seconds, function () {
    return DB::table('users')->get();
});
```

Pass `null` as the lifetime to `remember()` or `rememberNullable()` to keep a result without an expiry. If the store refuses a fill, the caller still receives the loaded value. Store exceptions propagate.

<a name="negative-caching"></a>
#### Negative Caching

When a loader returns `null`, `remember()`, `rememberWithWarmth()` and `staleWhileRevalidate()` skip the write. The next lookup runs the loader again.

To cache a missing result, use `rememberNullable()` or `staleWhileRevalidateNullable()`. All `remember` methods count a cached null as a hit. Both refresh methods serve a fresh cached null from `staleWhileRevalidateNullable()` without calling the loader. `get()` returns the default and `has()` returns false.

Give missing results a shorter lifetime so new records appear sooner. Here `$cache` is an injected `Hypervel\Contracts\Cache\Repository`.

```php
$name = $cache->rememberNullable(
    key: "catalog:product:{$id}:name",
    ttl: fn (?string $name): int => $name === null ? 30 : 3600,
    callback: fn (): ?string => $catalog->productName($id),
);
```

<a name="swr"></a>
#### Stale While Revalidate

Use `staleWhileRevalidate()` when a slightly outdated result is acceptable. Inject `Hypervel\Contracts\Cache\Repository` as `$cache`. Use a store with locks and a key dedicated to this operation.

```php
$summary = $cache->staleWhileRevalidate(
    key: 'catalog:summary',
    freshFor: 30,
    expireAfter: 120,
    lockFor: 15,
    callback: fn () => $catalog->summary(),
);
```

| Seconds since storage | Result |
| --- | --- |
| Under 30 | Return the cached value. |
| 30 to under 120 | Return the cached value and [defer](/docs/{{version}}/helpers#deferred-functions) one refresh per entry in this request or job. |
| 120 or more, or a miss | Run the loader immediately. Concurrent misses can run it more than once. |

`expireAfter` includes the fresh period. Require `0 <= freshFor < expireAfter`. Set `lockFor` longer than the longest refresh in seconds. A crashed worker releases its claim when the lease expires. Set `alwaysDefer: true` to request refresh even when the operation fails.

The refresh reads the full entry again under the lock. It skips a deleted or replaced entry. Invalidating during the loader cannot stop its write. A `null` result clears the stale entry unless you use `staleWhileRevalidateNullable()`.

<a name="retrieve-delete"></a>
#### Retrieve and Delete

`pull()` reads and deletes in separate steps. Concurrent callers can read the same value. On a miss or cached null it returns the default, calling a default closure after deletion so a replacement survives.

```php
$value = Cache::pull('key');

$value = Cache::pull('key', 'default');
```

<a name="replica-reads"></a>
### Read From a Replica

Ordinary database cache reads use the writer. Redis cache reads use the primary that owns the key. For stale-tolerant data, inject `Hypervel\Cache\CacheManager` as `$manager` and name a store explicitly.

```php
$reader = $manager->replicaReader('catalog');
$product = $reader->get('product:42');
$prices = $reader->getMany(['price:42', 'price:50']);
```

A replica can return a deleted value or miss a recent write. On a miss, use `$manager->store('catalog')->remember(...)` to recheck before computing a value. The reader offers only `get()` and `getMany()`. It never fills the cache, deletes expired rows or retries failures through the ordinary store. Avoid it for authentication, revocation, locks and other decisions that require current data.

- **Database** — Configure a read endpoint on the base connection. Use the [writable base name](/docs/{{version}}/database#services-that-require-a-writer) for the store. An explicit replica read overrides sticky and temporary writer preferences for that query. An open transaction stays on its writer. A permanent `::write` route has no usable read endpoint.
- **Redis** — Set `replica_connection` on the store to a separate connection in `database.redis`. Point it at a reader for the same dataset and budget for its own pool. Match Cluster mode, database, client prefix, serializer, compression and `pack_ignore_numbers`. On standalone or Sentinel use a distinct reader endpoint. Sentinel discovers the primary. On Cluster set [read routing](/docs/{{version}}/redis#clusters) to `primary_and_replicas` on the reader connection only. This permits primary reads even when replicas are available.
- **Tenant stores** — Configure the reader on the Redis backing store. The same reader follows the current tenant on every call. Stacks and local stores do not provide replica readers.

<a name="storing-items-in-the-cache"></a>
### Storing Items in the Cache

Inject `Hypervel\Contracts\Cache\Repository` for the default store. Give each write a lifetime in seconds, a `DateInterval`, a deadline or `null` for no expiry. Eviction can still remove a permanent entry.

```php
$cache->put('report:7', $report, ttl: 600);
$cache->put('import:cursor', $cursor, ttl: null);
```

`put()` and `putMany()` return void. They throw if the store refuses a write. For optional fills, use `tryPut()` or `tryPutMany()`. They return `false` on refusal and let exceptions propagate. A batch can succeed for some keys before a failure.

<a name="store-if-not-present"></a>
#### Store if Not Present

Use `add()` to create a value only if the key is absent or expired. It returns `true` on insertion. A live entry, including a cached null, prevents insertion. A nonpositive lifetime returns `false`. A refusal or file lock contention can also return `false`, so that result alone cannot prove another writer succeeded.

Redis, database, Swoole and file stores use conditional creation for both timed and permanent writes. Pass `ttl: null` for the store's permanent lifetime. Database stores use ten years. File stores need shared locks across all writers. Session stores only check the current session snapshot. Concurrent session saves can overwrite each other.

On a stack, the bottom layer decides whether `add()` succeeds. A successful insert clears upper copies so a delayed reply cannot overwrite a newer value. The next ordinary read fetches the current entry from the bottom and refills the upper layers. A failed clear is reported and can leave a stale copy. It does not roll back the insert. A losing add leaves every layer untouched.

```php
Cache::add('key', 'value', $seconds);
```

<a name="extending-item-lifetime"></a>
### Extending Item Lifetime

Use a single store to change a live entry’s expiry with `touch()`. It preserves the value, including null, and succeeds even if the expiry stays the same. A positive lifetime returns `false` for a missing or expired key.

Stacks reject positive lifetimes for `touch()` with `NotSupportedException`. Rewriting the entry to change its expiry could overwrite a concurrent update or restore a deleted value. An elapsed deadline still deletes the key from every layer.

```php
Cache::touch('key', 3600);
```

You may provide an integer number of seconds, a `DateInterval`, or a `DateTimeInterface` instance to specify the new lifetime or expiration time:

```php
Cache::touch('key', now()->plus(hours: 2));
```

An elapsed deadline or nonpositive lifetime uses the [deletion rules](#removing-items-from-the-cache).

<a name="removing-items-from-the-cache"></a>
### Removing Items From the Cache

Use `forget()` for one key and `forgetMany()` for an iterable of keys. Missing keys count as success. Both methods, `flush()` and `flushLocks()` return void and throw on refusal. A failed batch may already have removed some keys.

Nonpositive lifetimes and elapsed deadlines delete the targeted values. A refused deletion throws for `put()` and `putMany()` and returns `false` for `tryPut()`, `tryPutMany()` and `touch()`.

Use `flush()` or `php artisan cache:clear [store]` to clear a store.

- Redis clears only the selected layout. Plain stores skip the indexed segment. Indexed stores clear their data and indexes. Both preserve locks and funnel slots. Give each store a distinct, non-overlapping prefix. An empty store prefix requires a dedicated Redis database or an exclusive Redis client prefix.
- A Redis clear scans the database and runs `UNLINK` in batches. Writes can interleave and a failure can leave a partial clear. Use [tags](#cache-tags) for targeted invalidation.
- Use `Redis::connection('cache')->flushdb('ASYNC')` only if that connection has a dedicated database and you intend to delete **every key, including active locks**. This skips the scan and sends one command per primary.
- Database stores delete rows whose keys start with the literal store prefix. Use non-overlapping prefixes for shared tables. An empty prefix clears the whole table and requires dedicated tables.

<a name="cache-memoization"></a>
### Cache Memoization

Hypervel's memoized cache allows you to temporarily store resolved cache values in memory during a single request or job execution. This prevents repeated cache hits within the same execution, significantly improving performance.

To use the memoized cache, invoke the `memo` method:

```php
use Hypervel\Support\Facades\Cache;

$value = Cache::memo()->get('key');
```

The `memo` method optionally accepts the name of a cache store, which specifies the underlying cache store the memoized driver will decorate:

```php
// Using the default cache store...
$value = Cache::memo()->get('key');

// Using the Redis cache store...
$value = Cache::memo('redis')->get('key');
```

The first `get` call for a given key retrieves the value from your cache store, but subsequent calls within the same request or job will retrieve the value from memory:

```php
// Hits the cache...
$value = Cache::memo()->get('key');

// Does not hit the cache, returns memoized value...
$value = Cache::memo()->get('key');
```

When calling methods that modify cache values (such as `put`, `increment`, `remember`, etc.), the memoized cache automatically forgets the memoized value and delegates the mutating method call to the underlying cache store:

```php
Cache::memo()->put('name', 'John', 600);   // Writes to underlying cache...
Cache::memo()->get('name');           // Hits underlying cache...
Cache::memo()->get('name');           // Memoized, does not hit cache...

Cache::memo()->put('name', 'Jane', 600);   // Forgets memoized value, writes new value...
Cache::memo()->get('name');           // Hits underlying cache again...
```

The memoized store uses the same keys for tagged and untagged entries. Writing through it evicts the affected keys from the current memo. Calling `invalidateTags()` on it clears that store's entire memo before invalidating the backing entries. Changes through another repository leave values already memoized in this coroutine alone.

<a name="cache-tags"></a>
## Cache Tags

Use the key to identify one entry and tags to describe what can make it stale. Include every dimension that changes the result in the key. In a shared store, include the tenant in both keys and tenant-specific tags. The tenant cache driver qualifies both for you.

```php
$cache = $manager->store('catalog');
$page = $cache->remember(
    'site:7:page:42',
    600,
    fn () => $pages->render(7, 42),
    tags: ['site:7', 'template:9'],
);

$page = $cache->get('site:7:page:42');
$cache->invalidateTags(['template:9', 'site:8']);
```

This removes entries matching **any** requested tag. A missing tag is a successful no-op. Invalidation returns void and throws on failure. It can finish only part of a batch, and an in-flight fill can write after invalidation.

Use a nonempty list of nonempty strings or backed enum cases. Hypervel converts backed values to strings and ignores duplicates. The order never changes which entry a key selects.

| Operation | Effect on tags |
| --- | --- |
| `put()`, `putMany()`, `tryPut()`, `tryPutMany()` | A successful write replaces all tags. Omitting `tags` or passing `null` removes them. |
| `add()` | Only the winning insert sets tags. |
| `remember()`, `rememberWithWarmth()`, `rememberNullable()` | The fill sets tags. A hit leaves them alone. |
| `staleWhileRevalidate()`, `staleWhileRevalidateNullable()` | Pass `tags:` on each call so a refresh stores the intended tags. A replacement or invalidation before the refresh starts cancels that refresh. |
| `increment()` | Preserve the current tags unless a list is supplied. A new counter starts with only the supplied tags. |
| `touch()` | On a single store, preserve tags and update their deadlines. |
| `forget()`, `forgetMany()`, `pull()` | Remove by key. An old tag cannot invalidate a replacement that no longer carries it. |

Use `supportsTags()` to check a repository. The `array` and `worker-array` stores scan their local entries once per invalidation. Redis requires [indexing](#redis-tag-index). Memoized and tenant stores follow their backing store. The `null` store has nothing to invalidate. Database, file, session and Swoole stores reject tags.

<a name="redis-tag-index"></a>
### Enable Redis Tag Indexing

Set `'tags' => true` on a Redis store in `config/cache.php`. Use a fresh store prefix or clear the old layout before changing this setting. Changing the setting switches the physical keys for **every** entry in the store. Keep the setting consistent across workers.

```php
'catalog' => [
    'driver' => 'redis',
    'connection' => 'cache',
    'tags' => true,
],
```

Use Redis 8.0+ or Valkey 9.0+. Prefer Valkey 9.2+ for compact hashes with expiring fields. Run `php artisan doctor` to check the version and eviction settings on each primary.

- Reads use ordinary Redis strings. Batch reads group keys by bucket. Neither checks the tag index on a hit.
- Writes update an entry and its memberships in one same-slot script. A tagged touch needs two calls and returns `false` if the key disappears or its tags change between calls. A touch without tags needs one call.
- Standalone and Sentinel use one index. Cluster distributes indexed keys across 12 fixed buckets. Invalidating even a sparse tag checks every bucket. A single hot key stays on one primary. A nonempty Redis hash tag such as `{catalog}` in the client or store prefix deliberately pins the whole index to one slot. Omit braces in these prefixes to distribute entries. `putMany()` sends a separate script to each occupied bucket and splits large groups into smaller scripts. More tags reduce the number of entries per script. Keep unrelated, untagged workloads on a plain store to avoid index maintenance.
- An entry has one field per tag in each direction. The value and both sets of fields share a deadline. Budget for the indexes, the registry of tag names and old fields awaiting [pruning](#pruning-stale-tag-entries). In an isolated storage test with 10,000 entries, 32-byte values and three tags each, total storage averaged about 608 bytes per entry on Redis 8.0.6, 775 on Valkey 9.0.9 and 524 on Valkey 9.2.2. Key lengths and tag sharing affect the result.
- With a memory limit use `noeviction` or a `volatile-*` policy. An `allkeys-*` policy can evict an index while its values survive. With a volatile policy, only expiring values are eligible. Index hashes have field deadlines and no key expiry. Writes can fail when memory fills.

Before moving Cluster slots, see [preserving expiration deadlines](/docs/{{version}}/redis#moving-cluster-slots).

<a name="tagged-cache-stacks"></a>
### Tagged Cache Stacks

Enable tags on the bottom store. Once a layer supports tags, every layer below it must also support them. Give every unindexed or worker-local upper layer a positive lifetime cap, including inside nested stacks.

```php
'pages' => [
    'driver' => 'stack',
    'stores' => [
        'swoole' => ['ttl' => 3],
        'catalog',
    ],
],
```

Here `catalog` is the indexed Redis store above. A read can serve the Swoole copy for up to three seconds after invalidation. Use the shared store directly when that delay is unacceptable.

The stack invalidates every capable layer. Reads from lower layers copy the remaining lifetime and labels back up, honoring each layer's cap. If two stacks share a bottom store and one cannot handle tags, that stack returns a tagged hit without copying it into upper layers.

<a name="pruning-stale-tag-entries"></a>
### Prune Stale Tag Entries

Keep the scheduler running. Expiring fields disappear automatically, but overwrites, deletes and early eviction can leave old references. Invalidation checks current membership before deleting a value. Pruning reclaims old references, including permanent ones, and removes unused tag names. Frequent rewrites of long-lived entries can make both operations more expensive.

By default `cache:prune-stale-tags` runs daily at 03:43 for every built-in Redis store with indexing enabled, including named stores outside the default stack. In `config/cache.php`, set `pruning.stale_tags.schedule` for the frequency or `pruning.stale_tags.stores` for a list of target stores. A stack selects its matching layers. An empty list disables automatic selection.

For a custom store, implement `Hypervel\Contracts\Cache\CanPruneStaleTags` and select it by name. When `supportsTags()` returns true, the command calls `flushStaleTags()` and displays the returned metric names and counts.

```shell
php artisan cache:prune-stale-tags
php artisan cache:prune-stale-tags catalog
```

Both pruning commands accept explicit store names. Without names they use the configured selection even if scheduling is disabled. They check all targets before deleting anything. A manual run with no eligible target fails.

<a name="atomic-locks"></a>
## Atomic Locks

> [!WARNING]
> Use a lock-capable store such as `redis`, `database`, `file`, `swoole`, `array` or `worker-array`. For distributed locks, configure all servers to use the same shared lock storage.
>
> To share a Redis lock, use the same Redis database, client and cache prefixes, `_lock:` namespace, lock name and owner encoding. Reserve lock names starting with `_funnel:` for concurrency limits.
>
> A stack uses its bottom layer for locks.

<a name="managing-locks"></a>
### Managing Locks

Pass `Cache::lock()` a name and a lifetime in seconds. Negative lifetimes are invalid. Zero or an omitted lifetime keeps the lock until release on Redis, file, Swoole and array stores. The database store uses `lock_timeout` instead, a positive number of seconds that defaults to 86400.

```php
use Hypervel\Support\Facades\Cache;

$lock = Cache::lock('foo', 10);

if ($lock->get()) {
    // Lock acquired for 10 seconds...

    $lock->release();
}
```

The `get` method also accepts a closure. After the closure is executed, Hypervel will automatically release the lock:

```php
Cache::lock('foo', 10)->get(function () {
    // Lock acquired for 10 seconds and automatically released...
});
```

You may determine if a lock is currently held by any process using the `isLocked` method:

```php
if (Cache::lock('foo')->isLocked()) {
    // The lock currently exists...
}
```

If the lock is not available at the moment you request it, you may instruct Hypervel to wait for a specified number of seconds. If the lock cannot be acquired within the specified time limit, a `Hypervel\Contracts\Cache\LockTimeoutException` will be thrown:

```php
use Hypervel\Contracts\Cache\LockTimeoutException;

$lock = Cache::lock('foo', 10);

try {
    $lock->block(5);

    // Lock acquired after waiting a maximum of 5 seconds...
} catch (LockTimeoutException $e) {
    // Unable to acquire lock...
} finally {
    $lock->release();
}
```

The example above may be simplified by passing a closure to the `block` method. When a closure is passed to this method, Hypervel will attempt to acquire the lock for the specified number of seconds and will automatically release the lock once the closure has been executed:

```php
Cache::lock('foo', 10)->block(5, function () {
    // Lock acquired for 10 seconds after waiting a maximum of 5 seconds...
});
```

`block(0)` tries once without waiting. Set a positive interval in milliseconds with `betweenBlockedAttemptsSleepFor()` to control how often a waiting lock retries.

```php
Cache::lock('foo', 10)
    ->betweenBlockedAttemptsSleepFor(500)
    ->block(5, function () {
        // ...
    });
```

When using database locks, you may disable automatic pruning by setting your cache store's `lock_lottery` option to an empty array. You may then call `pruneExpiredLocks` on a database lock to remove expired locks explicitly.

<a name="managing-locks-across-processes"></a>
### Managing Locks Across Processes

Sometimes, you may wish to acquire a lock in one process and release it in another process. For example, you may acquire a lock during a web request and wish to release the lock at the end of a queued job that is triggered by that request. In this scenario, you should pass the lock's scoped "owner token" to the queued job so that the job can re-instantiate the lock using the given token.

In the example below, we will dispatch a queued job if a lock is successfully acquired. In addition, we will pass the lock's owner token to the queued job via the lock's `owner` method:

```php
$podcast = Podcast::find($id);

$lock = Cache::lock('processing', 120);

if ($lock->get()) {
    ProcessPodcast::dispatch($podcast, $lock->owner());
}
```

Within our application's `ProcessPodcast` job, we can restore and release the lock using the owner token:

```php
Cache::restoreLock('processing', $this->owner)->release();
```

If you would like to release a lock without respecting its current owner, you may use the `forceRelease` method:

```php
Cache::lock('processing')->forceRelease();
```

<a name="refreshing-locks"></a>
### Refreshing Locks

The `redis`, `database`, `file`, `swoole`, and `array` drivers support atomic lock refresh. Stop work if `refresh()` returns false. The lock has expired or changed owners.

```php
use Hypervel\Contracts\Cache\RefreshableLock;
use RuntimeException;

$lock = Cache::lock('processing', 60);

if (! $lock instanceof RefreshableLock) {
    throw new RuntimeException('Processing requires a refreshable lock.');
}

if ($lock->get()) {
    try {
        foreach ($items as $item) {
            $this->process($item);

            if (! $lock->refresh(120)) {
                throw new RuntimeException('Lost the lock while processing.');
            }
        }
    } finally {
        $lock->release();
    }
}
```

Pass positive seconds to change the duration for one refresh. A nonpositive argument throws `InvalidArgumentException`. Omit it to reuse the original duration. For locks acquired with zero seconds, `refresh()` checks ownership on permanent locks and extends the database driver's default timeout.

`getRemainingLifetime()` returns the seconds left, or `null` for a missing or permanent lock.

<a name="flushing-locks"></a>
### Flushing Locks

You may clear all atomic locks in the cache using the `flushLocks` method:

```php
Cache::flushLocks();
```

`redis`, `array`, `worker-array`, `swoole` and `tenant` support `flushLocks()`. `null` does nothing. `database` needs a separate lock table and `file` needs a separate lock directory. Stack stores delegate to their bottom layer, while memoized caches delegate to their underlying store.

You may check whether the current configuration supports flushing locks using the `supportsFlushingLocks` method:

```php
if (Cache::supportsFlushingLocks()) {
    Cache::flushLocks();
}
```

The repository throws `BadMethodCallException` for an unsupported store. Calling `flushLocks()` directly on a database or file store without separate lock storage throws `RuntimeException`.

> [!WARNING]
> `flushLocks()` removes active locks, including funnel slots, regardless of owner. Redis scans the lock database in batches and removes only keys under the store's lock prefix, even on a shared connection. Database stores delete locks under their store prefix. Every application sharing a prefix is affected.

You may also flush only cache locks from the command line using the `--locks` option:

```shell
php artisan cache:clear --locks
```

Without a store name, this clears locks on the application cache. For job, scheduler and command locks, name the [coordination store](#coordination-store), for example `php artisan cache:clear database-coordination --locks`. If a job overrides the store, name that store instead.

<a name="concurrency-limiting"></a>
### Concurrency Limiting

Inject `Hypervel\Contracts\Cache\Repository` as `$cache`. Use `withoutOverlapping()` on a shared lock store to run one callback at a time. Set the required `lockFor` in seconds above the longest run. The lock is released when the callback finishes or the lease expires, whichever comes first. `waitFor` defaults to 10 seconds.

```php
$cache->withoutOverlapping('catalog:import', fn () => $catalog->import(), lockFor: 120, waitFor: 5);
```

If the lock cannot be acquired within the specified wait time, a `Hypervel\Contracts\Cache\LockTimeoutException` will be thrown.

If you want controlled parallelism, use the `funnel` method to set a maximum number of concurrent executions. The `funnel` method works with any cache driver that supports locks:

```php
Cache::funnel('foo')
    ->limit(3)
    ->releaseAfter(60)
    ->block(10)
    ->then(function () {
        // Concurrency lock acquired...
    }, function () {
        // Could not acquire concurrency lock...
    });
```

The `funnel` key identifies the resource being limited. `limit()` sets the maximum concurrent executions. Zero or less denies every attempt immediately, even with `block()`. Set `releaseAfter()` to positive seconds, a positive interval or a future deadline so a crash releases the slot. An explicit `0` uses the store's [zero-second lock behavior](#atomic-locks). `block()` sets the wait in seconds. `sleep()` sets the retry interval in positive milliseconds.

For work that cannot fit inside a single callback, acquire a lease and release it explicitly later:

```php
use Hypervel\Contracts\Limiters\RefreshableLease;
use RuntimeException;

$lease = Cache::funnel('podcast-import')
    ->limit(3)
    ->releaseAfter(60)
    ->block(10)
    ->acquire();

try {
    foreach ($chunks as $chunk) {
        $this->import($chunk);

        if ($lease instanceof RefreshableLease && ! $lease->refresh()) {
            throw new RuntimeException('Lost the lease while processing.');
        }
    }
} finally {
    $lease->release();
}
```

A lease holds one slot until `release` succeeds or the `releaseAfter` safety timeout reclaims the slot after a crash. Refreshable leases support the same `refresh` and `getRemainingLifetime` methods as refreshable locks. Store-agnostic code should check `instanceof RefreshableLease` before refreshing, because some lock-backed stores cannot refresh atomically.

If you prefer to handle the timeout via exceptions instead of providing a failure closure, you may omit the second closure. A `Hypervel\Contracts\Limiters\LimiterTimeoutException` will be thrown if the lock cannot be acquired within the specified wait time:

```php
use Hypervel\Contracts\Limiters\LimiterTimeoutException;

try {
    Cache::funnel('foo')
        ->limit(3)
        ->releaseAfter(60)
        ->block(10)
        ->then(function () {
            // Concurrency lock acquired...
        });
} catch (LimiterTimeoutException $e) {
    // Unable to acquire concurrency lock...
}
```

If you would like to use a specific cache store for the concurrency limiter, you may invoke the `funnel` method on the desired store:

```php
Cache::store('redis')->funnel('foo')
    ->limit(3)
    ->block(10)
    ->then(function () {
        // Concurrency lock acquired using the "redis" store...
    });
```

> [!NOTE]
> The `funnel` method requires a cache store that supports locks (`Hypervel\Contracts\Cache\LockProvider`). If you attempt to use `funnel` with a cache store that does not support locks, a `BadMethodCallException` will be thrown.

<a name="adding-custom-cache-drivers"></a>
## Adding Custom Cache Drivers

<a name="writing-the-driver"></a>
### Writing the Driver

Implement [`Hypervel\Contracts\Cache\Store`](/docs/{{version}}/contracts). Use a conditional insert for `add(string $key, mixed $value, ?int $seconds): bool`. Positive seconds set a lifetime and null means permanent. Return the new integer from `increment()` or `false` on refusal, preserving the original value on failure. Return `true` from `forget()` for an absent key.

For tags implement `Hypervel\Contracts\Cache\TaggableStore`. Accept a trailing nullable list of normalized strings on writes and implement `supportsTags()` and `invalidateTags()`. Keep the key independent of the tags. Only null requests permanent storage. For `put()`, `putMany()` and `touch()`, zero or negative seconds delete the affected keys. Reject unsupported tags before deleting anything.

<a name="registering-the-driver"></a>
### Registering the Driver

To register the custom cache driver with Hypervel, we will use the `extend` method on the `Cache` facade. Since other service providers may attempt to read cached values within their `boot` method, we will register our custom driver within a `booting` callback. By using the `booting` callback, we can ensure that the custom driver is registered just before the `boot` method is called on our application's service providers but after the `register` method is called on all of the service providers. We will register our `booting` callback within the `register` method of our application's `App\Providers\AppServiceProvider` class:

```php
<?php

namespace App\Providers;

use App\Extensions\CustomStore;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->booting(function () {
            Cache::extend('custom', function (Application $app, array $config) {
                return Cache::repository(new CustomStore);
            });
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ...
    }
}
```

The first argument passed to the `extend` method is the name of the driver. This will correspond to your `driver` option in the `config/cache.php` configuration file. The second argument is a closure that should return a `Hypervel\Cache\Repository` instance. The closure will be passed an `$app` instance, which is an instance of the [service container](/docs/{{version}}/container), and the cache store's configuration array.

Once your extension is registered, update the `CACHE_STORE` environment variable or `default` option within your application's `config/cache.php` configuration file to the name of your extension.

<a name="console-commands"></a>
## Console Commands

Hypervel includes several Artisan commands for working with cache stores:

<div class="overflow-auto">

| Command | Purpose |
| --- | --- |
| `cache:clear [store]` | Flush a cache store. |
| `cache:clear [store] --tags=tag-a,tag-b` | Flush tagged entries. Every tag name must be non-empty. Use `--tags` and `--locks` separately. |
| `cache:clear [store] --locks` | Flush cache locks for a store that supports lock flushing. |
| `cache:forget {key} [store]` | Forget a single cache key. |
| `cache:prune-db-expired [store...]` | Prune expired rows from a database cache store. |
| `cache:prune-stale-tags [store...]` | Prune stale Redis tag index entries. |
| `make:cache-table` | Create the `cache` and `cache_locks` table migrations. |
| `cache:table` | Alias of `make:cache-table`. |

</div>

To prevent `cache:clear` from running in production, call the command's `prohibit` method from your `AppServiceProvider`'s `boot` method. This also prevents clearing locks:

```php
use Hypervel\Cache\Console\ClearCommand;

ClearCommand::prohibit($this->app->isProduction());
```

<a name="events"></a>
## Events

To execute code on every cache operation, you may listen for various [events](/docs/{{version}}/events) dispatched by the cache:

> [!NOTE]
> `add()` uses the store's conditional write and emits no synthetic read or write events. Only write and tag invalidation events carry tags. Reads and ordinary deletes identify entries by key.

<div class="overflow-auto">

| Event Name                                      |
|-------------------------------------------------|
| `Hypervel\Cache\Events\CacheFlushed`            |
| `Hypervel\Cache\Events\CacheFlushing`           |
| `Hypervel\Cache\Events\CacheFlushFailed`        |
| `Hypervel\Cache\Events\CacheLocksFlushed`       |
| `Hypervel\Cache\Events\CacheLocksFlushing`      |
| `Hypervel\Cache\Events\CacheLocksFlushFailed`   |
| `Hypervel\Cache\Events\CacheHit`                |
| `Hypervel\Cache\Events\CacheMissed`             |
| `Hypervel\Cache\Events\ForgettingKey`           |
| `Hypervel\Cache\Events\KeyForgetFailed`         |
| `Hypervel\Cache\Events\KeyForgotten`            |
| `Hypervel\Cache\Events\KeyRetrievalFailed`      |
| `Hypervel\Cache\Events\KeyWriteFailed`          |
| `Hypervel\Cache\Events\KeyWritten`              |
| `Hypervel\Cache\Events\ManyKeysRetrievalFailed` |
| `Hypervel\Cache\Events\RetrievingKey`           |
| `Hypervel\Cache\Events\RetrievingManyKeys`      |
| `Hypervel\Cache\Events\WritingKey`              |
| `Hypervel\Cache\Events\WritingManyKeys`         |

</div>

`KeyWriteFailed`, `KeyForgetFailed`, `CacheFlushFailed`, and `CacheLocksFlushFailed` expose a nullable `exception`. It contains the exact thrown exception when an operation throws and remains `null` when the store reports failure by returning `false`.

To increase performance, you may disable cache events by setting the `events` configuration option to `false` for a given cache store in your application's `config/cache.php` configuration file:

```php
'database' => [
    'driver' => 'database',
    // ...
    'events' => false,
],
```

Memoized caches rely on their backing repositories for events. For example, `flushLocks()` reports the backing store’s name.

<a name="credits"></a>
## Credits

Hypervel Cache began as a port of [Laravel Cache](https://github.com/illuminate/cache) and has been adapted for Hypervel's framework architecture and coroutine runtime.
