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
