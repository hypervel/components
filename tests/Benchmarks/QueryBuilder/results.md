# Query builder measurements

Building a query and compiling it to SQL takes 32% to 75% less time. The smallest select goes from 6.9 to 4.2 µs, a `whereIn()` with 100 values from 30.3 to 11.5 µs, and an insert of 100 rows from 72.6 to 23.0 µs. The inputs the shortcuts cannot serve gain 19% to 49%.

## What changed

The SQL and the bindings are the same. The work removed is the Collection pipelines, closures and regular expressions the builder and grammar ran for every query:

- `compileWheresToArray()`, `compileOrdersToArray()`, `columnize()`, `cleanBindings()` and `compileInsert()` use plain loops.
- `compileComponents()` calls the grammar's own clause compilers by name. A component only a subclass compiles is still found by its name.
- `concatenate()` joins its segments in one loop, and `removeLeadingBoolean()` cuts a leading `and ` or `or ` without the regular expression, which stays for anything else.
- `wrapSegments()` wraps a single segment directly.
- `MySqlGrammar::comparisonParameter()` no longer builds a closure for every comparison.
- `parameterize()` writes the placeholders for a list of bound values in one step, and a list that holds an expression in one loop with no method call per bound value. A grammar with its own `parameter()` or `isExpression()` is asked about each value as before.
- `addBinding()` casts only the values it adds, and `setBindings()` casts what it stores. Before, every array added cast all earlier bindings again. `mergeWheres()` adds its bindings through `addBinding()`.
- `whereIn()` counts nested values without building a flattened copy.
- `whereIntegerInRaw()` reads its values in one loop and flattens a nested value where it stands.

## Method

Measured December 12, 2026, on an idle Linux x86-64 machine with six logical processors reporting Intel Core i7-7700 at 3.60 GHz.

- Before: components `eff56c3de`.
- After: the same query builder and grammar code with the changes above.
- Both worktrees had independent installs with equal dependency versions.

PHP 8.5.13, CLI OPcache enabled, JIT disabled, each process pinned to one core. Each figure is the median of five processes per revision, alternating which revision ran first. Each process took seven 200 ms samples per scenario and reported their median. Ranges are the lowest and highest of the five processes.

## Results

Microseconds per query.

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `select-where-id` | 6.86 (6.61–7.05) | 4.21 (4.17–4.29) | −38.7% |
| `select-three-wheres` | 12.09 (11.90–12.61) | 8.18 (8.07–8.38) | −32.3% |
| `where-in-15` | 11.84 (11.55–11.88) | 5.22 (5.06–5.30) | −55.9% |
| `where-in-100` | 30.28 (29.84–30.65) | 11.46 (11.30–11.66) | −62.1% |
| `where-in-1000` | 214.52 (213.53–216.37) | 71.53 (70.87–72.00) | −66.7% |
| `where-integer-in-raw-15` | 8.52 (8.31–8.55) | 4.00 (3.98–4.04) | −53.0% |
| `where-integer-in-raw-100` | 19.96 (19.81–20.24) | 6.68 (6.49–6.76) | −66.5% |
| `where-integer-in-raw-1000` | 136.54 (134.98–140.52) | 33.63 (33.30–33.89) | −75.4% |
| `insert-100-rows` | 72.55 (72.20–73.03) | 23.02 (22.68–23.19) | −68.3% |

The inputs the shortcuts cannot serve:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `where-integer-in-raw-nested-100` | 30.85 (30.27–31.18) | 15.63 (15.26–16.18) | −49.3% |
| `insert-100-rows-expression` | 82.13 (80.69–83.03) | 50.34 (50.08–51.60) | −38.7% |
| `insert-100-rows-own-parameter` | 90.12 (88.96–90.46) | 73.20 (72.43–74.73) | −18.8% |

With the JIT in function mode the twelve scenarios change by −30% to −78% (three processes per revision).

Whole queries and requests, measured the same way with the Eloquent and Http suites:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `query-1` (Eloquent) | 62.15 (60.20–62.89) | 58.68 (58.57–60.32) | −5.6% |
| `query-100` (Eloquent) | 156.12 (154.77–168.41) | 153.80 (150.08–155.03) | −1.5% |
| `eager-load-belongs-to-50` (Eloquent) | 149.88 (146.73–153.66) | 137.64 (133.74–141.42) | −8.2% |
| `request-chirps-page` (Http) | 796.41 (790.79–817.35) | 792.56 (777.71–801.30) | −0.5% |
| `request-chirp` (Http) | 407.40 (402.23–413.08) | 405.14 (393.67–419.17) | −0.6% |

The two requests run three and two queries, so they change by a few microseconds, which is inside their spread.

## Checked and dropped

- `wrap()` passing a name without a dot straight to `wrapSegments()` in place of `explode()`: 248 ns either way.
- A list with an expression left to `parameter()` after the check for one: `insert-100-rows-expression` gained 12% in place of 39%.
- A nested list in `whereIntegerInRaw()` sent back through `Arr::flatten()` and `Arr::whereNotNull()` as a whole: `where-integer-in-raw-nested-100` gained 9% in place of 49%.

## Joins, havings, JSON paths, bindings and `where()`

A second pass over building and compiling selects, on top of the changes above. Joins, `having` clauses, unions and a select read with its bindings take 18% to 35% less time, a `where` on a JSON path 37% less, and a plain `where()` 0.4 to 0.6 µs less.

### What changed

The SQL and the bindings are the same.

