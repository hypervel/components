# ClickHouse

- [Introduction](#introduction)
- [Requirements and Installation](#requirements-and-installation)
- [Configuration](#configuration)
    - [Connection Options](#connection-options)
    - [Read and Write Endpoints](#read-and-write-endpoints)
    - [Query Settings and Timeouts](#query-settings-and-timeouts)
    - [Development Resource Usage](#development-resource-usage)
- [Creating the Database](#creating-the-database)
- [Native Database Client](#native-database-client)
- [Querying](#querying)
    - [ClickHouse Clauses](#clickhouse-clauses)
    - [Pagination](#pagination)
    - [Inspecting Query Plans](#inspecting-query-plans)
- [Parameters and Raw SQL](#parameters-and-raw-sql)
    - [Array Predicates](#array-predicates)
    - [Rendering and Unprepared SQL](#rendering-and-unprepared-sql)
- [Results and Streaming](#results-and-streaming)
    - [PHP Value Types](#php-value-types)
    - [Maps](#maps)
    - [Streaming Rows](#streaming-rows)
    - [Raw Import and Export](#raw-import-and-export)
- [External Tables](#external-tables)
- [Inserting Data](#inserting-data)
    - [Map Input](#map-input)
    - [Acknowledgement and Retries](#acknowledgement-and-retries)
- [Sessions](#sessions)
- [Cancellation and Progress](#cancellation-and-progress)
- [Eloquent](#eloquent)
    - [Casts and Persistence](#casts-and-persistence)
    - [Separate Insert Tables](#separate-insert-tables)
    - [Unsupported Operations](#unsupported-operations)
- [Schema and Migrations](#schema-and-migrations)
    - [Column Types and Modifiers](#column-types-and-modifiers)
    - [Primary and Sorting Keys](#primary-and-sorting-keys)
    - [Changing Columns](#changing-columns)
    - [Skipping Indexes and Projections](#skipping-indexes-and-projections)
    - [Table and Partition Maintenance](#table-and-partition-maintenance)
- [Updates and Deletes](#updates-and-deletes)
    - [Heavyweight Mutations](#heavyweight-mutations)
- [Query Events and Errors](#query-events-and-errors)
- [Materialized Views](#materialized-views)
    - [Refreshable Views](#refreshable-views)
    - [Security and Initial Data](#security-and-initial-data)
- [Dictionaries and Named Collections](#dictionaries-and-named-collections)
    - [Dictionary Source Queries](#dictionary-source-queries)
- [Kafka Ingestion](#kafka-ingestion)
- [Introspection and Database Commands](#introspection-and-database-commands)
    - [Migration Ledgers](#migration-ledgers)
    - [Portable Schema Dumps](#portable-schema-dumps)
- [Performance](#performance)
- [Testing](#testing)
    - [Parallel Isolation](#parallel-isolation)
    - [Resetting Table Data](#resetting-table-data)
- [Known Issues](#known-issues)

<a name="introduction"></a>
## Introduction

The ClickHouse package lets you run analytical queries, import data, and manage schemas using Hypervel's database APIs. You may use the `DB` facade, the package's `ClickHouse` facade, or Eloquent models with the same configured connections and coroutine-aware pool.

ClickHouse is designed for analytical workloads, so some familiar relational features, such as transactions and unique constraints, aren't available. This guide explains those differences alongside the APIs they affect.

<a name="requirements-and-installation"></a>
## Requirements and Installation

Install the package with Composer:

```sh
composer require hypervel/clickhouse
```

The package requires Hypervel 0.4, 64-bit PHP 8.5+, Swoole 6.3.2+, curl, zlib, and ClickHouse 26.11+. The driver checks the server version when connecting and rejects unsupported versions.

> [!NOTE]
> Official x86 ClickHouse images require x86-64-v3/AVX2. If you're running ClickHouse in a VM, ensure it exposes those CPU features.

The service provider is discovered automatically. Optionally publish the facade configuration:

```sh
php artisan vendor:publish --tag=clickhouse-config
```

<a name="configuration"></a>
## Configuration

Add a connection to the `connections` array in `config/database.php`:

```php
/*
|--------------------------------------------------------------------------
| ClickHouse Connection
|--------------------------------------------------------------------------
|
| Configure the HTTP endpoint used for analytical queries and ingestion.
| Native client options are separate from this HTTP connection.
|
*/

'clickhouse' => [
    'driver' => 'clickhouse',
    'url' => env('CLICKHOUSE_URL'),
    'host' => explode(',', (string) env('CLICKHOUSE_HOSTS', '127.0.0.1')),
    'port' => (int) env('CLICKHOUSE_PORT', 8123),
    'database' => env('CLICKHOUSE_DATABASE', 'analytics'),
    'username' => env('CLICKHOUSE_USERNAME', 'default'),
    'password' => env('CLICKHOUSE_PASSWORD', ''),
    'secure' => (bool) env('CLICKHOUSE_SECURE', false),
    'sticky' => true,
],
```

With this configuration, set `CLICKHOUSE_PORT=8443` when enabling HTTPS with `CLICKHOUSE_SECURE=true`, or use your server's HTTPS port.

Use a database account with only the privileges your application needs. A database must already exist before application queries or migrations use it; see [Creating the Database](#creating-the-database).

`config/clickhouse.php` selects the facade's connection through `CLICKHOUSE_CONNECTION`, defaulting to `clickhouse`. It doesn't change `database.default`, so your application's transactional database can remain the default:

```php
use Hypervel\Support\Facades\DB;
use Hypervel\ClickHouse\Facades\ClickHouse;

$events = DB::connection('clickhouse')->table('events')->get();
$events = ClickHouse::table('events')->get();
$archive = ClickHouse::connection('archive')->table('events')->get();
```

<a name="connection-options"></a>
### Connection Options

The following options may be set on your connection in `config/database.php`. A connection URL can supply the required endpoint and authentication values.

| Option | Default / behavior |
| --- | --- |
| `driver` | Required: `clickhouse`. |
| `url` | Optional `clickhouse://user:password@host:port/database?secure=true`. Supplied URL fields override matching configuration fields. Percent-encode credentials and database names when needed. |
| `host` | Required hostname/IP or nonempty list of hosts; no scheme, port, or path. |
| `port` | 8123, or 8443 when `secure` is true and no port is configured. An explicitly configured port always wins. |
| `database`, `username`, `password` | Required strings; the password may be empty. |
| `secure` | `false`; enables HTTPS. |
| `tls.verify_peer`, `tls.verify_host` | Both `true`. Keep verification enabled in production. |
| `tls.ca_file` | Optional CA file; omission/null uses curl's default trust configuration. |
| `tls.certificate`, `tls.private_key` | Optional client certificate/key paths, supplied together for mutual TLS. |
| `tls.passphrase` | Optional private-key passphrase; requires the certificate/key pair. |
| `timezone` | `UTC`; sets the server session timezone. Date objects still bind as exact instants. |
| `connect_timeout` | `5.0` seconds for endpoint selection, including its initial version check; candidates share one deadline set to the largest value among the role's endpoints. |
| `timeout` | `null`, meaning no overall HTTP execution deadline. Otherwise a positive number of seconds. |
| `read`, `write` | Optional role overrides; see below. With no separate read role, reads use the write endpoint. |
| `sticky` | Enable to route reads on the same connection to its writer after a write. The example enables it explicitly. |
| `cluster` | Optional default cluster for schema operations. Doesn't broadcast ordinary data writes. |
| `engine` | `MergeTree`, unless a table specifies its own engine expression. |
| `migrations_engine` | `MergeTree`; independent of the normal table default. Clustered ledgers need replicated/shared storage. |
| `settings` | Empty map; named scalar ClickHouse settings applied to requests. The driver overrides settings needed to preserve the operation's documented behavior. |
| `mask_bindings_in_exception_messages` | `false`; enable to keep placeholders in exception messages. Explicit `getRawSql()` and `getBindings()` still expose their values. |
| `cli` | Optional native-client configuration described below. |

Hypervel's normal database `prefix`, pooling, and migration-connection options remain available; see its [database documentation](/docs/{{version}}/database). ClickHouse connections also take part in early release: while your code waits on other services, an idle connection returns its pool slot and borrows one again on its next query. Running queries, streams, and sessions keep their slot, as do connections that have written when the connection has more than one write host (see [Updates and Deletes](#updates-and-deletes)). Configure shared connections during application boot, not by changing global configuration for each tenant or request. Put tenant filters and query-specific settings on the individual builder.

<a name="read-and-write-endpoints"></a>
### Read and Write Endpoints

You may configure separate read and write servers. Both inherit the base connection's options. When servers share credentials and ports, provide their hostnames as a list:

```php
'read' => ['host' => ['analytics-read-1', 'analytics-read-2']],
'write' => ['host' => ['analytics-write-1', 'analytics-write-2']],
'sticky' => true,
```

For servers with different ports or credentials, provide a list of configuration arrays under `read` or `write` instead. Values in each array override the base configuration, and values in its `url` take precedence. Every endpoint on a connection must target the same database; use a separate connection for a different database. The driver tries servers in a random order when opening a connection, then keeps using the selected server until the connection is lost or refreshed. It doesn't select a new server for every query or discover servers outside your configuration.

`useWritePdo()` retains its Laravel name even though this driver uses HTTP. Use it for a read that must reach the writer. An explicit `clickhouse::read` connection stays on the read side even for statements, sessions, and forced-write reads; it cannot fall back to configured writers. See [Updates and Deletes](#updates-and-deletes) for replica visibility.

<a name="query-settings-and-timeouts"></a>
### Query Settings and Timeouts

You may customize ClickHouse settings for an individual query using `settings`. The `timeout` method accepts a positive whole number of seconds:

```php
$events = ClickHouse::table('events')
    ->where('tenant_id', $tenantId)
    ->settings(['max_threads' => 4])
    ->timeout(15)
    ->get();
```

`timeout(15)` sets the server execution limit and allows two additional seconds for HTTP completion. `timeout(null)` restores the connection default. The schema builder accepts the same timeout convention for DDL, metadata, and change preparation. Without a deadline, replica waits may continue indefinitely.

When executing SQL directly, use `QueryOptions` to provide the same settings:

```php
use Hypervel\ClickHouse\Query\QueryOptions;

$result = ClickHouse::selectResult(
    'SELECT count() AS total FROM events WHERE tenant_id = ?',
    [$tenantId],
    options: QueryOptions::make()->settings(['max_threads' => 4])->timeout(15),
);
```

Settings, external tables, progress callbacks, timeouts, and upload compression apply to the whole statement. Add them to the outer query builder, not a subquery. Use the dedicated connection and query APIs for credentials, session IDs, query IDs, and formats. The driver reserves settings needed to preserve returned values and completion guarantees. Per-request profiles have a [known limitation](#known-issues); profiles assigned to database users remain supported.

Request bodies of 64 KiB or more are gzip-compressed automatically. If you're uploading data that's already compressed, such as a Parquet file for an insert or external table, call `compressUploads(false)` on the query builder or `QueryOptions`:

```php
ClickHouse::table('events')
    ->compressUploads(false)
    ->insertFormat($resource, 'Parquet');
```

This only affects uploads; response compression remains enabled.

<a name="development-resource-usage"></a>
### Development Resource Usage

ClickHouse's defaults target production workloads and can use more CPU and memory than needed locally. For small development environments, see ClickHouse's [low-memory configuration guidance](https://clickhouse.com/docs/operations/tips#using-less-than-16gb-of-ram). Tune for your workload; development limits aren't production recommendations.

<a name="creating-the-database"></a>
## Creating the Database

Create the configured database before running migrations, loading a schema dump, or preparing parallel test databases. Set `CLICKHOUSE_DB=analytics` when starting the official ClickHouse image, or configure a separate `clickhouse_bootstrap` connection to an existing database such as `system` and run:

```php
use Hypervel\Support\Facades\Schema;

Schema::connection('clickhouse_bootstrap')->createDatabase('analytics');
```

The bootstrap account needs permission to create databases. Hypervel's automatic missing-database creation during migrations supports its built-in drivers, not ClickHouse; a missing ClickHouse database produces the native database-not-found error.

<a name="native-database-client"></a>
## Native Database Client

Install the official `clickhouse-client` to use Hypervel's interactive database command:

```sh
php artisan db clickhouse
php artisan db clickhouse --read
```

The PHP driver doesn't require this executable for queries, migrations, or schema dumps. Its native port is independent of the HTTP port. Add a `cli` array to the connection when the defaults don't fit:

| Option | Default / behavior |
| --- | --- |
| `command` | `clickhouse-client`; an executable name or path. |
| `host` | The selected connection role's first host. |
| `port` | 9000, or 9440 with native TLS enabled. |
| `secure` | Inherits the selected connection's `secure` value. |
| `config_file` | Bundled empty client configuration; doesn't load your personal or system client configuration. |
| `arguments` | Empty list; additional native options as `--name` or `--name=value`. |

The selected username and password are passed through the child process environment, not its command line. An explicit `config_file` retains ClickHouse's native precedence: credentials inside that file override environment credentials. Leave authentication out of that file when the application connection should supply it.

Additional arguments cannot override managed endpoint, authentication, or configuration-file options, including their abbreviations. Use the corresponding connection fields instead. Extra native settings and TLS options remain available, without shell interpolation.

<a name="querying"></a>
## Querying

Use Hypervel's normal `select`, `where`, joins, aggregates, pagination, chunking, and lazy-query APIs. `get()` returns a collection of `stdClass` rows; `select()` on the connection returns an array of those rows.

```php
$events = ClickHouse::table('events')
    ->prewhere('tenant_id', $tenantId)
    ->whereBetween('occurred_at', [$from, $to])
    ->whereArrayContains('tags', 'production')
    ->orderByDesc('occurred_at')
    ->limit(100)
    ->get();
```

Relational index hints, lateral joins, full-text predicates, and Laravel's cross-database JSON predicates aren't supported. Use bound native functions through `whereRaw()` / `selectRaw()` where appropriate. PDO fetch modes also aren't available; use the normal typed object rows, `mapRows()`, or a raw export format instead.

<a name="clickhouse-clauses"></a>
### ClickHouse Clauses

The query builder supports ClickHouse-specific clauses alongside Hypervel's usual query methods.

<a name="filtering-with-prewhere-and-qualify"></a>
#### Filtering with PREWHERE and QUALIFY

Use `prewhere` to filter rows before reading the remaining columns. Nested conditions use the familiar `where` methods:

```php
use Hypervel\ClickHouse\Query\Builder;

$events = ClickHouse::table('events')
    ->prewhere(function (Builder $query) use ($tenantId) {
        $query->where('tenant_id', $tenantId)->where('service', 'api');
    })
    ->get();
```

The `prewhere` family includes `orPrewhere`, raw and column comparisons, IN, null, between, and date/time/day/month/year comparisons, including their applicable negated forms.

To filter the result of a window function, use `qualify`:

```php
$latest = ClickHouse::table('events')
    ->selectRaw('*, row_number() OVER (PARTITION BY tenant_id ORDER BY occurred_at DESC) AS position')
    ->qualify('position', 1)
    ->get();
```

`qualify` also has OR, raw, nested, column, IN, null, and between forms. As with `prewhere`, nested closures use ordinary `where` methods. You may call `whereRaw` or `selectRaw` with bindings for native functions, including ClickHouse's JSON functions.

<a name="array-and-map-queries"></a>
#### Array and Map Queries

To return one row for each array element, use `arrayJoin`:

```php
$tags = ClickHouse::table('events')
    ->arrayJoin('tags', 'tag')
    ->select('id', 'tag')
    ->get();
```

`leftArrayJoin` also retains rows with empty arrays. Both methods have `*Sub` forms for subqueries. To filter without expanding rows, use `whereArrayContains`, `whereArrayDoesntContain`, `whereArrayContainsAll`, `whereArrayContainsAny`, `whereArrayEmpty`, or `whereArrayNotEmpty`. Use `whereMapContainsKey` to check for a Map key.

<a name="join-matching"></a>
#### Join Matching

You may select ClickHouse's join matching behavior with the `strictness` argument:

```php
use Hypervel\ClickHouse\Query\JoinStrictness;

$events = ClickHouse::table('events')
    ->join('services', 'services.id', '=', 'events.service_id', strictness: JoinStrictness::Any)
    ->get();
```

`JoinStrictness` also provides `All`, `Asof`, `Semi`, and `Anti`. Both `join` and `joinSub` accept `global: true` for distributed joins. For distributed membership checks, use `whereGlobalIn` or `whereGlobalNotIn`.

<a name="common-table-expressions"></a>
#### Common Table Expressions

Use `withExpression` to name a query that another part of the statement can reference:

```php
$recent = ClickHouse::table('events')->where('occurred_at', '>=', $since);

$totals = ClickHouse::query()
    ->withExpression('recent_events', $recent)
    ->from('recent_events')
    ->selectRaw('tenant_id, count() AS total')
    ->groupBy('tenant_id')
    ->get();
```

`withRecursiveExpression` creates a recursive CTE. Use `withMaterializedExpression` when the CTE should be evaluated once for the statement.

<a name="filling-missing-values"></a>
#### Filling Missing Values

The `orderByWithFill` method fills gaps in an ordered result. For example, to include missing numeric sequence values:

```php
$samples = ClickHouse::table('samples')
    ->select('sequence', 'amount')
    ->orderByWithFill('sequence', from: 0, to: 100, step: 1)
    ->interpolate(['amount'])
    ->get();
```

`interpolate(['amount'])` repeats the preceding amount for generated rows. Associative entries accept expressions or bound values. Calling `interpolate()` emits the clause without a column list; `interpolate(null)` removes it. Interpolation requires a filled ordering, and `reorder()` removes both. The optional `staleness` argument limits how far filling continues from an original value.

<a name="grouping-and-set-operations"></a>
#### Grouping and Set Operations

Use `groupByWithRollup`, `groupByWithCube`, or `groupByGroupingSets([['tenant_id'], []])` to include subtotals. To limit rows within each group, call `limitBy($limit, $columns, offset: 0)` after choosing the ordering.

You may combine result sets with `union`, `intersect`, or `except`. Their `unionAll`, `intersectAll`, and `exceptAll` forms retain duplicates according to the selected operation.

Tables that support them may also use `final()` to apply their merge rules while reading, or `sample($factor, offset: $offset)` to read a sample.

<a name="pagination"></a>
### Pagination

`paginate()` runs a separate query to count the rows in the result, including rows produced by grouping, QUALIFY, LIMIT BY, set operations, and filled ordering. An ordinary ungrouped `count()` removes ordering, so it doesn't count generated fill rows.

Use `simplePaginate()` when no total is needed, or supply an already known `total` to `paginate()`. For large scans, prefer `chunkById()` / `lazyById()` with a stable, suitable key or a stream over increasing offsets. Multi-query iteration doesn't provide a transactionally fixed snapshot.

Cursor and ID-based paging retain rows generated by `WITH FILL` and their interpolated values. The paging key must uniquely identify generated rows as well as stored rows; a table ID can repeat on generated rows when another column is filled. For a single filled series, use the filled column as the key. If filling is applied to a union's combined result, wrap it with `fromSub()` before cursor or ID-based paging. Filling within an individual union member remains supported.

For bounded chart and report results, prefer `get()`. For large exports, stream one filled query instead of repeatedly paging a large filled range: each page reconstructs the filled result before filtering it. The fill's `from` and `to` bounds do not filter existing rows, and splitting the source query into page-sized ranges can change interpolation at the boundaries.

ID-based paging with `LIMIT BY` or `QUALIFY` rejects an unselected source column hidden by a same-named output alias. ClickHouse's alias setting changes what that reference means. Select the paging value under a separate, unambiguous name and pass that name as the `alias` argument to `chunkById()` or `lazyById()`, keeping the paging column and selected source consistently qualified.

<a name="inspecting-query-plans"></a>
### Inspecting Query Plans

Use `explain` to inspect how ClickHouse will execute a query:

```php
$plan = ClickHouse::table('events')
    ->where('tenant_id', $tenantId)
    ->explain('PLAN', ['indexes' => true]);
```

The method returns a collection of native plan rows. Supported modes are `AST`, `SYNTAX`, `QUERY TREE`, `PLAN`, `PIPELINE`, `ANALYZE`, `ESTIMATE`, and `WHATIF`, with named boolean or integer display options. `SYNTAX` may return several lines in one row.

> [!WARNING]
> `ANALYZE` executes the SELECT, rather than only describing it.

<a name="parameters-and-raw-sql"></a>
## Parameters and Raw SQL

Ordinary positional bindings are sent as typed server parameters, not concatenated SQL. Booleans, integers, floats, strings, enums (their backed value or case name), and date objects retain their meaning. Date objects infer `DateTime64(6, 'UTC')` and preserve microseconds and their represented instant. Supply `Y-m-d` strings for date-only values, or an explicit `Date` / `Date32` type.

Homogeneous nonempty lists infer an Array type. Specify a type for empty/all-null arrays, tuples, associative values, and other cases where PHP values don't identify a type:

```php
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Types\Type;

$rows = ClickHouse::select(
    'SELECT * FROM events WHERE tenant_id = ? AND id IN ?',
    [$tenantId, Parameter::of(Type::array(Type::uint64()), $ids)],
);
```

Native named parameters can declare the type directly:

```php
$rows = ClickHouse::select(
    'SELECT * FROM {table:Identifier} WHERE id IN {ids:Array(UInt64)}',
    ['table' => 'events', 'ids' => $ids],
);
```

`Parameter::identifier($name)` binds one identifier component through a positional placeholder. It doesn't turn arbitrary SQL into a safe identifier, and one component isn't a qualified database/table pair. Ordinary strings remain values. Missing/extra bindings and conflicting repeated declarations fail before execution.

<a name="array-predicates"></a>
### Array Predicates

An array passed to `where('tags', '=', $tags)` is one complete ClickHouse Array value, not its first element. `whereRaw('hasAny(tags, ?)', [$tags])` also binds one Array.

`whereIn('id', $ids)` keeps Laravel's scalar-list API and generates a placeholder for each member. To bind the whole list as one typed parameter, use `whereRaw('id IN ?', [$ids])`, adding `Parameter::of(...)` when inference isn't possible. Very large membership sets belong in [external tables](#external-tables): the server's multipart field limit applies to individual query parameters and defaults to 128 KiB.

<a name="rendering-and-unprepared-sql"></a>
### Rendering and Unprepared SQL

You may use `toRawSql()` to inspect a query with its bindings rendered as SQL literals. It preserves precise integers, decimals, dates, composite values, and binary strings. For Dynamic and Variant values, ClickHouse can select different subtypes when using parameters rather than literals. Select `dynamicType()` or `variantType()` when your application needs to know the subtype.

`unprepared($sql, $options)` executes trusted SQL unchanged, without discovering or replacing placeholders, and accepts optional `QueryOptions`. Ordinary views preserve native parameters for invocation time, even when values accompany their creation. To persist a fixed query-builder filter, render the SELECT with `toRawSql()` and execute the complete trusted CREATE VIEW through `unprepared()`. Intentionally parameterized views retain their placeholders. Materialized views instead bind values at creation.

Raw expressions, engine definitions, and other structural SQL are trusted application code. Bind data values; don't build expressions by concatenating user input.

<a name="results-and-streaming"></a>
## Results and Streaming

Use `result()` to retrieve rows together with totals, extremes, and query statistics:

```php
$result = ClickHouse::table('events')
    ->selectRaw('tenant_id, count() AS total')
    ->groupBy('tenant_id')
    ->withTotals()
    ->withExtremes()
    ->result();

$rows = $result->rows();
$total = $result->totals();
$extremes = $result->extremes();
$summary = $result->summary();
```

The result also provides `columns()` with each column's name and parsed type, `progress()` with the final progress counters, and `queryId()` with the query identifier. The summary includes row and byte counts, elapsed nanoseconds, and available server memory usage. Extremes contain `min` and `max` rows. `rowsBeforeLimitAtLeast()` is a server estimate, not a pagination total.

To transform a buffered result, pass a closure to `mapRows()`. It receives the entire row collection and returns its replacement, while the result keeps its metadata. With Eloquent, rows are model instances; totals and extremes remain aggregate data.

<a name="php-value-types"></a>
### PHP Value Types

| ClickHouse type | Returned value |
| --- | --- |
| Signed integers through Int64; UInt8–UInt32 | `int` |
| UInt64 and wider integers; Decimal types | Exact decimal `string`, even when the value fits a PHP integer |
| Floating-point types; Bool | `float` (including NaN/infinity); `bool` |
| String/FixedString, UUID/IP, enums, date/time | `string`; binary bytes are preserved |
| Array; unnamed Tuple | Recursively decoded list |
| Named Tuple; JSON object | `stdClass` |
| Nested | List of decoded named rows |
| Map | `MapValue`, preserving ordered entries and duplicate keys |
| Geometry families; QBit | Nested numeric arrays; QBit uses its declared element type |
| Nullable / LowCardinality / SimpleAggregateFunction | Null or the underlying decoded value |
| AggregateFunction | Opaque binary string; query the appropriate `*Merge` function for its value |
| JSON / Dynamic / Variant | The values carried by JSON; not a complete native subtype description |

Alias duplicate output column names explicitly. Object rows reject duplicate names rather than overwriting a value. Use a raw format when duplicate names or full native type identity are intentional.

<a name="maps"></a>
### Maps

ClickHouse Maps may contain duplicate keys, so the driver returns a `MapValue` rather than a PHP array. You may read entries using array access or the `get`, `has`, `keys`, and `values` methods:

```php
use Hypervel\ClickHouse\Query\MapValue;

$labels = MapValue::fromArray(['region' => 'eu', 'service' => 'api']);
$duplicates = MapValue::fromPairs([['tag', 'web'], ['tag', 'production']]);

$first = $duplicates->get('tag');
$all = $duplicates->pairs();
```

Lookups return the first matching entry. `has()` includes keys whose value is null, while `isset()` returns false for those keys. Integer and string keys follow PHP's array-key rules; composite keys are compared strictly by their contents.

Use `pairs()` or direct iteration to retain duplicate entries. When the keys can be represented in a PHP array, `toArray()` keeps the first value for each key and JSON serialization produces an object. Otherwise, both retain the list of pairs. Maps are read-only: create a new `MapValue` to change entries. A Map nested inside JSON, Dynamic, or Variant may not carry enough type information in the response to be returned as a `MapValue`.

<a name="streaming-rows"></a>
### Streaming Rows

For large results, use `stream()` to process rows without loading the whole result into memory. It returns a single-use `ResultStream` and captures the query when called; execution starts when you iterate. The ordinary `cursor()` method returns a `LazyCollection` and captures the query only when iteration begins.

```php
$stream = ClickHouse::table('events')->where('tenant_id', $tenantId)->stream();

try {
    foreach ($stream as $event) {
        $writer->write($event);
    }

    $summary = $stream->summary();
} finally {
    $stream->close();
}
```

Memory is bounded by buffered chunks and the largest row, not the total row count. `get()` and `result()` deliberately buffer all rows. Column metadata becomes available when received; totals, extremes, progress, and summary require successful exhaustion. `completed()` reports success, and `queryId()` is available before execution.

Ordinary iteration releases its resources on completion, exceptions, and `break`. If you keep an iterator without finishing it, call `close()` when you're done. Closing waits for the stream's background work to stop, and calling it again is harmless. Advancing a closed iterator throws `Hypervel\Database\StreamClosedException`.

> [!WARNING]
> ClickHouse can report an error after returning some rows. Only complete, successful iteration establishes that the query succeeded.

`mapRows()` transforms each streamed row. Query-builder after-query callbacks receive one-row collections; empty replacements omit a row. Streaming model reads don't eager-load relationships, matching Eloquent cursors.

<a name="raw-import-and-export"></a>
### Raw Import and Export

To export a query in a native format, call `streamFormat('Parquet')` on its builder. The returned `RawStream` yields binary chunks and provides the same `queryId()`, `completed()`, and `close()` methods as a row stream. You may also request CSV, TSV, Native, RowBinary, or another server-supported format. Ordinary reads always use the driver's typed result format, even if the SQL specifies another FORMAT.

`insertFormat(source: $resource, format: 'Parquet', columns: [...])` imports raw bytes. Resources remain caller-owned; iterable byte chunks and factories are also supported. Close your resource in `finally`. Raw exports never retry and can deliver bytes before a later error; publish a completed output only after successful exhaustion when partial files aren't acceptable.

<a name="external-tables"></a>
## External Tables

External tables let you send temporary data with a query. They are useful for large joins or membership checks without creating a persistent staging table:

```php
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Types\Type;

$targets = ExternalTable::fromRows(
    name: 'targets',
    structure: ['host_id' => Type::uint64()],
    rows: $hostRows,
);

$events = ClickHouse::table('events')
    ->externalTable($targets)
    ->join('targets', 'targets.host_id', '=', 'events.host_id')
    ->get();
```

`fromStream($name, $structure, $source, $format)` accepts an iterable of byte chunks or a readable resource; `fromFile($name, $structure, $path, $format)` opens and closes its file lazily. Structures accept `Type` values or parsed type strings.

Arrays can be sent again if the query retries. A factory must produce the same input each time, and a file must remain unchanged. A directly supplied iterator, generator, or resource can only be sent once and disables read retries. A second use throws an exception. Since pagination normally runs both a count and a data query, use a reusable source, `simplePaginate()`, or a supplied total. Chunking also requires a source that can be sent with each query.

External tables share input settings across the request. If any source enables pair-form Maps, every row source uses that form and raw JSON-family input must already match it. Pass `mapsAsPairs: true` for streaming sources that need it; the driver doesn't buffer or rewrite raw data to discover types.

Row/raw insert uploads cannot also carry external tables. For transformed ingestion, upload the source and lookup rows as external tables, then call `insertUsing($columns, $query)` to execute INSERT SELECT. Bound SQL inserts can carry external tables; direct `insertRows()` / `insertFormat()` bodies cannot.

<a name="inserting-data"></a>
## Inserting Data

`insert()` keeps Laravel's boolean return and row/batch API. Wrap a row containing Array, Map, JSON, or Tuple values in an explicit row list, so its interpretation doesn't depend on which column comes first:

```php
$row = ['tags' => ['production', 'api'], 'tenant_id' => $tenantId];

ClickHouse::table('events')->insert([$row]);
Event::insert([$row]);          // Raw insertion, without model casts.
Event::fillAndInsert([$row]);   // Apply model defaults, timestamps, and casts.
Event::create($row);            // Model persistence already knows this is one row.
```

Ordinary arrays use JSONEachRow. An `Expression` inside finite `insert()` input uses a bound VALUES statement instead. `insertRows()` always accepts a sequence of rows and rejects SQL expressions:

```php
use Hypervel\ClickHouse\Query\InsertOptions;

$result = ClickHouse::table('events')->insertRows(
    rows: $rows,
    columns: ['tenant_id', 'occurred_at', 'payload'],
    options: InsertOptions::make()->synchronous(),
);

$queryId = $result->queryId();
$summary = $result->summary();
$waited = $result->waited();
$retried = $result->retried();
```

Omit `columns` to use the first row's keys. Every row must have exactly the same keys; key order may differ. Arrays are validated and normalized before transmission. Generators are processed one row at a time, without retaining the batch. Row sources, raw byte sources and external-table sources run in the coroutine performing the query, so they can use its context and database connections; a source that queries another database returns that session between upload chunks. A source failure after bytes have been sent can leave a partially applied write and is reported as ambiguous, not automatically retried.

Dates supplied as objects preserve their instant and microseconds. Use `Y-m-d` for Date/Date32 columns. Ordinary associative arrays work for JSON, named Tuples, and object-readable Maps; native Map results can be inserted again without conversion. Null remains null and unknown fields fail by default. The immutable `InsertOptions` methods `nullAsDefault()` and `skipUnknownFields()` deliberately opt into more permissive server parsing.

<a name="map-input"></a>
### Map Input

Use `MapValue::fromPairs()` for duplicate keys or keys that PHP arrays cannot represent. Boolean, composite, and declared polymorphic keys require this pair format. When you supply rows as an array, the driver detects these Maps automatically. For generators or untyped polymorphic keys, select the format explicitly with `InsertOptions::make()->mapsAsPairs()`.

Pair mode applies to the entire request: represent every Map column with `MapValue`, including empty Maps. Plain arrays can still represent JSON and named Tuples. ClickHouse's type conversions still apply; pair mode preserves the submitted entries but doesn't guarantee that Variant retains each value's PHP type.

<a name="acknowledgement-and-retries"></a>
### Acknowledgement and Retries

Ordinary inserts use awaited asynchronous insertion: the server buffers the insert, and the call waits for insertion to finish. `synchronous()` disables that buffering and is useful for already-batched uploads. Measure both modes with your actual batch sizes and latency needs.

`insertRowsWithoutWaiting()` instead returns only the query ID once the server accepts its asynchronous input. It cannot report later insertion errors and never retries. Use it only when that weaker acknowledgement is intentional. For Kafka tables, see [Kafka ingestion](#kafka-ingestion).

Even an awaited insert can be lost on power failure. If you need to sync each new part to disk on a local MergeTree table, add `$table->settings(['fsync_after_insert' => 1, 'fsync_part_directory' => 1])` to its migration. These [MergeTree settings](https://clickhouse.com/docs/reference/settings/merge-tree-settings/fsync) slow down inserts, especially for wide parts.

To allow one retry after a connection loss, give one logical insert a stable token and replayable input:

```php
$result = ClickHouse::table('events')->insertRows(
    fn (): iterable => $repository->rowsFor($batchId),
    options: InsertOptions::make()->deduplicated($batchId),
);
```

Arrays retain normalized snapshots. A closure must produce identical input on every invocation. Direct generators/iterators and open resources are not replayable, even when a resource can seek. A query ID isn't a deduplication token. Reuse a token only for the same logical insert, with identical input and settings; use distinct tokens for intentionally separate identical inserts. ClickHouse's content-based deduplication can otherwise collapse identical content within an active window.

Retry safety also depends on the destination:

| Write path | Required retention and policy |
| --- | --- |
| Non-replicated MergeTree | Enable and size `non_replicated_deduplication_window`; its default is zero. |
| ReplicatedMergeTree / SharedMergeTree | Size both `replicated_deduplication_window` and `replicated_deduplication_window_seconds` for the retry period and load. |
| Materialized views | Retain enough deduplication history at the source and every destination. The explicit option enables dependent-view deduplication. |
| Distributed | Use `synchronous()->deduplicated($token)`, deterministic shard routing, and sufficient retention at every final shard. The option forces foreground forwarding. |
| Buffer anywhere in the path | Not covered: a later flush doesn't retain the request's token and settings. |

For Distributed tables, use synchronous insertion and foreground forwarding as shown above. Asynchronous buffering can combine inserts without forwarding their individual tokens to the shards, and background forwarding isn't covered by this retry guarantee. Configure retention for your topology: once ClickHouse forgets an insert's token, sending it again can create duplicates.

Ordinary `insert()`, bound SQL inserts, INSERT SELECT, DDL, mutations, sessions, timeouts, and no-wait uploads never retry. `insertUsing()` executes synchronously and returns the reported written-row count. For deliberate manual INSERT SELECT retries, a stable `insert_deduplication_token` can be supplied through `settings()`; the application owns identical input/settings and destination retention.

When both tables use the `Distributed` engine on the same cluster, ClickHouse can run the entire INSERT SELECT separately on each shard. If a group spans shards, call `settings(['parallel_distributed_insert_select' => 0])` on the destination builder before `insertUsing()` so ClickHouse combines the group's results before writing.

When executing an INSERT as SQL, use `insertResult($sql, $bindings, options: ..., insertOptions: ...)` to receive a rich `Result` with the package's insert acknowledgement settings. General `statementResult()` and `unprepared()` execute SQL without applying those insert settings.

<a name="sessions"></a>
## Sessions

Use a session for temporary tables or other operations that must share server state:

```php
use Hypervel\ClickHouse\Connection;

ClickHouse::session(function (Connection $connection): void {
    $connection->statement('CREATE TEMPORARY TABLE targets (id UInt64) ENGINE = Memory');
    $connection->table('targets')->insertRows([['id' => 42]]);
    $targets = $connection->table('targets')->get();
}, timeout: 60);
```

Session operations stay on one write endpoint, keeping the connection's pool slot until the callback returns, and don't reconnect or retry. Expiry fails rather than silently replacing lost state. Nested sessions must use the same timeout, and concurrent statements using one session ID retain ClickHouse's session-lock behavior. Start and consume session-dependent streams inside the callback; session state isn't inherited by child coroutines. A session isn't a transaction.

<a name="cancellation-and-progress"></a>
## Cancellation and Progress

Use `queryId($id)` to assign your own query identifier and `onProgress($callback)` to receive cumulative `Progress` counters. Progress callbacks run in the coroutine consuming the result.

Reads may retry once after a connection loss, but only before delivering rows or invoking a progress callback. Call `retryOnConnectionLoss(false)` for reads with side effects. `allowStreamLikeDirectSelect()` permits consuming SELECTs from engines such as Kafka and always disables retries; these SELECTs are disabled by default.

Closing an unfinished stream stops its HTTP request and attempts to cancel the query on the server that received it. To cancel manually, call `cancelQuery($id)`. It sends an asynchronous kill to the connection's write endpoint and returns whether that request succeeded, not whether the query has finished; it also returns `true` when no matching query is running. Select the appropriate server explicitly; use SQL for cluster-wide cancellation.

<a name="eloquent"></a>
## Eloquent

Extend the package model to use normal Eloquent scopes, casts, accessors, events, factories, relationships, and collections:

```php
use Hypervel\ClickHouse\Eloquent\Casts\AsMap;
use Hypervel\ClickHouse\Eloquent\Model;

class Event extends Model
{
    protected array $fillable = ['id', 'tenant_id', 'occurred_at', 'labels'];

    public bool $timestamps = false;

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'labels' => AsMap::class,
        ];
    }
}
```

Models use the connection selected by `clickhouse.default` unless you set their `$connection` property. Primary keys default to non-incrementing strings, suitable for UUIDs and exact UInt64 values. Assign keys in your application or use Hypervel's UUID/ULID model concerns. ClickHouse doesn't provide auto-incrementing keys or a last-insert ID.

> [!WARNING]
> Eloquent expects model keys to identify one row, but ClickHouse doesn't enforce this. Use `find()`, `save()`, and model `delete()` only when your ingestion process guarantees one logical row per key. For versioned or duplicate-key data, use explicit queries. `FINAL` applies merge rules while reading; it isn't a unique constraint.

<a name="casts-and-persistence"></a>
### Casts and Persistence

`create()`, saves, timestamps, touches, and soft deletes use the normal lifecycle. Date casts store `Y-m-d`; datetime casts retain UTC microseconds without changing public cast behavior. Model queries read `DateTime` values as ISO-8601 UTC, so cast attributes resolve to exact instants in the application timezone and uncast datetime attributes read as `2026-09-08T16:02:03Z`; query builder results are unchanged. Native Map attributes already arrive as `MapValue`; `AsMap` is optional when you also want that behavior immediately on assignment. Ordinary `array` / `json` casts retain their JSON-string storage semantics and aren't Map casts.

`result()` hydrates models and eager-loads requested relationships while retaining aggregate metadata. `stream()` hydrates lazily without eager loading. Raw `insert()` / `insertRows()` don't apply model casts; use `fillAndInsert()` for cast-aware bulk insertion.

<a name="separate-insert-tables"></a>
### Separate Insert Tables

When a materialized view transfers inserted rows to your read table, you may give the model a separate insert destination:

```php
protected ?string $insertTable = 'events_ingest';
```

You may also call `setInsertTable()`. Only inserts use that destination; reads, scopes, updates, and deletes continue using the model's normal table.

<a name="unsupported-operations"></a>
### Unsupported Operations

Uniqueness-dependent helpers such as `insertOrIgnore()`, `upsert()`, `updateOrInsert()`, `createOrFirst()`, `firstOrCreate()`, and `updateOrCreate()` throw, including relationship forms. `firstOrNew()` remains available because it doesn't promise atomic persistence. Relationships are supported, but multi-statement relationship writes aren't transactional. Row locks, lock-based helpers, and transactions cannot be supplied by this driver.

<a name="schema-and-migrations"></a>
## Schema and Migrations

Use the normal `Schema` facade with the package's Blueprint:

```php
use Hypervel\Support\Facades\Schema;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Types\Type;

Schema::connection('clickhouse')->create('events', function (Blueprint $table): void {
    $table->uuid('id');
    $table->uint64('tenant_id');
    $table->dateTime64('occurred_at', precision: 6, timezone: 'UTC')
        ->codec('Delta', 'ZSTD(3)');
    $table->lowCardinality('service', Type::string());
    $table->array('tags', Type::string());
    $table->map('labels', Type::string(), Type::string());

    $table->engine('MergeTree');
    $table->partitionBy('toYYYYMM(occurred_at)');
    $table->orderBy('tenant_id', 'occurred_at', 'id');
    $table->ttl('occurred_at + INTERVAL 90 DAY DELETE');
});
```

Pass native SQL strings to `engine`, including arguments for ReplacingMergeTree, AggregatingMergeTree, replicated/shared engines, or external-service engines. Table `settings()` stores settings on the table, unlike per-request query settings. Engine, codec, and TTL expressions must come from trusted application code.

<a name="column-types-and-modifiers"></a>
### Column Types and Modifiers

Common Laravel helpers retain their natural mappings:

| Helpers | ClickHouse storage |
| --- | --- |
| `string()`, text sizes; `char($name, $length)` | String; FixedString |
| Tiny/small/integer/big integer helpers | Int8/16/32/64; unsigned variants use UInt. Medium integers use Int32. |
| `float()`, `double()`, `decimal()`, `boolean()` | Float32/64 according to precision, Float64, Decimal, Bool |
| `date()`, datetime/timestamp helpers | Date; DateTime or DateTime64 according to precision |
| `dateTimeTz()`, `timestampTz()` | DateTime/DateTime64 with the configured timezone |
| `time()` | Time/Time64 without a timezone |
| `json()`, `jsonb()` | JSON |
| `binary()` | String, or FixedString when explicitly fixed |
| `uuid()`, `ulid()`, `year()` | UUID, FixedString(26), UInt16 |
| `ipAddress()`, `macAddress()` | IPv6, FixedString(17); IPv4 input becomes IPv4-mapped IPv6 |
| `enum()` | Enum8/Enum16 with consecutive values starting at one |

Native helpers include signed/unsigned integers through 256 bits, BFloat16, Decimal32/64/128/256, Date32, DateTime64, Time64, intervals, IPv4/IPv6, explicit Enum8/Enum16 mappings, Array, Map, Tuple, Nested, Nullable, LowCardinality, Dynamic, Variant, QBit, aggregate-function types, and geometry families. Compose uncommon combinations with `column($name, Type $type)`:

```php
$table->tuple('position', ['latitude' => Type::float64(), 'longitude' => Type::float64()]);
$table->column('samples', Type::array(Type::nullable(Type::float64())));
$table->aggregateFunction('requests', 'count', []);
```

You may parse a type declaration with `Type::parse($declaration)` and render it with `(string) $type`. For trusted syntax the parser doesn't recognize, use `Type::raw()`. ClickHouse validates whether the type is available and supported by the table's engine.

Columns support `nullable()`, `lowCardinality()`, `default()`, `materialized()`, `alias()`, `ephemeral()`, `codec()`, `ttl()`, `comment()`, `first()`, and `after()`. Choose only one default/generated expression. `storedAs()` maps to MATERIALIZED, `virtualAs()` to ALIAS, and `useCurrent()` to `DEFAULT now()`. Wrapper combinations still follow native type rules.

Auto-increment, foreign keys, unique/relational indexes, indexed morph helpers, generic spatial/vector/set types, timezone-bearing `timeTz()`, collation/charset, and automatic-on-update timestamps throw where their semantics cannot be preserved. Use native types and ordering explicitly rather than assuming a relational declaration has an equivalent.

<a name="primary-and-sorting-keys"></a>
### Primary and Sorting Keys

MergeTree tables require an explicit `orderBy(...)`. Call `orderBy()` without columns only when you deliberately want no sorting key. Their primary keys are sparse indexes, not unique constraints, and ClickHouse requires an explicit `primary(...)` to be a prefix of the sorting key:

```php
$table->primary(['tenant_id']);
$table->orderBy('tenant_id', 'occurred_at', 'id');
```

KeeperMap and EmbeddedRocksDB instead require a single-column `primary(...)` without `orderBy()`. Inserting an existing key replaces its value; KeeperMap's strict mode rejects it. These engines don't enable relational helpers such as `insertOrIgnore()` or `upsert()`. The same key rules apply to a materialized view's owned storage.

<a name="changing-columns"></a>
### Changing Columns

When using `change()`, include every modifier you want the column to retain. Omitted defaults, generated expressions, comments, codecs, and TTL are removed. Indexes aren't changed:

```php
Schema::connection('clickhouse')->table('events', function (Blueprint $table): void {
    $table->string('service')->comment('Service name')->change();
});
```

Changing a column reads its existing definition, including during `migrate --pretend`, so the table must exist and be readable. A dry run makes that read without changing the database. Ordinary queries in pretend mode don't contact the server.

To remove a modifier explicitly, call `removeDefault()`, `removeMaterialized()`, `removeAlias()`, `removeComment()`, `removeCodec()`, or `removeTtl()` on the Blueprint, passing the column name: `$table->removeCodec('service')`. ClickHouse cannot remove `EPHEMERAL` from an existing column; when using `change()`, explicitly retain `ephemeral()`, replace it with `default()`, `materialized()`, or `alias()`, or drop the column instead.

> [!WARNING]
> Removing an omitted DEFAULT, MATERIALIZED, or ALIAS requires an ALTER before applying the new column definition. These statements aren't transactional: if the second fails, the removal remains applied. Other modifier-only changes don't require this split.

<a name="skipping-indexes-and-projections"></a>
### Skipping Indexes and Projections

Define these on a table Blueprint:

```php
use Hypervel\ClickHouse\Query\Builder as QueryBuilder;

$table->skipIndex('service_set', 'service', 'set(100)', granularity: 4);
$table->projection('by_service', fn (QueryBuilder $query) => $query
    ->select(['service', 'occurred_at', 'id'])
    ->orderBy('service')
    ->orderBy('occurred_at'));
```

Projection sorting keys don't accept descending order, fill, or interpolation. Bound values are stored as typed literals, with the [Dynamic/Variant distinction](#rendering-and-unprepared-sql) described earlier. You can inspect the saved definition in `system.projections.query`. Set request options on the schema builder, not the query inside the projection.

Use `dropSkipIndex()` / `dropProjection()` on Blueprint to remove definitions. Materialize existing data or clear only its index/projection data through the schema builder. The `Schema` facade is typed as Hypervel's shared schema builder, so retrieve the builder from the ClickHouse connection when calling ClickHouse-only methods; static analysis then recognizes them:

```php
$schema = ClickHouse::connection('clickhouse')->getSchemaBuilder()->timeout(30);
$schema->materializeSkipIndex('events', 'service_set', partition: 202609);
$schema->clearProjection('events', 'by_service', partition: 202609);
```

You may also call `materializeProjection()` or `clearSkipIndex()`. These operations return `MutationResult` and default to `sync: MutationSync::AllReplicas`. Materialization waits according to `mutations_sync`, while clearing uses `alter_sync`. Neither removes the definition.

<a name="table-and-partition-maintenance"></a>
### Table and Partition Maintenance

The schema builder supports `rename()`, `attach()`, `detach()`, `exchange()`, `truncate()`, and `optimize()`. Expensive optimization is explicit: `optimize('events', partition: 202609, final: true)` requests a final merge. `deduplicate` accepts true, columns, or a trusted expression; `cleanup` requires the native engine/settings prerequisites. Don't use forced final merges as routine per-request maintenance.

Partition methods are `attachPartition()`, `detachPartition()`, `dropPartition()`, `replacePartition()`, `movePartitionToTable()`, `movePartitionToDisk()`, `movePartitionToVolume()`, `fetchPartition()`, `freezePartition()`, and `unfreezePartition()`. They share the scalar/tuple/ID/expression forms described under mutations, with bound values rather than application-side quoting. Rare server commands remain available through bound `statement()` or trusted `unprepared()`.

Use `onCluster($name)` and `timeout($seconds)` on the schema builder to select a cluster and limit waiting. Definitions can override the cluster or call `withoutCluster()` for local execution. Calling `onCluster()` without a name requires a configured cluster. Schema operations wait for all replicas where ClickHouse supports that guarantee; set a timeout to avoid an indefinite wait. Temporary tables require an active [session](#sessions).

<a name="updates-and-deletes"></a>
## Updates and Deletes

Use ordinary `update()` and `delete()` for lightweight changes. ClickHouse requires the target table name without an alias. Tables using SQL-style updates must explicitly enable `$table->lightweightUpdates()` in their schema, which materializes ClickHouse's block-number and block-offset columns. Append-only tables don't pay that storage cost by default.

```php
ClickHouse::table('events')->where('id', $id)->update(['status' => 'closed']);
ClickHouse::table('events')->where('expires_at', '<', $cutoff)->delete();
```

Both methods return `0` because ClickHouse doesn't report their affected-row count. That isn't a failure indication; Eloquent persistence remains successful when execution completes. Omitting a predicate means all rows. Joins, ordering, and limits that cannot preserve native write semantics throw instead of being ignored. `truncate()` empties the whole table regardless of an attached predicate, and rejects partition targeting.

`update()` completes on the replica that receives it. Writer-routed reads on the same connection instance observe the update: use `useWritePdo()`, enable sticky reads, or read inside that connection's session. When the connection has more than one write host, a connection that has written keeps its pool slot, and so its replica, until the coroutine ends; calling `forgetRecordModificationState()` gives this up. A different pooled connection, coroutine, request, or read endpoint may reach a replica that hasn't received it yet. When reading another replica, explicitly run `SYSTEM SYNC REPLICA` there first, or use `updateMutation(..., MutationSync::AllReplicas)` for a heavyweight update that waits for replicas. Soft deletes are updates and follow the same visibility rules.

`delete()` sets `lightweight_delete_mode='alter_update'` and `lightweight_deletes_sync=2` to wait for deletion-mask mutations on all replicas. Patch-style deletion doesn't honor that wait; it remains available through explicit SQL with `statementResult()` or `unprepared()`, with replica-local completion. `truncate()` and heavyweight mutations retain their native replica-wait behavior. These guarantees remain subject to ClickHouse's [Keeper recovery limitation](https://github.com/ClickHouse/ClickHouse/issues/23513).

For tables with projections, choose the table's `lightweight_mutation_projection_mode` of `rebuild` or `drop` before lightweight deletion, or use an explicit heavyweight deletion. The driver doesn't silently change that cost or table policy.

<a name="heavyweight-mutations"></a>
### Heavyweight Mutations

Use explicit mutations for large, preferably partition-aligned rewrites:

```php
use Hypervel\ClickHouse\Mutations\MutationSync;

$result = ClickHouse::table('events')
    ->inPartition(202609)
    ->where('tenant_id', $tenantId)
    ->timeout(30)
    ->updateMutation(['status' => 'archived'], MutationSync::AllReplicas);
```

`deleteMutation()` provides the corresponding deletion. `MutationSync` offers `Async`, `CurrentReplica`, `AllReplicas` (default), and `ActiveReplicas`. `onCluster($name)` explicitly distributes mutations or truncation; it isn't accepted on ordinary inserts/updates/deletes. `withoutCluster()` selects local execution.

Partition arguments accept ordinary scalar/tuple values, `Partition::id($id)`, or `Partition::expression($expression)` from the package root namespace. These are distinct server forms; use the one matching your partition definition.

The returned `MutationResult` provides `queryId()`, `synchronization()`, `command()`, `acknowledged()`, and `waited()`. With asynchronous execution, acknowledgement means the command was distributed or queued, not that the data rewrite finished.

To inspect or cancel a mutation, retrieve its record from the schema builder. The query ID isn't a `system.mutations` ID:

```php
$schema = ClickHouse::connection('clickhouse')->getSchemaBuilder();
$mutations = $schema->mutations('events');

// $mutationId identifies the specific mutation you want to inspect.
$schema->waitForMutation('events', $mutationId, timeout: 30);

// To cancel a mutation instead of waiting for it:
$statuses = $schema->killMutation('events', $mutationId);
```

`mutations()` returns an array of `MutationInfo` records with IDs, command, pending parts, completion flags, timestamps, and failure details. You may pass either a record or its ID to `waitForMutation()`. Never identify a mutation by SQL text or timestamp: concurrent identical commands have different IDs. These reads observe the selected writer, not every replica. Keep non-replicated mutation inspection on one server through a session or a single-endpoint connection.

Waiting requires explicit completion. An unknown ID, disappeared pending record, killed mutation, recorded failure, or timeout throws. Missing metadata doesn't prove success. Killing returns native status rows, or an empty collection when no retained mutation matches; it isn't rollback, doesn't undo already changed parts, and doesn't implicitly broadcast across a cluster.

<a name="query-events-and-errors"></a>
## Query Events and Errors

You may use `DB::listen()` and query logs as usual. The package also dispatches `Hypervel\ClickHouse\Events\QueryCompleted` with the query ID, endpoint without credentials, read/write role, summary, progress, totals, extremes, format, and setting names. Register listeners through Hypervel's event system during application boot.

The event's `waitedForInsert` property is true after an awaited or synchronous insert, false after a no-wait acknowledgement, and null for non-inserts or general SQL methods that don't apply insert settings.

Streams emit success only after complete exhaustion. Their elapsed duration includes time spent consuming rows. A late server failure emits the normal `QueryFailed` event; abandoned or canceled streams don't emit success. Bulk row/raw bodies and external-table sources aren't copied into event bindings. Finite `insert()` retains normal binding visibility.

Database execution failures use the package's `Exceptions\QueryException`, which extends Hypervel's database exception. It exposes `queryId` and `endpoint`, plus the normal SQL/bindings and `getRawSql()`. Inspect its previous exception to distinguish `ClickHouseException` (native server code), `ConnectionException` (transport/protocol failure), and `AmbiguousWriteException` (the write may have applied). A lost acknowledgement can remain ambiguous even if a subsequent retry fails before sending anything. Reconcile using your application's insert identity rather than treating the exception as proof that nothing was written.

Validation errors remain `InvalidArgumentException`; package-specific unsupported operations use `LogicException`, while inherited grammar rejections retain Hypervel's `RuntimeException`. HTTP 200 alone doesn't guarantee success. The driver also checks for late server errors.

Progress callback failures and cancellation of the calling coroutine propagate unchanged. If the response producer is canceled independently, the caller receives a `Hypervel\Coroutine\Exceptions\ChildCancellationException`. Use `getPrevious()` to inspect the original failure. Before retrying a write, check whether ClickHouse already applied it.

Avoid logging sensitive bound values; enable `mask_bindings_in_exception_messages` when needed. Explicit SQL, query logs, and `getRawSql()` can still contain application data or credentials written into DDL. Prefer deployment-managed named collections for secret-bearing engine/dictionary configuration. Package events are created only when listeners exist, and query logging should remain off unless needed for diagnostics.

<a name="materialized-views"></a>
## Materialized Views

Create a destination table first, then attach an incremental view:

```php
use Hypervel\ClickHouse\Query\Builder as QueryBuilder;
use Hypervel\ClickHouse\Schema\MaterializedViewDefinition;
use Hypervel\ClickHouse\Schema\SqlSecurity;

ClickHouse::connection('clickhouse')->getSchemaBuilder()->createMaterializedView(
    'events_by_minute',
    fn (MaterializedViewDefinition $view) => $view
        ->to('event_minutes')
        ->sqlSecurity(SqlSecurity::Definer)
        ->as(fn (QueryBuilder $query) => $query
            ->from('events_ingest')
            ->selectRaw('tenant_id, toStartOfMinute(occurred_at) AS minute, countState() AS requests')
            ->groupBy('tenant_id', 'minute')),
);
```

The destination's `requests` column must store `AggregateFunction(count)`, with an engine/ordering suitable for aggregate states. Read totals using `countMerge(requests)`. Incremental views process inserted blocks; they don't continuously recompute arbitrary changes to source tables.

Alternatively, omit `to()` and let the view own its storage. Configure it with `engine()`, `orderBy()`, `primary()`, `partitionBy()`, `sampleBy()`, and `ttl()`. A view with a TO destination cannot also own storage. Calling `as()` captures the SELECT, so later changes to that query builder don't alter the definition. Its values are bound when the view is created.

<a name="refreshable-views"></a>
### Refreshable Views

Refreshable views use `refreshEvery('1 MINUTE', offset: '10 SECOND')` or `refreshAfter('1 MINUTE')`. `randomizeFor()`, `dependsOn()`, and `append()` configure native scheduling/dependencies and append rather than replacement. `empty()` skips initial refresh. Use native `SYSTEM REFRESH VIEW` / `SYSTEM WAIT VIEW` SQL for explicit refresh control.

Use `settings()` for a view's owned storage, `querySettings()` for its SELECT, and `refreshSettings()` for its refresh schedule. To set a timeout or cluster for creation, use the schema builder rather than the embedded query.

<a name="security-and-initial-data"></a>
### Security and Initial Data

`sqlSecurity()` accepts `SqlSecurity::Definer`, `Invoker`, or `None`; ClickHouse validates which modes apply. `definer($user)` chooses a quoted username. Explicit Definer without a username selects CURRENT_USER. Don't assume an omitted security clause has that meaning for incremental views: `ignore_empty_sql_security_in_create_view_query` affects it. Configure security deliberately.

`populate()` uses ClickHouse's atomic **local** snapshot for plain incremental creation over MergeTree-family and Memory sources. That guarantee doesn't cover other sources, replace forms, remote replicas, or distributed writes. In a Replicated database, owned Replicated-family storage additionally requires `database_replicated_allow_heavy_create`; TO views and non-replicated owned engines aren't subject to that restriction. Plan backfills and concurrent ingestion accordingly.

Use `createOrReplaceMaterializedView()` for native replacement and normal schema `drop()` / `dropIfExists()` to remove a view. Native restrictions remain server errors; replacement isn't a package-managed backfill workflow.

<a name="dictionaries-and-named-collections"></a>
## Dictionaries and Named Collections

Define lookup keys and attributes independently of table-column modifiers:

```php
use Hypervel\ClickHouse\Schema\DictionaryDefinition;
use Hypervel\ClickHouse\Types\Type;

ClickHouse::connection('clickhouse')->getSchemaBuilder()->createDictionary('services_dict', function (DictionaryDefinition $dictionary): void {
    $dictionary->primaryKey('id', Type::uint64());
    $dictionary->column('name', Type::string())->default('unknown');
    $dictionary->source("CLICKHOUSE(DB 'analytics' TABLE 'services')");
    $dictionary->layout('HASHED()');
    $dictionary->lifetime(min: 60, max: 300);
});
```

The local source authenticates as `default` unless USER is supplied; it doesn't inherit the creating connection's account. The example requires that account to read `analytics.services`. Prefer named collections for source credentials rather than putting passwords in migrations.

Repeated `primaryKey()` calls create a complex key in column declaration order. Attributes support literal `default()` values and independent `expression($sql, $bindings)` values, plus `hierarchical()`, `bidirectional()`, `injective()`, and `isObjectId()`. Use `range($minColumn, $maxColumn)` for range layouts. Source/layout strings, lifetime, settings, and native restrictions are checked by ClickHouse.

`createOrReplaceDictionary()` replaces a definition; `dropDictionary()` / `dropDictionaryIfExists()` remove it. Named collections are server-wide and use `createNamedCollection($name, $values)`, `alterNamedCollection($name, $changes, $deletes)`, and `dropNamedCollection($name)`. Their native privileges are required; the driver doesn't grant them or include deployment-managed collections in schema dumps.

<a name="dictionary-source-queries"></a>
### Dictionary Source Queries

SQL in a dictionary source's `QUERY`, `WHERE`, or `INVALIDATE_QUERY` runs in the source account's session. The source's `DB` option qualifies its main `TABLE`; it doesn't select a database for that SQL. Qualify physical table and lookup names, such as `analytics.services`, when they need to follow the destination database and restore order in a portable schema dump. Unqualified names stay unchanged.

<a name="kafka-ingestion"></a>
## Kafka Ingestion

A native Kafka table can feed the same materialized-view API:

```php
Schema::connection('clickhouse')->create('events_queue', function (Blueprint $table): void {
    $table->uint64('id');
    $table->engine('Kafka');
    $table->settings([
        'kafka_broker_list' => 'broker:9092',
        'kafka_topic_list' => 'events',
        'kafka_group_name' => 'analytics-events',
        'kafka_format' => 'JSONEachRow',
        'kafka_num_consumers' => 1,
        'kafka_commit_every_batch' => 0,
    ]);
});
```

Attach a materialized view to move those rows into a suitably defined MergeTree destination. Configure broker authentication and malformed-message handling deliberately. `kafka_handle_error_mode='stream'` exposes `_error` and `_raw_message` so a view can retain rejected input instead of silently discarding it.

The Kafka engine can commit offsets before the destination rows reach disk. To reduce the risk of losing rows on power failure, enable the [MergeTree sync settings](#acknowledgement-and-retries) on every local destination, including tables populated by chained materialized views. These settings cannot protect rows when the offset is committed before insertion, as can happen with `kafka_commit_every_batch=1` when Kafka stores the offsets. See [Kafka data durability](https://clickhouse.com/docs/reference/engines/table-engines/integrations/kafka#data-durability).

When writing to a Kafka table, ClickHouse 26.11 can report success even if the broker never receives the messages. [ClickHouse 26.12 and later](https://github.com/ClickHouse/ClickHouse/issues/111825) report delivery failures. What a successful delivery confirms depends on the producer's `acks` setting.

For standard ingestion without application-specific processing, choose an external service:

- **ClickPipes:** managed ingestion when using ClickHouse Cloud.
- **Official Kafka Connect Sink:** purpose-built ClickHouse integration with optional exactly-once mode. Explicitly set `exactlyOnce=true` (default false), retain durable KeeperMap state, disable connector buffering, and use synchronous inserts or `async_insert=1,wait_for_async_insert=1`. Self-hosted clusters may need `keeperOnCluster`. Manual offset rewinds require coordinated KeeperMap repair. Follow the [connector configuration](https://clickhouse.com/docs/integrations/connectors/data-ingestion/kafka/kafka-clickhouse-connect-sink) and [delivery design](https://github.com/ClickHouse/clickhouse-kafka-connect/blob/main/docs/DESIGN.md).
- **Redpanda Connect:** useful when its deployment model and Bloblang transformations fit your stack. Its [delivery contract is at-least-once](https://docs.redpanda.com/connect/guides/delivery_semantics/); destinations must tolerate replay. Its [`sql_insert` output](https://docs.redpanda.com/connect/components/outputs/sql_insert/) supports ClickHouse, batching, and parallelism. Benchmark the actual rows/batches against the purpose-built sink instead of assuming equivalent throughput.

For application/domain processing, use an application-owned Kafka consumer: decode and validate a bounded batch, perform an awaited insert with stable source identities and a replay-tolerant table design, then acknowledge its offsets. Never acknowledge first or use `insertRowsWithoutWaiting()` at that boundary. If using a deduplication token, derive it from an exactly reproducible batch; repartitioning or changing batch boundaries mustn't reuse it for different input. A crash between insertion and acknowledgement causes redelivery, so idempotence is still required.

These consumers/connectors are deployed separately. The database driver doesn't own broker consumption, offset tracking, or pipeline orchestration.

<a name="introspection-and-database-commands"></a>
## Introspection and Database Commands

You may inspect the database with Hypervel's `getTables()`, `getViews()`, `getColumns()`, `getIndexes()`, and existence checks. ClickHouse databases correspond to schema names. Omitting the listing filter includes user databases; `getCurrentSchemaListing()` selects the configured database. Listings include external tables even when their data cannot be cleared by a test reset.

For ClickHouse-specific information, use the additional metadata methods:

```php
$schema = ClickHouse::connection('clickhouse')->getSchemaBuilder()->timeout(10);
$table = $schema->describeTable('events');
$columns = $schema->describeColumns('events');
$projections = $schema->projections('events');
$dictionaries = $schema->dictionaries('analytics');
```

`TableInfo` retains the engine/full engine clause, keys, canonical CREATE, TTL/settings, columns, skipping indexes, projections, and nullable exact row/byte estimates. Size estimates remain decimal strings; common framework integer fields return null when they can't represent the value. `ColumnInfo` retains its parsed `Type`, default kind/expression, comment, codec, and TTL. Dictionary metadata includes declared types and observed loading/failure state without forcing a load.

Primary indexes are non-unique and marked sparse only when the table has a sorting key. Skipping indexes retain their native type. Detailed metadata is subject to the server's query-size and parser limits. Metadata reads use the writer, aren't retried, and aren't cached between operations.

Index `columns` contains the complete list of plain column names, or an empty list when any key is an expression. `key_columns` preserves key positions with null for expressions. Use `hasIndex` with an index name to find an expression index; column-list lookup accepts only plain names. Full SQL expressions are available through `describeTable()->primaryKey` and each entry's `expression` in `describeTable()->skipIndexes`.

Normal `db:show`, `db:table`, `db:monitor`, and `db:wipe` use these APIs. Wiping respects the selected database and view distinction: use `--drop-views` when views must also be removed. Dependencies are ordered before deletion; retained dependent objects aren't silently dropped and native dependency guards remain enabled.

<a name="migration-ledgers"></a>
### Migration Ledgers

Run `migrate --database=clickhouse` to store migration history in ClickHouse. The migration table contains `migration String` and `batch UInt64`, uses the configured `migrations_engine`, and is ordered by `(batch, migration)`. Normal migrate, rollback, refresh, and fresh commands use the same driver.

You can keep the ledger on a relational connection instead and set a migration's `$connection` to `clickhouse`. The command's selected connection owns the ledger; the migration's connection owns its DDL. `migrations_connection` remains Hypervel's pool-to-direct connection redirection, not a second ledger selector.

A clustered ledger needs both distributed metadata and replicated data: for example, ON CLUSTER or a Replicated database together with ReplicatedMergeTree storage, or a suitable Cloud shared setup. A Replicated database alone doesn't replicate ordinary MergeTree rows. Configure `migrations_engine` for that topology; the package doesn't infer it from your hosts.

<a name="portable-schema-dumps"></a>
### Portable Schema Dumps

You may create a schema dump with Hypervel's usual command:

```sh
php artisan schema:dump --database=clickhouse
php artisan schema:dump --database=clickhouse --without-migration-data
```

Migrations can load the dump without `clickhouse-client`. Loading waits for each statement to finish across replicas, like other schema operations, bounded by the connection's `timeout`. It contains native definitions in dependency order and, unless omitted, the migration history. It isn't a backup of your application data. References to the dumped database are changed to the destination database when loaded, including supported dictionary-source queries. External databases and remote sources remain unchanged. Materialized views recreate their owned storage; named collections must already exist.

Every dump requires the server setting `display_secrets_in_show_and_select=1` and the `displaySecretsInShowAndSelect` privilege, including schemas without credentials. Without them, the driver cannot verify that ClickHouse hasn't hidden a value needed to restore the schema. The setting defaults off and may not be available on a managed service. If these checks fail, an existing dump is left untouched.

> [!WARNING]
> Dumps and SQL logs/events produced while loading them can contain inline credentials. Protect these files and prefer named collections for credentials.

Qualify physical names inside dictionary source SQL as described above. If an overridden endpoint or named collection makes a source's locality unknown and it needs retargeting, dumping fails with the dictionary name. Remove redundant same-server endpoint overrides, or keep the relevant remote database/query configuration in its deployment-owned named collection without changing its meaning.

Prefer `table.column` or an explicit alias over a database-prefixed column expression when aliases, nested fields, or derived sources make the meaning ambiguous. The dump refuses unsafe retargeting rather than guessing. Dynamic/computed dependencies and external prerequisites remain deployment responsibilities. Existing handwritten SQL files are executed unchanged, statement by statement.

<a name="performance"></a>
## Performance

Start with the table and workload: put common tenant/time filters in a suitable sorting key, select only needed columns, and batch ingestion. Use `stream()` / `cursor()` for large scans rather than retaining every row. Increase pool concurrency only while throughput improves; more concurrent queries can increase latency once the server or PHP worker is CPU-bound. Keep query logging and expensive listeners off the normal ingestion path.

For already-batched uploads, compare `InsertOptions::make()->synchronous()` with the default awaited asynchronous mode. Async buffering helps combine small inserts, but its buffering delay still counts toward acknowledgement latency. Don't switch to no-wait insertion just to improve a benchmark: it provides a weaker guarantee.

<a name="testing"></a>
## Testing

ClickHouse works with Hypervel's native database assertions, migrations, factories, and reset traits; it doesn't need a separate application testing API.

| Arrangement | Traits and connection lists |
| --- | --- |
| Rebuild ClickHouse schema per test | `DatabaseMigrations` with migrations targeting ClickHouse |
| Retain schema and clear rows | `DatabaseTruncation`, with ClickHouse in `connectionsToTruncate` |
| Refresh a transactional database alongside ClickHouse | `RefreshDatabase` + `DatabaseTruncation`, with disjoint transaction/truncation connection lists |
| Existing transactional schema alongside ClickHouse | `DatabaseTransactions` + `DatabaseTruncation`, with the same separation |

For example, an application using PostgreSQL as its default database can configure its test class as follows:

```php
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\RefreshDatabase;

class AnalyticsTest extends TestCase
{
    use DatabaseTruncation;
    use RefreshDatabase;

    protected array $connectionsToTransact = ['pgsql'];

    protected array $connectionsToTruncate = ['clickhouse'];
}
```

Register migrations for both databases and explicitly target ClickHouse in its migrations. Never put ClickHouse in `connectionsToTransact`: transaction-based `RefreshDatabase` cannot roll it back and throws. Don't combine truncation with `DatabaseMigrations` or `LazilyRefreshDatabase`.

Hybrid tests seed each connection after its own reset, not through the shared automatic `#[Seed]` and `#[Seeder]` attributes. Use `afterRefreshingDatabase()` for transactional seeds and `afterTruncatingDatabase()` for subsequent ClickHouse resets; initial migration setup must seed ClickHouse too. Testbench's `defineDatabaseSeeders()` is available for its initial setup. This preserves native lifecycle order instead of clearing one database's newly seeded data through another strategy.

<a name="parallel-isolation"></a>
### Parallel Isolation

Hypervel automatically rewrites and prepares only `database.default` for parallel testing. If ClickHouse is default, its native database-creation path works once the bootstrap database exists. If it is non-default, your test setup must configure and create its separate worker database before migration/reset traits run.

Use the runner's `{database}_test_{TEST_TOKEN}` convention, preserve the assigned token, and honor `HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES`. Resolve a connection URL before replacing its database; don't leave a URL or read/write database override that routes back to a shared database. Configure this before provider boot, and use a separate bootstrap connection to an existing database for creation. Never share an application or production database with destructive tests.

Use unique object names and clean up after each test unless a database reset trait handles that for you. External fixtures, such as Kafka topics, also need separate names for each worker.

<a name="resetting-table-data"></a>
### Resetting Table Data

The native `DatabaseTruncation` trait resets selected tables with table-owned disk storage, plus Memory and KeeperMap tables. This includes materialized-view inner tables, ordinary Distributed spools, and owned `File(CSV)` storage. Known-empty tables need no truncate request. Buffer tables throw a clear exception because they can hold rows but don't support truncation.

External stores and read-through tables aren't cleared automatically. Your fixtures own Kafka topics and offsets, Redis, object storage, explicit-path File data, and alias targets. Use `exceptTables` and explicit `ClickHouse::connection('clickhouse')->getSchemaBuilder()->truncate(...)` where native truncation fits your fixture's cleanup. A failed reset can follow earlier successful truncations; it fails the test rather than claiming all data was cleared. Verify the ownership metadata when deploying Cloud-specific engines.

<a name="known-issues"></a>
## Known Issues

- **Dynamic parameters:** Explicit `Dynamic` parameters can change values. Bind concrete types such as `Int64` or `String` instead. See [ClickHouse #118382](https://github.com/ClickHouse/ClickHouse/issues/118382).
- **Polymorphic Map parameters:** A bound Map containing `Variant`, `Dynamic`, `Geometry`, or `JSON` in its key/value types fails with code 53. Use a concrete type such as `Map(String, Point)`, or explicitly render the query with `toRawSql()` and execute it through `unprepared()`. Array/Tuple-root parameters and row inserts aren't affected by this bug. See [ClickHouse #109662](https://github.com/ClickHouse/ClickHouse/issues/109662).
- **Per-request profiles:** The `profile` setting is rejected because ClickHouse can allow a per-request profile to override completion and insert-acknowledgement settings. Assign profiles to database users or pass individual settings instead. See [ClickHouse #118396](https://github.com/ClickHouse/ClickHouse/issues/118396).
