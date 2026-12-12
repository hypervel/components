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