- `Builder::getBindings()` gathers the bindings in two loops. A nested value is still flattened. Every executed select, every join and every sub-select reads them.
- `compileJoins()` and `compileHavings()` use plain loops.
- `wrapJsonPath()` wraps its segments in a loop and runs its regular expression only for a path with a quote. `wrapJsonPathSegment()` runs its own only for a segment that ends in `]`.
- `MySqlGrammar::whereRowValues()` builds no closure per call.
- `Builder::where()` adds a column name compared with an integer, a float or a string by `=`, `<`, `>`, `<=`, `>=`, `<>`, `!=`, `like`, `not like`, `ilike` or `not ilike` directly. Such a call passes every check in `where()` unchanged. The checks are overridable methods, so only `Builder` itself and `JoinClause`, which inherit them all, do this. Any other builder class keeps every check.
- `invalidOperator()` and `isBitwiseOperator()` lower-case the operator once, and `where()` looks for a JSON path only when the value is a boolean.

### Method

Measured December 12, 2026, on the same machine and PHP settings as above.

- Before: components `cfdc6a79e`.
- After: the same code with the changes of this section.

Each figure is the median of five processes per revision, seven for the two inputs the shortcut does not serve.

### Results

Microseconds per query.

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `select-where-id` | 4.19 (4.17–4.26) | 3.61 (3.60–3.69) | −13.9% |
| `select-three-wheres` | 8.17 (7.96–8.34) | 7.02 (6.80–7.15) | −14.1% |
| `select-with-bindings` | 5.41 (5.39–5.53) | 4.17 (4.10–4.26) | −22.9% |
| `select-where-array` | 8.23 (8.17–8.45) | 6.97 (6.92–6.99) | −15.3% |
| `select-where-nested` | 10.30 (10.19–10.67) | 8.58 (8.49–8.70) | −16.7% |
| `select-where-sub` | 13.08 (12.91–13.24) | 12.58 (12.42–12.71) | −3.8% |
| `select-where-json` | 9.11 (9.09–9.24) | 5.72 (5.63–5.75) | −37.2% |
| `select-join` | 11.30 (11.02–11.45) | 8.36 (8.09–8.66) | −26.1% |
| `select-join-closure` | 14.63 (14.53–15.14) | 9.45 (9.09–9.56) | −35.4% |
| `select-group-having` | 7.01 (6.98–7.27) | 5.60 (5.50–5.62) | −20.1% |
| `select-union` | 12.52 (12.32–12.70) | 10.25 (10.16–10.40) | −18.2% |
| `select-aliases` | 4.55 (4.51–4.66) | 4.57 (4.55–4.72) | +0.4% |

Nothing was changed for aliased names, so `select-aliases` is level.

The inputs the `where()` shortcut does not serve:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `select-three-wheres-own-builder` | 7.27 (7.08–7.53) | 7.37 (7.28–7.44) | +1.4% |
| `select-where-checked` | 5.64 (5.46–5.78) | 5.75 (5.65–5.93) | +2.1% |

Both are inside the spread of their runs.

With the JIT in function mode the eleven changed scenarios move by −10% to −41% (three processes per revision), `select-three-wheres-own-builder` by −5.2% and `select-where-checked` by −3.7%.

Whole queries and requests, with the Eloquent and Http suites:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `query-1` (Eloquent) | 60.15 (59.50–64.05) | 58.84 (58.41–65.61) | −2.2% |
| `eager-load-belongs-to-50` (Eloquent) | 139.27 (136.32–153.40) | 138.88 (136.16–140.71) | −0.3% |
| `request-chirps-page` (Http) | 790.92 (783.51–809.37) | 786.03 (783.58–813.19) | −0.6% |
| `request-chirp` (Http) | 395.18 (389.69–399.10) | 391.45 (386.79–404.60) | −0.9% |

All four are inside their spread.

### Checked and dropped

- A per-class answer in place of the two class names, so that any builder class that inherits the checks is served: a class with its own check then paid for the lookup that refused it, 4.7% on `select-three-wheres-own-builder`, about 0.1 µs per `where()`.
- The shortcut for the base class only, without `JoinClause`: `select-join-closure` gained 26% in place of 35%.
- A split of an aliased name without the regular expression: the expression accepts any whitespace and letter case around `as`, so a cheaper split would need it as a fallback.

## The builder's read methods

A third pass, over what the builder does around a select once it is built. Reading one row takes 13% to 23% less time, an aggregate 31% to 33% less, a page 12% to 34% less, and a cursor over 100 rows 73% less. The statements run on a connection that returns its rows at once, so the database is not in these figures.

### What changed

The SQL, the bindings and the results are the same.

- `get()` on `Builder` itself sets its columns, applies the before-query callbacks, prepares the query and runs the select once. Before, `get()`, `runSelect()` and `toSql()` each applied the callbacks and prepared the query, so one select did both three times, inside a closure handed to `onceWithColumns()`. Those methods are overridable, so any other builder class still goes through them. `pluck()` runs its select the same way.
- `value()`, `rawValue()`, `soleValue()`, `pluck()`, the aggregates and the pagination count set and restore the fetch arguments in place, with no closure per call.
- The aggregates, the pagination count and the keyset isolation copy the query once in place of twice. `cloneWithout()` and `cloneWithoutBindings()` are overridable, so a builder subclass still calls both.
- `cloneWithout()` resets the builder's own clauses by name and asks reflection only about any other property.
- `prepareForSelect()` returns at once for a query with no keyset conditions and no keyset sort.
- `cursor()` on `Builder` itself yields a row as it is while no after-query callback is registered. Before, every row was wrapped in a collection to be passed through the callbacks.
- `ensureOrderForCursorPagination()`, `withoutSelectAliases()` and `stripTableForPluck()` use loops and string functions in place of collections, closures and a regular expression, and the cursor paginator's parameters are read with `array_column()`.

