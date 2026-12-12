# Query builder benchmarks

This developer-only harness times building a query and compiling it to SQL, without running it. Every query an application sends pays this cost before the database sees it. It is not an application command or part of the PHPUnit suite.

See [recorded measurements](results.md).

Run from the components root on an idle machine:

```shell
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/QueryBuilder/benchmark.php
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/QueryBuilder/benchmark.php --scenarios=select-where-id,where-in-100 --json
```

Each scenario is a tight loop over one query. `--scenarios` accepts comma-separated names. `--samples` sets the number of timed samples (default 7) and `--sample-ms` their length (default 200); `--operations` fixes the loop count instead. The table shows nanoseconds per query (median, minimum and maximum of the samples) and the peak heap one query adds.

The queries are built on a MySQL connection that is never opened: compiling SQL needs the grammar, not the database.

## Coverage

| Scenarios | Purpose |
|---|---|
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

## Comparing revisions

Run the same script in independently installed baseline and modified worktrees with the same PHP build and settings. Start a new process for each run, alternate which worktree goes first, and compare the medians of at least five runs each. A file changed in the last two seconds is not cached by OPcache and runs slower, so wait before timing a tree you have just edited.
