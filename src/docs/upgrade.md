# Upgrade Guide

- [Upgrading To 0.4 From 0.3](#upgrade-04)
- [Recommended Upgrade Path](#recommended-upgrade-path)
- [What Changed](#what-changed)
- [Session Storage](#session-storage)
- [Redis Configuration](#redis-configuration)
- [Immutable Dates](#immutable-dates)
- [Migration References](#migration-references)

<a name="upgrade-04"></a>
## Upgrading To 0.4 From 0.3

Hypervel 0.4 is a complete rewrite of the framework that makes Hypervel standalone and decouples it from Hyperf. Previous versions of Hypervel were built on top of Hyperf. Hypervel 0.4 replaces much of that foundation with fresh ports of Laravel packages, while preserving Hypervel's Swoole and coroutine runtime.

Because of the size of this change, an in-place upgrade from Hypervel 0.3 to Hypervel 0.4 is not recommended. The framework structure, configuration, testing stack, package internals, namespaces, and many application-level APIs have changed enough that a traditional step-by-step upgrade guide would be longer and less useful than starting from a clean 0.4 application.

<a name="recommended-upgrade-path"></a>
## Recommended Upgrade Path

For existing Hypervel 0.3 applications, we recommend creating a fresh Hypervel 0.4 application and migrating your application code into it intentionally.

In practice, this means moving your routes, controllers, models, database migrations, jobs, listeners, tests, views, configuration, and frontend code into a new Hypervel 0.4 application while updating each area to match the new Laravel-style APIs and coroutine-safe architecture.

This approach gives you a clean 0.4 application structure, avoids carrying forward obsolete Hyperf-era configuration, and makes it easier to spot the places where your application needs to adapt to Hypervel's new foundation.

<a name="what-changed"></a>
## What Changed

When migrating from Hypervel 0.3 to 0.4, the most important shift is that your application is moving from a Hyperf-based framework to a standalone Laravel-style framework built for Swoole.

The biggest areas to review are:

<div class="content-list" markdown="1">

- Namespaces and APIs now use `Hypervel\` classes that closely follow Laravel's public API.
- Configuration uses the new Laravel-style application structure, with app config files overriding framework defaults instead of replacing every value.
- Request-scoped state is stored in coroutine-safe context APIs instead of worker-wide mutable state.
- Testing uses Hypervel's new PHPUnit 13-based testing stack, including coroutine-aware feature tests and the new Testbench package.

</div>

<a name="session-storage"></a>
## Session Storage

Hypervel's Redis session driver now persists sessions directly instead of routing them through a cache store. Remove `SESSION_STORE` from your environment configuration. Redis sessions use `SESSION_CONNECTION` to select the Redis connection and `SESSION_PREFIX` to separate their keys.

The generated sessions table now uses a nullable, indexed string for `user_id`, supporting integer, UUID, ULID, and application-defined identifiers. It also includes a nullable `auth_provider` column so authentication providers that use the same identifiers remain separate. The `ip_address` column is created using the `ipAddress` column type, which uses the native `inet` type on PostgreSQL.

Existing tables are not changed when you regenerate the migration. Compare your application's sessions migration with the current `make:session-table` output and create a new migration suitable for your database driver. Before managing user sessions, change `sessions.user_id` from an unsigned integer to a nullable, indexed string, add the nullable `sessions.auth_provider` column, and update `sessions.ip_address` to the type created by `ipAddress`. Existing rows with a null provider remain absent from managed session lists until active sessions rewrite them or idle sessions expire. PostgreSQL applications must convert any existing text values appropriately when changing the IP column to `inet`.

The protected extension points on `DatabaseSessionHandler` have also changed. The `getDefaultPayload` method now receives the session identifier before the serialized data:

```php
protected function getDefaultPayload(string $sessionId, string $data): array
```

The `addUserInformation` and `userId` methods have been removed because session ownership is qualified by both the authentication provider and user identifier. If you customize database session payloads, override `getDefaultPayload` and update both `auth_provider` and `user_id` together.

See the [session documentation](/docs/{{version}}/session) for native Redis configuration and the user-session management API.

<a name="redis-configuration"></a>
## Redis Configuration

Redis Cluster, Sentinel, and command event settings have been standardized. Update each Redis connection as follows:

<div class="content-list" markdown="1">

- Move `prefix`, `read_timeout`, `tcp_keepalive` and retry settings to [Redis options](/docs/{{version}}/redis#phpredis). Use lowercase named keys and enum cases or exact backing values for codecs, backoff and Cluster failover. Replace `scan` with the separate booleans `scan_retry` and `scan_prefix`. Keep `timeout` and `context` on the connection.
- Put TLS options directly in `context` and `sentinel.context`. Remove the `ssl` and `stream` wrappers from Redis settings, including URLs and directly constructed subscribers.
- Replace `cluster.enable` with `cluster.enabled`. Keep `seeds` in the `cluster` array and remove the `name` and `persistent` options. If the old `enable` key remains on a connection with `host` and `port` values, Hypervel treats it as a standalone connection.
- Replace `sentinel.enable` with `sentinel.enabled` and `sentinel.auth` with the nested `username` and `password` options. Configure discovery `timeout`, `read_timeout` and `context` inside `sentinel`. These are independent of the master's `timeout`, `options.read_timeout` and `context`. Remove the Sentinel `persistent` option. If the old `enable` key remains on a connection with `host` and `port` values, Hypervel connects directly to that server instead of resolving the master through Sentinel.
- Replace `event.enable` with the connection-level `events` boolean. The old key is ignored, which disables Redis command events without an error.

</div>

Redis Cluster settings belong to each named connection. The top-level `database.redis.clusters` configuration used by Laravel is not supported. See the [Redis documentation](/docs/{{version}}/redis#clusters) for the complete Cluster and Sentinel configuration.

<a name="immutable-dates"></a>
## Immutable Dates

The `Date` facade and the `now()` and `today()` helpers return `Carbon\CarbonImmutable` instances. Hypervel uses `Hypervel\Support\CarbonImmutable` by default. Replace mutable date classes configured during boot with immutable classes, and ensure custom factories and date callbacks return immutable dates. Ordinary Eloquent and request date casts use this factory.

Assign the result when changing a date:

```php
$expiresAt = $expiresAt->addMinutes(5);
```

Change `Hypervel\Support\Carbon` type declarations that receive factory-created dates to `Carbon\CarbonImmutable`, or to `Carbon\CarbonInterface` if they also accept mutable dates. Use `$date->toMutable()` when an integration requires a mutable value.

<a name="migration-references"></a>
## Migration References

The following documentation pages are the best starting points when moving an existing application to Hypervel 0.4:

<div class="content-list" markdown="1">

- [Installation](/docs/{{version}}/installation)
- [Directory Structure](/docs/{{version}}/structure)
- [Configuration](/docs/{{version}}/configuration)
- [Lifecycle](/docs/{{version}}/lifecycle)
- [Database](/docs/{{version}}/database)
- [Queues](/docs/{{version}}/queues)
- [Testing](/docs/{{version}}/testing)
- [Coroutines](/docs/{{version}}/coroutines)
- [Coroutine Context](/docs/{{version}}/coroutine-context)
- [Session](/docs/{{version}}/session)

</div>

> [!NOTE]
> Future Hypervel 0.x upgrades are expected to be much more conventional. The 0.3 to 0.4 upgrade is the largest breaking change expected before Hypervel reaches 1.0.