### Method

Measured December 12, 2026, on the same machine and PHP settings as above.

- Before: components `5e36f3459`.
- After: the same code with the changes of this section.

Each figure is the median of five processes per revision. Five scenarios had seven: the three cursor ones, `read-get-own-builder` and `read-exists`.

### Results

Microseconds per statement.

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `read-get` | 5.16 (5.09–5.29) | 4.47 (4.39–4.56) | −13.3% |
| `read-first` | 5.76 (5.59–5.91) | 4.93 (4.83–4.96) | −14.4% |
| `read-find` | 5.60 (5.51–5.69) | 4.75 (4.63–4.86) | −15.2% |
| `read-value` | 6.38 (6.17–6.40) | 5.26 (5.13–5.40) | −17.5% |
| `read-pluck` | 6.59 (6.47–6.88) | 5.08 (5.04–5.16) | −23.0% |
| `read-pluck-keyed` | 7.29 (7.11–7.58) | 5.73 (5.59–5.98) | −21.4% |
| `read-pluck-aliased` | 7.73 (7.66–7.87) | 6.12 (6.07–6.20) | −20.9% |
| `read-count` | 8.48 (8.25–8.70) | 5.84 (5.78–6.12) | −31.2% |
| `read-max` | 8.63 (8.35–8.95) | 5.78 (5.73–6.44) | −33.0% |
| `read-paginate` | 26.02 (25.29–26.32) | 19.62 (19.26–19.84) | −24.6% |
| `read-simple-paginate` | 12.87 (12.59–12.95) | 11.39 (11.23–11.65) | −11.5% |
| `read-cursor-paginate` | 19.54 (19.12–20.18) | 12.94 (12.82–13.30) | −33.8% |
| `read-chunk` | 6.66 (6.39–6.73) | 5.73 (5.66–6.03) | −13.9% |
| `read-chunk-by-id` | 14.14 (13.82–14.25) | 12.81 (12.68–13.09) | −9.4% |
| `read-cursor` | 6.12 (5.96–6.18) | 5.29 (5.21–5.43) | −13.5% |
| `read-cursor-100` | 41.95 (40.52–43.17) | 11.40 (11.18–11.59) | −72.8% |
| `clone-without-own-clause` | 0.58 (0.57–0.59) | 0.39 (0.38–0.40) | −33.3% |

The cases the direct paths do not serve:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `read-get-own-builder` | 5.27 (5.15–5.51) | 5.12 (5.03–5.19) | −2.9% |
| `read-count-own-builder` | 8.66 (8.37–8.89) | 6.91 (6.84–6.97) | −20.3% |
| `read-cursor-100-after-query` | 47.14 (46.49–48.63) | 47.13 (46.54–47.37) | 0.0% |
| `read-exists` | 4.57 (4.50–4.98) | 4.42 (4.30–4.56) | −3.1% |

A builder subclass keeps every overridable step, its two copies of the query included. It still gains from the fetch arguments set in place, from `cloneWithout()` and `cloneWithoutBindings()` without a closure or reflection for the builder's own clauses, and from the early return in `prepareForSelect()`. A cursor with a callback is level. `exists()` itself is unchanged and only meets the early return in `prepareForSelect()`; its ranges overlap. With that early return taken out again, 20 of the 21 scenarios here are slower, by 1% to 5% (five processes per build).

`select-where-id` and `select-three-wheres`, which build and compile without running, are level (−0.6% and +1.0%).

With the JIT in function mode (three processes per revision) the seventeen scenarios of the first table change by −7% to −73%, `read-count-own-builder` by −17%, `read-exists` by +1.0%, `read-get-own-builder` by −0.7% and `read-cursor-100-after-query` by −3.1%. In tracing mode the seventeen change by −6% to −67%.

Function mode does not measure `read-cursor-100-after-query` to better than about 10%. It moved by that much between two builds that differ only in the early return of `prepareForSelect()`, which the scenario meets once per cursor, and between two worktrees holding the same code. Why is not established.

Whole queries and requests, with the Eloquent and Http suites:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `query-1` (Eloquent) | 58.17 (58.13–59.26) | 57.12 (56.01–58.29) | −1.8% |
| `eager-load-belongs-to-50` (Eloquent) | 135.34 (133.61–140.35) | 136.34 (135.47–139.89) | +0.7% |
| `request-chirps-page` (Http) | 771.39 (760.30–792.46) | 768.46 (754.52–773.82) | −0.4% |
| `request-chirp` (Http) | 391.33 (383.35–395.58) | 380.98 (376.20–387.87) | −2.6% |

All four ranges overlap. A select is about 0.7 µs cheaper, and these run one to three of them.

### Checked and dropped

- `get()` calling `runSelect()`, with the test for the base class inside `runSelect()`: about 0.1 µs slower per select than running the steps in `get()`.
- A truthiness test in place of `=== []` for the cursor's callbacks: the two differ by at most 3 ns per row in any JIT mode.

## The builder's write methods

A fourth pass, over `update()`, `insert()`, `upsert()`, `delete()` and `toRawSql()` and the grammar code behind them. An update takes 47% to 64% less time, an upsert of one row 38% to 39% less, an insert or upsert of 100 rows 26% to 31% less, a delete 10% to 27% less, and `toRawSql()` 27% to 52% less. The statements run on a connection that answers at once, so the database is not in these figures.

### What changed

The SQL and the bindings are the same.

