# Redis

- [Introduction](#introduction)
- [Requirements](#requirements)
- [Configuration](#configuration)
    - [Key Prefixes](#key-prefixes)
    - [Configuring the Connection Scheme](#configuring-the-connection-scheme)
    - [PhpRedis](#phpredis)
    - [Retry and Backoff Configuration](#retry-and-backoff-configuration)
    - [Unix Socket Connections](#unix-socket-connections)
    - [PhpRedis Serialization and Compression](#phpredis-serialization)
    - [Clusters](#clusters)
    - [Sentinel](#sentinel)
    - [Connection Pooling](#connection-pooling)
- [Interacting With Redis](#interacting-with-redis)
    - [Using Multiple Redis Connections](#using-multiple-redis-connections)
    - [Registering Redis Macros](#registering-redis-macros)
    - [Redis Command Events](#redis-command-events)
    - [Holding a Pooled Connection](#holding-a-pooled-connection)
    - [Pinned Connections](#pinned-connections)
    - [Checking Cluster Connections](#checking-cluster-connections)
    - [Concurrency Limiting](#concurrency-limiting)
    - [Rate Limiting](#rate-limiting)
    - [Deleting Keys by Pattern](#deleting-keys-by-pattern)
    - [Transactions](#transactions)
    - [Pipelining Commands](#pipelining-commands)
    - [Advanced Helpers](#advanced-helpers)
- [Pub / Sub](#pubsub)
    - [Wildcard Subscriptions](#wildcard-subscriptions)
    - [Using the Subscriber](#using-the-subscriber)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

[Redis](https://redis.io) is an open source, advanced key-value store. It is often referred to as a data structure server since keys can contain [strings](https://redis.io/docs/latest/develop/data-types/strings/), [hashes](https://redis.io/docs/latest/develop/data-types/hashes/), [lists](https://redis.io/docs/latest/develop/data-types/lists/), [sets](https://redis.io/docs/latest/develop/data-types/sets/), and [sorted sets](https://redis.io/docs/latest/develop/data-types/sorted-sets/).

<a name="requirements"></a>
## Requirements

Install and enable [PhpRedis](https://packagist.org/packages/phpredis/phpredis) 6.4.0 or later for the PHP runtime that starts your workers. If your distribution ships an older extension, use [PIE](https://github.com/php/pie) and check the loaded version.

```shell
pie install 'phpredis/phpredis:^6.4'
php --ri redis
```

| Feature | Minimum Redis | Minimum Valkey |
| --- | --- | --- |
| Ordinary operations, including locks | 7.2 | 8.0 |
| [Indexed cache stores](/docs/{{version}}/cache#redis-tag-index) or user session tracking | 8.0 | 9.0 |

Both features in the second row expire individual hash fields. A shared connection needs the highest version required by any of its uses. Run [`php artisan doctor`](/docs/{{version}}/doctor) to check active connections.

On [Amazon ElastiCache](https://docs.aws.amazon.com/AmazonElastiCache/latest/dg/engine-versions.html), Redis OSS 7.1 falls below the minimum. Choose a Valkey version that meets the requirements for your features.

<a name="configuration"></a>
## Configuration

Configure Redis in `config/database.php`. Put shared client settings under `redis.options`. Override individual settings under a connection's `options`. These examples use the file’s `Hypervel\Support\Number` import.

```php
'redis' => [
    'options' => [
        'prefix' => env('REDIS_PREFIX', app_id() . ':'),
        'max_retries' => Number::tryParseNonNegativeInteger(env('REDIS_MAX_RETRIES', 3)),
        'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
        'backoff_base' => Number::tryParseNonNegativeInteger(env('REDIS_BACKOFF_BASE', 100)),
        'backoff_cap' => Number::tryParseNonNegativeInteger(env('REDIS_BACKOFF_CAP', 1000)),
    ],

    'default' => [
        'url' => env('REDIS_URL'),
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'username' => env('REDIS_USERNAME'),
        'password' => env('REDIS_PASSWORD'),
        'port' => Number::tryParseNonNegativeInteger(env('REDIS_PORT', 6379)),
        'database' => Number::tryParseNonNegativeInteger(env('REDIS_DB', 0)),
        'pool' => [
            'min_retained_connections' => (int) env('REDIS_MIN_RETAINED_CONNECTIONS', 1),
            'max_connections' => (int) env('REDIS_MAX_CONNECTIONS', 10),
            'connect_timeout' => 10.0,
            'wait_timeout' => 3.0,
            'heartbeat_interval' => ($duration = env('REDIS_HEARTBEAT_INTERVAL')) === null ? null : (float) $duration,
            'heartbeat_timeout' => (float) env('REDIS_HEARTBEAT_TIMEOUT', 1.0),
            'idle_check_interval' => null,
            'max_idle_time' => ($duration = env('REDIS_MAX_IDLE_TIME', 60)) === null ? null : (float) $duration,
            'max_lifetime' => ($duration = env('REDIS_MAX_LIFETIME')) === null ? null : (float) $duration,
        ],
    ],
],
```

The shipped `cache`, `session`, `queue` and `reverb` connections share the settings shown above through a `base` array. Each connection can override individual fields. The base contains settings directly. It cannot refer to another connection or contain another base.

Each connection can use a standalone server, Sentinel or Cluster. Credentials, `context`, `pool` and local `options` are optional. Standalone and Sentinel connections default to database zero.

An omitted or null `name` disables `CLIENT SETNAME`. An omitted or null `timeout` uses the pool's `connect_timeout`. Without a `scheme`, the URL or context selects the transport, defaulting to TCP. Cluster also uses its seeds to select a transport and has no client name.

URL parameters override matching settings. For example, `?options[read_timeout]=2.5` preserves the local prefix. The same one-level merge applies to `pool`, `cluster`, `sentinel` and TLS `context`. Supply complete lists such as Cluster seeds. Prefixes are literal strings, including `0`.

Within a record, the URL wins over individual fields. A connection's own fields override the shared URL. For example, these settings select database 1 for cache and database 0 for the other connections.

```ini
REDIS_URL="tcp://127.0.0.1:6379?database=0"
REDIS_CACHE_DB=1
```

To change the endpoint when using `REDIS_URL`, set the connection's own URL, such as `REDIS_CACHE_URL`, or remove its `base` and configure it independently. A connection's own URL replaces the entire shared URL, including its credentials and query settings. Separate defaults such as `REDIS_PASSWORD` still apply.

An inherited URL fixes the host, port, scheme, Cluster and Sentinel modes, seeds, Sentinel nodes and master name. Changing these could send credentials to another server or drop TLS. You can still override Sentinel credentials and timeouts. Without a URL, override the host and port independently.

Use a nonempty connection name. Omit the name or pass `null` for the default. Names such as `jobs.primary` are literal keys in `database.redis`. The names `client`, `options` and `clusters` are reserved. Set `events`, `cluster.enabled` and `sentinel.enabled` to booleans. They default to false.

Include a scheme and host in each URL. Use `redis`, `valkey` or `tcp` for TCP and `rediss`, `valkeys` or `tls` for TLS. Schemes are case-insensitive. The URL determines the transport. Hypervel rejects `driver` and `scheme` query parameters. For [Unix sockets](#unix-socket-connections), leave the URL and scheme unset.

Percent-encode reserved characters and non-ASCII bytes in the username and password. For example, write `@` as `%40`. You can also omit credentials from the URL and set `username` and `password` separately. Hypervel decodes URL credentials once. Malformed URLs fail before a connection opens.

Use ports 1–65535 for TCP and TLS. With separate settings, put the port in `port`, outside `host`. A scheme in the host must match the configured scheme. Use port 0 only for an absolute Unix socket path. Avoid integer casts on port settings. A typo such as `638O` can become port 638.

Choose a database in the URL path (`/2`) or query (`?database=2`). Supplying both is an error. Either overrides the connection's `database` setting. Use a nonnegative integer or a string of decimal digits. [Parse the environment value](/docs/{{version}}/helpers#method-number-try-parse-non-negative-integer) before connecting. An integer cast can silently select database 0 for malformed input. Redis Cluster supports only database 0.

<a name="key-prefixes"></a>
#### Key Prefixes

Hypervel prefixes every key it stores in Redis using the `prefix` option of your Redis configuration. By default, this prefix is derived from your [application ID](/docs/{{version}}/configuration#application-id). If several instances of the same application share a Redis server, such as a production and a staging environment hosted on the same machine, they will use the same prefix and read each other's data. For example, the queue worker of one instance may process jobs that were dispatched by another instance.

To avoid this, give each instance a unique prefix using the `REDIS_PREFIX` environment variable, or point each instance to its own Redis database using the `REDIS_DB` environment variable. The `cache`, `session`, `queue`, and `reverb` connections use the same database unless you set `REDIS_CACHE_DB`, `REDIS_SESSION_DB`, `REDIS_QUEUE_DB`, or `REDIS_REVERB_DB`:

```ini
REDIS_PREFIX=my_application_staging:
```

If your application uses [Horizon](/docs/{{version}}/horizon), Horizon stores its own data under a separate prefix, which may be configured using the `HORIZON_PREFIX` environment variable.

> [!WARNING]
> Changing the prefix of an existing application will cause any queued jobs and cached values stored under the previous prefix to be ignored.

<a name="configuring-the-connection-scheme"></a>
#### Configuring the Connection Scheme

By default, Redis connections will use the `tcp` scheme when connecting to your Redis servers. However, you may use TLS / SSL encryption by adding a `scheme` member to the connection:

```php
'scheme' => 'tls',
```

When `scheme` is omitted or null, a non-empty `context` configuration selects TLS.

<a name="phpredis"></a>
### PhpRedis

Keep the connection timeout, name and TLS context on the connection. Set client options by their lowercase names. For example, the following connection waits up to five seconds to connect and two seconds for a reply.

```php
'timeout' => 5.0,
'name' => 'hypervel',
'options' => [
    'read_timeout' => 2.0,
    'scan_retry' => true,
    'scan_prefix' => true,
],
```

| Option | Behavior |
| --- | --- |
| `read_timeout` | Nonnegative seconds, applied when opening the data socket. Zero uses PHP's `default_socket_timeout`. Sentinel discovery has its own [timeout](#sentinel). |
| `tcp_keepalive` | Zero disables keepalive. A positive integer enables it. Set zero on Cluster connections and Unix sockets to override a shared positive value. |
| `scan_retry`, `scan_prefix` | Independent booleans controlling retries on empty scan pages and prefixing of key match patterns. See [scanning keys](#advanced-helpers). |
| `prefix` | A string applied to keys and subscriber channels. An empty string disables a shared prefix. |
| `reply_literal`, `null_multibulk_as_null`, `pack_ignore_numbers` | Booleans for literal status replies, null array replies and leaving numbers unencoded. |

Put TLS options directly in `context`, for example `'context' => ['cafile' => '/etc/ssl/redis-ca.pem']`. Use the same flat array for standalone, Cluster and subscriber connections.

<a name="retry-and-backoff-configuration"></a>
#### Retry and Backoff Configuration

Set these options together under `redis.options` or on one connection. The shipped defaults are three retries, a 100 ms base and a 1,000 ms cap. The algorithm defaults to `decorrelated_jitter`.

```php
'options' => [
    'max_retries' => 2,
    'backoff_algorithm' => Hypervel\Redis\BackoffAlgorithm::FullJitter,
    'backoff_base' => 50,
    'backoff_cap' => 500,
],
```

Use a `BackoffAlgorithm` case or its exact value. Supported values are `default`, `decorrelated_jitter`, `full_jitter`, `equal_jitter`, `exponential`, `uniform` and `constant`. Use nonnegative integers for counts and milliseconds. For example, `REDIS_CACHE_MAX_RETRIES=0` disables retries for the cache connection without changing the queue connection.

PhpRedis handles connection retries. Hypervel does not replay a failed command because Redis may already have applied it.

<a name="unix-socket-connections"></a>
#### Unix Socket Connections

Redis connections can also be configured to use Unix sockets instead of TCP. This can offer improved performance by eliminating TCP overhead for connections to Redis instances on the same server as your application. To configure Redis to use a Unix socket, set your `REDIS_HOST` environment variable to the path of the Redis socket and the `REDIS_PORT` environment variable to `0`:

```env
REDIS_HOST=/run/redis/redis.sock
REDIS_PORT=0
```

<a name="phpredis-serialization"></a>
#### PhpRedis Serialization and Compression

Choose a case from `Hypervel\Redis\RedisSerializer` and `Hypervel\Redis\RedisCompression`, or use their exact string values in `options`.

```php
'options' => [
    'serializer' => 'php',
    'compression' => 'lz4',
    'pack_ignore_numbers' => true,
],
```

Serialization and compression both default to `none`. Serializers include `php`, `json`, `igbinary` and `msgpack`. Compression supports `lzf`, `zstd` and `lz4`. Check optional codec support with `php --ri redis`. Set `compression_level` to an integer supported by the chosen codec.

Keep atomic counters unencoded on standalone and Cluster connections. Enable `pack_ignore_numbers` or disable both serialization and compression. To enforce the [cache class allowlist](/docs/{{version}}/cache#serializable-cached-objects), set `serializer` to `none` on the cache connection.

<a name="clusters"></a>
### Clusters

If your application is utilizing Redis Cluster, you should define a `cluster` array on the Redis connection. Hypervel uses PhpRedis' native Redis Cluster client:

```php
'default' => [
    'username' => env('REDIS_USERNAME'),
    'password' => env('REDIS_PASSWORD'),
    'pool' => [
        'min_retained_connections' => (int) env('REDIS_MIN_RETAINED_CONNECTIONS', 1),
        'max_connections' => (int) env('REDIS_MAX_CONNECTIONS', 10),
        'connect_timeout' => 10.0,
        'wait_timeout' => 3.0,
        'heartbeat_interval' => ($duration = env('REDIS_HEARTBEAT_INTERVAL')) === null ? null : (float) $duration,
        'heartbeat_timeout' => (float) env('REDIS_HEARTBEAT_TIMEOUT', 1.0),
        'idle_check_interval' => null,
        'max_idle_time' => ($duration = env('REDIS_MAX_IDLE_TIME', 60)) === null ? null : (float) $duration,
        'max_lifetime' => ($duration = env('REDIS_MAX_LIFETIME')) === null ? null : (float) $duration,
    ],
    'cluster' => [
        'enabled' => true,
        'seeds' => env_array('REDIS_CLUSTER_SEEDS'),
    ],
],
```

The `seeds` option should contain one or more `host:port` entries for nodes in the cluster. Redis Cluster does not support selecting logical databases, so Cluster records do not contain a `database` member. They also omit the standalone-only `url`, `host`, `port`, and `name` members.

All nodes in a Cluster connection share one transport. Select TLS with `'scheme' => 'tls'`, a `tls://` seed or a non-empty top-level `context` array. Bare seeds inherit the selected transport. Hypervel rejects conflicting schemes because PhpRedis applies one stream context to every node it discovers.

This restriction only applies to Redis Cluster. Standalone connections may use `scheme => 'tcp'` with non-TLS stream context options such as `bindto`.

Set `options.read_routing` on a connection to a `Hypervel\Redis\ClusterReadRouting` case or its string value. Only Cluster supports choices other than `primary`.

| Value | Where PhpRedis sends reads |
| --- | --- |
| `primary` (default) | The primary for each key's slot. More shards distribute traffic across more primaries. |
| `replica_on_error` | The primary first, then a replica if sending to the primary fails. |
| `primary_and_replicas` | A random choice among the primary and its replicas. |
| `replicas` | Temporarily disabled. PhpRedis can loop on redirects if a shard has no reachable replica. Hypervel rejects this setting before connecting. |

Read routing cannot promote a replica. Configure failover in the service. Replication is asynchronous, so a replica can still return a deleted value. Keep primary routing for ordinary cache data, locks, sessions, queue and batch state, funnels and Horizon. Use a separate connection for [explicit replica cache reads](/docs/{{version}}/cache#replica-reads).

PhpRedis can cache the Redis Cluster slot map between pooled connections. You may enable this feature in your `php.ini` file:

```ini
redis.clusters.cache_slots = 1
```

Redis Cluster queue keys and all funnel slot keys use hash tags to keep each multi-key Lua script on one slot. Hypervel preserves explicit tags such as `{orders}:high` and generates a tag for untagged names. Reserve `_funnel:` for Redis funnel slots.

Redis Cluster transactions require every key to use the same hash slot. You may place related keys together by giving them a shared hash tag, such as `{visits}:user` and `{visits}:total`. A transaction that uses different slots on the same master throws a `RedisClusterException` and commits nothing. If the keys are owned by different masters, PhpRedis may split the transaction into independent transactions, so a failure may leave commands committed on one master but not another. After either failure, Hypervel rebuilds the failed connection before its next use.

When a watched key changes, PhpRedis normally reports an aborted transaction by returning `false`. On Redis Cluster, PhpRedis currently returns an array containing `false` for each queued command. Since this is also a valid command result, applications should not rely on the result shape to detect a watched-key conflict when using Redis Cluster.

<a name="moving-cluster-slots"></a>
#### Preserve Expiration Deadlines When Moving Slots

[Indexed cache entries](/docs/{{version}}/cache#redis-tag-index) and [tracked sessions](/docs/{{version}}/session#managing-user-sessions) use both value and hash-field deadlines. Legacy `MIGRATE` can move a value's deadline a few milliseconds later than the fields that track it. A touch during the gap can extend a value without its tags. Bulk logout can miss a live session.

Before resharding, verify on your deployment that the move preserves absolute deadlines for both keys and fields. Test the atomic slot migration tools available on [Redis 8.4+](https://redis.io/docs/latest/develop/whats-new/8-4/) and [Valkey 9.0+](https://valkey.io/topics/atomic-slot-migration/) with your server and tooling versions. Compare `PEXPIRETIME` and `HPEXPIRETIME` before and after a move.

If your tool cannot preserve deadlines, including legacy moves on Redis 8.0–8.3, pause traffic and background writers. Clear disposable caches before moving slots and rebuild before resuming traffic. Keep revocations and session state separate from disposable data. Use a verified migration path for that state or keep it on its existing deployment.

<a name="sentinel"></a>
### Sentinel

Redis Sentinel provides high availability for Redis by monitoring your Redis master and replica instances and reporting the current master node. To configure Redis Sentinel in your Hypervel application, add a `sentinel` array to the Redis connection:

```php
'default' => [
    'username' => env('REDIS_USERNAME'),
    'password' => env('REDIS_PASSWORD'),
    'database' => Number::tryParseNonNegativeInteger(env('REDIS_DB', 0)),
    'sentinel' => [
        'enabled' => true,
        'master_name' => env('REDIS_SENTINEL_MASTER', 'mymaster'),
        'nodes' => env_array('REDIS_SENTINEL_NODES'),
    ],
],
```

Set `sentinel.username` and `sentinel.password` for Sentinel itself. The top-level credentials authenticate with Redis. Allow the Redis user to run `ROLE`. Each new Sentinel connection, including a subscriber, checks the server's role after authentication. If the reported server is unreachable or no longer primary, Hypervel asks the next Sentinel. Each discovery pass tries each distinct Redis address at most once. Reusing a socket costs no extra commands.

The nested `timeout` and `read_timeout` settings default to `0.0`. The nested `context` defaults to an empty array.

Sentinel nodes may use `tcp://` or `tls://` schemes. For both Sentinel nodes and Cluster seeds, supply `host:port` with a port from 1 to 65535. Bracket IPv6 addresses. Configure credentials separately. Hypervel checks the full list before attempting discovery. An unreachable Sentinel still allows failover to another node.

```php
'sentinel' => [
    'enabled' => true,
    'master_name' => 'mymaster',
    'nodes' => ['tls://[::1]:26379'],
    'context' => ['verify_peer' => true],
],
```

Set TLS options directly in `sentinel.context` for discovery. The top-level `scheme` and `context` configure the connection to the resolved Redis master.

<a name="connection-pooling"></a>
### Connection Pooling

Hypervel pools Redis connections so commands can reuse established sockets across coroutines instead of opening a new connection for every command. Each Redis connection may define a `pool` array:

```php
'default' => [
    // ...

    'pool' => [
        'min_retained_connections' => 1,
        'max_connections' => 10,
        'connect_timeout' => 10.0,
        'wait_timeout' => 3.0,
        'heartbeat_interval' => null,
        'heartbeat_timeout' => 1.0,
        'idle_check_interval' => null,
        'max_idle_time' => 60.0,
        'max_lifetime' => null,
    ],
],
```

When the `pool` array is omitted, Hypervel uses a managed-connection floor of one and allows up to 10 connections, with 10-second connection, three-second wait, and 60-second idle timeouts. Heartbeats and maximum-lifetime recycling are disabled, and the heartbeat timeout is one second. The environment variables shown above only apply to connection records that declare a `pool` array.

The `min_retained_connections` option controls how many connections Hypervel keeps when trimming excess idle connections. Connections are opened only when needed, so the first operation that uses a new connection waits for it to open. This setting does not create connections in advance or replace connections that fail, expire, or are discarded. The pool may have no idle connections while they are all in use.

The `max_connections` option limits how many connections a worker may open. You may use `connect_timeout` to limit how long Hypervel waits while opening a Redis connection, and `wait_timeout` to limit how long a coroutine waits for an available pool connection.

To check idle connections in the background, set `heartbeat_interval` to a positive number of seconds. Set it to null to disable these checks. The `heartbeat_timeout` option limits how long a ping may run before the connection is discarded.

The `max_idle_time` option controls how long a connection may remain unused before it expires. Background heartbeats remove idle connections above `min_retained_connections`; a connection that has expired is also refreshed before its next use. Set `max_idle_time` to null to disable idle expiry.

You may use `max_lifetime` to replace connections periodically, even when they are used regularly. Connections are replaced only while idle or before their next use. Each connection receives a lifetime between 90 and 100 percent of this value so they do not all reconnect at once. Set `max_lifetime` to null to disable lifetime expiry.

For a managed primary endpoint that moves through DNS, set a finite `max_lifetime` on read-only workloads. A demoted server can keep answering reads and heartbeats. A worker that never writes may never see a rejection. New connections use the endpoint your resolver returns, so account for DNS caching too.

On a standalone or Sentinel pool, a `READONLY` or `MASTERDOWN` error retires the current group of sockets in that worker. Hypervel replaces them on subsequent checkout without interrupting other borrowers. Cluster handles changes per shard. Redis infrastructure promotes replicas. Failover can interrupt operations, and asynchronous replication can lose recent writes. Hypervel does not replay failed writes. Retry only when repeating the operation is safe.

Idle and lifetime recycling are checked when a connection is borrowed from the pool. When heartbeat is enabled, Hypervel also runs a background sweep over idle pooled Redis connections so stale sockets are found before a request needs them. Heartbeat and max lifetime recycling apply to Hypervel's worker pool whether the connection points directly at Redis, a managed Redis service, or a proxy.

For the full option reference and custom maintenance behavior, see the [pool documentation](/docs/{{version}}/pools#connection-pool-options).

<a name="interacting-with-redis"></a>
## Interacting With Redis

You may interact with Redis by calling various methods on the `Redis` [facade](/docs/{{version}}/facades). The `Redis` facade supports dynamic methods, meaning you may call any [Redis command](https://redis.io/commands) on the facade and the command will be passed directly to Redis. In this example, we will call the Redis `GET` command by calling the `get` method on the `Redis` facade:

```php
<?php

namespace App\Http\Controllers;

use Hypervel\Support\Facades\Redis;
use Hypervel\View\View;

class UserController extends Controller
{
    /**
     * Show the profile for the given user.
     */
    public function show(string $id): View
    {
        return view('user.profile', [
            'user' => Redis::get('user:profile:'.$id),
        ]);
    }
}
```

As mentioned above, you may call any of Redis' commands on the `Redis` facade. Hypervel uses magic methods to pass the commands to the Redis server. If a Redis command expects arguments, you should pass those to the facade's corresponding method:

```php
use Hypervel\Support\Facades\Redis;

Redis::set('name', 'John');

$values = Redis::lrange('names', 5, 10);
```

Alternatively, you may pass commands to the server using the `Redis` facade's `command` method, which accepts the name of the command as its first argument and an array of values as its second argument:

```php
$values = Redis::command('lrange', ['name', 5, 10]);
```

PhpRedis's standalone/Sentinel and Cluster clients use different parameter names for some commands. Use positional arguments when the same command code must work with either client.

`Redis::get()` returns `null` for a missing key. If Redis refuses the connection because it has reached its client limit, the call throws an exception.

<a name="using-multiple-redis-connections"></a>
#### Using Multiple Redis Connections

Your application's `config/database.php` configuration file allows you to define multiple Redis connections / servers. You may obtain a connection to a specific Redis connection using the `Redis` facade's `connection` method:

```php
$redis = Redis::connection('cache');
```

To obtain an instance of the default Redis connection, you may call the `connection` method without any additional arguments:

```php
$redis = Redis::connection();
```

You may disconnect a named Redis connection and flush its pool using the `purge` method. This method is intended for bootstrapping code, tests, or administrative tooling:

```php
Redis::purge('cache');
```

<a name="registering-redis-macros"></a>
#### Registering Redis Macros

You may register custom Redis connection methods using the `macro` method:

```php
use Hypervel\Support\Facades\Redis;

Redis::macro('getMany', function (array $keys): array|false|\Redis|\RedisCluster {
    return $this->mget($keys);
});

$values = Redis::getMany(['first', 'second']);
```

Macros should be registered during application boot. A macro call is recorded as one Redis command event; native commands executed by the macro are not recorded separately.

<a name="redis-command-events"></a>
#### Redis Command Events

Redis command events may be enabled for an individual connection using the `events` option:

```php
'default' => [
    // ...
    'events' => true,
],
```

You may also enable or disable Redis command events for every connection during application boot:

```php
Redis::enableEvents();
Redis::disableEvents();
```

These methods are intended for application boot. If a pool was created earlier in the same startup lifecycle with the other setting, Hypervel replaces that pool generation on its next use. Matching pools are left untouched. Connections already checked out from a replaced generation may finish their current work and are destroyed when returned.

To listen for failed commands, register a callback using the `Redis` facade's `listenForFailures` method in the `boot` method of a service provider:

```php
use Hypervel\Redis\Events\CommandFailed;
use Hypervel\Support\Facades\Log;
use Hypervel\Support\Facades\Redis;

Redis::listenForFailures(function (CommandFailed $event): void {
    Log::error('Redis command failed.', [
        'connection' => $event->connectionName,
        'command' => $event->command,
        'exception' => $event->exception,
    ]);
});
```

Listening for a failure does not suppress the command's exception. Use `Redis::listen` for successful commands. Both `CommandExecuted` and `CommandFailed` report elapsed milliseconds in `$event->time`, including zero for very fast commands.

When Hypervel detects that a coroutine was canceled while waiting for a Redis reply, it throws a `Swoole\Coroutine\CanceledException` without calling the command's success or failure listeners. This also applies when you cancel the coroutine without asking Swoole to throw an exception.

<a name="holding-a-pooled-connection"></a>
#### Holding a Pooled Connection

Most Redis facade calls check out a connection from the pool, execute the command, and immediately return the connection to the pool. If you need to run several operations against the same pooled connection, use the `withConnection` method:

```php
use Hypervel\Redis\RedisConnection;
use Hypervel\Support\Facades\Redis;

$values = Redis::withConnection(function (RedisConnection $connection): array|false|\Redis|\RedisCluster {
    $connection->set('first', 'John');
    $connection->set('second', 'Jane');

    return $connection->mget(['first', 'second']);
});
```

Use `$connection->selectedDatabase()` inside `withConnection()` or on a command event's connection to read the database index without sending a command. Cluster always uses database 0. After a disconnect, the connection reports the database it will select on reconnect.

Hypervel transforms some PhpRedis command results by default. To get the raw PhpRedis results, pass `transform: false` to `withConnection`.

```php
$values = Redis::withConnection(function (RedisConnection $connection): array|false|\Redis|\RedisCluster {
    return $connection->mget(['first', 'missing']);
}, transform: false);
```

In raw mode, PhpRedis returns `false` for missing keys in an `mget` result, while Hypervel's transformed mode returns `null`.

<a name="pinned-connections"></a>
#### Pinned Connections

Use `withPinnedConnection()` to make facade calls inside a callback reuse one pooled connection. The callback receives no arguments. Use [`withConnection()`](#holding-a-pooled-connection) when you need the connection itself.

```php
use Hypervel\Support\Facades\Redis;

Redis::withPinnedConnection(function () {
    Redis::incr('request:count');
    Redis::expire('request:count', 60);
});
```

The pinned connection is stored in coroutine context for the duration of the callback and is returned to the pool when the callback completes.

<a name="checking-cluster-connections"></a>
#### Checking Cluster Connections

You may determine if a Redis connection is configured as a Redis Cluster connection using the `isCluster` method:

```php
if (Redis::connection('cache')->isCluster()) {
    // ...
}
```

<a name="concurrency-limiting"></a>
#### Concurrency Limiting

Use `Redis::funnel()` to limit concurrent operations on a named resource. A `limit()` of zero or less denies every attempt immediately, even with `block()`.

```php
use Hypervel\Support\Facades\Redis;

Redis::funnel('reports')
    ->limit(3)
    ->releaseAfter(60)
    ->block(10)
    ->then(function () {
        // One of three slots is held for this callback...
    });
```

The `limit` method defines the number of slots. Set `releaseAfter()` to positive seconds, a positive interval or a future deadline for crash recovery. For both `funnel()` and `throttle()`, `block()` sets the wait in seconds and `sleep()` sets the retry interval in positive milliseconds. `block(0)` tries once. If a slot cannot be acquired within the wait time and no failure callback is supplied, Hypervel throws a `Hypervel\Contracts\Limiters\LimiterTimeoutException`:

```php
use Hypervel\Contracts\Limiters\LimiterTimeoutException;

try {
    Redis::funnel('reports')
        ->limit(3)
        ->releaseAfter(60)
        ->block(10)
        ->then(fn () => $this->buildReport());
} catch (LimiterTimeoutException $e) {
    // Unable to acquire a slot...
}
```

For work that needs to hold a slot across several operations, acquire a lease and release it when the work is complete:

```php
use RuntimeException;

$lease = Redis::funnel('reports')
    ->limit(3)
    ->releaseAfter(60)
    ->block(10)
    ->acquire();

try {
    foreach ($steps as $step) {
        $this->runStep($step);

        if (! $lease->refresh()) {
            throw new RuntimeException('Lost the lease while processing.');
        }
    }
} finally {
    $lease->release();
}
```

Redis funnel leases are refreshable. Calling `refresh()` extends the slot's `releaseAfter` timeout if the lease still owns it, while `release()` frees the slot immediately. The `owner()` method returns the lease owner token, and `getRemainingLifetime()` returns the number of seconds before the slot expires or `null` when the slot does not exist or has no expiry.

If the process exits without releasing the lease, Redis expires the slot after the `releaseAfter` timeout. A `releaseAfter(0)` lease is permanent: Redis will not expire the slot, `getRemainingLifetime()` returns `null`, and `refresh()` only verifies that the lease still owns the slot. Permanent leases must be released explicitly to reclaim capacity.

<a name="rate-limiting"></a>
#### Rate Limiting

Use `Redis::throttle()` to cap executions per window. An `allow()` value of zero or less denies every attempt without waiting or contacting Redis. `every()` requires positive seconds, a positive interval or a future deadline.

```php
Redis::throttle('api')
    ->allow(100)
    ->every(60)
    ->block(5)
    ->then(function () {
        // At most 100 executions per 60 seconds...
    }, function () {
        // Could not acquire capacity within five seconds...
    });
```

Unlike `funnel`, a throttle does not return a releasable lease. It counts executions in a fixed window that begins with the first execution and resets once the configured duration has elapsed.

For application rate limiting through Redis or another configured store, consult the [rate limiting documentation](/docs/{{version}}/rate-limiting).

<a name="deleting-keys-by-pattern"></a>
#### Deleting Keys by Pattern

The `flushByPattern` method deletes all keys matching a pattern using Redis' `SCAN` command. The pattern should not include your configured Redis prefix, since Hypervel handles the prefix automatically:

```php
$deleted = Redis::flushByPattern('users:*');
```

When calling `flushByPattern` on an already-held connection, acquire the connection with `transform: false`.

If Redis cannot scan the keys or delete a batch, `flushByPattern` throws an exception. Earlier batches may already have been deleted.

<a name="transactions"></a>
### Transactions

The `Redis` facade's `transaction` method provides a convenient wrapper around Redis' native `MULTI` and `EXEC` commands. The `transaction` method accepts a closure as its only argument. This closure will receive a Redis connection instance and may issue any commands it would like to this instance. All of the Redis commands issued within the closure will be executed in a single, atomic transaction:

```php
use Hypervel\Support\Facades\Redis;

Redis::transaction(function (\Redis|\RedisCluster $redis): void {
    $redis->incr('{visits}:user', 1);
    $redis->incr('{visits}:total', 1);
});
```

The closure form returns the command results. If Redis refuses to start the transaction, Hypervel throws a `RedisException` before calling the closure. On a standalone connection, a watched-key conflict at execution returns `false`.

To queue a transaction inside a pipeline, call `multi()` and `exec()` on the pipeline client. Its results are available when the outer pipeline executes. Calling `Redis::transaction($callback)` while the pipeline is open throws a `LogicException`.

Finish the pipeline or transaction before using a framework operation that needs a reply from the same connection. This includes acquiring or releasing a limiter slot, saving a Redis session, reserving a job, reading batch progress, and scanning keys. These operations throw a `LogicException` before issuing their commands. You may still queue an ordinary raw job push.

When using Redis Cluster, every key in a transaction must use the same hash slot. Please review the [Cluster configuration](#clusters) section for the transaction and watched-key constraints that apply to PhpRedis Cluster connections.

> [!NOTE]
> In Hypervel, the closure form of `transaction` returns the pooled connection as soon as the transaction is executed. Calling `Redis::transaction()` without a closure pins a connection for the rest of the coroutine, so the closure form is preferred for application code.

> [!WARNING]
> When defining a Redis transaction, you may not retrieve any values from the Redis connection. Remember, your transaction is executed as a single, atomic operation and that operation is not executed until your entire closure has finished executing its commands.

<a name="lua-scripts"></a>
#### Lua Scripts

The `eval` method provides another method of executing multiple Redis commands in a single, atomic operation. However, the `eval` method has the benefit of being able to interact with and inspect Redis key values during that operation. Redis scripts are written in the [Lua programming language](https://www.lua.org).

The `eval` method can be a bit scary at first, but we'll explore a basic example to break the ice. The `eval` method expects several arguments. First, you should pass the Lua script (as a string) to the method. Secondly, you should pass the number of keys (as an integer) that the script interacts with. Thirdly, you should pass the names of those keys. Finally, you may pass any other additional arguments that you need to access within your script.

In this example, we will increment a counter, inspect its new value, and increment a second counter if the first counter's value is greater than five. Finally, we will return the value of the first counter:

```php
$value = Redis::eval(<<<'LUA'
    local counter = redis.call("incr", KEYS[1])

    if counter > 5 then
        redis.call("incr", KEYS[2])
    end

    return counter
LUA, 2, 'first-counter', 'second-counter');
```

To reuse a script, pass the same arguments to `Redis::evalsha()`. If you restrict Redis commands, allow both `EVALSHA` and `EVAL`. Hypervel uses `EVAL` when Redis hasn't cached the script yet or when you queue it in a pipeline or transaction.

> [!NOTE]
> Please consult the [Redis documentation](https://redis.io/commands/eval) for more information on Redis scripting.

<a name="pipelining-commands"></a>
### Pipelining Commands

Sometimes you may need to execute dozens of Redis commands. Instead of making a network trip to your Redis server for each command, you may use the `pipeline` method. The `pipeline` method accepts one argument: a closure that receives a Redis instance. You may issue all of your commands to this Redis instance and they will all be sent to the Redis server at the same time to reduce network trips to the server. The commands will still be executed in the order they were issued:

```php
use Hypervel\Support\Facades\Redis;

Redis::pipeline(function (\Redis $pipe): void {
    for ($i = 0; $i < 1000; $i++) {
        $pipe->set("key:$i", $i);
    }
});
```

PhpRedis does not support pipelining on Redis Cluster connections. Pipelining remains available for standalone and Sentinel connections.

> [!NOTE]
> In Hypervel, the closure form of `pipeline` returns the pooled connection as soon as the pipeline is executed. Calling `Redis::pipeline()` without a closure pins a connection for the rest of the coroutine, so the closure form is preferred for application code.

> [!WARNING]
> The native `reset()` command is not available on pooled connections because it clears authentication and selected database state owned by the pool. For facade-managed connections, use `Redis::discard()`, `Redis::unwatch()`, or `Redis::exec()`. Within a `withConnection` callback, call `discardTransaction()`, `unwatch()`, or `exec()` on the connection passed to the callback. Calling `discard()` on a held connection removes it from the pool instead of abandoning its Redis transaction.

<a name="advanced-helpers"></a>
### Advanced Helpers

Start `Redis::scan()`, `hscan()`, `sscan()` or `zscan()` with a `null` cursor. Pass the cursor from each `[$cursor, $items]` result to the next call. The proxy takes it by value. Process the items even when the returned cursor is zero. Stop on `false`. An empty page can have a continuation. Failed scans throw.

`scan()` matches keys and defaults to `*`. Enable `options.scan_prefix` to prefix its pattern. On Cluster it visits all masters unless you specify a `node` in the scan options. The other scans match fields or members directly, without a key prefix. Omit the pattern or pass `null` for all fields or members.

Use `safeScan` to stream keys while holding a pooled connection. Pass a logical key pattern as you would to `get`. The method adds the connection prefix exactly once, even with `options.scan_prefix` enabled, and removes it from returned keys.

```php
use Hypervel\Redis\RedisConnection;
use Hypervel\Support\Facades\Redis;

$keys = Redis::withConnection(function (RedisConnection $connection): array {
    return iterator_to_array($connection->safeScan('users:*'));
}, transform: false);
```

On a raw connection (`transform: false`), PhpRedis updates the cursor by reference and applies `options.scan_prefix` to every explicit pattern. Use `$connection->withoutScanPrefix($callback)` for a raw field or member pattern. This preserves key prefixing and restores the scan options when the callback finishes.

The `evalWithShaCache` method executes a Lua script using `evalSha` and automatically falls back to `eval` when Redis has not cached the script yet:

```php
$result = Redis::evalWithShaCache(
    script: 'return redis.call("get", KEYS[1])',
    keys: ['first-counter'],
);
```

If you have configured PhpRedis serialization or compression but need to run a block of commands using raw values, you may use the `withoutSerializationOrCompression` method:

```php
$count = Redis::withoutSerializationOrCompression(function (): int {
    return Redis::incr('raw-counter');
});
```

When passing serialized values to Lua scripts as `ARGV` values, the `pack` method may be used to pack values using PhpRedis' configured serializer:

```php
$packed = Redis::withConnection(function (RedisConnection $connection): array {
    return $connection->pack([
        'John',
        'Jane',
    ]);
});
```

<a name="pubsub"></a>
## Pub / Sub

Hypervel provides a convenient interface to the Redis `publish` and `subscribe` commands. These Redis commands allow you to listen for messages on a given "channel". You may publish messages to the channel from another application, or even using another programming language, allowing easy communication between applications and processes.

First, let's set up a channel listener using the `subscribe` method. We'll place this method call within an [Artisan command](/docs/{{version}}/artisan) since calling the `subscribe` method begins a long-running process:

```php
<?php

namespace App\Console\Commands;

use Hypervel\Console\Command;
use Hypervel\Support\Facades\Redis;

class RedisSubscribe extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'redis:subscribe';

    /**
     * The console command description.
     */
    protected string $description = 'Subscribe to a Redis channel';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        Redis::subscribe(['test-channel'], function (string $message): void {
            echo $message;
        });
    }
}
```

Now we may publish messages to the channel using the `publish` method:

```php
use Hypervel\Support\Facades\Redis;
use Hypervel\Support\Facades\Route;

Route::get('/publish', function () {
    // ...

    Redis::publish('test-channel', json_encode([
        'name' => 'John',
    ]));
});
```

Hypervel's pooled Redis connections cannot execute raw `subscribe`, `psubscribe`, or `ssubscribe` commands directly because Pub/Sub requires a long-lived dedicated socket. The `Redis::subscribe`, `Redis::psubscribe`, and `Redis::subscriber` methods create a dedicated subscriber socket instead of using the connection pool. Sharded Pub/Sub is not supported.

<a name="wildcard-subscriptions"></a>
#### Wildcard Subscriptions

Using the `psubscribe` method, you may subscribe to a wildcard channel, which may be useful for catching all messages on all channels. The channel name will be passed as the second argument to the provided closure:

```php
Redis::psubscribe(['*'], function (string $message, string $channel): void {
    echo $message;
});

Redis::psubscribe(['users.*'], function (string $message, string $channel): void {
    echo $message;
});
```

<a name="using-the-subscriber"></a>
#### Using the Subscriber

For more control over a long-running subscriber, you may use the `subscriber` method. This method returns a `Hypervel\Redis\Subscriber\Subscriber` instance backed by a dedicated socket connection:

```php
use Hypervel\Support\Facades\Redis;

$subscriber = Redis::subscriber();

try {
    $subscriber->subscribe('orders');

    while ($message = $subscriber->channel()->pop()) {
        echo $message->channel.': '.$message->payload;
    }
} finally {
    $subscriber->close();
}
```

The subscriber supports `subscribe`, `unsubscribe`, `psubscribe`, `punsubscribe`, `ping`, `channel`, and `close` methods. It uses the selected connection's standalone, Sentinel, or Cluster topology and supports TCP, TLS, IPv4, IPv6, and Unix sockets. Message payloads are returned as the exact bytes sent by Redis, including embedded newlines and null bytes. Messages received from pattern subscriptions include the matched pattern on the message's `pattern` property.

<a name="credits"></a>
## Credits

Hypervel Redis is based on [Laravel Redis](https://github.com/illuminate/redis) and has been adapted for Hypervel's framework architecture and coroutine runtime.
