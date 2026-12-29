# Cache

- [Introduction](#introduction)
- [Configuration](#configuration)
    - [Array Cache Stores](#array-cache-stores)
    - [Serializable Cached Objects](#serializable-cached-objects)
    - [Driver Prerequisites](#driver-prerequisites)
    - [Swoole Table Cache](#swoole-table-cache)
    - [Building Cache Stacks](#building-cache-stacks)
    - [Session Cache](#session-cache)
    - [Cache Failover](#cache-failover)
- [Cache Usage](#cache-usage)
    - [Obtaining a Cache Instance](#obtaining-a-cache-instance)
    - [Retrieving Items From the Cache](#retrieving-items-from-the-cache)
    - [Storing Items in the Cache](#storing-items-in-the-cache)
    - [Extending Item Lifetime](#extending-item-lifetime)
    - [Removing Items From the Cache](#removing-items-from-the-cache)
    - [Cache Memoization](#cache-memoization)
    - [The Cache Helper](#the-cache-helper)
- [Cache Tags](#cache-tags)
    - [Redis Tag Modes](#redis-tag-modes)
    - [All Tag Mode](#all-tag-mode)
    - [Any Tag Mode](#any-tag-mode)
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

Some of the data retrieval or processing tasks performed by your application could be CPU intensive or take several seconds to complete. When this is the case, it is common to cache the retrieved data for a time so it can be retrieved quickly on subsequent requests for the same data. The cached data is usually stored in a very fast data store such as [Redis](https://redis.io), a relational database, local files, or Swoole tables.

Thankfully, Hypervel provides an expressive, unified API for various cache backends, allowing you to take advantage of their blazing fast data retrieval and speed up your web application.

> [!NOTE]
> Redis reserves `_lock:` after the cache prefix for locks, and `_all:` and `_any:` for cache tags. Keep application keys outside these namespaces. Clients sharing cache values need matching prefixes and serialization settings. With native serialization, Hypervel wraps `false` and arrays whose only key is `__hypervel_cache_native_value`. To share those values with clients using PHP serialization directly, configure `Redis::SERIALIZER_NONE` on both sides.

<a name="configuration"></a>
## Configuration

Your application's cache configuration file is located at `config/cache.php`. In this file, you may specify which cache store you would like to be used by default throughout your application. Hypervel supports Redis, relational databases, local files, filesystem disks, Swoole tables, session storage, cache stacks, failover stores, and the `array`, `worker-array`, and `null` stores that are convenient for automated tests and in-memory cache data.

The cache configuration file also contains a variety of other options that you may review. By default, Hypervel is configured to use the `database` cache driver, which stores serialized cache values in your application's database.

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

The policy applies to serializing array and worker-array stores, database, file, storage, Redis using `Redis::SERIALIZER_NONE`, and Swoole. A stack applies the same policy through each serializing layer. Array stores with serialization disabled keep live values, while the session cache follows the separate serializer selected in `config/session.php`.

When a denied root object is read, PHP returns an `__PHP_Incomplete_Class`. Nested denied objects follow normal PHP behavior: using the object directly raises an error containing `The script tried to` and names the denied class. Eloquent's `toArray` and `toJson` omit an incomplete relation instead of returning it as `null`. Add the named class to the configured array or a boot-time resolver. If the class was removed from the application, clear the stale cache entry instead.

You may register an optional boot-time callback for top-level incomplete objects. Without a callback, Hypervel leaves PHP's incomplete object unchanged:

```php
use Hypervel\Support\Facades\Cache;

Cache::handleUnserializableClassUsing(function (string $key, ?string $class) {
    // ...
});
```

Native PhpRedis serializers restore values before Hypervel can apply the PHP class policy. Use `Redis::SERIALIZER_NONE` when policy enforcement is required. Native PHP and igbinary serializers preserve PHP object types while bypassing the policy. Msgpack also preserves classes and references when `msgpack.php_only=1`; without PHP-only mode, and with the JSON serializer, objects become arrays. Configure `msgpack.php_only` in `php.ini` before workers start rather than changing this process-wide setting while requests are running.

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

The scheduler removes expired database cache entries at 11 minutes past each hour. Configure `pruning.database.schedule` or disable the task with `pruning.database.enabled` in `config/cache.php`. By default, it prunes database stores backing your default cache, including stack and failover layers. To prune specific stores instead, list their names in `pruning.database.stores`. You can also run `php artisan cache:prune-db-expired` manually or pass one or more store names.

<a name="redis"></a>
#### Redis

Before using a Redis cache with Hypervel, install the PhpRedis PHP extension using [PIE](https://github.com/php/pie):

```shell
pie install phpredis/phpredis
```

Redis cache tags support two modes. The default `all` mode works on standard Redis deployments. The `any` tag mode requires Redis 8.0+ or Valkey 9.0+ and PhpRedis 6.3.0+, because it uses Redis hash-field expiration commands for tag indexes.

```php
'redis' => [
    'driver' => 'redis',
    'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
    'tag_mode' => env('REDIS_CACHE_TAG_MODE', 'all'),
    'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'cache'),
],
```

You may run the `cache:redis-doctor` command to verify your Redis cache configuration and feature support:

```shell
php artisan cache:redis-doctor
```

Cache operations, locks, and funnels need replies from Redis as they run, so they cannot use a Redis connection while it is queuing a pipeline or transaction. Calling them inside a `pipeline` or `transaction` callback on the connection they use throws a `LogicException`, so make those calls before or after the pipeline.

<a name="storage"></a>
#### Storage

The `storage` cache driver allows you to store cached values on any of your application's configured [filesystem disks](/docs/{{version}}/filesystem). This can be useful when you want to use an existing disk, such as an S3 disk, as a key / value cache store:

```php
'storage' => [
    'driver' => 'storage',
    'disk' => env('CACHE_STORAGE_DISK'),
    'path' => env('CACHE_STORAGE_PATH', 'framework/cache/data'),
],
```

Reserve the directory named by the prefix’s `xxh128` hash under `path`. Each prefix, including the empty string, has its own directory. Clearing the store deletes only that directory, even when `path` is the disk root.

<a name="swoole-table-cache"></a>
### Swoole Table Cache

The `swoole` cache driver stores cache values in a Swoole table. This can be useful for very hot cache values that should be served from memory without a Redis or database round trip. Swoole tables are stored in memory and are cleared when the server restarts. The table is shared by the workers forked from one server, so forgetting a key in one worker removes it for all of them. It is not shared with independently started processes, such as `queue:work`, other server instances, or other machines.

Resolving a Swoole cache store, directly or inside a stack, leaves its table unallocated in a standalone command until the store needs it. Servers allocate their configured tables before forking workers.

Swoole tables are bounded by their configured row count and column size. Hypervel's Swoole cache store supports `lru`, `lfu`, `ttl`, and `noeviction` eviction policies, as well as a memory-limit buffer and eviction proportion:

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

The available eviction policy constants are `EVICTION_POLICY_LRU`, `EVICTION_POLICY_LFU`, `EVICTION_POLICY_TTL`, and `EVICTION_POLICY_NOEVICTION`.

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

When you call `add` with a positive TTL, it returns `false` if the item already exists. Likewise, calling `get` on a lock returns `false` if the lock is already held. If the table has no room to add the item, acquire the lock, or store the result of an `increment` or `decrement`, Hypervel throws an exception.

When flushing a large Swoole table with `flush` or `flushLocks`, choose a time when traffic is low. If another worker waits more than one second to write to the table or remove an expired item during a read, it throws an exception.

<a name="cache-intervals"></a>
#### Cache Intervals

In addition to the typical methods provided by Hypervel's cache system, the Swoole cache driver features interval based caches. These caches are automatically refreshed at the specified interval and should be registered within the `boot` method of one of your application's service providers. For example, the following cache will be refreshed every sixty seconds:

```php
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\DB;

Cache::store('swoole')->interval('order-count', function () {
    return DB::table('orders')->count();
}, seconds: 60);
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

This configuration aggregates two other cache stores: `swoole` and `redis`. When caching data, both stores are written sequentially. Set a layer's `ttl` to a positive number of seconds to cap its lifetime, or omit it to inherit the item's lifetime.

When retrieving data, if there is a cache hit in the `swoole` layer, the data will be returned immediately and the Redis cache will not be queried. If there is a cache miss in the `swoole` layer, the stack driver will check the Redis layer. If Redis contains the value, the value will be returned and backfilled into the Swoole layer for future requests.

If a later layer rejects a write or throws an exception, Hypervel removes the value from the earlier layers that were already written. A failed backfill does not hide a valid value from a lower layer. However, exceptions raised while backfilling are still thrown so configuration and service failures remain visible.

Locks and lock-backed helpers, such as `Cache::lock`, `Cache::funnel`, and `Cache::withoutOverlapping`, are delegated to the bottom layer of the stack. Use a lock-capable bottom store, such as Redis, when a stack is your default cache store.

> [!WARNING]
> Each application server has its own Swoole table. When one server updates or forgets a key, another server can keep serving its local copy until it expires. Keep the local layer's `ttl` short enough for the data you cache. In the example above, another server can serve its existing copy for up to three seconds. Without a layer cap, the item's full lifetime applies.

`Cache::flexible()` rechecks its refresh marker against the bottom layer after acquiring the lock so a stale local marker does not trigger a duplicate refresh.

<a name="session-cache"></a>
### Session Cache

The `session` cache driver stores cache values inside the active session store. This is useful for per-user scratch data that should live with the user's session:

```php
'session' => [
    'driver' => 'session',
    'key' => env('SESSION_CACHE_KEY', '_cache'),
],
```

Session cache values use the serialization strategy configured for the session. With the default `json` strategy, cached PHP objects do not retain their type or value across requests, so this store does not provide PSR-16's exact-value guarantee for objects. If your application needs to cache PHP objects in the session, set the `serialization` option in `config/session.php` to `php` and review the [security considerations](/docs/{{version}}/session#configuration).

<a name="cache-failover"></a>
### Cache Failover

The `failover` driver retries cache data operations on another store when a store fails. [Atomic locks](#atomic-locks) always use one store.

To configure a failover cache store, specify the `failover` driver and provide an array of store names to attempt in order. By default, Hypervel includes an example failover configuration in your application's `config/cache.php` configuration file:

```php
'failover' => [
    'driver' => 'failover',
    'stores' => [
        'database',
        'array',
    ],
],
```

Once you have configured a store that uses the `failover` driver, you will need to set the failover store as your default cache store in your application's `.env` file to make use of the failover functionality:

```ini
CACHE_STORE=failover
```

When a cache store operation fails and failover is activated, Hypervel will dispatch the `Hypervel\Cache\Events\CacheFailedOver` event, allowing you to report or log that a cache store has failed. Its `storeName` identifies the failed backing store, while `failoverStoreName` identifies the configured failover store when available.

Reads, writes and increments stop at the first store that returns without throwing. `forget`, `flush` and flushing [cache tags](#cache-tags) try every store to prevent stale values from reappearing. A partial failure returns `false`. If every store throws, the last exception propagates.

A data read can use a different store from the lock protecting it. Use a single store when both must share a backend.

<a name="cache-usage"></a>
## Cache Usage

<a name="obtaining-a-cache-instance"></a>
### Obtaining a Cache Instance

To obtain a cache store instance, you may use the `Cache` facade, which is what we will use throughout this documentation. The `Cache` facade provides convenient, terse access to the underlying implementations of the Hypervel cache contracts:

```php
<?php

namespace App\Http\Controllers;

use Hypervel\Support\Facades\Cache;

class UserController extends Controller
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

Like `get`, these methods accept a default value or a closure that returns the default when the item is missing. An `InvalidArgumentException` is thrown if the retrieved value has an incompatible type, or if the item is missing and no suitable default is provided. The `integer` and `float` methods also accept numeric strings that represent valid integer or float values, respectively.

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
#### Incrementing / Decrementing Values

The `increment` and `decrement` methods may be used to adjust the value of integer items in the cache. Both of these methods accept an optional second argument indicating the amount by which to increment or decrement the item's value:

```php
// Initialize the value if it does not exist...
Cache::add('key', 0, now()->plus(hours: 4));

// Increment or decrement the value...
Cache::increment('key');
Cache::increment('key', $amount);
Cache::decrement('key');
Cache::decrement('key', $amount);
```

If the item does not exist or has expired, these methods start from zero and store the new value indefinitely.

When using a Redis cache store, atomic counters require disabling both PhpRedis serialization and compression or enabling the PhpRedis 6.2+ `pack_ignore_numbers` option. See the [PhpRedis serialization documentation](/docs/{{version}}/redis#phpredis-serialization) for configuration details.

<a name="retrieve-store"></a>
#### Retrieve and Store

Sometimes you may wish to retrieve an item from the cache, but also store a default value if the requested item doesn't exist. For example, you may wish to retrieve all users from the cache or, if they don't exist, retrieve them from the database and add them to the cache. You may do this using the `Cache::remember` method:

```php
$value = Cache::remember('users', $seconds, function () {
    return DB::table('users')->get();
});
```

If the item does not exist in the cache, the closure passed to the `remember` method will be executed and its result will be placed in the cache.

If you need to know whether the item was retrieved from the cache instead of by executing the given closure, you may use the `rememberWithWarmth` method. This method returns an array containing the cached value and a boolean indicating whether the item was "warm", meaning it was retrieved from the cache and not resolved from the closure:

```php
[$value, $warm] = Cache::rememberWithWarmth('users', $seconds, function () {
    return DB::table('users')->get();
});
```

You may use the `rememberForever` method to retrieve an item from the cache or store it forever if it does not exist:

```php
$value = Cache::rememberForever('users', function () {
    return DB::table('users')->get();
});
```

<a name="negative-caching"></a>
#### Negative Caching

Sometimes `null` is a real result that you want to cache. For example, you may look up a user, a feature flag, or an external resource and determine that nothing exists. Caching that "not found" result can prevent repeated database queries or API calls for the same missing data. This is often referred to as *negative caching*.

By default, the `remember` family does not cache `null` values. If the closure returns `null`, the value will be treated as a cache miss and the closure will run again on the next call.

If you would like to cache `null` results, you may use the `rememberNullable`, `rememberForeverNullable`, and `flexibleNullable` methods:

```php
$value = Cache::rememberNullable('users:'.$id, 300, function () use ($id) {
    return User::find($id);
});

$value = Cache::rememberForeverNullable('settings:'.$key, function () use ($key) {
    return Settings::get($key);
});

$value = Cache::flexibleNullable('users:'.$id, [5, 10], function () use ($id) {
    return User::find($id);
});
```

If the closure returns a real value, it will be cached as usual. If the closure returns `null`, Hypervel will cache that result and return `null` on subsequent calls until the cache entry expires or is cleared.

The `searNullable` method is also available as an alias of `rememberForeverNullable`.

<a name="swr"></a>
#### Stale While Revalidate

When using the `Cache::remember` method, some users may experience slow response times if the cached value has expired. For certain types of data, it can be useful to allow partially stale data to be served while the cached value is recalculated in the background, preventing some users from experiencing slow response times while cached values are calculated. This is often referred to as the "stale-while-revalidate" pattern, and the `Cache::flexible` method provides an implementation of this pattern.

The flexible method accepts an array that specifies how long the cached value is considered "fresh" and when it becomes "stale". The first value in the array represents the number of seconds the cache is considered fresh, while the second value defines how long it can be served as stale data before recalculation is necessary.

If a request is made within the fresh period (before the first value), the cache is returned immediately without recalculation. If a request is made during the stale period (between the two values), the stale value is served to the user, and a [deferred function](/docs/{{version}}/helpers#deferred-functions) is registered to refresh the cached value after the response is sent to the user. If a request is made after the second value, the cache is considered expired, and the value is recalculated immediately, which may result in a slower response for the user:

```php
$value = Cache::flexible('users', [5, 10], function () {
    return DB::table('users')->get();
});
```

<a name="retrieve-delete"></a>
#### Retrieve and Delete

If you need to retrieve an item from the cache and then delete the item, you may use the `pull` method. Like the `get` method, `null` will be returned if the item does not exist in the cache:

```php
$value = Cache::pull('key');

$value = Cache::pull('key', 'default');
```

<a name="storing-items-in-the-cache"></a>
### Storing Items in the Cache

You may use the `put` method on the `Cache` facade to store items in the cache:

```php
Cache::put('key', 'value', $seconds = 10);
```

If the storage time is not passed to the `put` method, the item will be stored indefinitely:

```php
Cache::put('key', 'value');
```

Instead of passing the number of seconds as an integer, you may also pass a `DateTimeInterface` instance representing the desired expiration time of the cached item:

```php
Cache::put('key', 'value', now()->plus(minutes: 10));
```

<a name="store-if-not-present"></a>
#### Store if Not Present

The `add` method will only add the item to the cache if it does not already exist in the cache store. The method will return `true` if the item is actually added to the cache. Otherwise, the method will return `false`. The `add` method is an atomic operation on stores that provide native support for it:

```php
Cache::add('key', 'value', $seconds);
```

<a name="extending-item-lifetime"></a>
### Extending Item Lifetime

The `touch` method allows you to extend the lifetime (TTL) of an existing cache item. The `touch` method will return `true` if the cache item exists and its expiration time was successfully extended. If the item does not exist in the cache, the method will return `false`:

```php
Cache::touch('key', 3600);
```

You may provide an integer number of seconds, a `DateInterval`, or a `DateTimeInterface` instance to specify the new lifetime or expiration time:

```php
Cache::touch('key', now()->plus(hours: 2));
```

Providing a zero or negative number of seconds, or an expiration time in the past, removes the item from the cache.

<a name="storing-items-forever"></a>
#### Storing Items Forever

The `forever` method may be used to store an item in the cache permanently. Since these items will not expire, they must be manually removed from the cache using the `forget` method:

```php
Cache::forever('key', 'value');
```

> [!NOTE]
> If you are using the `swoole` driver, items stored using the `forever` method do not expire based on time, but may still be evicted when the table reaches its capacity, depending on the configured eviction policy.

<a name="removing-items-from-the-cache"></a>
### Removing Items From the Cache

You may remove items from the cache using the `forget` method:

```php
Cache::forget('key');
```

You may pass an array of keys to remove multiple items. The method returns `true` only if every removal succeeds:

```php
Cache::forget(['first', 'second']);
```

You may also remove items by providing a zero or negative number of expiration seconds:

```php
Cache::put('key', 'value', 0);

Cache::put('key', 'value', -5);
```

Use `flush()` or `php artisan cache:clear [store]` to clear a store.

- Redis removes values and tag indexes under the store prefix. Locks and funnel slots survive. Give each store a distinct, non-overlapping prefix. An empty store prefix requires a dedicated Redis database or an exclusive Redis client prefix.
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
Cache::memo()->put('name', 'John');   // Writes to underlying cache...
Cache::memo()->get('name');           // Hits underlying cache...
Cache::memo()->get('name');           // Memoized, does not hit cache...

Cache::memo()->put('name', 'Jane');   // Forgets memoized value, writes new value...
Cache::memo()->get('name');           // Hits underlying cache again...
```

The memoized cache also supports [cache tags](#cache-tags) when the underlying store does. In all mode, values are memoized separately for each list of tags, and flushing tags through the memoized cache forgets the memoized tagged values:

```php
$permissions = Cache::memo()->tags(['permissions', "user:{$user->id}"])->remember(
    "permissions:{$user->id}", 3600, fn () => $user->loadPermissions()
);
```

When the underlying store uses [any tag mode](#any-tag-mode), tagged items are read by their plain keys, so `Cache::memo()->tags(...)->remember(...)` and `Cache::memo()->get(...)` share memoized values. A tagged write through the memoized cache forgets the memoized value for its key, and a tag flush through the memoized cache forgets every memoized value for the store.

Memoized values are scoped to the current request, job, or coroutine context. They are not stored on the worker for the lifetime of the process.

<a name="the-cache-helper"></a>
### The Cache Helper

In addition to using the `Cache` facade, you may also use the global `cache` function to retrieve and store data via the cache. When the `cache` function is called with a single, string argument, it will return the value of the given key:

```php
$value = cache('key');
```

If you provide an array of key / value pairs and an expiration time to the function, it will store values in the cache for the specified duration:

```php
cache(['key' => 'value'], $seconds);

cache(['key' => 'value'], now()->plus(minutes: 10));
```

When the `cache` function is called without any arguments, it returns an instance of the `Hypervel\Contracts\Cache\Factory` implementation, allowing you to call other caching methods:

```php
cache()->remember('users', $seconds, function () {
    return DB::table('users')->get();
});
```

> [!NOTE]
> When testing calls to the global `cache` function, you may use the `Cache::shouldReceive` method just as if you were [testing the facade](/docs/{{version}}/mocking#mocking-facades).

<a name="cache-tags"></a>
## Cache Tags

> [!WARNING]
> Cache tags are supported by the `redis`, `array`, `failover`, `null`, and `stack` cache drivers. Stack tags require an any-mode composition; see [Tagged Cache Stacks](#tagged-cache-stacks). Cache tags are not supported by the `file`, `storage`, `database`, `swoole`, or `session` drivers. The [memoized cache](#cache-memoization) supports tags when its underlying store does.

The `flush` method returns `true` only when every tag or taggable stack layer accepts the flush. The null cache driver rejects tag identifier writes, so tagged flushes on that driver return `false` even though tagged reads continue to behave as cache misses.

<a name="redis-tag-modes"></a>
### Redis Tag Modes

Hypervel's Redis cache driver supports two tag modes: `all` and `any`. You may configure the mode using the `tag_mode` option for your Redis cache store:

```php
'redis' => [
    'driver' => 'redis',
    'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
    'tag_mode' => env('REDIS_CACHE_TAG_MODE', 'all'),
],
```

The `all` mode is the default and behaves like Laravel's classic tagged cache: the full set of tags acts as a namespace. The `any` mode treats tags as invalidation indexes instead of namespaces.

The two Redis tag modes write to different tag namespaces (`_all:tag:...` and `_any:tag:...`) and cannot share tagged cache data. If you switch modes on an existing store, you should flush the cache first.

<a name="all-tag-mode"></a>
### All Tag Mode

In `all` mode, cache tags allow you to tag related items in the cache and then flush all cached values that have been assigned a given tag. You may access a tagged cache by passing an ordered array of tag names. For example, let's access a tagged cache and `put` a value into the cache:

```php
use Hypervel\Support\Facades\Cache;

Cache::tags(['people', 'artists'])->put('John', $john, $seconds);
Cache::tags(['people', 'authors'])->put('Anne', $anne, $seconds);
```

Items stored via tags may not be accessed without also providing the tags that were used to store the value. To retrieve a tagged cache item, pass the same ordered list of tags to the `tags` method, then call the `get` method with the key you wish to retrieve:

```php
$john = Cache::tags(['people', 'artists'])->get('John');

$anne = Cache::tags(['people', 'authors'])->get('Anne');
```

You may flush all items that are assigned a tag or list of tags. For example, the following code would remove all caches tagged with either `people`, `authors`, or both. So, both `Anne` and `John` would be removed from the cache:

```php
Cache::tags(['people', 'authors'])->flush();
```

In contrast, the code below would remove only cached values tagged with `authors`, so `Anne` would be removed, but not `John`:

```php
Cache::tags('authors')->flush();
```

<a name="any-tag-mode"></a>
### Any Tag Mode

The Redis `any` tag mode requires Redis 8.0+ or Valkey 9.0+ and PhpRedis 6.3.0+. In this mode, tags are used for writing, indexing, and flushing only. Items are stored under their plain cache keys, so you should retrieve them without calling `tags()`:

```php
use Hypervel\Support\Facades\Cache;

Cache::tags(['user:42', 'team:7'])->put('profile:42', $profile, 3600);

$profile = Cache::get('profile:42');
```

Because tags are invalidation indexes in `any` mode, flushing any one tag removes all cache items that were written with that tag:

```php
Cache::tags(['user:42'])->flush();
```

Tag membership is synchronized by tagged writes. Plain `Cache::forget($key)` removes any-mode tag membership for that key, and `Cache::touch($key, $ttl)` keeps the key and tag metadata TTLs in sync. Plain `put` and `forever` are plain rewrites; they do not add tags or refresh tag metadata for an already-tagged value. To change a tagged value's TTL or tags, write it again through `tags()`. Avoid application keys starting with `_any:tag:` or ending in `:_any:tags`, which Redis uses for tag indexes. On Redis Cluster, a flush across slots can stop after removing a tag entry but before deleting its value, so retrying the flush may miss that value. A flush can also miss a key that is retagged while stale tags are being pruned.

> [!WARNING]
> In `any` mode, attempting to retrieve, check, pull, forget, touch, or retrieve many cache items through a tagged cache will throw a `BadMethodCallException`. Use the direct `Cache::get`, `Cache::has`, `Cache::pull`, `Cache::forget`, `Cache::touch`, and `Cache::many` methods with the full cache key instead.

The `items` method returns a generator yielding all key / value pairs indexed by the given tags. This can be useful for debugging or bulk operations:

```php
foreach (Cache::tags(['user:42'])->items() as $key => $value) {
    // ...
}
```

<a name="tagged-cache-stacks"></a>
### Tagged Cache Stacks

The `stack` driver supports cache tags when its taggable layers are all configured in `any` mode. Tagged stack writes record tag indexes in the taggable layers, while reads continue to use the stack's plain-key path: an L1 hit returns immediately, and an L2 hit backfills upper layers. Flush tagged entries through `tags()`, then read them through the plain cache key:

```php
Cache::store('stack')->tags(['user:42'])->put('profile:42', $profile, 3600);

$profile = Cache::store('stack')->get('profile:42');

Cache::store('stack')->tags(['user:42'])->flush();
```

A stack supports tags when it has at least one taggable layer, and every layer from the first taggable layer down to the bottom is an any-mode taggable store. Non-taggable microcache layers may sit above that region:

```php
'auth-stack' => [
    'driver' => 'stack',
    'stores' => [
        'swoole' => ['ttl' => 3],
        'redis-any',
    ],
],

'redis-any' => [
    'driver' => 'redis',
    'connection' => 'cache',
    'tag_mode' => 'any',
],
```

Putting a non-taggable layer below the taggable region is rejected because it can resurrect flushed values. For example, a `[redis-any, file]` stack could flush Redis, then miss Redis, read the old value from `file`, and backfill the flushed value into Redis again.

After a tag flush, non-taggable upper layers may still serve their cached value until that layer's TTL expires. This bounded staleness is the normal microcache tradeoff. Configure node-local upper layers with a short `ttl` override; without one, staleness is bounded by the cached item's own TTL. Use `Cache::store(...)->supportsTags()` to test whether a configured stack currently supports tags.

Direct stack writes and `Cache::touch()` use plain layer writes. For tagged stack items, write the value through `tags()` again when tag metadata must remain authoritative for a TTL or tag change.

<a name="pruning-stale-tag-entries"></a>
### Pruning Stale Tag Entries

Redis tag indexes may accumulate stale references to expired or deleted cache items. You may prune stale tag entries using the `cache:prune-stale-tags` Artisan command:

```shell
php artisan cache:prune-stale-tags

php artisan cache:prune-stale-tags redis
```

The scheduler prunes Redis tag indexes daily at 03:43 when Redis backs the default cache, including its stack or failover layers. In `config/cache.php`, set `pruning.stale_tags.schedule` to change the time or `pruning.stale_tags.enabled` to `false` to disable the task. To select specific stores instead, set `pruning.stale_tags.stores` to their names. Multiple stores are pruned in order, just as when you pass them to the command.

<a name="atomic-locks"></a>
## Atomic Locks

> [!WARNING]
> Use a lock-capable store such as `redis`, `database`, `file`, `swoole`, `array` or `worker-array`. For distributed locks, configure all servers to use the same shared lock storage.
>
> To share a Redis lock, use the same Redis database, client and cache prefixes, `_lock:` namespace, lock name and owner encoding. Reserve lock names starting with `_funnel:` for concurrency limits.
>
> A stack uses its bottom layer. A [failover store](#cache-failover) uses the first configured store that supports locks for both `lock` and `restoreLock`. Errors propagate without triggering `CacheFailedOver`. Switching stores during an outage could give two callers the same lock.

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

The `redis`, `database`, `file`, `swoole`, and `array` cache lock drivers support atomic TTL refresh and remaining-lifetime inspection via the `Hypervel\Contracts\Cache\RefreshableLock` interface. This is useful for long-running work where you want to extend the lock as you go rather than acquiring a single conservative lock up front:

```php
use RuntimeException;

$lock = Cache::lock('processing', 60);

if ($lock->get()) {
    try {
        foreach ($items as $item) {
            $this->process($item);

            if (! $lock->refresh()) {
                throw new RuntimeException('Lost the lock while processing.');
            }
        }
    } finally {
        $lock->release();
    }
}
```

The `refresh` method is atomic. If the lock has expired or has been acquired by another process, it will return `false` without modifying the lock. You may pass an explicit TTL to refresh the lock for a different duration:

```php
$lock->refresh(120);
```

Calling `refresh` without arguments re-applies the duration used when the lock was acquired. For native-expiry drivers such as Redis, file, Swoole, and array, a lock acquired with `0` seconds is permanent, so `refresh()` verifies ownership and returns whether this process still owns the lock. Database locks cannot be truly permanent because the database has no native TTL cleanup; a lock acquired with `0` seconds uses the driver's default crash-safety timeout, and `refresh()` extends that timeout again.

Calling `refresh` with a non-positive explicit TTL will throw an `InvalidArgumentException`.

You may inspect the number of seconds remaining before a refreshable lock expires using the `getRemainingLifetime` method. This method returns `null` if the lock does not exist or has no expiration:

```php
$remaining = $lock->getRemainingLifetime();
```

> [!NOTE]
> If your code may receive different lock implementations, check that the lock is an instance of `Hypervel\Contracts\Cache\RefreshableLock` before calling `refresh` or `getRemainingLifetime`. Non-refreshable lock drivers throw a `RuntimeException` for these methods.

<a name="flushing-locks"></a>
### Flushing Locks

You may clear all atomic locks in the cache using the `flushLocks` method:

```php
Cache::flushLocks();
```

`redis`, `array`, `worker-array`, `swoole` and `tenant` support `flushLocks()`. `null` does nothing. `database` needs a separate lock table and `file` needs a separate lock directory. Stack stores delegate to their bottom layer, while memoized caches delegate to their underlying store. A failover store flushes only its [selected lock store](#atomic-locks), which must support flushing.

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

To clear another store's locks, name it directly with `php artisan cache:clear <store> --locks`.

<a name="concurrency-limiting"></a>
### Concurrency Limiting

Hypervel's atomic lock functionality also provides a few ways to limit concurrent execution of closures. Use `withoutOverlapping` when you want to allow only one running instance across your infrastructure:

```php
Cache::withoutOverlapping('foo', function () {
    // Lock acquired after waiting a maximum of 10 seconds...
});
```

By default, the lock is held until the closure finishes executing, and the method waits up to 10 seconds to acquire the lock. You may customize these values using additional arguments:

```php
Cache::withoutOverlapping('foo', function () {
    // Lock acquired for 120 seconds after waiting a maximum of 5 seconds...
}, lockFor: 120, waitFor: 5);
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

To create our custom cache driver, we first need to implement the `Hypervel\Contracts\Cache\Store` [contract](/docs/{{version}}/contracts). So, a custom cache implementation might look something like this:

```php
<?php

namespace App\Extensions;

use Hypervel\Contracts\Cache\Store;

class CustomStore implements Store
{
    public function get(string $key): mixed {}
    public function many(array $keys): array {}
    public function put(string $key, mixed $value, int $seconds): bool {}
    public function putMany(array $values, int $seconds): bool {}
    public function increment(string $key, int $value = 1): bool|int {}
    public function decrement(string $key, int $value = 1): bool|int {}
    public function forever(string $key, mixed $value): bool {}
    public function touch(string $key, int $seconds): bool {}
    public function forget(string $key): bool {}
    public function flush(): bool {}
    public function getPrefix(): string {}
}
```

We just need to implement each of these methods using your underlying cache backend. For an example of how to implement each of these methods, take a look at the `Hypervel\Cache\RedisStore` in the [Hypervel cache source code](https://github.com/hypervel/cache/blob/{{version}}/src/RedisStore.php). Once our implementation is complete, we can finish our custom driver registration by calling the `Cache` facade's `extend` method:

```php
Cache::extend('custom', function (Application $app, array $config) {
    return Cache::repository(new CustomStore);
});
```

> [!NOTE]
> If you're wondering where to put your custom cache driver code, you could create an `Extensions` namespace within your `app` directory. However, keep in mind that Hypervel does not have a rigid application structure and you are free to organize your application according to your preferences.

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
| `cache:redis-doctor [--store=]` | Run diagnostic checks against a Redis cache store. |
| `cache:redis-benchmark [--store=]` | Benchmark Redis cache scenarios, including tag modes, bulk operations, and reads. |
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
> Cache additions handled by a store's native atomic `add` operation do not dispatch cache events. Redis `any` tag mode performs `add` atomically with or without a time-to-live. On Redis Cluster, the conditional value write is atomic while tag index updates run separately and can race with a concurrent write to the same key.

<div class="overflow-auto">

| Event Name                                      |
|-------------------------------------------------|
| `Hypervel\Cache\Events\CacheFailedOver`         |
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

Memoized and failover caches rely on their backing repositories for events by default. For example, `flushLocks()` reports the selected lock store's name. The `CacheFailedOver` event still reports [data failover](#cache-failover).

<a name="credits"></a>
## Credits

Hypervel Cache began as a port of [Laravel Cache](https://github.com/illuminate/cache) and has been adapted for Hypervel's framework architecture and coroutine runtime.