- `update()` builds its column values and their bindings in one loop. Before, it mapped three closures over a Collection of the values.
- The grammars' `compileUpdateColumns()`, `prepareBindingsForUpdate()`, `prepareBindingsForUpdateFrom()`, `prepareBindingsForDelete()` and `compileUpsert()` use loops in place of Collections, closures, `Arr::except()` and `Arr::flatten()`. `compileUpsert()` wraps each column once.
- `groupJsonColumnsForUpdate()` returns null when no key is a JSON path or a qualified name (on MySQL: when no key is a JSON path), and the plain columns are then compiled and bound as they stand. Before, PostgreSQL and SQLite built a group per column for every update, and MySQL for every joined one.
- `insert()`, `insertOrIgnore()`, `insertOrIgnoreReturning()` and `upsert()` on `Builder` itself gather and cast the bindings of their records in one pass. `cleanBindings()` and `castBinding()` are overridable, so any other builder class still goes through both.
- `cleanBindings()` and `addBinding()` with a list of values cast in place on `Builder` and `JoinClause`. A subclass of either still calls `castBinding()` for every value.
- `upsert()` reads the values to bind from its update list in a loop, with no Collection, and `updateFrom()` adds each join's bindings in a loop, with no `Arr::except()` and `Arr::flatten()` per join.
- `substituteBindingsIntoRawSql()` copies the text between quotes, question marks and backslashes whole. Before, it looked at every character of the SQL, with a `strlen()` and an `in_array()` call for each. The PostgreSQL grammar returns before its operator loop when the result holds no `??`.
- The PostgreSQL grammar's `wrapJsonPathAttributes()`, `parseJsonPathArrayKeys()`, `compileUpdateFrom()` and the column list of `whereFullText()` use loops in place of Collections and closures.

### Method

Measured December 12, 2026, on the same machine and PHP settings as above.

- Before: components `ce9013714`.
- After: the same code with the changes of this section.

Each figure is the median of five processes per revision. A scenario without a suffix runs on the MySQL grammar, `-pgsql` on PostgreSQL's and `-sqlite` on SQLite's.

### Results

Microseconds per statement.

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `write-update` | 11.95 (11.68–12.15) | 4.29 (4.25–4.32) | −64.1% |
| `write-update-pgsql` | 11.34 (11.21–11.55) | 4.27 (4.22–4.34) | −62.4% |
| `write-update-sqlite` | 11.28 (10.93–11.46) | 4.34 (4.26–4.38) | −61.5% |
| `write-update-json` | 14.63 (14.26–14.92) | 5.48 (5.44–5.57) | −62.5% |
| `write-update-json-pgsql` | 16.17 (15.91–16.43) | 6.79 (6.75–6.93) | −58.0% |
| `write-update-json-sqlite` | 12.90 (12.50–13.04) | 6.16 (6.01–6.26) | −52.2% |
| `write-update-sub` | 19.16 (19.03–19.30) | 10.06 (9.65–10.21) | −47.5% |
| `write-update-join` | 15.92 (15.84–16.55) | 6.89 (6.73–7.07) | −56.7% |
| `write-update-from-pgsql` | 12.08 (11.93–12.39) | 6.08 (5.97–6.28) | −49.6% |
| `write-update-limit` | 11.00 (10.91–11.16) | 4.01 (3.93–4.12) | −63.6% |
| `write-update-limit-pgsql` | 16.74 (16.54–17.16) | 8.63 (8.55–8.83) | −48.5% |
| `write-update-limit-sqlite` | 14.56 (14.35–14.68) | 7.02 (6.96–7.12) | −51.7% |
| `write-increment` | 11.16 (11.04–11.46) | 4.28 (4.17–4.32) | −61.6% |
| `write-update-or-insert` | 23.31 (23.01–23.72) | 12.43 (12.32–12.63) | −46.7% |
| `write-insert` | 3.74 (3.69–3.86) | 3.37 (3.33–3.44) | −9.7% |
| `write-insert-get-id` | 3.68 (3.63–3.74) | 3.57 (3.53–3.62) | −3.0% |
| `write-insert-100` | 90.98 (90.29–93.10) | 67.20 (66.36–67.45) | −26.1% |
| `write-insert-100-expression` | 123.98 (123.21–125.77) | 98.54 (97.89–99.98) | −20.5% |
| `write-upsert` | 9.79 (9.70–9.88) | 5.95 (5.90–6.07) | −39.2% |
| `write-upsert-pgsql` | 10.00 (9.89–10.06) | 6.20 (6.18–6.26) | −38.0% |
| `write-upsert-sqlite` | 10.03 (9.79–10.17) | 6.21 (6.04–6.28) | −38.1% |
| `write-upsert-100` | 99.31 (97.90–99.49) | 68.13 (67.37–70.27) | −31.4% |
| `write-delete` | 2.91 (2.81–2.94) | 2.11 (2.08–2.19) | −27.4% |
| `write-delete-join` | 6.18 (6.07–6.26) | 5.20 (5.14–5.35) | −15.9% |
| `write-delete-limit` | 3.69 (3.64–3.75) | 2.85 (2.80–2.93) | −22.8% |
| `write-delete-limit-pgsql` | 8.02 (7.81–8.11) | 7.23 (6.89–7.34) | −9.9% |
| `write-delete-limit-sqlite` | 6.42 (6.22–6.58) | 5.63 (5.58–5.83) | −12.2% |
| `raw-sql` | 9.79 (9.61–9.86) | 5.09 (4.95–5.10) | −48.0% |
| `raw-sql-pgsql` | 10.59 (10.46–10.72) | 5.05 (4.92–5.23) | −52.3% |
| `raw-sql-where-in-100` | 47.35 (46.60–48.38) | 34.42 (34.30–34.69) | −27.3% |

