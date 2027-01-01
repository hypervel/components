# Rate Limiting

- [Introduction](#introduction)
- [Configuration](#configuration)
    - [Available Stores](#available-stores)
    - [Database Store](#database-store)
    - [Swoole Store](#swoole-store)
- [Defining Rate Limits](#defining-rate-limits)
    - [Choosing a Rate Limit](#choosing-a-rate-limit)
    - [Fixed Windows](#fixed-windows)
    - [Calendar Windows](#calendar-windows)
    - [Sliding Windows](#sliding-windows)
    - [Leaky Buckets](#leaky-buckets)
    - [Weighted Operations](#weighted-operations)
    - [Unlimited](#unlimited)
- [Using the Rate Limiter](#using-the-rate-limiter)
    - [Consuming Capacity](#consuming-capacity)
    - [Consuming Multiple Limits](#consuming-multiple-limits)
    - [Inspecting State](#inspecting-state)
    - [Attempting Operations](#attempting-operations)
    - [Clearing State](#clearing-state)
    - [Selecting a Store](#selecting-a-store)
- [Exponential Backoff](#exponential-backoff)
- [Named Rate Limiters](#named-rate-limiters)
    - [Scoping Named Rate Limits](#scoping-named-rate-limits)
- [Custom Stores](#custom-stores)
- [Failure Behavior](#failure-behavior)

<a name="introduction"></a>
## Introduction

Hypervel includes a powerful rate limiter that you may use to limit HTTP routes, queued jobs, authentication attempts, external API calls, and other operations. Rate limit state is stored using dedicated, atomic operations instead of Hypervel's general-purpose cache.

The rate limiter supports:

- fixed-window limits;
- calendar windows that reset at the start of each minute, hour, day, or month;
- sliding-window limits;
- continuously replenishing leaky buckets;
- weighted operations;
- capped exponential failure backoff;
- Redis, Swoole, database, and worker-local array stores; and
- custom rate limiter stores.

After consuming capacity, Hypervel returns the decision, remaining capacity, and retry or reset delay. Your application does not need to query the store again.

> [!NOTE]
> If you are limiting incoming HTTP requests, consult the [routing rate limiter documentation](/docs/{{version}}/routing#rate-limiting). For queued jobs, consult the [queue middleware documentation](/docs/{{version}}/queues#rate-limiting).

<a name="configuration"></a>
## Configuration

Define stores in `config/rate-limiter.php`. You choose the store names. Each `driver` must match its registered name exactly, including case and hyphens.

```php
return [
    'default' => env('RATE_LIMITER_STORE', 'database'),

    'stores' => [
        'database' => [
            'driver' => 'database',
            'connection' => env('RATE_LIMITER_DB_CONNECTION'),
            'table' => env('RATE_LIMITER_DB_TABLE', 'rate_limits'),
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('RATE_LIMITER_REDIS_CONNECTION', 'default'),
        ],

        'swoole' => [
            'driver' => 'swoole',
            'rows' => (int) env('RATE_LIMITER_SWOOLE_ROWS', 65536),
            'conflict_proportion' => 0.2,
            'memory_limit_buffer' => 0.05,
            'prune_interval' => 60,
        ],

        'worker-array' => [
            'driver' => 'worker-array',
        ],
    ],

    'prefix' => env('RATE_LIMITER_PREFIX', app_id() . '_rate_limiter'),
];
```

The `prefix` keeps rate limit state separate when multiple applications use the same backend. Hypervel includes this value when generating its hashed keys.

<a name="available-stores"></a>
### Available Stores

Hypervel includes four rate limiter stores:

| Store | Scope | Recommended Use |
|---|---|---|
| `redis` | Shared across application servers | High-throughput distributed rate limiting |
| `database` | Shared across application servers | Distributed rate limiting without requiring Redis |
| `swoole` | Workers belonging to one Swoole server instance | Very high-throughput local limiting |
| `worker-array` | One worker process | Automated tests only |

The Redis store evaluates each fixed-window, sliding-window, leaky-bucket, and backoff decision atomically in a single cached Lua script, using one pooled connection checkout per operation. The database store is a portable shared option when Redis is not available, but does not offer the same throughput. MySQL, MariaDB, and PostgreSQL use conditional writes and fall back to row locks on contention, while SQLite uses a write transaction.

The Swoole store keeps native integer state in shared memory. It is shared by workers forked from the same server master, but not by independent Hypervel server instances or different machines.

> [!WARNING]
> Do not use the `worker-array` store for application rate limiting. It maintains independent state in every worker, so limits are not shared across workers or servers. Expired unused keys remain in memory until the worker exits, causing memory usage to keep growing as new keys are encountered. Applications should select this store only for automated tests.

<a name="database-store"></a>
### Database Store

The database store uses its configured connection or `database.default`. A scoped `DB::usingConnection()` call cannot reset a quota. Include the tenant in the limit key when tenants have independent budgets.

The database store uses a dedicated `rate_limits` table. Fresh Hypervel applications include this migration by default. Existing applications may generate it using the `make:rate-limiter-table` command:

```shell
php artisan make:rate-limiter-table

php artisan migrate
```

The `rate-limiter:table` command is also available as an alias.

> [!WARNING]
> You may not consume capacity, record failures, clear state, or prune expired rows while the selected database connection is already inside a transaction. Hypervel will throw a `LogicException` if you attempt to do so.

If your application needs to rate limit while another connection is inside a transaction, configure a separate named connection using the store's `connection` option. The connection may use the same database server or a dedicated rate limiter database. Run the `rate_limits` migration on every connection used by a database rate limiter store.

PostgreSQL limiter connections must use the default `READ COMMITTED` transaction isolation level. Hypervel will throw an `InvalidArgumentException` before changing limiter state if another isolation level is configured. Higher isolation levels can cause concurrent updates to the same limit to fail. MySQL and MariaDB's default `REPEATABLE READ` isolation level is supported.

> [!NOTE]
> The `inspect` method remains available inside a transaction because it does not change rate limit state. Under MySQL or MariaDB's `REPEATABLE READ` isolation, it reads the outer transaction's snapshot and may not include changes committed after the transaction began.

The database store leaves expired rows for the [scheduler](/docs/{{version}}/scheduling#running-the-scheduler) to prune. When the default limiter uses the database, cleanup runs hourly at 41 minutes past the hour.

> [!WARNING]
> Keep scheduled cleanup running or expired limiter keys will accumulate in the database.

In `config/rate-limiter.php`, change `pruning.schedule` to choose another time or set `pruning.enabled` to `false` to disable the task. The optional `pruning.stores` list replaces the default selection. Named stores run one after another and must support pruning.

You may pass one or more store names to prune in order and choose the number of entries to delete per batch:

```shell
php artisan rate-limiter:prune database --chunk=2000
```

<a name="swoole-store"></a>
### Swoole Store

The Swoole store allocates its table before server workers are forked. Changes to its table settings therefore require a server restart.

Set `rows` higher than the greatest number of rate limit keys that may be active at once. A key remains active for its fixed window, up to two sliding-window periods, its leaky-bucket refill time, or its backoff inactivity time. For example, if up to 40,000 client IP addresses may have active one-minute limits at once, configure substantially more than 40,000 rows.

Swoole rounds `rows` up to a power of two with a minimum of 64 and allocates an additional collision area based on `conflict_proportion`. Hash collisions may exhaust that collision area before the table's total row count reaches its configured size. Hypervel logs a warning when table or collision pressure enters the configured `memory_limit_buffer`, which defaults to `0.05` when omitted, and throws `Hypervel\RateLimiter\Exceptions\SwooleTableFullException` if a live entry cannot be allocated. It never evicts active limiter state because doing so could admit excess traffic.

Worker zero prunes expired rows at the configured `prune_interval`, in seconds. Consuming capacity, recording a failure, or clearing a key also replaces or removes expired state for that key. Inspection treats expired state as empty without changing the table.

<a name="defining-rate-limits"></a>
## Defining Rate Limits

Rate limits are immutable. Methods such as `by`, `cost`, and `burst` return a new rate limit without changing the original, so you may safely reuse them in long-running workers.

Use the `by` method to scope a rate limit to a user, tenant, IP address, or any other stable identifier:

```php
use Hypervel\RateLimiter\Limit;

$limit = Limit::perMinute(60)->by('user:'.$user->id);
```

Enums, strings, integers, stringable objects, and `null` are accepted as keys. Backed enums use their values, while unit enums use their case names. A `null` key represents the same shared rate limit as an empty string.

Invalid rate limit settings throw `Hypervel\RateLimiter\Exceptions\InvalidRateLimitException` before the store is changed.

<a name="choosing-a-rate-limit"></a>
### Choosing a Rate Limit

Hypervel provides several rate limits for different kinds of work:

| Rate Limit | When to Use It |
|---|---|
| Fixed window | You want a simple limit that resets all capacity at once. |
| Calendar window | You want capacity to reset on the clock, such as an API quota that resets at midnight. |
| Sliding window | You want to smooth the traffic spike that may occur at a fixed-window boundary. |
| Leaky bucket | You want capacity to replenish continuously or need precise burst control. |
| Exponential backoff | You want repeated failures to create progressively longer delays. |

<a name="fixed-windows"></a>
### Fixed Windows

The `Limit` class defines a fixed window whose timer begins with its first accepted operation:

```php
use Hypervel\RateLimiter\Limit;

$perSecond = Limit::perSecond(10);
$perMinute = Limit::perMinute(60);
$perFiveMinutes = Limit::perMinutes(5, 300);
$perHour = Limit::perHour(1000);
$perDay = Limit::perDay(10_000);
```

Each factory also accepts a duration multiplier. For example, the following rate limit allows 120 operations during a two-minute window:

```php
$limit = Limit::perMinute(120, decayMinutes: 2);
```

A denied operation does not consume capacity or extend the active window.

<a name="calendar-windows"></a>
### Calendar Windows

The `CalendarWindow` class resets capacity at the start of each minute, hour, day, or month, rather than a fixed time after the first operation. This matches APIs whose quotas reset on the clock, such as a daily quota that resets at midnight:

```php
use Hypervel\RateLimiter\CalendarWindow;

$perMinute = CalendarWindow::perMinute(60);
$perHour = CalendarWindow::perHour(1000);
$perDay = CalendarWindow::perDay(10_000);
$perMonth = CalendarWindow::perMonth(100_000);
```

A daily window may reset at another time of day, given in the 24-hour `HH:MM` or `HH:MM:SS` format:

```php
$limit = CalendarWindow::perDay(10_000, at: '01:00');
```

Calendar windows follow your application's timezone. If a provider resets its quota in another timezone, use the `timezone` method:

```php
$limit = CalendarWindow::perDay(10_000)->timezone('America/Los_Angeles');
```

Windows follow the local clock when daylight saving time begins or ends, so a daily window may last 23 or 25 hours, and an hour that happens twice is two separate hourly windows. When the clocks go back and a daily reset time happens twice, the window resets the first time. When the clocks go forward past a daily reset time, the window resets later by the same amount that day.

Calendar windows support the same `by`, `cost`, `globally`, `after`, and `response` modifiers as fixed windows. A denied operation does not consume capacity, and `resetAfter()` returns the time until the active window resets, or zero when no window is active.

<a name="sliding-windows"></a>
### Sliding Windows

The `SlidingWindow` class provides a rolling approximation that smooths traffic across window boundaries:

```php
use Hypervel\RateLimiter\SlidingWindow;

$perSecond = SlidingWindow::perSecond(10);
$perMinute = SlidingWindow::perMinute(60);
$perFiveMinutes = SlidingWindow::perMinutes(5, 300);
$perHour = SlidingWindow::perHour(1000);
$perDay = SlidingWindow::perDay(10_000);
```

Sliding windows support the same `by`, `cost`, `globally`, `after`, and `response` modifiers as fixed windows.

Like a fixed window, the first accepted operation starts the timer. Hypervel keeps the current and previous window counts, then gradually reduces how much the previous count contributes as the current window passes. This avoids the sharp reset at a fixed-window boundary while keeping the amount of stored state constant.

Sliding windows are an approximation rather than an exact record of every operation during the preceding period. Use a leaky bucket when you need capacity to replenish continuously.

Each factory accepts a window multiplier. For example, the following rate limit allows approximately 120 operations during a rolling two-minute period:

```php
$limit = SlidingWindow::perMinute(120, windowMinutes: 2);
```

Sliding-window state may contribute for up to two window periods. As a result, `resetAfter()` may return up to twice the configured window. Denied operations and inspections do not change the counts or extend their expiration.

The capacity and window must be positive and small enough for every configured store to represent them exactly. Invalid values are rejected when the rate limit is created.

<a name="leaky-buckets"></a>
### Leaky Buckets

The `LeakyBucket` class replenishes capacity continuously instead of resetting all capacity at one window boundary. Hypervel implements this leaky-bucket behavior using the Generic Cell Rate Algorithm (GCRA).

```php
use Hypervel\RateLimiter\LeakyBucket;

$limit = LeakyBucket::perSecond(100)
    ->burst(200)
    ->by('api-token:'.$token->id);
```

This rate limit sustains 100 operations per second while allowing an initial burst of up to 200 operations. The burst value is the total immediately available capacity, not additional capacity beyond the configured rate.

If `burst` is omitted, it defaults to the rate supplied to the factory. To keep only one operation immediately available at a time, use `burst(1)`:

```php
$limit = LeakyBucket::perSecond(100)->burst(1);
```

The same `perMinute`, `perMinutes`, `perHour`, and `perDay` factories available on `Limit` are also available on `LeakyBucket`. Each factory accepts a period multiplier. For example, the following rate limit sustains 120 operations every two minutes:

```php
$limit = LeakyBucket::perMinute(120, periodMinutes: 2);
```

<a name="weighted-operations"></a>
### Weighted Operations

By default, an operation consumes one unit of capacity. Use `cost` when some operations should consume more:

```php
$limit = Limit::perMinute(100)
    ->cost(5)
    ->by('uploads:'.$user->id);
```

The cost may not exceed the fixed-window, calendar-window, or sliding-window capacity, or the leaky-bucket burst capacity. A denied weighted operation leaves the current capacity unchanged.

<a name="unlimited"></a>
### Unlimited

Use `Limit::none()` when a named limiter should deliberately allow all operations:

```php
return $user->isAdministrator()
    ? Limit::none()
    : Limit::perMinute(60)->by($user->id);
```

Unlimited rate limits do not access the configured store.

<a name="using-the-rate-limiter"></a>
## Using the Rate Limiter

You may interact with the rate limiter using the `Hypervel\Support\Facades\RateLimiter` facade. By default, operations use the store configured by the `default` option. You may also inject `Hypervel\RateLimiter\RateLimiter` into your classes.

<a name="consuming-capacity"></a>
### Consuming Capacity

The `consume` method atomically decides whether the requested capacity is available and, when allowed, commits the operation:

```php
use Hypervel\RateLimiter\Limit;
use Hypervel\Support\Facades\RateLimiter;

$result = RateLimiter::consume(
    Limit::perMinute(5)->by('send-message:'.$user->id),
);

if ($result->denied()) {
    return 'Try again in '.$result->retryAfter().' seconds.';
}
```

A `LimitResult` provides:

- `allowed()` and `denied()`;
- `limit()`, the configured capacity;
- `remaining()`, the whole capacity immediately available after the decision;
- `retryAfter()`, the minimum whole seconds until the same cost may be accepted; and
- `resetAfter()`, the whole seconds until all current state stops contributing to the rate limit.

Durations are rounded up, ensuring a caller is never instructed to retry before capacity is actually available.

<a name="consuming-multiple-limits"></a>
### Consuming Multiple Limits

Use `consumeMany` when an operation must satisfy several limits, such as an application-wide quota and a customer quota:

```php
$results = RateLimiter::consumeMany([
    Limit::perHour(1000)->by('application')->globally(),
    Limit::perHour(10)->by('customer:'.$customer->id),
]);

foreach ($results as $result) {
    if ($result->denied()) {
        return 'Try again in '.$result->retryAfter().' seconds.';
    }
}

// Perform the operation...
```

Results follow the supplied order and stop at the first denied limit. Except on Redis Cluster, a denied group consumes no capacity. Repeating the same limit combines its costs; `Unlimited` entries require no storage. You may pass a named limiter as the second argument, just as with `consume`.

Standalone Redis handles a group in a single round trip once its script is cached. A group containing only one non-unlimited limit uses the same operation as `consume`.

On Redis Cluster, keys remain distributed across slots. The store checks each limit before consuming them individually, requiring up to two calls per limit. A denial during the initial checks consumes nothing, but a denial during consumption can leave earlier charges. This can occur when another request consumes capacity between the two passes, or when repeated keys exhaust their combined capacity.

<a name="inspecting-state"></a>
### Inspecting State

The `inspect` method returns a decision without consuming capacity or creating state:

```php
use Hypervel\RateLimiter\Limit;
use Hypervel\Support\Facades\RateLimiter;

$limit = Limit::perMinute(5)->by('send-message:'.$user->id);

$result = RateLimiter::inspect($limit);

if ($result->allowed()) {
    // The requested capacity is currently available...
}
```

Inspection is useful when your application must decide whether to begin expensive work before recording a separate event. Because another request may consume capacity immediately afterward, you should not use `inspect` followed by `consume` as a replacement for a single atomic `consume` call.

<a name="attempting-operations"></a>
### Attempting Operations

The `attempt` method consumes capacity before executing a callback. It returns `false` when the rate limit is denied; otherwise, it returns the callback result. A `null` callback result is converted to `true`:

```php
use Hypervel\RateLimiter\Limit;
use Hypervel\Support\Facades\RateLimiter;

$limit = Limit::perMinute(5)->by('send-message:'.$user->id);

$executed = RateLimiter::attempt($limit, function () use ($message): void {
    $message->send();
});

if ($executed === false) {
    return 'Too many messages sent!';
}
```

The accepted capacity remains consumed if the callback throws an exception. This preserves the atomic admission decision and avoids allowing repeated failing work for free.

<a name="clearing-state"></a>
### Clearing State

The `clear` method removes the state for a rate limit:

```php
use Hypervel\RateLimiter\Limit;
use Hypervel\Support\Facades\RateLimiter;

$limit = Limit::perMinute(5)->by('send-message:'.$user->id);

RateLimiter::clear($limit);
```

To clear existing state, use the same rate limit type, capacity, window or refill settings, key, and global scope that created it. Changing any of these settings starts fresh state while the old entry expires naturally.

Callbacks and operation cost do not change the stored identity. This allows the same rate limit to charge operations with different costs.

<a name="selecting-a-store"></a>
### Selecting a Store

Use `store` to perform an operation against a configured store other than the default:

```php
use Hypervel\RateLimiter\Limit;
use Hypervel\Support\Facades\RateLimiter;

$limit = Limit::perMinute(5)->by('send-message:'.$user->id);

$result = RateLimiter::store('redis')->consume($limit);
```

The store name may also be an enum. You should configure the default store during application boot instead of changing it during a request, since the configured default is shared by the entire worker.

<a name="exponential-backoff"></a>
## Exponential Backoff

Exponential backoff tracks failures rather than admitted requests. This makes it suitable for authentication failures or unstable external services:

```php
use Hypervel\Auth\AuthenticationException;
use Hypervel\RateLimiter\Backoff;
use Hypervel\Support\Facades\RateLimiter;

$backoff = Backoff::exponential(
    after: 5,
    initialDelay: 1,
    maxDelay: 300,
    resetAfter: 3600,
)->by('login:'.$username.':'.$request->ip());

$decision = RateLimiter::inspect($backoff);

if ($decision->denied()) {
    return 'Try again in '.$decision->retryAfter().' seconds.';
}

try {
    $this->authenticate($request);
    RateLimiter::clear($backoff);
} catch (AuthenticationException $exception) {
    RateLimiter::recordFailure($backoff);

    throw $exception;
}
```

The failure identified by `after` creates the initial delay. Every subsequent recorded failure doubles that delay until `maxDelay` is reached. If no failure is recorded during `resetAfter`, the history expires. A successful operation should call `clear`.

The returned `BackoffResult` provides `allowed()`, `denied()`, `failures()`, and `retryAfter()`.

<a name="named-rate-limiters"></a>
## Named Rate Limiters

Named rate limiters are registered with the facade's `for` method and may select their own store:

```php
use Hypervel\RateLimiter\LeakyBucket;
use Hypervel\Support\Facades\RateLimiter;

RateLimiter::for('api', function ($request) {
    return LeakyBucket::perSecond(100)
        ->burst(200)
        ->by($request->user()?->getAuthIdentifier() ?? $request->ip());
}, store: 'redis');
```

You should register named limiters during application boot because their definitions are shared for the lifetime of the worker. Named limiters may be used by routing and queue middleware. The routing documentation covers [attaching named limiters to routes](/docs/{{version}}/routing#attaching-rate-limiters-to-routes), response callbacks, global rate limits, and stacked rate limits.

You may add custom methods using `RateLimiter::macro('name', $callback)`. Macro closures can use `$this` to access the rate limiter manager, including its `for` and `store` methods. Register macros during application boot; they are shared by all requests in the worker.

<a name="scoping-named-rate-limits"></a>
### Scoping Named Rate Limits

If every named rate limit should also be separated by an account, workspace, or another value from the current context, you may register a key scope resolver:

```php
use Hypervel\Support\Facades\Context;
use Hypervel\Support\Facades\RateLimiter;

RateLimiter::resolveKeyScopeUsing(function (string $limiter): ?string {
    return Context::get('account_id');
});
```

Each registered resolver may contribute one scope. Hypervel combines the non-null scopes in registration order, allowing your application and installed packages to contribute independent dimensions without replacing one another. A resolver may return `null` when its scope does not apply.

The resolver receives the named limiter, so it may vary its scope between limiters. It runs when Hypervel builds a key for a named rate limiter operation, including route and queue middleware.

Register scope resolvers only during application boot. Passing `null` to `resolveKeyScopeUsing` clears every registered resolver. Changing the registered resolvers or their order creates new stored keys, while previous state expires normally.

Scope resolvers apply only when an operation supplies a limiter name. If an admission policy should remain shared across every registered scope, use the `globally` method:

```php
RateLimiter::for('shared-api', function () {
    return Limit::perMinute(1000)->globally();
});
```

<a name="custom-stores"></a>
## Custom Stores

Custom drivers implement `Hypervel\RateLimiter\Contracts\Store`. The contract contains the following methods:

```php
use Hypervel\RateLimiter\AdmissionPolicy;
use Hypervel\RateLimiter\Backoff;
use Hypervel\RateLimiter\BackoffResult;
use Hypervel\RateLimiter\Cooldown;
use Hypervel\RateLimiter\CooldownResult;
use Hypervel\RateLimiter\LimitResult;

interface Store
{
    public function consume(string $key, AdmissionPolicy $policy): LimitResult;

    /**
     * @param list<array{key: string, policy: AdmissionPolicy}> $policies
     * @return list<LimitResult>
     */
    public function consumeMany(array $policies): array;

    public function block(string $key, int $durationMicroseconds): CooldownResult;

    public function inspect(
        string $key,
        AdmissionPolicy|Backoff|Cooldown $policy,
    ): LimitResult|BackoffResult|CooldownResult;

    public function recordFailure(string $key, Backoff $backoff): BackoffResult;

    public function clear(string $key): bool;
}
```

A custom store receives validated `Limit`, `CalendarWindow`, `SlidingWindow`, and `LeakyBucket` objects through the `AdmissionPolicy` type, while backoff operations receive a `Backoff` instance. A calendar window counts like a fixed window, but new state expires at the end of the window that its `window` method returns for the store's current time. Both use epoch microseconds. The `$key` has already been hashed to a fixed length. The `consume` method must check and consume capacity atomically, while `inspect` must not change state. The `recordFailure` method updates backoff state, and `clear` removes state for a key. Custom stores should return the same decisions and timing values as Hypervel's built-in stores.

The `consumeMany` method evaluates entries in order, including repeated keys, and returns results through the first denial. Store all accepted changes together; on denial, leave capacity unchanged and report remaining capacity without the discarded charges. The `block` method extends a cooldown without shortening an existing block.

If your custom store retains expired state, it may also implement `Hypervel\RateLimiter\Contracts\PrunableStore` so it can be targeted by the `rate-limiter:prune` command.

The `PrunableStore` contract contains one method:

```php
interface PrunableStore
{
    public function pruneExpired(int $chunkSize = 1000): int;
}
```

You may register a custom driver from a service provider's `boot` method using the manager's `extend` method:

```php
use Hypervel\Contracts\Foundation\Application;
use Hypervel\RateLimiter\Contracts\Store;
use Hypervel\RateLimiter\RateLimiter;

public function boot(RateLimiter $rateLimiter): void
{
    $rateLimiter->extend('custom', function (Application $app, array $config): Store {
        return new CustomRateLimiterStore(/* ... */);
    });
}
```

Then add the driver to `rate-limiter.stores`:

```php
'custom' => [
    'driver' => 'custom',
],
```

The manager also passes the requested store name to the driver callback as `$config['name']`. This value replaces any `name` entry in the store configuration.

<a name="failure-behavior"></a>
## Failure Behavior

If the configured store fails, Hypervel throws an exception. It never silently allows the operation or switches to another store.

Choose a store that provides the availability and sharing your application requires. Switching stores automatically would produce different limits on different workers or application servers.
