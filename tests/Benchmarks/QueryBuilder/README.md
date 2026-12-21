# Query builder benchmarks

This developer-only harness times building a query, compiling it to SQL and the builder's own work around running it, without the database. Every query an application sends pays this cost on top of the database's. It is not an application command or part of the PHPUnit suite.

See [recorded measurements](results.md).

Run from the components root on an idle machine:

```shell
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/QueryBuilder/benchmark.php
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/QueryBuilder/benchmark.php --scenarios=select-where-id,where-in-100 --json
```

Each scenario is a tight loop over one query. `--scenarios` accepts comma-separated names. `--samples` sets the number of timed samples (default 7) and `--sample-ms` their length (default 200); `--operations` fixes the loop count instead. The table shows nanoseconds per query (median, minimum and maximum of the samples) and the peak heap one query adds.

The queries are built on a MySQL connection that is never opened: compiling SQL needs the grammar, not the database. The `read-*` and `write-*` scenarios run their statements on a connection that answers every statement at once (`Fixtures/ReturnsAtOnce.php`), so the builder's read and write methods are timed and the database is not. A scenario whose name ends in `-pgsql` or `-sqlite` runs on that driver's connection and grammar; those exist only where the driver's own code differs.

The `connection-*` scenarios are the exception: they run real statements on an in-memory SQLite table of 100 rows, so what the connection adds on top of PDO is timed. Swoole's SQLite hook is off while they run, since inside a coroutine it sends every SQLite step to a thread pool.

## Coverage