Selects that run the same code:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `where-in-15` | 5.16 (5.06–5.20) | 4.73 (4.59–4.84) | −8.4% |
| `where-in-100` | 11.18 (10.95–11.35) | 8.70 (8.60–8.97) | −22.2% |
| `where-in-1000` | 70.83 (69.95–71.52) | 47.63 (47.21–47.86) | −32.8% |
| `select-where-json-pgsql` | 6.65 (6.34–6.65) | 4.08 (3.95–4.13) | −38.7% |
| `select-full-text-pgsql` | 5.38 (5.32–5.49) | 3.34 (3.26–3.44) | −37.9% |

The cases the direct paths do not serve:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `where-in-100-own-builder` | 11.19 (10.92–11.34) | 11.39 (11.22–11.42) | +1.8% |
| `write-insert-100-own-builder` | 91.35 (91.28–92.80) | 86.61 (86.32–87.00) | −5.2% |

A builder subclass keeps `cleanBindings()` and `castBinding()` for every value. Its `whereIn()` is level: the ranges overlap, and two earlier runs of the pair gave +0.2% and 0.0%. Its insert still gains from the records flattened in a loop.

Selects the changes do not touch are level: `select-where-id` +1.6%, `select-three-wheres` +0.3%, `select-where-sub` +0.9%, `read-get` +0.8%, and over seven processes `select-join-closure` +0.2%, `select-union` +1.2% and `select-where-nested` −1.8%.

Two of the changes were also measured by themselves. `groupJsonColumnsForUpdate()` returning null for plain columns, against the same code with the groups always built:

| Scenario | Groups always built | Null for plain columns | Change |
|---|---:|---:|---:|
| `write-update-pgsql` | 5.31 (5.04–5.46) | 4.23 (4.11–4.26) | −20.3% |
| `write-update-sqlite` | 5.26 (5.10–5.30) | 4.28 (4.21–4.38) | −18.7% |
| `write-update-limit-pgsql` | 9.33 (8.96–9.45) | 8.54 (8.44–8.69) | −8.5% |
| `write-update-from-pgsql` | 7.38 (7.31–7.44) | 6.59 (6.52–6.69) | −10.7% |
| `write-update-join` | 7.11 (6.98–7.23) | 6.77 (6.62–6.87) | −4.8% |
| `write-update-json-pgsql` | 6.56 (6.40–6.71) | 6.56 (6.45–6.71) | +0.1% |
| `write-update-json-sqlite` | 5.86 (5.70–6.18) | 6.06 (5.89–6.09) | +3.4% |

An update with a JSON path still builds its groups and pays for the look at its keys first; the ranges of the two JSON scenarios overlap.

The record bindings gathered and cast in one pass, against the same code with the records flattened first and cleaned second:

| Scenario | Two passes | One pass | Change |
|---|---:|---:|---:|
| `write-insert` | 3.55 (3.49–3.60) | 3.34 (3.31–3.42) | −5.9% |
| `write-insert-100` | 76.16 (75.78–77.17) | 65.94 (65.27–68.35) | −13.4% |
| `write-insert-100-expression` | 109.85 (107.78–112.80) | 98.84 (97.22–99.40) | −10.0% |
| `write-insert-100-own-builder` | 86.94 (85.56–89.20) | 87.50 (86.56–88.74) | +0.6% |

Whole queries and requests, with the Eloquent and Http suites. They run selects only, so they are the check that the shared binding code costs a read nothing:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `query-1` (Eloquent) | 57.40 (56.35–58.10) | 57.78 (56.00–58.45) | +0.7% |
| `eager-load-belongs-to-50` (Eloquent) | 135.36 (131.85–138.23) | 132.73 (132.49–135.69) | −1.9% |
| `request-chirps-page` (Http) | 756.61 (751.98–772.43) | 753.31 (743.99–767.24) | −0.4% |
| `request-chirp` (Http) | 386.86 (381.31–389.18) | 381.91 (378.02–389.13) | −1.3% |

All four ranges overlap.

### Checked and dropped

- Sorting each record's keys into a new array in `insert()`, in place of `ksort()` on a copy: 6% faster for 100 rows and twice as slow for one.
- A test for the `]` at the end of a JSON path segment ahead of the regular expression in `parseJsonPathArrayKeys()`: 130 ns with it against 125 without, for a segment without array keys.

## The connection

A fifth pass, over what `PdoConnection` does around PDO for every statement. A one-row select takes 13% less time, an update 15% less, an insert 10% less and a cursor 9% less. These scenarios run real statements on in-memory SQLite, so PDO's own time is in the figures: the gain is 0.7 to 1.5 µs a statement, and 2.6 to 3.9 µs for one with 100 bindings.

### What changed

The statements, their results, events and errors are the same.

- `select()`, `cursor()`, `statement()` and `affectingStatement()` run their statement inside the connection's own frame, without building a closure for `run()` to hand to `runQueryCallback()`. Both methods are overridable, so a connection class that overrides either still goes through them. The statement code is one method that both routes call.
- `getPdo()` and `getReadPdo()` return an open handle at once while the worker has no session configurator and no session state to check. With a configurator registered they go straight to the session synchronization, which reads an open handle and its state without the two calls that resolved them.
- `getReadPdo()` on a connection without a read handle calls `getPdo()`. Before, it resolved the write handle itself.
- `logQuery()` returns once it has added the duration when there is no `QueryExecuted` listener, no duration handler and no query log.
- `bindValues()` binds integers and strings before it tests for the other kinds of value.
- `cursor()` hands its rows on with `yield from`.

### Method

Measured December 12, 2026, on the same machine and PHP settings as above.

