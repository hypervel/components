# Database: Getting Started

- [Introduction](#introduction)
    - [Configuration](#configuration)
        - [PDO Error Mode](#pdo-error-mode)
        - [MySQL and MariaDB SQL Modes](#mysql-and-mariadb-sql-modes)
        - [Inspecting SQL Bindings](#inspecting-sql-bindings)
        - [Lock Timeouts](#lock-timeouts)
        - [PostgreSQL Keepalives](#postgresql-keepalives)
        - [PostgreSQL Server Options](#postgresql-server-options)
    - [Read and Write Connections](#read-and-write-connections)
        - [Preventing Stale Database Reads](#preventing-stale-database-reads)
        - [Using the Write Connection for Reads](#using-the-write-connection-for-reads)
        - [Reading From a Replica After a Write](#reading-from-a-replica-after-a-write)
        - [Waiting for Read Replicas](#waiting-for-read-replicas)
    - [Connection Pooling](#connection-pooling)
        - [Releasing and Pinning Connections](#releasing-and-pinning-connections)
    - [Configuring Database Session State](#configuring-database-session-state)
    - [Extending Database Connections](#extending-database-connections)
        - [Detecting Database Failures](#detecting-database-failures)
        - [Early Release for Custom Drivers](#early-release-for-custom-drivers)
    - [Static Analysis](#static-analysis)
- [Running SQL Queries](#running-queries)
    - [Using Multiple Database Connections](#using-multiple-database-connections)
    - [Running Analytical Queries on Vitess](#running-analytical-queries-on-vitess)
    - [Listening for Query Events](#listening-for-query-events)
    - [Monitoring Cumulative Query Time](#monitoring-cumulative-query-time)
    - [Monitoring Long-Running Transactions](#monitoring-long-running-transactions)
- [Database Transactions](#database-transactions)
- [Connecting to the Database CLI](#connecting-to-the-database-cli)
    - [Custom Database Clients](#custom-database-clients)
- [Inspecting Your Databases](#inspecting-your-databases)
- [Monitoring Your Databases](#monitoring-your-databases)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

Almost every modern web application interacts with a database. Hypervel makes interacting with databases extremely simple across a variety of supported databases using raw SQL, a [fluent query builder](/docs/{{version}}/queries), and the [Eloquent ORM](/docs/{{version}}/eloquent). Currently, Hypervel provides first-party support for four databases:

<div class="content-list" markdown="1">

- MariaDB 11.8.2+
- MySQL 8.4+
- PostgreSQL 17+
- SQLite 3.40.1+ with JSON support

</div>

Hypervel checks the version reported by PDO when it opens each physical connection. Do not set a `version` in the connection configuration. For SQLite, check the library linked to PHP with `php --ri pdo_sqlite`. Installing a newer `sqlite3` command alone does not change that library.

SQLite and PostgreSQL connections require Swoole to be built with that database's support (`--enable-swoole-sqlite` or `--enable-swoole-pgsql`), so queries run without blocking other coroutines. MySQL and MariaDB connections require the PDO MySQL extension to use PHP's default mysqlnd driver. See the [installation requirements](/docs/{{version}}/installation#requirements).

<a name="configuration"></a>
### Configuration

The configuration for Hypervel's database services is located in your application's `config/database.php` configuration file. In this file, you may define all of your database connections, as well as specify which connection should be used by default. Most of the configuration options within this file are driven by the values of your application's environment variables. Examples for most of Hypervel's supported database systems are provided in this file.

By default, Hypervel's sample [environment configuration](/docs/{{version}}/configuration#environment-configuration) uses SQLite. However, you are free to modify your database configuration as needed for your local database.

Use the `mysql` driver for MySQL and `mariadb` for MariaDB. When opening a PDO connection, Hypervel checks the driver against the server greeting.

A proxy must advertise the backend database type and a supported version. Hypervel sees only the greeting and cannot verify the server behind it. MariaDB greetings must contain `MariaDB`. MySQL proxies, including Vitess and PlanetScale, must advertise MySQL 8.4 or later and support `SKIP LOCKED`.

<a name="pdo-error-mode"></a>
#### PDO Error Mode

PDO connections require `PDO::ERRMODE_EXCEPTION`, which is already the default. Setting `PDO::ATTR_ERRMODE` to warning or silent mode in a connection's `options` array throws an `InvalidArgumentException` when connecting. Other PDO options remain configurable.

Exception mode ensures that failed statements throw rather than returning false and allowing a transaction to commit incomplete work. Query failures retain Laravel-style `QueryException` wrapping, including the original exception, SQL, and bindings.

Custom connectors and PDO instances supplied directly, including those returned by closures, must also use exception mode. Do not change the mode through a raw PDO handle. Hypervel validates its connector options when connecting; it does not recheck the mode on every query or when a supplied handle is used.

<a name="mysql-and-mariadb-sql-modes"></a>
#### MySQL and MariaDB SQL Modes

MySQL and MariaDB connections must configure either `strict` or `modes`. The shipped configuration uses `'strict' => true`. To choose the session's SQL modes explicitly, set `modes` on the connection; this takes precedence over `strict`:

```php
'modes' => ['STRICT_TRANS_TABLES', 'NO_ENGINE_SUBSTITUTION', 'NO_BACKSLASH_ESCAPES'],
```

If your application uses `NO_BACKSLASH_ESCAPES`, include it here instead of relying on the server's default mode. Hypervel uses this configuration to quote values correctly. Keep the backslash-escaping mode consistent across read and write connections.

<a name="emulated-prepares"></a>
#### Emulated Prepares

MySQL and MariaDB connections emulate prepared statements by default. Hypervel prepares a query, runs it once, and discards it, so a separate prepare on the server adds a network round trip to each prepared query. With emulation, PDO quotes the bound values itself and sends the finished query in one round trip:

```php
'emulate_prepares' => (bool) env('DB_EMULATE_PREPARES', true),
```

We recommend leaving this option enabled for MySQL and MariaDB. If you need server-side prepared statements, set it to `false` on the connection. These connections also emulate prepares when the option is omitted, and a `PDO::ATTR_EMULATE_PREPARES` value in the connection's `options` array takes precedence over it. SQLite runs in-process, so there is no round trip to save.

PostgreSQL connections do not emulate prepares. PDO sends each query with its bound values in one round trip without creating a prepared statement on the server, so these connections also work with transaction poolers such as PgBouncer. To emulate prepares on a PostgreSQL connection, set `emulate_prepares` to `true`. If a custom PostgreSQL connector enables emulation only through its default PDO options, also set `emulate_prepares` to `true` on the connection, including in any `read` or `write` configuration that differs.

When emulating, MySQL throws an exception if a bound string that is not a valid date is compared with a date column, instead of matching no rows. Validate date input before using it in a query.

<a name="sqlite-configuration"></a>
#### SQLite Configuration

SQLite databases are contained within a single file on your filesystem. You can create a new SQLite database using the `touch` command in your terminal: `touch database/database.sqlite`. After the database has been created, you may easily configure your environment variables to point to this database by placing the absolute path to the database in the `DB_DATABASE` environment variable:

```ini
DB_CONNECTION=sqlite
DB_DATABASE=/absolute/path/to/database.sqlite
```

A relative filename such as `database/database.sqlite` is rejected, because which file it names would depend on the directory the process was started in. In a configuration file use `database_path('database.sqlite')`. In a `DB_URL`, write the absolute path after the three slashes: `sqlite:////absolute/path/to/database.sqlite`. `:memory:` and `file:` URIs are used as written.

If Hypervel needs to compare two SQLite database locations, for example to check that tenant data lives in the same database, omit the `vfs` option from file URIs. A custom virtual filesystem can change which names refer to the same database.

By default, foreign key constraints are enabled for SQLite connections. If you would like to disable them, you should set the `DB_FOREIGN_KEYS` environment variable to `false`:

```ini
DB_FOREIGN_KEYS=false
```

<a name="inspecting-sql-bindings"></a>
#### Inspecting SQL Bindings

Database exception messages keep the SQL placeholders. To inspect values explicitly, use `getBindings()` or `getRawSql()` on the exception. Those values, driver messages, raw SQL, query logs and query events can contain [sensitive data](/docs/{{version}}/sensitive-data#diagnostics).

<a name="lock-timeouts"></a>
#### Lock Timeouts

A lock timeout limits how long a database statement may wait to acquire a lock. It does not limit the total duration of a transaction. Hypervel does not change your database's lock timeout unless you configure one.

For MariaDB, MySQL, and PostgreSQL connections, you may specify a positive timeout in seconds using the `lock_timeout` option:

```php
'lock_timeout' => (int) env('DB_LOCK_TIMEOUT', 5),
```

On MariaDB and MySQL, Hypervel applies this value to both InnoDB row locks and metadata locks. As a result, DDL statements issued through the connection will also stop waiting after this interval.

SQLite uses its existing `busy_timeout` option, expressed in milliseconds:

```php
'busy_timeout' => (int) env('DB_BUSY_TIMEOUT', 5_000),
```

The `busy_timeout` option applies only to SQLite connections and is ignored by other database drivers.

The timeout is applied whenever Hypervel creates or reconnects a physical database connection. An expired timeout is treated as a concurrency error, so a [transaction configured with multiple attempts](#handling-concurrency-errors) may retry it. If different parts of your application need different timeout policies, define separate database connections for them.

<a name="postgresql-keepalives"></a>
#### PostgreSQL Keepalives

PostgreSQL's client library enables TCP keepalives by default. You may adjust them using these options in your PostgreSQL connection configuration:

```php
'keepalives' => 1,
'keepalives_idle' => 600,
'keepalives_interval' => 30,
'keepalives_count' => 5,
```

The idle and interval values are in seconds; the count limits unanswered probes. Set `keepalives` to `0` to disable keepalives. Omitting these options or setting them to `null` leaves the PostgreSQL client's defaults unchanged; `0` uses the system default for idle, interval, and count.

These options apply to TCP connections, not Unix-domain sockets. See PostgreSQL's [connection parameter documentation](https://www.postgresql.org/docs/current/libpq-connect.html#LIBPQ-PARAMKEYWORDS) for platform support.

<a name="postgresql-server-options"></a>
#### PostgreSQL Server Options

Use `server_options` to send PostgreSQL settings when a connection opens. This is useful for settings that a proxy or pooler must receive before the first query:

```php
'server_options' => [
    'statement_timeout' => '5s',
    'synchronous_commit' => 'off',
],
```

These options may also be placed inside a connection's `read` or `write` configuration. Dedicated configuration keys, such as `search_path`, `timezone`, `isolation_level`, `lock_timeout`, `synchronous_commit`, `application_name`, and `charset`, take precedence over their corresponding server options. Use strings such as `'on'` and `'off'` for boolean PostgreSQL settings.

<a name="configuration-using-urls"></a>
#### Configuration Using URLs

Typically, database connections are configured using multiple configuration values such as `host`, `database`, `username`, `password`, etc. Each of these configuration values has its own corresponding environment variable. This means that when configuring your database connection information on a production server, you need to manage several environment variables.

Some managed database providers such as AWS and Heroku provide a single database "URL" that contains all of the connection information for the database in a single string. An example database URL may look something like the following:

```html
mysql://root:password@127.0.0.1/forge?charset=UTF-8
```

These URLs typically follow a standard schema convention:

```html
driver://username:password@host:port/database?options
```

The connection's `url` overrides the individual settings it supplies, including credentials. The shipped direct connections read `DB_URL`. PostgreSQL poolers use `DB_POOLED_URL`.

MySQL and MariaDB require a host or a Unix socket. Set `DB_SOCKET` to a nonblank path to use the socket once, ignoring the entire TCP host list. An empty string or null selects TCP. For PostgreSQL, use the socket directory as the host or omit the `host` key in your connection config to use the local default.

Every TCP host must be a nonblank string. Hypervel checks every host in a list after applying URL and role overrides. A blank `DB_HOST` can send different clients to different destinations.

Set `port` to an integer or decimal string from 1 to 65535. Omit it to use the client default. An explicit null or blank port fails validation. MySQL and MariaDB ignore the port when using a socket. PostgreSQL uses the port even for a socket and prefers a non-null `connect_via_port` over `port`.

<a name="read-and-write-connections"></a>
### Read and Write Connections

Set `read` and `write` on the same connection to route queries to different hosts. In `config/database.php`, use `Hypervel\Support\Number` to parse the port so a value like `3306x` cannot silently select port 3306.

```php
'mysql' => [
    'driver' => 'mysql',

    'read' => [
        'host' => [
            '192.168.1.1',
            '192.168.1.2',
        ],
    ],
    'write' => [
        'host' => [
            '192.168.1.3',
        ],
    ],
    'sticky' => true,

    'port' => Number::tryParseNonNegativeInteger(env('DB_PORT', 3306)),
    'database' => env('DB_DATABASE', 'hypervel'),
    'username' => env('DB_USERNAME', 'root'),
    'password' => env('DB_PASSWORD', ''),
    'unix_socket' => env('DB_SOCKET', ''),
    'charset' => env('DB_CHARSET', 'utf8mb4'),
    'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
    'prefix' => env('DB_PREFIX', ''),
    'prefix_indexes' => true,
    'strict' => true,
    'engine' => null,
    'options' => extension_loaded('pdo_mysql') ? array_filter([
        \Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
    ]) : [],
    'pool' => [
        'min_retained_connections' => (int) env('DB_MIN_RETAINED_CONNECTIONS', 1),
        'max_connections' => (int) env('DB_MAX_CONNECTIONS', 10),
        'connect_timeout' => 10.0,
        'wait_timeout' => 3.0,
        'heartbeat_interval' => ($duration = env('DB_HEARTBEAT_INTERVAL')) === null ? null : (float) $duration,
        'heartbeat_timeout' => (float) env('DB_HEARTBEAT_TIMEOUT', 1.0),
        'idle_check_interval' => null,
        'max_idle_time' => ($duration = env('DB_MAX_IDLE_TIME', 60)) === null ? null : (float) $duration,
        'max_lifetime' => ($duration = env('DB_MAX_LIFETIME')) === null ? null : (float) $duration,
    ],
],
```

To split reads and writes, define both `read` and `write`. Each side inherits the main connection settings. For example, use `'write' => []` to keep the main host as the writer and set only the replica hosts under `read`. If you use a single server, omit both keys.

In this example, Hypervel tries the two read hosts in random order when opening a connection. Writes go to `192.168.1.3`. Both sides share credentials, the database name and other settings. Each side may also define a `url`. Values from that URL take precedence over the other endpoint settings.

Set the driver or URL on the main connection. All readers and writers must use that driver, even when you request a specific side. Server versions may differ as long as each meets the minimum. To query both MySQL and MariaDB, configure separate named connections.

To inspect every candidate without opening a connection, inject `Hypervel\Database\Connectors\ConnectionFactory` and call `$factory->endpoints($settings, $name)` with the connection settings and name. The `read` and `write` lists include inherited settings and URL overrides. An unsplit connection appears in both lists.

You may also resolve a specific side of a configured read / write connection by appending `::read` or `::write` to the connection name:

```php
$users = DB::connection('mysql::read')->select('select * from users');
$count = DB::connection('mysql::write')->table('users')->count();
```

Use these suffixes when you need to explicitly inspect a replica or force reads through the write connection. Normal application queries do not need them; Hypervel routes reads, writes, transactions, and sticky reads automatically.

Eloquent rejects writes on `::read`, including when it is the scoped default. Use the base name for ordinary writes. Models created or retrieved through `::write` retain that connection and its current transaction.

Rows retrieved through `::read` use the base connection for subsequent operations, so saves reach the primary. A new, unsaved model made on `::read` retains the reader and rejects a save. Build it on a writable connection instead.

When matching transaction records to a connection, use `$connection->getNameWithReadWriteType()`. The base name alone cannot distinguish `mysql` from `mysql::write`, which can own separate transactions.

<a name="services-that-require-a-writer"></a>
#### Services That Require a Writer

Use the writer when a read decides whether to write, grants access or can end a session. For example, a replica can still return a user whose account was deleted. On a base connection, call `useWritePdo()` on the query or wrap related reads in `usingWritePdo()`. Use a replica when the only consequence of lag is that someone sees older data. A writer read alone does not prevent a concurrent change. Use a conditional write or a transaction with the appropriate lock when the decision must be atomic.

Database caches and locks, sessions, rate limiters, queues, failed jobs, batches and password reset tokens require a writable connection. They reject `::read` both as an explicit name and as the current default when no name is set. Select the base name, such as `mysql`, in configuration and in `DB::usingConnection()`. Use `usingReadPdo()` for individual queries that can tolerate replica lag. A transaction keeps those queries on its writer.

Eloquent selects rows on the writer for `destroy()`, `forceDestroy()`, pruning, pivot changes such as `sync()` and `toggle()`, and relationship timestamp updates. Permission also checks existing assignments on the writer before changing them, and fills its role and permission caches from the writer, rejecting `::read`. Budget for these reads on the primary even with `sticky` disabled. Ordinary relationship reads such as `allRelatedIds()` keep their usual routing.

Use a writable connection for Passport purges, OIDC client sessions, activity logging and cleanup, nested set mutations, Telescope storage and the [AI conversation store](/docs/{{version}}/ai-sdk). Telescope reads exception counts and entries it will update from the writer. Browsing entries can still use replicas.

Build and touch a relationship in the same connection scope. If a new default would send the timestamp update to a different connection, `touch()` throws before writing.

<a name="the-sticky-option"></a>
#### The `sticky` Option

The `sticky` option is an *optional* value that can be used to allow the immediate reading of records that have been written to the database during the current request cycle. If the `sticky` option is enabled and a "write" operation has been performed against the database during the current request cycle, any further "read" operations will use the "write" connection. This ensures that any data written during the request cycle can be immediately read back from the database during that same request. In Hypervel, sticky state belongs to the coroutine's connection and survives an early release of its physical session. If the write side can reach more than one server, the connection keeps its session after writing instead; see [releasing and pinning connections](#releasing-and-pinning-connections). Other coroutines have independent routing state. It is up to you to decide if this is the desired behavior for your application.

A long-running queue worker gives each job its own coroutine, so one job's writes do not send later jobs' reads to the write connection.

If you need to perform write operations without triggering stickiness for subsequent reads (for example, updating job progress or recording audit timestamps), you may execute the operations within the `withoutAffectingStickiness` method. Afterward, reads keep the routing they had before the callback, so a connection that was already sticky stays sticky:

```php
use Hypervel\Support\Facades\DB;

DB::withoutAffectingStickiness(function () use ($jobId) {
    DB::table('jobs')->where('id', $jobId)->update(['started_at' => now()]);
});
```

<a name="preventing-stale-database-reads"></a>
#### Preventing Stale Database Reads

While the `sticky` option only affects the current request, the `Hypervel\Foundation\Http\Middleware\PreventStaleDatabaseReads` middleware allows subsequent requests in the same session to read recently written data from the write connection. This can help prevent users from seeing stale data while your read replicas catch up with the write database.

To enable this behavior, append the middleware to the `web` middleware group in your application's `bootstrap/app.php` file:

```php
use Hypervel\Foundation\Configuration\Middleware;
use Hypervel\Foundation\Http\Middleware\PreventStaleDatabaseReads;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->web(append: [
        PreventStaleDatabaseReads::class,
    ]);
})
```

The middleware tracks writes to the default database connection in the user's session. By default, requests within two seconds of a write will use the write connection for reads on that connection. You may customize this duration using the middleware's `for` method:

```php
$middleware->web(append: [
    PreventStaleDatabaseReads::for(5),
]);
```

Since this middleware relies on the session, it must run after the `Hypervel\Session\Middleware\StartSession` middleware. It does not affect reads made by other sessions or on other database connections. Child coroutines resolve their own connections, so their reads and writes are not covered by this middleware.

<a name="using-the-write-connection-for-reads"></a>
#### Using the Write Connection for Reads

If you need to ensure that all reads on a connection use the write database while executing a callback, you may use the connection's `usingWritePdo` method:

```php
use Hypervel\Support\Facades\DB;

$users = DB::connection()->usingWritePdo(fn ($connection) => $connection->table('users')->get());
```

This also applies to Eloquent queries and relationship queries executed within the callback using the same connection. The method returns the callback's result and restores the connection's previous read preference when the callback finishes, even if an exception is thrown.

<a name="reading-from-a-replica-after-a-write"></a>
#### Reading From a Replica After a Write

If earlier writes made a connection sticky, you may use `usingReadPdo` for queries that can tolerate replication lag:

```php
$reports = DB::usingReadPdo(fn ($connection) => $connection->table('reports')->get());
```

The method returns the callback's result and restores the previous read preference even if the callback throws. A new write inside the callback makes a sticky connection use the writer again. Reads inside a transaction or on an explicit `::write` connection always use the writer.

<a name="waiting-for-read-replicas"></a>
#### Waiting for Read Replicas

Read replicas apply each write shortly after it is committed. When a later read must see a particular write, you may record the write's commit ID and check it before reading. Retrieve the ID using the `getLastCommitId` method once the write's transaction has committed:

```php
use Hypervel\Support\Facades\DB;

DB::table('orders')->insert($order);

$commitId = DB::getLastCommitId();
```

Commit IDs are strings, so you may store them in the user's session or pass them to a queued job. The `hasCommitId` method determines whether the read connection has applied the commit. Its optional `wait` argument specifies how many seconds to wait for the commit to arrive. If the replica has not caught up, you may read from the write connection instead:

```php
$order = DB::hasCommitId($commitId, wait: 2)
    ? DB::table('orders')->find($orderId)
    : DB::connection()->usingWritePdo(fn ($connection) => $connection->table('orders')->find($orderId));
```

If you have recorded several commit IDs, the `mergeCommitIds` method combines them into one ID that is applied once all of them are:

```php
$commitId = DB::mergeCommitIds([$profileCommitId, $orderCommitId]);
```

Commit IDs require MySQL with `log_bin` and `gtid_mode` enabled, MariaDB with its binary log enabled, or PostgreSQL. Waiting on PostgreSQL requires PostgreSQL 19 or newer and should happen before you start a transaction. Commit IDs can only be compared within the same replication setup.

The check applies to the database session your connection currently holds. Since Hypervel may return idle sessions to the pool during [external calls](#releasing-and-pinning-connections), a later query may use a session on another replica. If reads after an external call depend on the check, perform the check and those reads within `withPinnedSession`. Pass `reconnect: false` so a lost connection raises an exception before reads can continue on an unchecked session.

```php
$connection = DB::connection();

$connection->withPinnedSession(function () use ($connection, $commitId) {
    $applied = $connection->hasCommitId($commitId, wait: 2);

    // External calls, then reads that rely on $applied...
}, reconnect: false);
```

<a name="connection-pooling"></a>
### Connection Pooling

Hypervel uses connection pools to keep database access efficient within long-lived Swoole workers. When a coroutine resolves a database connection, Hypervel borrows a physical session from the worker's pool. The coroutine keeps its own connection object, including query logs, callbacks and read / write routing state. Query and schema builders retain that object even if its idle session is returned to the pool and another session is borrowed later. When the coroutine or task ends, Hypervel rolls back unfinished transactions, including those started directly through PDO or SQL, and returns its remaining borrowed sessions.

Children started through Hypervel's coroutine helpers inherit each application's default connection name at creation. A child started inside `DB::usingConnection('reports', ...)` keeps `reports` after the callback returns. Changing the selection in one coroutine never changes another's. Use [detached background work](/docs/{{version}}/coroutines#detached-background-work) for an independent selection.

A connection and the query builders created from it belong to the coroutine or task that resolved them. Build queries inside each child coroutine instead of passing builders or connections between coroutines, and do not keep them after the coroutine or task finishes. Connections that support early release remain usable across releases within that execution, but throw an exception if asked to borrow another session after it finishes.

Each connection may define its own `pool` configuration:

```php
'mysql' => [
    // ...

    'pool' => [
        'min_retained_connections' => (int) env('DB_MIN_RETAINED_CONNECTIONS', 1),
        'max_connections' => (int) env('DB_MAX_CONNECTIONS', 10),
        'connect_timeout' => 10.0,
        'wait_timeout' => 3.0,
        'heartbeat_interval' => ($duration = env('DB_HEARTBEAT_INTERVAL')) === null ? null : (float) $duration,
        'heartbeat_timeout' => (float) env('DB_HEARTBEAT_TIMEOUT', 1.0),
        'idle_check_interval' => null,
        'max_idle_time' => ($duration = env('DB_MAX_IDLE_TIME', 60)) === null ? null : (float) $duration,
        'max_lifetime' => ($duration = env('DB_MAX_LIFETIME')) === null ? null : (float) $duration,
    ],
],
```

The `min_retained_connections` option controls how many connections Hypervel keeps when trimming excess idle connections. Connections are opened only when needed, so the first operation that uses a new connection waits for it to open. This setting does not create connections in advance or replace connections that fail, expire, or are discarded. The pool may have no idle connections while they are all in use.

The `max_connections` option determines the maximum number of connections that may be opened for the worker. The `connect_timeout` option controls how long Hypervel will wait while opening a new database connection, while `wait_timeout` controls how long a coroutine may wait for an available connection when the pool is exhausted.

You may enable background health checks by setting `heartbeat_interval` to a positive number of seconds. By default, it is null and heartbeats are disabled. These checks do not fire query events, write to query logs, or invoke query duration handlers. PDO drivers use a raw `SELECT 1` query, while other drivers use their own health checks. The `heartbeat_timeout` option limits how long a check may run before the connection is discarded.

The `max_idle_time` option controls how long a connection may remain unused before it expires. Background heartbeats remove idle connections above `min_retained_connections`; a connection that has expired is also refreshed before its next use. Set `max_idle_time` to null to disable idle expiry.

You may use `max_lifetime` to replace connections periodically, even when they are used regularly. Hypervel replaces an expired connection only while it is idle or before it is reused. To avoid reconnecting every connection at once, each connection receives a lifetime between 90 and 100 percent of the configured value. By default, `max_lifetime` is null and lifetime expiry is disabled.

For the full option reference and custom maintenance behavior, see the [pool documentation](/docs/{{version}}/pools#connection-pool-options).

For a connection with separate read and write hosts, each base pool slot may lazily open one write PDO and one read PDO. It does not open one PDO per configured host. If `max_connections` is `10`, a worker may therefore hold up to roughly 20 server-side database connections for that configured connection once both sides have been used. Size your database server, PgBouncer, PgDog, or other pooler capacity with that in mind. Increase `max_connections` for more concurrent database work per worker, not simply because you configured more read hosts.

When a read side is configured, explicit `::read` connections use a separate read-side pool built from the merged read configuration, including the base `pool` settings unless the read configuration overrides them. Extensions registered through `DB::extend` for the connection name or its top-level driver receive the complete connection configuration so they can select their own endpoints. Without a read side, `::read` uses the base pool. Explicit `::write` connections do not create a separate pool, but a coroutine that uses both `mysql` and `mysql::write` at the same time may borrow two slots from the base pool. Most applications do not need these suffixes in normal query paths because Hypervel already routes reads, writes, transactions, and sticky reads automatically.

If your `read` configuration contains a list of connection records, Hypervel chooses a record for each new physical connection and chooses again when reconnecting. All records in an explicit `::read` pool must have the same effective `pool` options, including inherited defaults. Conflicting options throw an exception when the pool is created, since the records share one pool capacity and lifecycle policy. Derived read pools cannot use in-memory SQLite databases.

Heartbeat and max lifetime recycling apply to Hypervel's worker pool whether the connection points directly at the database or through a proxy / pooler. They help long-running workers avoid stale sockets and rotate old idle connection generations before those connections are used by a request.

For PostgreSQL transaction poolers such as PgBouncer, select `pgsql-pooled`. Set `DB_POOLED_URL` or supply `DB_POOLED_HOST` or `DB_HOST`. The pooler port defaults to 6432. Set `DB_POOLED_PORT` to change it. The pooler ignores `DB_URL` and `DB_PORT`. Migrations use the direct `pgsql` connection through `migrations_connection`.

You may use `migrations_connection` on any database connection to instruct migration commands to run against another configured connection. This is useful when a runtime connection points at a database pooler that does not support every operation required by migrations.

When you need a direct connection for migrations or schema operations, configure it as a normal connection and reference it with `migrations_connection`. Hypervel does not use Laravel's `::direct` connection suffix.

<a name="releasing-and-pinning-connections"></a>
#### Releasing and Pinning Connections

A request may spend much longer waiting for an external service than running database queries. Holding a database session throughout that wait prevents other requests from using it, even though the database has no work to do.

Hypervel automatically returns the current execution's idle database sessions to their pools at these boundaries:

- Before outgoing [HTTP client](/docs/{{version}}/http-client) requests, including retries and redirects, after request callbacks, and whenever reading a streamed response waits for more data.
- Before sending [mail](/docs/{{version}}/mail), after the message is built and `MessageSending` listeners have run.
- Before Pusher, Ably and Mercure [broadcasts](/docs/{{version}}/broadcasting).
- Before requests from [Scout's](/docs/{{version}}/scout) default Meilisearch and Typesense HTTP clients. This automatic release is not added to a custom Typesense `client` supplied in `client-settings`.
- During `scout:import`, after each chunk finishes and before the command waits for the remaining chunks.
- Before sleeping while waiting for a cache lock, a cache or Redis funnel, or a Redis throttle.
- Before a Redis [`subscribe` or `psubscribe`](/docs/{{version}}/redis#pubsub) call connects, and each time it waits for its next message.
- Before [Reverb](/docs/{{version}}/reverb) waits for a new Redis message or a reconnect delay. Messages already queued for delivery can reuse the same session.
- Before Saloon waits for a rate limit, a request delay or a retry delay.
- Before the `retry` helper sleeps between attempts, including HTTP client retry delays.
- Before the [Concurrency](/docs/{{version}}/concurrency) coroutine driver starts its tasks, and before a [Saloon pool](/docs/{{version}}/saloon#concurrent-requests) admits or waits for requests.
- Before running or waiting for a [process](/docs/{{version}}/processes), and before stopping one with a positive grace period.
- Before [filesystem](/docs/{{version}}/filesystem) operations on built-in S3, GCS, FTP and SFTP disks, and custom disks registered with `poolable: true`, except path formatting and temporary-URL capability checks.
- Before requests from [Socialite's](/docs/{{version}}/socialite) default HTTP client and the default [Slack webhook](/docs/{{version}}/notifications#slack-notifications) client.
- Before borrowing a pooled SQS or Beanstalkd queue connection.
- Before each command from the S3, SQS and SES clients Hypervel creates, including commands sent inside a pooled disk's or queue's borrow callback. This happens before credentials are fetched.
- Before starting a [gRPC](/docs/{{version}}/grpc) call or retry attempt, and before waiting for a retry delay.
- Before a [streamed response](/docs/{{version}}/responses#streamed-responses) starts sending its content and before each chunk it writes to the client, including event streams and streamed downloads. A file sent in chunks releases once, before its first chunk.

The next database operation borrows a session automatically. Existing connection objects, builders, query logs and sticky reads remain valid. No database connection is opened merely to release it.

Registered [session configurators](#configuring-database-session-state) apply the current execution's settings before a borrowed PDO is used, updating the physical session only when its desired state changes. Ordinary database queries need no changes to take advantage of early release.

Before other external work, you may release idle sessions explicitly using `DB::releaseIdleConnections()`. This is also useful before starting concurrent work: each child coroutine owns its own connections and cannot release a session held by its parent.

```php
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Http;

use function Hypervel\Coroutine\parallel;

$order = DB::table('orders')->find($orderId);

DB::releaseIdleConnections();

$responses = parallel([
    fn () => Http::get($inventoryUrl),
    fn () => Http::get($shippingUrl),
]);
```

Faked HTTP requests do not release connections. If you provide your own Guzzle client using `setClient`, call `DB::releaseIdleConnections()` yourself before sending requests.

Process waits release idle sessions when the wait begins. If an output callback performs database work, it may call `DB::releaseIdleConnections()` before returning to wait for more output.

The same applies to filesystem and gRPC streams: opening a stream releases idle sessions, but reading each chunk or message does not. Consumers and raw-access callbacks that query the database may release their sessions before further external work. Commands from an S3 disk's client already release before each command, including inside raw-access callbacks.

A streamed response releases idle sessions before its callback or generator runs and before each chunk is written to the client. If a callback queries the database and then waits on something else before writing a chunk, such as sleeping between the events of an event stream, it may call `DB::releaseIdleConnections()` before that wait.

Socialite clients configured with a custom Guzzle `handler` or supplied through `setHttpClient()`, injected SQS clients, and unpooled custom filesystem drivers control their own transports. Call `DB::releaseIdleConnections()` before their external waits when needed. AWS SDK clients you create yourself can release before each command the same way Hypervel's clients do:

```php
use Aws\Middleware;
use Aws\Sqs\SqsClient;
use Hypervel\Support\Facades\DB;

$client = new SqsClient($config);

$client->getHandlerList()->prependInit(
    Middleware::tap(fn () => DB::releaseIdleConnections()),
    'release_idle_database_connections',
);
```

Active queries, transactions, open cursors and `Schema::withoutForeignKeyConstraints` callbacks retain their sessions automatically. This includes transactions started directly through PDO or SQL, on either the read or write connection. In particular, an HTTP call inside `DB::transaction()` keeps the transaction's connection. Completed `chunk` or `lazy` query batches may release between batches.

When a connection's writes may reach different servers, because its write side lists several hosts or records, a connection that has modified records keeps its session until the execution ends. Sticky and write-routed reads then reach the server that took its writes, even after a `usingReadPdo` callback. To give up the retained session and sticky routing for those writes, call `forgetRecordModificationState()` on the connection outside all `usingReadPdo` callbacks. Each callback restores the write state it inherited. Writes made within `withoutAffectingStickiness` likewise do not keep the session after the callback returns.

If your code requires the same physical session across an external call, wrap the entire operation in `DB::withPinnedSession()`. For a named connection, call `withPinnedSession()` on that connection. For example, a PostgreSQL session-level advisory lock must be released on the session that acquired it:

```php
$connection = DB::connection('pgsql');

$response = $connection->withPinnedSession(function () use ($connection, $accountId, $paymentUrl, $payload) {
    $connection->selectFromWriteConnection('select pg_advisory_lock(?)', [$accountId]);

    try {
        return Http::post($paymentUrl, $payload);
    } finally {
        $connection->selectFromWriteConnection('select pg_advisory_unlock(?)', [$accountId]);
    }
}, reconnect: false);
```

Pinning is also needed for temporary tables, retained raw PDOs or statements, and manual session changes spanning a release boundary. It applies to a manual `disableForeignKeyConstraints` / `enableForeignKeyConstraints` pair; prefer the scoped `withoutForeignKeyConstraints` method. Each pin protects its connection until the callback returns or throws, and pins may be nested. Complete any lazy work inside the callback rather than returning it for later execution. By default, a lost connection may reconnect. Pass `reconnect: false` when the rest of the operation depends on the original session. A lost connection then raises an exception. The scoped `withoutForeignKeyConstraints` method also stops if the session that disabled the checks is lost.

Connections registered through `DB::extend` retain their complete driver object until execution ends; early release leaves them alone unless the driver [opts in](#early-release-for-custom-drivers). All drivers retain their complete connection when selectable write records (or read records in an explicit `::read` pool) specify different database names or table prefixes. PDO drivers registered through `Connection::resolverFor` participate in early release when those values agree.

<a name="configuring-database-session-state"></a>
### Configuring Database Session State

PDO database connections may stay open and be reused across requests and jobs. If your application uses a PDO session setting that can change between requests or jobs, you may use a session configurator to keep it up to date. Native and HTTP database drivers should configure their own client sessions through their connection implementation.

Session configurators implement the `SessionConfigurator` contract. The following example keeps PostgreSQL's `application_name` setting up to date:

```php
<?php

declare(strict_types=1);

namespace App\Database;

use Hypervel\Database\PdoConnection;
use Hypervel\Database\SessionConfigurator;
use PDO;

final class ApplicationNameConfigurator implements SessionConfigurator
{
    public function __construct(
        private readonly string $applicationName,
    ) {
    }

    public function state(PdoConnection $connection): ?string
    {
        return $connection->getDriverName() === 'pgsql'
            ? $this->applicationName
            : null;
    }

    public function apply(PDO $pdo, string $state, PdoConnection $connection): void
    {
        $statement = $pdo->prepare(
            "select set_config('application_name', ?, false)"
        );
        $statement->execute([$state]);
        $statement->closeCursor();
    }
}
```

You should register the configurator in the `boot` method of a service provider:

```php
use App\Database\ApplicationNameConfigurator;
use Hypervel\Database\PdoConnection;

PdoConnection::configureSessionUsing(
    new ApplicationNameConfigurator($this->app->make('config')->string('app.name'))
);
```

Registered configurators remain active for the lifetime of the worker and may be shared by several coroutines, so you should register them only during application boot. If a setting depends on the current request or job, read that context inside the `state` method. Do not store request or job data on the configurator itself. If you register more than one configurator, Hypervel runs them in registration order.

The `state` method returns a string that represents the settings the configurator wants to apply. The string should change whenever any setting managed by the configurator changes. Hypervel uses this string to determine whether the database connection needs to be updated. This method is called whenever Hypervel retrieves a PDO, so it should be fast and must not query the database or another service. If building the string takes work, compute it once when the request or job context is set instead of rebuilding it on every call.

An empty string is a valid state. Return `null` only when the configurator will never manage that database connection. Do not return `null` to represent missing request or job context when that context is required for security. Instead, return a real state that prevents the connection from receiving unintended access.

The `apply` method receives the PDO that needs to be configured. Use this PDO directly and bind any dynamic values as parameters. Do not call `getPdo`, `getReadPdo`, or run queries through the database connection from `apply`. Hypervel detects this and throws an exception.

The `apply` method must apply all the settings represented by the state string to the database session. When using PostgreSQL, use session-level `SET` or `set_config(..., false)`. Do not use `SET LOCAL` or `set_config(..., true)`, since those settings last only for the current transaction.

Hypervel tracks the applied state separately for the read and write PDOs. It applies the settings when a PDO is first used, when the state changes, after a reconnect, and after a rollback that may have undone a setting. Returning a connection to the pool or committing a transaction does not cause unchanged settings to be applied again. If configuration fails, Hypervel will not run the application query, and a pooled connection will not be returned as healthy.

When the state has not changed, Hypervel runs no configuration SQL. The `state` method is still called, so it should remain quick. If you do not register a configurator, Hypervel stores no session state and runs no configuration SQL.

The `getPdo` and `getReadPdo` methods configure the PDO before returning it. The `getRawPdo` and `getRawReadPdo` methods do not. Hypervel also cannot detect changes made through a PDO that your application kept from an earlier call. Do not manually change a setting that is owned by a configurator through one of these paths.

> [!NOTE]
> SQL executed by `apply` uses PDO directly and does not appear in Hypervel's query log or trigger query events. When a query triggers configuration, the setup time is included in that query's duration.

> [!WARNING]
> If a setting must persist across queries and your application connects through a database proxy or connection pooler, use a mode that keeps the same database session. For example, PgBouncer must use session pooling. Transaction and statement pooling may send consecutive queries to different database sessions, so the setting may be missing from the next query. Hypervel cannot detect the pooler's mode for you. Direct database connections are not affected.

<a name="extending-database-connections"></a>
### Extending Database Connections

Hypervel provides separate extension points for PDO drivers and drivers that use another transport.

If your driver uses PDO, register a connection resolver during application boot. The resolver receives the PDO connection or a closure that opens it, the database name, table prefix, and normalized configuration. It should return a `PdoConnection` instance:

```php
use App\Database\TenantAwareMySqlConnection;
use Closure;
use Hypervel\Database\Connection;
use Hypervel\Database\PdoConnection;
use PDO;

Connection::resolverFor('mysql', function (
    PDO|Closure $pdo,
    string $database,
    string $prefix,
    array $config,
): PdoConnection {
    return new TenantAwareMySqlConnection(
        $pdo, $database, $prefix, $config
    );
});
```

For a custom PDO driver name, also bind `db.connector.{driver}` in your service provider. The connector must implement `Hypervel\Database\Connectors\ConnectorInterface`; its `connect` method receives the configuration and returns a PDO instance. Existing driver names use Hypervel's built-in connectors unless you replace their binding.

If your driver uses an HTTP client, native extension, or another non-PDO transport, extend the driver-neutral `Connection` class and register it during application boot using the `DB::extend` method:

```php
use App\Database\ClickHouseConnection;
use Hypervel\Database\Connection;
use Hypervel\Support\Facades\DB;

DB::extend('clickhouse', function (array $config, ?string $name): Connection {
    return new ClickHouseConnection(
        database: $config['database'] ?? '',
        tablePrefix: $config['prefix'],
        config: $config,
    );
});
```

The extension name may be a driver name or a configured connection name. A connection-specific extension takes precedence over a driver extension. The resolver receives the complete connection configuration with its base URL parsed and any `read` and `write` records retained. The driver owns endpoint selection and parsing of role-specific URLs. Pooled connections also include the normalized `connect_timeout` value, allowing the driver to apply the pool's connection deadline to its client.

Custom connections implement their own query execution, transactions, escaping, health check, reconnection, and cleanup behavior. They must also return their driver key, such as `clickhouse`, from the protected `getDefaultDriverName` method. Hypervel uses this value when the connection has no configured driver name; an explicitly configured driver name still takes precedence.

Hypervel's database pool calls these connection methods without assuming PDO, so a native or HTTP driver does not need to create a fake PDO instance.

Drivers with separate read and write resources may call the protected `resolveReadWriteType` method before selecting a resource. It returns `read` or `write`, honoring active transactions, forced write routing, and sticky reads. Pass `false` for a write operation. The method also records the selected role for query events and exceptions. Resource lookup remains the driver's responsibility; if a read falls back to the write resource, record that fallback in `latestReadWriteTypeRetrieved`.

An explicit `::read` connection with a configured read side carries `read_write_type = 'read'`. The driver must use that side for every operation, including statements and forced-write reads, just as Hypervel's PDO drivers do. Without a read side, use the connection's ordinary fallback behavior; direct resolution may still supply the read marker. For `::write`, use `resolveReadWriteType` to select the writer. The resolver enforces this role independently of the connection's diagnostic name.

Use the protected `run` method when your execution callback returns a completed response. If execution continues while rows are consumed, use `runStreaming` instead. It accepts the same query, bindings, and callback arguments, with the callback returning an iterable. Hooks and execution begin when iteration starts, and success is logged only after normal exhaustion. The recorded duration includes consumer work between yields, which also counts toward cumulative query-duration thresholds. Iteration failures follow the normal query-exception and `QueryFailed` paths; cancellation passes through unchanged. The callback remains responsible for closing its resources in a `finally` block when iteration ends or is abandoned.

If an active stream is explicitly closed, its next advancement must throw `Hypervel\Database\StreamClosedException` instead of ending as though the query completed. `runStreaming` passes this exception through unchanged, without incrementing the connection's error count, logging a successful query, or dispatching query events. Resource cleanup still belongs in the driver's `finally` block.

`runStreaming` calls the existing lost-connection retry hook only before the first value has been yielded. Drivers must also reject retries when their operation cannot be replayed safely, including when a progress callback has already exposed part of the response. The streaming boundary restores the outer operation's role when a consumer resumes it after running another query. Existing PDO cursors retain their execute-time event boundary.

Both execution methods construct database errors through the protected `newQueryException` method. Drivers whose parameter types need custom error formatting may override this method to return a `QueryException` subclass. Preserve the original query, bindings, and cause; exceptions that are not database failures may be rethrown unchanged. The base implementation continues to prepare bindings and enrich unique-constraint errors with the reported index or columns.

When a query has to re-establish a missing or lost connection first, a failure to reconnect is reported through `newQueryException` only if the protected `isDriverError` method recognizes it as your driver's exception. Override that method so connection failures reach callers as query exceptions, just like failures from the query itself. Other reconnect failures are thrown unchanged.

Custom drivers used with database cache locks must identify unique-constraint violations through `isUniqueConstraintError` so lock contention can be handled without hiding other database failures.

Query builders with statement-level options may override the protected `Query\Builder::prepareQueryForEmbedding` method to reject options that belong on the outer statement. It runs when attaching a subquery, scalar or exists predicate, or union member. Call the parent first, validate the returned query, and return it so callback preparation and the built-in rejection of embedded timeouts are preserved.

Custom query execution methods should run `applyBeforeQueryCallbacks()`, then call the protected `prepareForSelect()` method and use the returned builder for both SQL and bindings. It preserves the caller's query while preparing pagination around bounded union members. Drivers with additional row-selection clauses can override `requiresKeysetIsolation()` and `isolateKeysetSelect()` to retain those clauses inside the selected page and request options outside it. When those clauses depend on ordering, call `restoreKeysetOrdering()` on the inner query to preserve which rows they select. `getRawBindings()` describes the caller's clauses; `getBindings()` returns parameters in the order required by the prepared SQL.

Custom Eloquent builders may override `ensureCanCreateOrFirst(): void` to reject helpers that depend on unique-constraint recovery. Call `parent::ensureCanCreateOrFirst()` before allowing an operation so it rejects a read-only connection. Both `firstOrCreate` and `createOrFirst` check before reading or writing, including their relationship forms. Related helpers such as `updateOrCreate` can trigger multiple checks, so keep overrides side-effect-free. Relationships use the related model's builder.

The migration repository delegates its table definition to `Schema\Builder::createMigrationRepositoryTable`. A driver may override this method when it needs a different physical schema, while retaining the standard repository and migration commands. Its table must support storing migration names and integer batch numbers; the default definition also includes an auto-incrementing `id`. Repository reads may return batch numbers as integers or numeric strings, depending on the driver, and do not require an `id` column.

Schema builders may override the protected `selectMetadata(string $query): array` method to customize metadata execution without copying the public inspection methods. The default reads from the write connection, so schema checks observe the same database that migrations modify. It covers schema, table, view, type, column, index, and foreign-key list reads, including built-in builder overrides, SQLite's stored table definitions, and the checks derived from them. Session-state reads and capability probes retain their own execution paths. Return the raw rows expected by the driver's processor. For schema writes, the protected `executeStatements(array $statements): void` method executes compiled statements in order and throws if a statement returns false.

The native `DatabaseTruncation` testing trait delegates to `Schema\Builder::truncateTables` after applying its table filters. It passes the complete list of selected schema-qualified names with the connection's table prefix temporarily disabled. The default implementation checks for rows on the write connection and truncates non-empty tables through the query builder, so replica lag cannot skip cleanup. Drivers with engine-specific reset behavior may override this bulk method while keeping `getTables` accurate and using the native testing traits. If a selected table cannot be safely reset, throw an exception instead of silently leaving test data behind.

Custom `processColumns()` implementations must include [`default` and `default_literal`](#inspecting-your-databases) in each column. Return each as a string or `null`. Only supply a literal when binding it to the column reproduces the database default.

When overriding schema metadata queries, keep the grammar and processor formats together. MySQL, MariaDB and PostgreSQL return one row per index key, ordered by index name and key position. Each row contains `name`, `column_name` (null for an expression), `type` and `unique`; PostgreSQL also supplies `primary` and `partial`. Foreign-key queries return one row per column pair, ordered by constraint name and position, with `name`, `column_name`, `foreign_schema`, `foreign_table`, `foreign_column_name`, `on_update` and `on_delete`. PostgreSQL action values are native catalog codes; MySQL and MariaDB use action names. These formats preserve identifiers containing commas and avoid MySQL's aggregation length limit.

SQLite column rows supply `auto_increment` from native rowid-alias metadata. Index rows retain their schema-rebuild metadata and add comma-separated hexadecimal `key_columns`, using `-` for expression positions. Foreign-key rows contain hexadecimal `columns` and `foreign_columns` lists, with a null target list when any implicit target cannot be resolved. They also retain an internal `implicit` flag so table rebuilds preserve references with omitted target columns. The processors decode these values into the public metadata arrays; the internal flag is excluded from public output.

To add column modifiers, a `Schema\Blueprint` subclass may override the protected `newColumnDefinition(array $attributes)` method and return its own `ColumnDefinition` subclass. Declare `@extends Blueprint<YourColumnDefinition>` on the Blueprint subclass so static analysis recognizes the custom return type from inherited helpers such as `string`, `unsignedBigInteger`, and `timestamps`. Foreign-ID helpers retain their specialized definition and constraint methods. Column-list accessors continue to return base definitions because a Blueprint may contain several definition types.

Custom query builders may declare their binding-slot names through the third `Query\Builder` template argument, after the result key and row types. Initialize the additional keys in the builder's `bindings` array; the existing binding methods validate those keys at runtime. The `newQuery`, `forNestedWhere`, and protected `cloneForPaginationCount` methods return `static`, retaining the concrete builder and its binding types. Overrides must preserve that return contract. The protected `forSubQuery` method returns a base query builder because a join's subquery belongs to its parent query, not the join itself.

<a name="detecting-database-failures"></a>
#### Detecting Database Failures

The default lost-connection and concurrency detectors recognize PDO failures. The lost-connection detector also recognizes the framework's `LostConnectionException` and native mysqlnd protocol warnings, which can occur even in exception mode. An application or HTTP exception does not become a database failure merely because its message contains database error text.

You may recognize additional lost connections by registering a callback with `LostConnectionDetector::detectUsing` in a service provider's `boot` method. Returning `true` identifies a lost connection; returning `false` lets the default checks run. For example, a custom driver may report lost sessions using a `ConnectionLostException`:

```php
use Hypervel\Database\LostConnectionDetector;
use Hypervel\Database\QueryException;
use Throwable;
use Vendor\Database\ConnectionLostException;

LostConnectionDetector::detectUsing(function (Throwable $e): bool {
    while ($e instanceof QueryException && $e->getPrevious() !== null) {
        $e = $e->getPrevious();
    }

    return $e instanceof ConnectionLostException;
});
```

Replace the example vendor exception with your driver's exception type. The callback receives the exception supplied by the caller, which may be a `QueryException`. Unwrap it before matching a driver's exception or message: the SQL and bindings in the query wrapper are not evidence of a database failure. The callback is shared by all instances of the default detector for the worker's lifetime; pass `null` to remove it.

To replace the detection policy, bind your own implementation of `Hypervel\Contracts\Database\LostConnectionDetector` in a service provider's `register` method. Extend the default detector and call its parent method to retain its callback and built-in checks:

```php
$this->app->singleton(
    \Hypervel\Contracts\Database\LostConnectionDetector::class,
    \App\Database\LostConnectionDetector::class,
);
```

Use the binding approach with `Hypervel\Contracts\Database\ConcurrencyErrorDetector` and the default `Hypervel\Database\ConcurrencyErrorDetector` for retryable concurrency failures. Custom detectors should also unwrap query exceptions before matching driver failures.

A connection's protected recovery methods can customize its own behavior, but shared consumers such as queue workers and cache locks use the bound detectors. Queue workers only consult the detector for database exceptions and their causes, not every exception thrown by a job.

<a name="early-release-for-custom-drivers"></a>
#### Early Release for Custom Drivers

By default, a connection registered through `DB::extend` keeps its pool slot until the execution that resolved it ends. To let [early release](#releasing-and-pinning-connections) return the slot between operations, implement the `Hypervel\Database\LeasableConnection` interface. When the pool's selectable endpoint records agree on driver, database and table prefix, the pool keeps the connection your extension creates as the physical connection and gives each caller its own logical connection, created by the `newLeasedConnection` method.

The logical connection holds the caller's state, such as its grammar, listeners, query log and table prefix, but none of the physical connection's resources. Instead, it calls the given closure whenever an operation needs them. The closure returns the physical connection currently held for the caller, borrowing one from the pool after an early release:

```php
use Closure;
use Hypervel\Database\Connection;
use Hypervel\Database\LeasableConnection;

class ClickHouseConnection extends Connection implements LeasableConnection
{
    protected ?Closure $physical = null;

    public function newLeasedConnection(Closure $physical): static
    {
        $connection = new static(
            database: $this->database,
            tablePrefix: $this->tablePrefix,
            config: $this->config,
        );

        $connection->physical = $physical;

        return $connection;
    }

    protected function client(): Client
    {
        $owner = $this->physical === null ? $this : ($this->physical)();

        return $owner->client ??= $owner->connectClient();
    }
}
```

Queries executed through `run` and `runStreaming` keep their physical connection until they finish. Wrap any other operation that relies on the same physical connection across a wait, such as a control request or a server-side session, in `withPinnedSession`. Calling `disconnect` on the logical connection closes the physical connection it currently holds, and the next operation borrows a replacement. When the execution that owns a logical connection ends, its `resetForPool` method runs before the physical connection returns to the pool, so stop any work that is still using it there.

The pool retains modified sessions when the standard host, port and write settings can select different servers. If your driver's routing or session state requires additional retention, override `hasPinnedSession` and include the parent's result in your check.

<a name="static-analysis"></a>
### Static Analysis

The `hypervel/phpstan` extension understands local scopes, soft deleting query methods such as `withTrashed` and `restore`, custom Eloquent builders, and query methods forwarded through Eloquent models, builders, and relationships. See the [static analysis documentation](/docs/{{version}}/static-analysis) to enable it in your application.

<a name="running-queries"></a>
## Running SQL Queries

Once you have configured your database connection, you may run queries using the `DB` facade. The `DB` facade provides methods for each type of query: `select`, `update`, `insert`, `delete`, and `statement`.

<a name="running-a-select-query"></a>
#### Running a Select Query

To run a basic SELECT query, you may use the `select` method on the `DB` facade:

```php
<?php

namespace App\Http\Controllers;

use Hypervel\Support\Facades\DB;
use Hypervel\View\View;

class UserController extends Controller
{
    /**
     * Show a list of all of the application's users.
     */
    public function index(): View
    {
        $users = DB::select('select * from users where active = ?', [1]);

        return view('user.index', ['users' => $users]);
    }
}
```

The first argument passed to the `select` method is the SQL query, while the second argument is any parameter bindings that need to be bound to the query. Typically, these are the values of the `where` clause constraints. Parameter binding provides protection against SQL injection.

The `select` method will always return an `array` of results. Each result within the array will be a PHP `stdClass` object representing a record from the database:

```php
use Hypervel\Support\Facades\DB;

$users = DB::select('select * from users');

foreach ($users as $user) {
    echo $user->name;
}
```

<a name="selecting-scalar-values"></a>
#### Selecting Scalar Values

Sometimes your database query may result in a single, scalar value. Instead of being required to retrieve the query's scalar result from a record object, Hypervel allows you to retrieve this value directly using the `scalar` method:

```php
$burgers = DB::scalar(
    "select count(case when food = 'burger' then 1 end) as burgers from menu"
);
```

<a name="selecting-multiple-result-sets"></a>
#### Selecting Multiple Result Sets

If your application calls stored procedures that return multiple result sets, you may use the `selectResultSets` method to retrieve all of the result sets returned by the stored procedure:

```php
[$options, $notifications] = DB::selectResultSets(
    "CALL get_user_options_and_notifications(?)", [$request->user()->id]
);
```

<a name="using-named-bindings"></a>
#### Using Named Bindings

Instead of using `?` to represent your parameter bindings, you may execute a query using named bindings:

```php
$results = DB::select('select * from users where id = :id', ['id' => 1]);
```

<a name="binding-floating-point-values"></a>
#### Binding Floating-Point Values

PDO connections preserve finite floating-point values when converting them to query parameters, regardless of PHP's `precision` and `serialize_precision` settings. For example, `1.234567890123456` retains its digits instead of being rounded to PHP's display precision. SQL escaping uses the same conversion.

Floating-point arithmetic remains approximate: `0.1 + 0.2` is sent as `0.30000000000000004`. Use decimal strings for exact decimal values, and round computed values explicitly when your application requires a fixed number of decimal places, including before equality comparisons. Eloquent's `decimal:2` cast rounds attributes when reading them; it does not round outgoing bindings.

<a name="binding-binary-values"></a>
#### Binding Binary Values

Wrap binary data in `BinaryParameter` when using the query builder. PostgreSQL rejects text bindings containing a NUL byte with `QueryException`.

```php
use Hypervel\Database\BinaryParameter;
use Hypervel\Support\Facades\DB;

$uuid = new BinaryParameter($uuidBytes);

$user = DB::table('users')->where('uuid', $uuid)->first();

DB::table('users')
    ->where('id', $userId)
    ->update(['uuid' => $uuid]);

DB::table('users')->upsert(
    [['uuid' => $uuid, 'name' => 'John']],
    uniqueBy: ['uuid'],
    update: ['name'],
);
```

Models with binary primary keys also accept the wrapper in Eloquent's `find`, `whereKey`, and `whereKeyNot` methods:

```php
use App\Models\Device;
use Hypervel\Database\BinaryParameter;

$device = Device::query()->find(new BinaryParameter($uuidBytes));
```

The wrapper only expresses binding intent. It does not encode or validate the value, and ordinary text strings should not be wrapped.

When using `chunkById` or `lazyById` with binary strings returned by the query builder, use an `afterQuery` callback to provide a binary cursor. Pass its name as the cursor alias so the original column remains unchanged:

```php
use Hypervel\Database\BinaryParameter;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\DB;

DB::table('files')->afterQuery(function (Collection $rows) {
    foreach ($rows as $row) {
        $row->cursor = is_resource($row->hash)
            ? BinaryParameter::fromStream($row->hash)
            : new BinaryParameter($row->hash);
    }
})->chunkById(100, function (Collection $files) {
    // Process the files...
}, 'hash', 'cursor');
```

Hypervel cannot distinguish an unwrapped binary string from text. Eloquent attributes using the `AsBinary` cast and binary streams returned by PostgreSQL are handled automatically.

<a name="running-an-insert-statement"></a>
#### Running an Insert Statement

To execute an `insert` statement, you may use the `insert` method on the `DB` facade. Like `select`, this method accepts the SQL query as its first argument and bindings as its second argument:

```php
use Hypervel\Support\Facades\DB;

DB::insert('insert into users (id, name) values (?, ?)', [1, 'Marc']);
```

<a name="running-an-update-statement"></a>
#### Running an Update Statement

The `update` method should be used to update existing records in the database. The number of rows affected by the statement is returned by the method:

```php
use Hypervel\Support\Facades\DB;

$affected = DB::update(
    'update users set votes = 100 where name = ?',
    ['Anita']
);
```

<a name="running-a-delete-statement"></a>
#### Running a Delete Statement

The `delete` method should be used to delete records from the database. Like `update`, the number of rows affected will be returned by the method:

```php
use Hypervel\Support\Facades\DB;

$deleted = DB::delete('delete from users');
```

<a name="running-a-general-statement"></a>
#### Running a General Statement

Some database statements do not return any value. For these types of operations, you may use the `statement` method on the `DB` facade:

```php
DB::statement('drop table users');
```

<a name="running-an-unprepared-statement"></a>
#### Running an Unprepared Statement

Sometimes you may want to execute an SQL statement without binding any values. You may use the `DB` facade's `unprepared` method to accomplish this:

```php
DB::unprepared("update users set votes = 100 where name = 'Jane'");
```

> [!WARNING]
> Since unprepared statements do not bind parameters, they may be vulnerable to SQL injection. You should never allow user controlled values within an unprepared statement.

MySQL and MariaDB connections accept one statement per call. To run several statements from a single string, enable PDO's multi-statement option in the connection's `options` array:

```php
'options' => [
    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => true,
],
```

<a name="implicit-commits-in-transactions"></a>
#### Implicit Commits

When using the `DB` facade's `statement` and `unprepared` methods within transactions you must be careful to avoid statements that cause [implicit commits](https://dev.mysql.com/doc/refman/8.0/en/implicit-commit.html). These statements will cause the database engine to indirectly commit the entire transaction, leaving Hypervel unaware of the database's transaction level. An example of such a statement is creating a database table:

```php
DB::unprepared('create table a (col varchar(1) null)');
```

Please refer to the MySQL manual for [a list of all statements](https://dev.mysql.com/doc/refman/8.0/en/implicit-commit.html) that trigger implicit commits.

<a name="using-multiple-database-connections"></a>
### Using Multiple Database Connections

`DB::usingConnection('reports', $callback)` changes the default for queries in the current coroutine while the callback runs. Hypervel restores the previous default even if the callback throws. Database cache and rate limiter stores keep their configured connections.

To use a connection in a service, inject `Hypervel\Database\ConnectionResolverInterface` and call `$this->resolver->connection()` when you run the query. The default connection can change during a request. The container does not inject `Connection` or `ConnectionInterface` automatically, since a shared service would keep the first caller's connection.

If your application defines multiple connections in your `config/database.php` configuration file, you may access each connection via the `connection` method provided by the `DB` facade. The connection name passed to the `connection` method should correspond to one of the connections listed in your `config/database.php` configuration file:

```php
use Hypervel\Support\Facades\DB;

$users = DB::connection('sqlite')->select(/* ... */);
```

Hypervel applications should define database connections in the configuration file before the worker boots. Runtime connection configuration is not supported because database pools are worker-level resources and configuration mutation would affect concurrent coroutines in the same worker.

Hypervel's built-in MariaDB, MySQL, PostgreSQL, and SQLite connections extend `PdoConnection`. You may access their underlying PDO instance using the `getPdo` method. Hypervel applies any registered session configuration before returning the PDO:

```php
use Hypervel\Database\PdoConnection;

$connection = DB::connection();

if ($connection instanceof PdoConnection) {
    $pdo = $connection->getPdo();
}
```

The driver-neutral `Connection` class does not expose PDO methods because native and HTTP drivers do not have a PDO instance. Code that requires direct PDO access should accept or narrow to `PdoConnection` instead of a generic connection.

If you are building a low-level PDO extension, you may use `getRawPdo` to access the connection parameter without resolving or configuring it. This value may be a PDO, a lazy connection closure, or `null`. Applications should use `getPdo` or Hypervel's query APIs instead.

<a name="running-analytical-queries-on-vitess"></a>
### Running Analytical Queries on Vitess

When using a Vitess database, such as PlanetScale, you may use the `olap` method to execute analytical queries using the OLAP workload:

```php
use Hypervel\Support\Facades\DB;

$totals = DB::connection('mysql')->olap(fn ($connection) => $connection->table('orders')
    ->selectRaw('customer_id, sum(total) as total')
    ->groupBy('customer_id')
    ->get()
);
```

Hypervel sets the workload on both the read and write connections, then resets it to OLTP when the callback finishes, even if an exception is thrown. The `olap` method returns the callback's result. On MySQL connections that are not using Vitess, the callback is executed without changing the workload.

The connection remains [pinned](#releasing-and-pinning-connections) until the callback finishes, including while waiting for external services. Complete any lazy queries inside the callback. Nested `olap` calls share the outer scope, and a recovered connection receives the OLAP workload before queries resume.

You may determine whether a MySQL connection is using Vitess via the `isVitess` method:

```php
$isVitess = DB::connection('mysql')->isVitess();
```

<a name="listening-for-query-events"></a>
### Listening for Query Events

If you would like to specify a closure that is invoked for each SQL query executed by your application, you may use the `DB` facade's `listen` method. This method can be useful for logging queries or debugging. You may register your query listener closure in the `boot` method of a [service provider](/docs/{{version}}/providers):

```php
<?php

namespace App\Providers;

use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // ...
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DB::listen(function (QueryExecuted $query) {
            // $query->sql;
            // $query->bindings;
            // $query->time;
            // $query->toRawSql();
        });
    }
}
```

<a name="monitoring-cumulative-query-time"></a>
### Monitoring Cumulative Query Time

A common performance bottleneck of modern web applications is the amount of time they spend querying databases. Thankfully, Hypervel can invoke a closure or callback of your choice when it spends too much time querying the database during a single request. To get started, provide a query time threshold (in milliseconds) and closure to the `whenQueryingForLongerThan` method. You may invoke this method in the `boot` method of a [service provider](/docs/{{version}}/providers):

```php
<?php

namespace App\Providers;

use Hypervel\Database\Connection;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\ServiceProvider;
use Hypervel\Database\Events\QueryExecuted;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // ...
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DB::whenQueryingForLongerThan(500, function (Connection $connection, QueryExecuted $event) {
            // Notify development team...
        });
    }
}
```

Callbacks registered through the `DB` facade apply to every request the worker handles, so the facade's `whenQueryingForLongerThan` method may only be called while your application boots. To monitor only the current request, register the callback on the connection instead:

```php
DB::connection()->whenQueryingForLongerThan(500, function (Connection $connection, QueryExecuted $event) {
    // ...
});
```

<a name="monitoring-long-running-transactions"></a>
### Monitoring Long-Running Transactions

Long-running transactions hold their locks until they finish, which can slow down other requests. You may provide a duration threshold (in milliseconds) and closure to the `whenTransactionRunsLongerThan` method to be notified when a transaction takes too long. Only the outermost transaction is timed. The closure receives the connection, the `TransactionCommitted` or `TransactionRolledBack` event, and the transaction's duration in milliseconds:

```php
use Hypervel\Database\Connection;
use Hypervel\Database\Events\TransactionCommitted;
use Hypervel\Database\Events\TransactionRolledBack;
use Hypervel\Support\Facades\DB;

/**
 * Bootstrap any application services.
 */
public function boot(): void
{
    DB::whenTransactionRunsLongerThan(1000, function (Connection $connection, TransactionCommitted|TransactionRolledBack $event, float $duration) {
        // Notify development team...
    });
}
```

Like query time monitoring, the facade's `whenTransactionRunsLongerThan` method may only be called while your application boots. To monitor transactions during the current request only, call the method on the connection instead. Callbacks registered on a connection are invoked directly rather than through event listeners, so they still run when transaction events are faked or the connection has no event dispatcher:

```php
DB::connection()->whenTransactionRunsLongerThan(1000, function (Connection $connection, TransactionCommitted|TransactionRolledBack $event, float $duration) {
    // ...
});
```

<a name="database-transactions"></a>
## Database Transactions

Wrap only the writes that must commit together. A transaction around a middleware call to `$next` can commit partial writes when the router converts an exception to an error response.

You may use the `transaction` method provided by the `DB` facade to run a set of operations within a database transaction. If an exception is thrown within the transaction closure, the transaction will automatically be rolled back and the exception is re-thrown. If the closure executes successfully, the transaction will automatically be committed. You don't need to worry about manually rolling back or committing while using the `transaction` method:

```php
use Hypervel\Support\Facades\DB;

DB::transaction(function () {
    DB::update('update users set votes = 1');

    DB::delete('delete from posts');
});
```

The `transaction` method commits or rolls back the transaction it starts, so don't call `commit` or `rollBack` for that transaction inside the closure. If you do, an exception is thrown when the closure returns. You may nest `transaction` calls, or pair your own `beginTransaction` with `commit` or `rollBack` inside the closure. If a nested failure ends the outer transaction, such as a MySQL deadlock, the outer `transaction` call throws even when the closure catches the nested exception.

<a name="handling-concurrency-errors"></a>
#### Handling Concurrency Errors

The `transaction` method accepts an optional second argument which defines the number of times a transaction should be attempted. After a complete rollback, Hypervel retries detected deadlocks, serialization failures, and database lock errors. Unique constraint violations are not retried. Once the configured attempts have been exhausted, the exception will be thrown:

```php
use Hypervel\Support\Facades\DB;

DB::transaction(function () {
    DB::update('update users set votes = 1');

    DB::delete('delete from posts');
}, attempts: 5);
```

PostgreSQL and MariaDB report both an expired lock timeout and a `NOWAIT` lock failure as the same retryable error. Therefore, when a transaction allows multiple attempts, Hypervel may retry either condition on those databases. MySQL reports `NOWAIT` failures separately, and Hypervel does not retry them. Use a single attempt when a `NOWAIT` query must fail immediately without retrying.

<a name="manually-using-transactions"></a>
#### Manually Using Transactions

If you would like to begin a transaction manually and have complete control over rollbacks and commits, you may use the `beginTransaction` method provided by the `DB` facade:

```php
use Hypervel\Support\Facades\DB;

DB::beginTransaction();
```

You can rollback the transaction via the `rollBack` method:

```php
DB::rollBack();
```

Lastly, you can commit a transaction via the `commit` method:

```php
DB::commit();
```

> [!NOTE]
> The `DB` facade's transaction methods control the transactions for both the [query builder](/docs/{{version}}/queries) and [Eloquent ORM](/docs/{{version}}/eloquent).

<a name="connecting-to-the-database-cli"></a>
## Connecting to the Database CLI

If you would like to connect to your database's CLI, you may use the `db` Artisan command:

```shell
php artisan db
```

If needed, you may specify a database connection name to connect to a database connection that is not the default connection:

```shell
php artisan db mysql
```

If the connection defines `read` or `write`, specify exactly one of `--read` or `--write`, even for a custom driver. The base host may be different from both. To connect to the reader, run the following command.

```shell
php artisan db mysql --read
```

Hypervel validates both lists of endpoints and uses the first record and first host for the selected role. The record's URL overrides matching settings but cannot change the connection's declared driver. On a connection without a split, the command uses the first host. You can omit the role or select either one, but you cannot pass both flags.

The built-in clients and schema tools use PostgreSQL's `connect_via_database` and `connect_via_port` when set. They pass `sslmode`, `sslcert`, `sslkey` and `sslrootcert` to the client. Supply nonblank strings for the database override and TLS settings or omit them. Use a direct migration connection when the pooler does not support schema operations.

For MySQL and MariaDB, the command passes the password through `MYSQL_PWD`, so a password in a client option file such as `~/.my.cnf` takes precedence. When the connection requests TLS and the executable is `mysql`, Hypervel checks its version because it may be a MariaDB client with different TLS flags. With the MariaDB client, enable certificate verification and configure a trusted CA. Without explicit TLS settings, the client keeps its defaults.

<a name="custom-database-clients"></a>
### Custom Database Clients

Custom database drivers may support the `db` command by registering a resolver with `DatabaseCliManager` in a service provider's `boot` method. The resolver returns the executable, argument list, and optional environment variables for the client:

```php
use Hypervel\Database\DatabaseCliConfiguration;
use Hypervel\Database\DatabaseCliManager;
use SensitiveParameter;

/**
 * Bootstrap any application services.
 */
public function boot(DatabaseCliManager $clients): void
{
    $clients->extend('analytics', function (#[SensitiveParameter] array $connection): DatabaseCliConfiguration {
        return new DatabaseCliConfiguration(
            command: 'analytics-client',
            arguments: [$connection['database']],
            environment: ['ANALYTICS_HOST' => $connection['host']],
        );
    });
}
```

The resolver receives the connection configuration after URL parsing, read/write selection, and host-list selection. It is called once per command invocation and does not need to open a database connection. Validate any requirements specific to your client in the resolver; a client that uses a local file or socket does not need a host.

Pass arguments as separate list entries, not a shell command string. Use the environment map for credentials when the client supports it. Both arguments and environment variables default to empty arrays.

Use `DatabaseCliManager::extend()` during boot to replace the complete client configuration for a built-in driver. Resolvers remain registered for the worker lifetime.

<a name="inspecting-your-databases"></a>
## Inspecting Your Databases

Using the `db:show` and `db:table` Artisan commands, you can get valuable insight into your database and its associated tables. To see an overview of your database, including its size, type, number of open connections, and a summary of its tables, you may use the `db:show` command:

```shell
php artisan db:show
```

You may specify which database connection should be inspected by providing the database connection name to the command via the `--database` option:

```shell
php artisan db:show --database=pgsql
```

The command reports the connection it actually selected, so a name such as `pgsql::read` shows the read endpoint. Of the connection's settings it shows only the database, host, port and username. URLs, passwords and driver options are never printed, in text or JSON.

If you would like to include table row counts and database view details within the output of the command, you may provide the `--counts` and `--views` options, respectively. On large databases, retrieving row counts and view details can be slow:

```shell
php artisan db:show --counts --views
```

Use `db:show --json` for structured output and `--types` to include user-defined database types. The command reports the selected connection, including its role, and displays the database, host, port and username. It omits connection URLs, passwords and driver options. Omit `--database` to inspect the current default. Supplying it without a name is an error.

In addition, you may use the following `Schema` methods to inspect your database:

```php
use Hypervel\Support\Facades\Schema;

$tables = Schema::getTables();
$views = Schema::getViews();
$types = Schema::getTypes();
$columns = Schema::getColumns('users');
$indexes = Schema::getIndexes('users');
$foreignKeys = Schema::getForeignKeys('users');
```

Each index includes `columns`, containing its complete list of plain column names, and `key_columns`, preserving every key position with null for an expression. For an index on `(tenant_id, lower(email))`, `columns` is empty and `key_columns` is `['tenant_id', null]`. PostgreSQL `INCLUDE` columns are payloads and appear in neither list. The `partial` flag identifies indexes that cover only rows matching a predicate. Check it before treating a unique index as a guarantee for every row.

Each column includes `default`, the database's own text for the default or `null`. When `default_literal` is a string, binding it to the column stores the same value as letting the database supply the default. For example, a string column that defaults to the text `CURRENT_TIMESTAMP` reports `'CURRENT_TIMESTAMP'`, while a timestamp column that uses the current time reports `null`.

A `null` literal can also mean the column has no default or the database cannot reliably describe the value. For example, MySQL and MariaDB can round a `FLOAT` default or replace a character with `?` in the schema information. ClickHouse always reports `null` for `default_literal`.

To inspect a single column, use the `getColumn` method. An exact column name takes precedence over a case-insensitive match, and an empty array is returned if the column does not exist:

```php
$column = Schema::getColumn('users', 'email');
```

If you would like to inspect a database connection that is not your application's default connection, you may use the `connection` method:

```php
$columns = Schema::connection('sqlite')->getColumns('users');
```

<a name="table-overview"></a>
#### Table Overview

If you would like to get an overview of an individual table within your database, you may execute the `db:table` Artisan command. This command provides a general overview of a database table, including its columns, types, attributes, keys, and indexes:

```shell
php artisan db:table users
```

If you do not provide a table name, Hypervel will prompt you to select a table to inspect. You may also specify a database connection using the `--database` option or return JSON output using the `--json` option:

```shell
php artisan db:table users --database=pgsql --json
```

<a name="monitoring-your-databases"></a>
## Monitoring Your Databases

Using the `db:monitor` Artisan command, you can instruct Hypervel to dispatch a `Hypervel\Database\Events\DatabaseBusy` event if your database is managing at least a specified number of open connections.

To get started, you should schedule the `db:monitor` command to [run every minute](/docs/{{version}}/scheduling). The command accepts the names of the database connection configurations that you wish to monitor as well as the maximum number of open connections that should be tolerated before dispatching an event:

```shell
php artisan db:monitor --databases=mysql,pgsql --max=100
```

Scheduling this command alone is not enough to trigger a notification alerting you of the number of open connections. Without `--databases` the command checks the default connection, and without `--max` it only reports the counts. `--max` must be a whole number, and a blank name in the list fails the command before any database is read. When the command encounters a database whose open connection count is at or above your threshold, a `DatabaseBusy` event will be dispatched. A database whose driver cannot count its connections is shown as `UNAVAILABLE` and never dispatches the event. You should listen for this event within your application's `AppServiceProvider` in order to send a notification to you or your development team:

```php
use App\Notifications\DatabaseApproachingMaxConnections;
use Hypervel\Database\Events\DatabaseBusy;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Notification;

/**
 * Bootstrap any application services.
 */
public function boot(): void
{
    Event::listen(function (DatabaseBusy $event) {
        Notification::route('mail', 'dev@example.com')
            ->notify(new DatabaseApproachingMaxConnections(
                $event->connectionName,
                $event->connections
            ));
    });
}
```

<a name="credits"></a>
## Credits

Hypervel Database began as a port of [Laravel Database](https://github.com/illuminate/database) and has been adapted for Hypervel's framework architecture and coroutine runtime.