| Scenarios | Purpose |
|---|---|
| `wrap-first`, `wrap-column`, `wrap-qualified`, `wrap-own-segments` | Wrap a column on a new grammar, then measure plain and qualified names and a subclass overriding `wrapSegments()` on reused grammars |
| `select-ten-columns` | Select ten named columns by primary key |
| `select-where-id` | A new builder, `from()`, one `where()` and `toSql()`: the smallest query an application sends |
| `select-three-wheres` | Three `where` clauses, an `orderBy` and a `limit` |
| `select-three-wheres-own-builder` | Three `where` clauses on a builder subclass, which keeps every check in `where()` |
| `select-where-checked` | Two `where` clauses on a boolean and a null, which `where()` cannot add directly |
| `select-with-bindings` | The smallest select with its `getBindings()`, which every executed select reads |
| `select-where-array`, `select-where-nested` | `where([...])` with two pairs, and a `where()` closure with two conditions; each builds a nested builder |
| `select-where-sub` | `whereIn()` with a sub-select |
| `select-where-json` | A `where` on a JSON path |
| `select-aliases` | An aliased table and two aliased columns |
| `select-join`, `select-join-closure` | One join, and a join whose closure adds a condition |
| `select-group-having` | `groupBy()` with `having()` |
| `select-union` | A union with an `orderBy` and a `limit` |
| `where-in-15`, `where-in-100`, `where-in-1000` | `whereIn()` with that many integers, which binds each value |
| `where-integer-in-raw-15`, `where-integer-in-raw-100`, `where-integer-in-raw-1000` | `whereIntegerInRaw()`, which eager loads on integer keys use |
| `where-integer-in-raw-nested-100` | The same with each key in an array of its own, as a list of rows gives them |
| `insert-100-rows` | Compiling an insert of 100 rows with eight columns each |
| `insert-100-rows-expression` | The same with a raw expression as each row's last value |
| `insert-100-rows-own-parameter` | The same on a grammar with its own `parameter()`, which is asked about every value |
| `read-get`, `read-first`, `read-find`, `read-value`, `read-exists` | One row read with each method, from a query with a `where` and an `orderBy` (`find()` has neither) |
| `read-pluck`, `read-pluck-keyed`, `read-pluck-aliased` | `pluck()` of a column, of a column keyed by another, and of a qualified column with an alias |
| `read-count`, `read-max` | An aggregate, which runs on a copy of the query |
| `read-paginate`, `read-simple-paginate`, `read-cursor-paginate` | One page of 50 with each paginator, built through the container as an application's are |
| `read-chunk`, `read-chunk-by-id` | One chunk of each kind |
| `read-cursor`, `read-cursor-100` | A cursor over one row and over 100 |
| `read-cursor-100-after-query` | The same 100 rows with an after-query callback, which every row is passed through |
| `read-get-own-builder`, `read-count-own-builder` | `get()` and `count()` on a builder subclass, which keeps every overridable step |
| `clone-without-own-clause` | `cloneWithout()` of a property only a builder subclass has |
| `where-in-100-own-builder` | `whereIn()` with 100 integers on a builder subclass, whose `castBinding()` is called for every value |
| `write-insert`, `write-insert-100` | `insert()` of one row and of 100 rows with eight columns each |
| `write-insert-100-expression` | The same 100 rows with a raw expression as one value of each |
| `write-insert-100-own-builder` | The same 100 rows on a builder subclass |
| `write-insert-get-id` | `insertGetId()` of one row, which a new model's `save()` runs |
| `write-update`, `write-update-pgsql`, `write-update-sqlite` | `update()` of three columns with a `where` on the key |
| `write-update-json`, `write-update-json-pgsql`, `write-update-json-sqlite` | `update()` of a JSON path and a column |
| `write-update-sub` | `update()` with a query as a value |
| `write-update-join` | `update()` on a query with a join |
| `write-update-limit`, `write-update-limit-pgsql`, `write-update-limit-sqlite` | `update()` with an `orderBy` and a `limit`, which PostgreSQL and SQLite rewrite around a row identifier |
| `write-update-from-pgsql` | PostgreSQL's `updateFrom()` with a join |
| `write-increment` | `increment()` of one column |
| `write-update-or-insert` | `updateOrInsert()` for a row that exists: an `exists()` and an `update()` |
| `write-upsert`, `write-upsert-pgsql`, `write-upsert-sqlite` | `upsert()` of one row that updates three columns |
| `write-upsert-100` | `upsert()` of 100 rows that updates two columns |
| `write-delete`, `write-delete-join` | `delete()` with a `where` on the key, and on a query with a join |
| `write-delete-limit`, `write-delete-limit-pgsql`, `write-delete-limit-sqlite` | `delete()` with an `orderBy` and a `limit` |
| `raw-sql`, `raw-sql-pgsql` | `toRawSql()` of a select with two integer bindings |
| `raw-sql-where-in-100` | `toRawSql()` of a `whereIn()` with 100 integers |
| `select-where-json-pgsql` | A `where` on a JSON path, compiled by the PostgreSQL grammar |
| `select-full-text-pgsql` | `whereFullText()` on two columns, compiled by the PostgreSQL grammar |
| `connection-select` | `select()` of one row by its key, with one binding |
| `connection-select-read-handle` | The same on a connection that has a read handle of its own |
| `connection-select-own-connection` | The same on a connection subclass with its own `runQueryCallback()`, which keeps `run()` and its callback |
| `connection-select-session-configurator` | The same with a session configurator registered, which every handle a statement asks for is checked against |
| `connection-select-in-100`, `connection-select-in-100-strings`, `connection-select-in-100-nulls` | `select()` with 100 bindings: integers, strings, and nulls, which no shortcut in `bindValues()` serves |
| `connection-update`, `connection-update-own-connection` | `update()` of one row with two bindings, and the same on the connection subclass |
| `connection-insert` | `insert()` of one row with three bindings |
| `connection-cursor`, `connection-cursor-100` | `cursor()` read to its end, over one row and over 100 |

## Comparing revisions

Run the same script in independently installed baseline and modified worktrees with the same PHP build and settings. Start a new process for each run, alternate which worktree goes first, and compare the medians of at least five runs each. A file changed in the last two seconds is not cached by OPcache and runs slower, so wait before timing a tree you have just edited.