- Before: components `9c2d43f07`.
- After: the same code with the changes of this section.

Each figure is the median of five processes per revision. Swoole's SQLite hook is off, as in the Eloquent suite's `query-*` scenarios.

### Results

Microseconds per statement.

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `connection-select` | 9.53 (9.29–10.24) | 8.26 (7.96–8.29) | −13.4% |
| `connection-select-read-handle` | 9.46 (9.20–10.13) | 8.37 (8.11–8.46) | −11.5% |
| `connection-select-session-configurator` | 10.33 (9.95–11.19) | 8.84 (8.61–8.89) | −14.5% |
| `connection-select-in-100` | 58.37 (57.29–59.59) | 54.54 (54.41–55.36) | −6.6% |
| `connection-select-in-100-strings` | 82.90 (81.35–85.43) | 79.05 (77.40–79.52) | −4.6% |
| `connection-select-in-100-nulls` | 53.19 (52.59–54.21) | 50.55 (50.02–50.73) | −5.0% |
| `connection-update` | 6.65 (6.29–7.03) | 5.63 (5.54–5.93) | −15.3% |
| `connection-insert` | 6.53 (6.40–7.04) | 5.87 (5.76–5.96) | −10.1% |
| `connection-cursor` | 11.36 (11.25–12.67) | 10.33 (9.95–10.36) | −9.0% |
| `connection-cursor-100` | 57.39 (55.05–58.65) | 54.86 (52.97–56.24) | −4.4% |

The ranges of `connection-cursor-100` overlap.

The worst case, a connection class with its own `runQueryCallback()`:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `connection-select-own-connection` | 9.52 (9.28–10.37) | 9.00 (8.73–9.22) | −5.5% |
| `connection-update-own-connection` | 6.58 (6.51–7.12) | 6.24 (6.03–6.60) | −5.1% |

It keeps `run()` and `runQueryCallback()` for every statement and still gains from the handle getters, `logQuery()` and `bindValues()`.

Whole queries and requests, with the Eloquent and Http suites:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `query-1` (Eloquent) | 58.22 (57.15–58.60) | 55.94 (55.21–56.54) | −3.9% |
| `query-15` (Eloquent) | 75.31 (74.12–76.19) | 72.89 (70.49–73.30) | −3.2% |
| `query-100` (Eloquent) | 150.09 (147.28–152.64) | 150.74 (144.13–151.84) | +0.4% |
| `query-200` (Eloquent) | 238.74 (234.51–242.17) | 240.31 (236.41–243.98) | +0.7% |
| `eager-load-belongs-to-50` (Eloquent) | 135.37 (132.02–137.23) | 132.90 (132.24–134.54) | −1.8% |
| `request-chirps-page` (Http) | 757.76 (742.95–772.65) | 753.77 (748.74–775.30) | −0.5% |
| `request-chirp` (Http) | 383.55 (382.40–392.92) | 386.69 (373.66–390.83) | +0.8% |

The ranges of the last five overlap: a request runs three statements, and about 1 µs each is below what these scenarios can show.

### Checked and dropped

- The statement code and the small steps around it written into the frame: 0.12 to 0.26 µs more per statement, for the statement code twice and seven more methods whose override would turn the path off.
- The steady state of the session synchronization written into the two handle getters: 22 ns more per `getPdo()`, for a second copy of the code that keeps a pooled session's settings matched to its caller.

## Numeric column names

PHP stores some numeric column names as integer array keys. Its default sort compares `1` and `01` as equal, so two rows with the same columns in a different order could bind values to the wrong columns. Sorting names as strings gives every row the same order.

These comparisons use ordinary column names. Incorrect results for numeric columns are excluded. PHP 8.5.13, CLI OPcache on, JIT off, seven fresh processes per side in alternating order on one core. Times are medians and ranges of process medians in microseconds. Each process took five 55 ms samples, or 90 ms for `write-increment` and the two Eloquent upserts. Heap change is the difference in peak bytes per call.

### String sorting against `1b7bc633e`

| Operation | Before | After | Range before / after | Heap change |
| --- | ---: | ---: | --- | ---: |
| `write-insert` | 3.41 | 3.37 | 3.35–3.48 / 3.33–3.41 | 0 |
| `write-insert-100` | 65.56 | 59.59 | 64.53–68.42 / 58.66–60.50 | 0 |
| `write-insert-100-expression` | 99.56 | 92.10 | 96.35–103.1 / 91.29–94.48 | 0 |
| `write-upsert-100` | 67.38 | 61.29 | 67.06–72.18 / 60.92–63.16 | 0 |

### Preserving column keys with string sorting on both sides

These changes keep column names intact when merging attributes and applying casts, guards, timestamps and SQL bindings. The Eloquent upserts build timestamp defaults once and replace each row by index, avoiding a PHP reference per row.

| Operation | Before | After | Range before / after | Heap change |
| --- | ---: | ---: | --- | ---: |
| `select-where-array` | 6.91 | 6.95 | 6.78–7.34 / 6.88–7.21 | 0 |
| `write-update` | 4.26 | 4.28 | 4.12–4.29 / 4.24–4.49 | 0 |
| `write-update-pgsql` | 4.22 | 4.40 | 4.15–4.33 / 4.31–6.52 | 0 |
| `write-update-sqlite` | 4.22 | 4.33 | 4.17–4.96 / 4.25–4.76 | 0 |
| `write-update-json` | 5.34 | 5.43 | 5.22–5.56 / 5.21–5.56 | 0 |
| `write-update-json-pgsql` | 6.85 | 6.95 | 6.73–6.92 / 6.84–7.40 | 0 |
| `write-update-json-sqlite` | 6.26 | 6.30 | 6.13–6.45 / 6.11–7.23 | 0 |
| `write-upsert-100` | 62.15 | 62.35 | 60.97–62.92 / 59.98–62.96 | 0 |
| `write-increment` | 4.24 | 4.38 | 4.18–4.70 / 4.27–4.51 | 0 |
| `upsert-1` | 18.06 | 17.48 | 17.26–18.44 / 16.99–17.75 | 0 |
| `upsert-100` | 72.05 | 69.94 | 71.22–72.64 / 68.41–71.53 | -3,200 |
| `model-new-filled` | 1.395 | 1.412 | 1.372–1.456 / 1.389–1.476 | 0 |
| `model-new-filled-casts` | 4.93 | 5.09 | 4.88–5.04 / 4.86–5.50 | 0 |
| `collection-to-array-general-100` | 317.0 | 325.5 | 311.7–341.9 / 315.3–332.1 | 0 |
| `collection-to-array-pivot-100` | 246.2 | 246.9 | 241.8–260.8 / 239.8–250.1 | 0 |
| `save-insert` | 28.65 | 28.56 | 27.92–28.77 / 28.26–29.40 | 0 |
| `save-update` | 38.02 | 38.49 | 37.53–38.47 / 37.73–40.12 | 0 |
| `save-unchanged` | 4.33 | 4.43 | 4.23–4.41 / 4.33–4.50 | 0 |
| `create` | 39.33 | 40.13 | 38.72–39.64 / 38.55–42.04 | 0 |
| `request-chirps-page` | 771.6 | 783.7 | 765.0–790.7 / 759.8–791.6 | 0 |
| `request-chirp` | 395.1 | 398.2 | 391.1–429.1 / 388.6–421.2 | 0 |
| First runtime cast | 0.324 | 0.320 | 0.319–0.326 / 0.313–0.347 | 0 |
| Add a cast to a model with existing casts | 0.541 | 0.560 | 0.533–0.552 / 0.550–0.561 | 0 |
| Merge an empty cast list | 0.488 | 0.458 | 0.487–0.494 / 0.448–0.465 | 0 |
| Hydrate and read with declared and runtime casts | 2.18 | 2.21 | 2.13–2.26 / 2.16–2.47 | 0 |
| First `getCasts()` with only an integer key | 0.321 | 0.320 | 0.316–0.327 / 0.317–0.338 | 0 |
| First `getCasts()` with a key and a cast | 0.542 | 0.519 | 0.530–0.555 / 0.510–0.525 | -376 |
| Custom constructor with casts and defaults | 2.48 | 2.52 | 2.45–2.55 / 2.47–2.55 | 0 |
| Build a model with one supplied attribute | 1.649 | 1.705 | 1.621–1.658 / 1.675–1.734 | 0 |
| Hydrate a pivot | 7.84 | 7.90 | 7.74–8.17 / 7.73–8.34 | 0 |
| Hydrate a custom pivot | 2.91 | 2.84 | 2.85–2.98 / 2.81–2.92 | 0 |
| Custom pivot with defaults | 3.30 | 3.30 | 3.21–3.70 / 3.24–3.43 | 0 |
| SQLite `pluck()` of 100 cast values | 308.6 | 301.3 | 285.1–314.3 / 299.5–310.0 | 0 |

Passing the column map directly to `incrementEach()` for ordinary names avoids copying it. The 100-row Eloquent upsert uses 3,200 fewer bytes. Building a model with one supplied attribute took 57 ns more. The ranges for `create()` and both HTTP requests overlap.

The cast probes use fresh clones for the first lookup and merge. Keeping 1,000 models with the same runtime cast alive used 788,536 bytes before and after on PHP 8.4 and 8.5. Unconditionally calling `array_replace()` with an empty array raised that to 1,164,536 bytes. Reusing the nonempty input avoids the copy. In `getCasts()`, PHP can already reuse the temporary key array. Passing it through a helper instead raised peak heap from 376 to 752 bytes with one declared cast.

## Cursor parameters

Collecting cursor values in one pass preserves a column named `0`. Replacing the direction flag by key keeps the other numeric names intact. These temporary probes compared ordinary names with identical output against `914789ee8`. PHP 8.5.13, CLI OPcache on, file update protection zero, JIT off. Seven pairs of fresh processes alternated order on one CPU, with five 47 ms samples per process.

| Operation | Before (µs) | After (µs) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | ---: | ---: |
| Build and encode the next cursor, array with one key | 2.58 | 0.78 | 2.55–2.62 / 0.77–0.82 | -1,032 |
| Build and encode the next cursor, model with two keys | 4.26 | 2.07 | 4.14–4.30 / 2.03–2.14 | -1,032 |
| Convert a one-model page with both links to an array | 20.55 | 11.38 | 20.01–20.72 / 11.29–12.22 | -912 |
| Fetch one row from SQLite and build the next URL | 87.76 | 83.67 | 87.08–94.11 / 81.63–85.67 | 0 |

Comparing appended keys as strings keeps a numeric page name out of the extra query. Appending three keys including the page name took 184 → 193 ns. The ranges for ordinary URLs and both chirps requests overlapped.

## SELECT clause assembly

Appending the separator and clause separately avoids a temporary string for each clause after the first. Joining the compiled fragments used 32–48 fewer peak bytes. The timing ranges overlapped for complete queries and HTTP requests.

Compared with `1aa099647` on PHP 8.5.13, CLI OPcache on, JIT off. Median nanoseconds over seven alternating pairs of fresh processes, five for HTTP, with three 40 ms samples per process. The first six rows time only `concatenate()` on fragments from the MySQL grammar.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| Assemble a plain SELECT | 137.3 | 134.6 | 136.0–141.2 / 132.6–135.2 | -32 |
| Assemble an ID lookup | 180.1 | 174.9 | 177.6–183.2 / 173.4–183.6 | -40 |
| Assemble a count | 152.0 | 139.7 | 150.0–153.8 / 137.4–141.6 | -40 |
| Assemble three conditions, order and limit | 281.8 | 268.1 | 278.0–293.8 / 265.6–297.7 | -48 |
| Assemble a page | 290.9 | 278.3 | 287.3–294.3 / 272.5–287.7 | -40 |
| Assemble a grouped SELECT with HAVING | 246.3 | 235.8 | 244.3–248.5 / 230.9–240.6 | -48 |
| Compile a count | 1,539.6 | 1,530.1 | 1,503.6–1,756.7 / 1,517.3–1,561.7 | -40 |
| Compile a page | 2,141.7 | 2,117.0 | 2,101.7–2,325.2 / 2,053.8–2,213.6 | 0 |
| `select-where-id` | 3,492.3 | 3,558.3 | 3,400.8–3,676.3 / 3,477.0–3,608.1 | 0 |
| `select-three-wheres` | 7,033.2 | 6,916.1 | 6,809.1–7,157.7 / 6,836.5–7,636.1 | 0 |
| `select-group-having` | 5,541.2 | 5,647.0 | 5,350.7–6,521.6 / 5,429.9–5,770.2 | 0 |
| `select-union` | 10,203.1 | 10,229.5 | 9,867.8–11,014.4 / 9,899.9–10,437.4 | 0 |
| `read-get` | 4,416.8 | 4,441.8 | 4,337.7–4,705.6 / 4,321.3–4,585.9 | 0 |
| `read-paginate` | 17,972.1 | 17,765.5 | 17,779.3–18,167.0 / 17,347.1–18,923.8 | 0 |
| `request-chirp` | 370,970.6 | 372,079.8 | 359,499.7–381,780.6 / 363,817.1–382,446.8 | 0 |
| `request-chirps-page` | 714,632.2 | 712,752.2 | 704,480.1–789,242.1 / 690,963.7–769,022.6 | 0 |

### Alternatives measured separately

- A 256-entry cache of compiled SQL took 883 ns for a repeated ID lookup versus 2,321 ns without it. Rotating through 512 offsets or table names cost 45–51% more than compiling each time. Detecting a raw condition after three ordinary conditions cost 26% more. The cache also needed its own rules about which clauses and values affect SQL. Both HTTP ranges overlapped.
- Looking up prepared compiler method names instead of using `match` took 8–26% longer to compile the components.
- Returning a single wrapped column directly saved 30–38 ns on common names but added a branch for every column in longer lists. Appending columns to a string instead of using `implode()` took 12–17% longer on 100 names or long expressions.

## Wrapping unqualified columns

Grammars that inherit `wrapSegments()` can quote a plain name without splitting it into a one-element array. Checking inheritance once per class and copying the result to each grammar saved 44 ns and 216 peak bytes per plain name. A qualified name took about 15 ns longer. Constructing a grammar cost about 44 ns and 32 bytes more, so the first plain name paid for the extra setup once the class was warm.

Compared with `cc99f105e` on PHP 8.5.13, CLI OPcache on, JIT off. Median nanoseconds over seven alternating pairs of fresh processes with three 40 ms samples per process. `wrap-first` includes construction.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `wrap-first` | 307.6 | 299.8 | 302.2–325.8 / 293.7–314.1 | -184 |
| `wrap-column` | 213.4 | 169.3 | 209.1–218.5 / 165.8–182.1 | -216 |
| `wrap-qualified` | 546.8 | 561.4 | 540.6–554.2 / 552.6–577.8 | 0 |
| `wrap-own-segments` | 245.7 | 246.1 | 239.8–259.8 / 244.7–252.6 | 0 |
| `select-ten-columns` | 6,510.3 | 6,037.6 | 6,456.1–6,640.5 / 5,959.7–6,363.9 | -8 |
| `select-where-id` | 3,572.8 | 3,438.2 | 3,539.7–3,614.5 / 3,352.2–3,573.9 | 0 |
| `select-three-wheres` | 6,874.6 | 6,592.3 | 6,800.1–7,092.6 / 6,496.0–7,041.6 | 0 |
| `select-join` | 8,433.6 | 8,376.2 | 8,245.6–8,780.9 / 8,300.0–8,514.5 | 0 |
| `select-aliases` | 4,580.3 | 4,601.3 | 4,475.0–4,833.4 / 4,445.1–4,782.4 | 0 |
| `select-where-json` | 5,547.6 | 5,362.5 | 5,345.1–5,831.5 / 5,133.9–5,469.9 | 0 |
| `request-chirps-page` | 691,102.1 | 711,537.3 | 686,849.2–725,938.7 / 683,841.8–726,397.7 | +32 |
| `request-chirp` | 366,551.0 | 372,047.4 | 362,600.7–377,861.1 / 360,451.4–382,742.6 | +32 |

Selecting ten named columns took 7.3% less time. Swapping the trees gave 6,642 to 6,089 ns for the same query. HTTP ranges overlapped in both comparisons. After the swap the two request medians were within 0.5% of baseline.

Looking up the class on every plain name saved only 18 ns. Reflecting once per grammar added 107 ns to construction plus the first plain name. Inlining the expression and JSON checks as well saved another 13 ns on a plain name but gave up the allocation savings for grammars overriding either check. The complete query ranges overlapped in that comparison.
