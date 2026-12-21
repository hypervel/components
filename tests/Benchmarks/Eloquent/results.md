# Eloquent measurements

## Joined eager loading

`withJoined('author:id,name')` saves one query when a book belongs to one author. For 50 distinct foreign keys, full Eloquent reads took 21% less time on MySQL and 14% less on PostgreSQL. The gain depends on the cost of a round trip, the columns repeated for each parent and the other work in the request. A large pagination count can dominate the result.

Compared `2892f187a` with the joined loader added. Both trees used independent installs, PHP 8.5.13, CLI OPcache, file protection off, JIT disabled and one pinned PHP process at a time. The same projections, model output and counts of retrieved authors were checked before timing.

### Database reads

A separate coroutine benchmark compared `with` and `withJoined` on local databases with the normal Swoole hooks enabled. Each had 80,000 authors, every eleventh one soft deleted. A table of 80,000 chirps referenced distinct authors. A second table of 200 chirps shared ten authors. Both selected the latest 50 by ID, with the author's ID and name and a default for missing authors. The one-row read used `find`. Pages included the count. The MySQL delay experiment added a simulated 2 ms per query after execution.

Medians and ranges across ten alternating pairs of fresh processes. Each process measured 25 warm reads per case, or 13 with the simulated delay, including hydration and matching.

| Database | Read | Before (µs) | Joined preference (µs) | Queries |
| --- | --- | ---: | ---: | ---: |
| MySQL 8.4 | 50 distinct keys | 984.6 (944.5–1020.6) | 775.4 (731.2–858.6) | 2 → 1 |
| MySQL 8.4 | One row | 517.2 (490.9–573.5) | 424.0 (412.9–445.9) | 2 → 1 |
| MySQL 8.4 | 50 rows, ten keys | 844.0 (813.6–966.8) | 717.3 (672.6–781.3) | 2 → 1 |
| MySQL 8.4 | Ten keys, page 1 | 1114.2 (1004.4–1303.7) | 1037.2 (988.0–1243.7) | 3 → 2 |
| MySQL 8.4 | Ten keys, page 2 | 1093.3 (1021.1–1272.8) | 1070.8 (992.4–1203.2) | 3 → 3 |
| MySQL 8.4 | 80,000 rows, page 1 | 10795.2 (10680.1–11472.2) | 10694.6 (10447.6–10820.8) | 3 → 2 |
| MySQL 8.4 | 80,000 rows, page 2 | 10892.0 (10706.7–11253.5) | 10785.1 (10449.0–11153.9) | 3 → 3 |
| PostgreSQL 17 | 50 distinct keys | 1027.1 (970.9–1319.0) | 880.6 (832.4–920.7) | 2 → 1 |
| PostgreSQL 17 | One row | 580.5 (504.5–627.7) | 533.3 (491.9–572.2) | 2 → 1 |
| PostgreSQL 17 | 50 rows, ten keys | 885.3 (851.9–972.3) | 849.4 (815.5–890.3) | 2 → 1 |
| PostgreSQL 17 | Ten keys, page 1 | 1156.0 (1098.1–1342.1) | 1181.9 (1126.6–1221.6) | 3 → 2 |
| PostgreSQL 17 | Ten keys, page 2 | 1194.3 (1099.8–1217.7) | 1188.2 (1141.2–1254.7) | 3 → 3 |
| PostgreSQL 17 | 80,000 rows, page 1 | 5793.2 (5666.0–6019.3) | 5727.4 (5489.3–5984.4) | 3 → 2 |
| PostgreSQL 17 | 80,000 rows, page 2 | 5876.0 (5624.7–6137.2) | 5916.0 (5692.5–6052.4) | 3 → 3 |
| SQLite 3.45 | 50 distinct keys | 1365.8 (1306.0–1518.0) | 926.0 (890.3–973.6) | 2 → 1 |
| SQLite 3.45 | One row | 284.0 (269.3–334.7) | 229.8 (222.5–243.2) | 2 → 1 |
| SQLite 3.45 | 50 rows, ten keys | 985.6 (953.2–1129.9) | 880.3 (847.8–926.1) | 2 → 1 |
| SQLite 3.45 | Ten keys, page 1 | 1102.5 (1048.2–1184.3) | 1006.3 (981.7–1045.9) | 3 → 2 |
| SQLite 3.45 | Ten keys, page 2 | 1122.8 (1080.9–1174.7) | 1125.3 (1098.9–1152.3) | 3 → 3 |
| SQLite 3.45 | 80,000 rows, page 1 | 2869.9 (2795.6–2929.6) | 2418.0 (2365.7–2531.5) | 3 → 2 |
| SQLite 3.45 | 80,000 rows, page 2 | 2816.9 (2749.9–3165.2) | 2831.7 (2780.0–2947.8) | 3 → 3 |
| MySQL + 2 ms | 50 distinct keys | 5520.3 (5380.8–5625.2) | 2975.1 (2956.8–3078.8) | 2 → 1 |
| MySQL + 2 ms | One row | 5101.2 (5027.6–5404.6) | 2743.1 (2644.9–2783.6) | 2 → 1 |
| MySQL + 2 ms | 50 rows, ten keys | 5432.1 (5315.9–5570.1) | 2981.6 (2933.6–3274.9) | 2 → 1 |
| MySQL + 2 ms | Ten keys, page 1 | 7994.7 (7870.9–8015.2) | 5593.8 (5437.6–5648.0) | 3 → 2 |
| MySQL + 2 ms | Ten keys, page 2 | 7992.4 (7898.3–8098.1) | 7970.3 (7838.3–8242.3) | 3 → 3 |

Joining before skipping 75,000 rows cost 81 ms on MySQL, 51 ms on PostgreSQL and 18 ms on SQLite in a separate SQL comparison. Two ordinary queries took 15, 7 and 2 ms respectively. Any positive offset uses ordinary eager loading.

### Framework cost

Seven alternating pairs, three 40 ms samples per process. The Eloquent and HTTP harnesses disable the SQLite hook. Only the `query-joined` rows change the caller from `with` to `withJoined`. The other rows measure the cost to existing callers. Time ranges overlapped throughout.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `query-1` | 52,058.3 | 53,248.5 | 51,464.2–60,487.4 / 51,277.1–57,023.7 | +64 |
| `query-100` | 129,264.3 | 132,138.9 | 127,955.7–130,277.8 / 125,767.4–148,163.9 | +64 |
| `query-author-1` | 146,092.1 | 147,978.9 | 143,656.2–151,127.0 / 142,074.6–155,292.1 | +128 |
| `query-author-50` | 252,659.7 | 248,991.2 | 242,450.7–265,659.1 / 238,697.2–305,794.7 | +128 |
| `query-author-offset` | 249,475.9 | 250,378.2 | 245,190.0–266,745.2 / 241,545.8–274,430.0 | +128 |
| `request-chirps-page` | 695,329.0 | 700,817.2 | 685,181.2–735,645.9 / 693,408.7–742,652.7 | 0 |
| `request-chirp` | 365,334.4 | 381,823.7 | 360,850.8–414,327.2 / 363,325.1–442,169.7 | +128 |
| `query-joined-1` | 145,979.7 | 148,982.3 | 142,157.0–151,269.6 / 144,540.3–150,598.0 | +4296 |
| `query-joined-50` | 248,035.9 | 250,650.4 | 240,864.8–270,292.8 / 249,335.5–267,583.8 | +6624 |
| `query-joined-offset` | 245,271.8 | 247,139.3 | 244,042.3–283,868.9 / 244,103.7–286,659.1 | -272 |

Swapping worktrees and repeating the ordinary queries and requests gave differences under 2% with overlapping ranges. The single-chirp request went from 368.6 to 365.8 µs in that comparison. In a separate HTTP comparison using `withJoined` for all four author columns, the first page went from 711.8 to 727.3 µs and a single chirp from 369.4 to 367.6 µs. Both ranges overlapped. The joined first page added 15,864 bytes of peak heap.

## Serialization pass

Converting a collection through one serialization pass makes a page of 100 models with a shared relation 67% faster to turn into an array, and raises the public chirps workload from 481 to 593 requests per second. A model converted on its own is no slower.

### What changed

- `Eloquent\Collection::toArray()` and `jsonSerialize()`, and `ResourceCollection::toArray()`, run inside a `SerializationPass`.
- Inside a pass, the checks behind the stored-date shortcut are made once, and each connection's date format is read once, where every model made them before.
- A related model that several parents share is converted once per pass.
- `Model::toArray()` no longer creates a closure per model for its recursion guard.

### Method

Measured December 10, 2026, on an idle Linux x86-64 machine with six logical processors reporting Intel Core i7-7700 at 3.60 GHz.

- Before: components `3c31d6788`.
- After: the same code with the changes above.
- Both worktrees had independent installs with equal dependency versions.

#### Micro

PHP 8.4.28, CLI OPcache enabled, JIT disabled, each process pinned to one core. Each figure is the median of seven processes per revision, alternating which revision ran first. Each process took seven 200 ms samples per scenario and reported their median. Ranges are the lowest and highest process medians.

#### Request level

The chirps workload of the public framework benchmark, run with its own runner (`k6/run-ci.py`): 40 clients, 80% page requests (`Chirp::with('author')->orderByDesc('id')->paginate(50)` as JSON) and 20% single chirps, on MySQL 8.4. The application has one CPU and two workers, and PHP runs with `opcache.jit=function`. Each run is three trials of a 60-second capacity phase and a 60-second phase at a fixed 50 requests per second. Both images were built from the same application, each with the framework packages of its revision.

### Results

#### Micro

Microseconds per conversion. Bytes are the peak heap one conversion adds.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `collection-to-array-15` | 182.2 | 109.6 | −39.9% | 176.7–188.1 / 104.6–112.5 | 17,744 → 16,144 |
| `collection-to-array-100` | 1,183.2 | 388.8 | −67.1% | 1,165.8–1,218.1 / 379.6–394.6 | 105,184 → 62,104 |
| `collection-to-array-plain-100` | 437.5 | 267.5 | −38.8% | 429.4–450.7 / 262.7–271.0 | 55,624 → 56,208 |
| `collection-to-array-unshared-100` | 1,203.7 | 844.5 | −29.8% | 1,161.5–1,254.9 / 836.4–877.7 | 105,184 → 113,576 |
| `collection-to-array-nested` | 996.2 | 646.1 | −35.1% | 974.8–1,047.1 / 619.9–661.7 | 113,696 → 114,296 |
| `collection-to-array-empty-children-100` | 622.3 | 441.2 | −29.1% | 614.5–643.0 / 436.1–454.0 | 77,968 → 78,552 |
| `resource-collection-100` | 1,440.0 | 595.4 | −58.7% | 1,421.8–1,483.2 / 588.9–605.6 | 140,432 → 96,512 |
| `collection-json-15` | 187.4 | 113.5 | −39.5% | 181.3–193.3 / 110.9–116.7 | 19,152 → 16,712 |
| `collection-json-100` | 1,230.4 | 439.1 | −64.3% | 1,219.4–1,264.9 / 430.4–442.1 | 128,928 → 85,008 |
| `model-to-array` | 11.64 | 11.65 | 0.0% | 11.39–11.91 / 11.41–12.15 | 2,872 → 2,104 |
| `model-to-array-plain` | 4.21 | 4.05 | −3.9% | 4.10–4.27 / 3.93–4.28 | 1,624 → 1,240 |

A collection of two models is the smallest that starts a pass. Measured afterwards the same way, with the later changes on this branch also in place: `collection-to-array-2` 26.81 → 22.45 µs, −16.3% (ranges 26.12–30.26 / 21.93–23.27, bytes 4,736 → 5,256).

Reuse of shared related models, measured on its own by switching it off (median of five processes each): with reuse off, the shared and the unshared 100-chirp cases take the same time. Reuse makes the shared case 53% faster. It costs the unshared case about 6%: 0.15 µs per parent to look up the pass and 0.35 µs per related model to keep its array. Keeping the arrays in a `WeakMap` and in arrays keyed by object id measured the same.

#### Request level

| | Before | After | Change |
| --- | ---: | ---: | ---: |
| Capacity, requests per second (three trials) | 477.6, 481.3, 526.2 | 591.6, 599.8, 593.1 | |
| Capacity, median | 481.3 | 593.1 | +23.2% |
| Application CPU per request at capacity, median | 2.076 ms | 1.685 ms | −18.8% |
| Application CPU per request at 50 requests per second, median | 2.217 ms | 1.847 ms | −16.7% |
| p95 at 50 requests per second, median | 7.66 ms | 6.25 ms | −18.4% |
| p95 at capacity (three trials) | 174.2, 126.8, 86.9 ms | 79.1, 135.7, 141.3 ms | |

The p95 at capacity does not compare the revisions. It moves between trials of one revision by more than it moves between revisions, at near-equal throughput. Use the fixed-rate p95.

## Batch hydration

Hydrating the rows of a query in one batch is 46% to 78% faster, and the public chirps workload gains 2.4%.

### What changed

- `Model::newManyFromBuilder()` works out once per batch whether anything can receive the `retrieved` event, and skips the event call for every row when nothing can.
- For a class that inherits the methods that set a row, each row's attributes and original values are assigned directly, and the connection the copied model already has is not set again.
- A class that overrides one of those methods keeps its per-row steps, and `retrieved` still fires for every row when a listener or observer can receive it or the model dispatches its own `retrieved` event.

### Method

- Before: components `e2a5ba01f`.
- After: the same code with the changes above.
- The machine, the PHP build and the micro method are the ones above.
- Request level: as above, but the benchmark entry now runs one worker. Each side ran twice, the two runs before first. Figures are the median of the six trials, with the lowest and highest trial.

### Results

#### Micro

Microseconds per call. A call hydrates the rows through one query builder, as a query does.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `hydrate-1` | 10.42 | 10.56 | +1.3% | 10.12–10.59 / 10.28–10.71 | 3,096 → 3,096 |
| `hydrate-15` | 29.89 | 16.24 | −45.7% | 29.34–30.73 / 15.94–16.58 | 13,976 → 13,432 |
| `hydrate-100` | 128.6 | 38.3 | −70.2% | 127.0–132.2 / 37.5–40.5 | 81,496 → 80,952 |
| `hydrate-1000` | 1,176.3 | 262.7 | −77.7% | 1,135.8–1,188.2 / 254.2–283.0 | 790,616 → 790,072 |
| `hydrate-listener-100` | 201.8 | 174.4 | −13.6% | 200.3–207.3 / 170.9–180.9 | 81,496 → 81,496 |

A row costs 1.16 µs before and 0.25 µs after. Removing one step at a time from the old loop (median of five processes each) puts 0.69 µs on the `retrieved` event call, 0.16 µs on `setRawAttributes()` and 0.03 µs on `setConnection()`.

Two rows are the smallest batch. Measured afterwards the same way: `hydrate-2` 14.50 → 12.53 µs, −13.6% (ranges 14.11–15.63 / 12.41–13.38, 4,152 bytes both).

One row is built on its own and does not use this path, so `hydrate-1` is level: its ranges overlap. The serialization scenarios run none of the changed code and read within 3% either way, each with overlapping ranges.

A later fix to two differences between a batch and rows built one by one (`32af83a51`, against `acd62e5e2`) is level: −1.2% to +1.5% on the six `hydrate-*` scenarios over seven processes, each with overlapping ranges.

#### Request level

| | Before | After | Change |
| --- | ---: | ---: | ---: |
| Requests per second at capacity | 647.7 (645.6–656.4) | 663.2 (660.4–672.4) | +2.4% |
| Application CPU per request at capacity | 1.543 ms (1.523–1.548) | 1.507 ms (1.486–1.513) | −2.3% |
| Application CPU per request at 50 requests per second | 1.856 ms (1.842–1.896) | 1.820 ms (1.805–1.876) | −1.9% |
| p95 at 50 requests per second | 6.15 ms (5.65–6.40) | 6.15 ms (5.48–6.21) | level |

Every trial after is faster than every trial before. A page of this workload hydrates 60 rows, so the request gains less than the micro scenarios.

## Relation keys

Gathering the keys of an eager load is 50% to 95% faster, and its cost no longer grows with the square of the number of parents.

### What changed

- `Relation::getKeys()`, which has-one, has-many, many-to-many and through relations use for an eager load, reads each parent's key in one loop. Integer and string keys are deduplicated through array lookups. Before, each key was compared with every key kept so far, through four intermediate collections.
- The result is the same array: each key once, compared strictly, under the position of its first model, in sorted order.

### Method

- Before: components `f832c3022`.
- After: the same code with the change above.
- The machine, the PHP build and the micro method are the ones above.
- No request-level run: the chirps workload eager loads a `belongsTo` relation, which gathers its keys elsewhere.

### Results

Microseconds per call. A call gathers the keys of that many parents, each with its own key, newest first.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `relation-keys-15` | 9.21 | 3.82 | −58.6% | 9.03–9.35 / 3.74–3.85 | 3,680 → 1,744 |
| `relation-keys-100` | 53.1 | 24.6 | −53.7% | 52.2–54.7 / 24.2–24.9 | 13,552 → 19,088 |
| `relation-keys-1000` | 1,079.5 | 283.8 | −73.7% | 1,057.5–1,099.3 / 281.0–288.3 | 82,160 → 102,544 |
| `relation-keys-10000` | 66,770.5 | 4,946.1 | −92.6% | 66,316.4–68,147.8 / 4,667.0–5,064.1 | 1,188,080 → 1,577,104 |
| `relation-keys-string-15` | 9.67 | 3.94 | −59.2% | 9.50–9.81 / 3.90–4.03 | 3,680 → 1,744 |
| `relation-keys-string-100` | 78.2 | 39.0 | −50.2% | 77.7–78.8 / 38.2–40.4 | 13,552 → 19,088 |
| `relation-keys-string-1000` | 2,570.0 | 553.0 | −78.5% | 2,511.9–2,603.4 / 544.1–558.0 | 82,160 → 102,544 |
| `relation-keys-string-10000` | 195,323.6 | 8,938.7 | −95.4% | 193,160.6–196,606.5 / 8,587.1–9,251.2 | 1,188,080 → 1,577,104 |

From 100 keys up, the peak heap of a call is 25% to 41% higher: the lookup array is held beside the result until the call returns, 0.39 MB more for 10,000 parents.

## BelongsTo keys

Gathering the foreign keys of a `belongsTo` eager load is 7% to 26% faster, and a call that had to hold every child's key now holds only the distinct ones.

### What changed

- `BelongsTo::getEagerModelKeys()` deduplicates the keys as it gathers them, through the array's own keys, when they are all integers or all strings. Only the distinct keys are then sorted. Before, it sorted every child's key and then removed the duplicates with `array_unique()`, which converts each one to a string to compare it.
- Any other mix of keys, such as integers with numeric strings, takes the same steps as before.
- The list holds the same keys. Its order is the same whenever PHP orders the keys consistently, which covers integers, UUIDs and other strings of one kind. PHP's comparison has no consistent order for some mixes of numeric and other strings (`'9'`, `'10'` and `'5a'`); there the old order already depended on the order of the children, and the new one can differ from it.

### Method

- Before: components `02c1a46d6`.
- After: the same code with the change above.
- The machine, the PHP build and the micro method are the ones above.
- No request-level run: a page of the chirps workload gathers 50 keys, and the change saves 2.4 µs of its 1.48 ms.

### Results

Microseconds per call. A call gathers the foreign keys of that many children, newest first. The first four rows and `belongs-to-keys-string-100` are children of ten parents.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `belongs-to-keys-15` | 5.28 | 4.73 | −10.5% | 5.21–5.33 / 4.69–4.91 | 2,064 → 1,048 |
| `belongs-to-keys-50` | 17.02 | 14.60 | −14.2% | 16.54–17.23 / 14.42–14.92 | 4,944 → 1,048 |
| `belongs-to-keys-100` | 35.07 | 28.77 | −18.0% | 34.21–35.98 / 28.42–29.34 | 11,856 → 1,048 |
| `belongs-to-keys-1000` | 402.4 | 296.4 | −26.3% | 396.8–407.5 / 290.6–302.0 | 62,544 → 1,048 |
| `belongs-to-keys-distinct-100` | 35.34 | 32.95 | −6.8% | 34.93–35.76 / 32.49–33.24 | 16,368 → 10,840 |
| `belongs-to-keys-distinct-1000` | 391.7 | 364.4 | −7.0% | 383.7–394.4 / 361.6–370.5 | 113,776 → 61,528 |
| `belongs-to-keys-string-100` | 39.57 | 30.35 | −23.3% | 38.75–40.12 / 29.99–30.58 | 11,856 → 1,048 |
| `belongs-to-keys-string-distinct-1000` | 479.5 | 483.0 | +0.7% | 475.1–483.9 / 482.0–500.7 | 82,064 → 61,528 |

A thousand distinct string keys are level: nothing is deduplicated, and the ranges overlap. Every other row is outside its spread.

Most of what is left is reading the foreign key from each child, about 0.23 µs a child.

Two other forms were measured on the bare lists, without the models: gathering every key and deduplicating integers afterwards with `array_flip()` was slower and raised the peak heap by up to 31%, and a version with one state per kind of key was at most 5% faster on the bare list, 0.05 µs for a page of 50 keys, with three times the code.

## Serialization plan

Converting models through a plan compiled once per class, and without the recursion guard when a model has no loaded relations, makes a collection 17% to 51% faster to turn into an array. The public chirps workload goes from 691 to 730 requests per second. A class neither change can serve is 2% to 4% slower, about 0.1 µs per model.

### What changed

- Each model class gets a `SerializationPlan` on first use: which keys hold dates, which have a scalar cast, and which need the general date, accessor and cast methods. `attributesToArray()` converts through it, where every model went through the chain of methods that work those answers out again.
- The plan converts in place only what it reproduces exactly: plain values, `int`, `bool` and `string` casts, and dates. A stored date is serialized directly as before, and any other date goes through the model's `asDateTime()` and `serializeDate()`. Any other key goes through the same methods as before, called with those keys alone.
- Hidden, visible and appended attributes, `$timestamps` and the date format are still read from each model. A model whose casts were changed gets a plan for those casts, kept for the next model with the same casts.
- A class that overrides a method the plan does without keeps converting through those methods.
- `toArray()` converts the attributes of a model with no loaded relations without the recursion guard, and returns them when converting them loaded none. This does not read the plan, so it serves a class the plan refuses too, unless the class overrides the relation step.

### Method

- Before: components `0581fcc29`.
- After: `a15a18276`, which differs from it in tests only, with the changes above.
- The machine, the PHP build and the micro method are the ones above, with five processes per revision, and seven for `collection-to-array-refused-100`.
- Request level: as above, with one worker. Each side ran twice. Figures are the median of a run's three trials, with the lowest and highest trial.

### Results

#### Micro

Microseconds per conversion. Bytes are the peak heap one conversion adds.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `collection-to-array-2` | 22.75 | 15.84 | −30.4% | 22.24–23.28 / 15.64–16.39 | 5,256 → 5,648 |
| `collection-to-array-15` | 107.0 | 67.3 | −37.1% | 106.4–111.3 / 66.8–68.0 | 16,144 → 16,536 |
| `collection-to-array-100` | 381.6 | 274.6 | −28.0% | 376.5–398.6 / 268.5–278.6 | 62,104 → 62,496 |
| `collection-to-array-plain-100` | 271.2 | 132.5 | −51.1% | 266.3–274.6 / 130.9–133.3 | 56,208 → 55,896 |
| `collection-to-array-casts-100` | 370.1 | 182.9 | −50.6% | 360.8–372.1 / 182.0–183.6 | 62,016 → 61,496 |
| `collection-to-array-general-100` | 537.2 | 367.3 | −31.6% | 509.7–554.5 / 362.8–369.2 | 109,064 → 109,400 |
| `collection-to-array-merged-casts-100` | 378.8 | 209.0 | −44.8% | 367.2–385.7 / 207.8–211.6 | 62,016 → 61,496 |
| `collection-to-array-made-hidden-100` | 372.1 | 190.0 | −48.9% | 363.6–380.7 / 188.3–194.0 | 62,016 → 61,872 |
| `collection-to-array-zone-100` | 2,671.9 | 1,962.3 | −26.6% | 2,652.2–2,714.7 / 1,939.7–2,007.7 | 455,488 → 193,656 |
| `collection-to-array-refused-100` | 372.1 | 385.7 | +3.7% | 361.6–391.3 / 373.5–390.7 | 62,016 → 62,032 |
| `collection-to-array-unshared-100` | 856.9 | 484.5 | −43.5% | 829.3–884.9 / 479.2–502.1 | 113,576 → 113,968 |
| `collection-to-array-nested` | 653.0 | 331.4 | −49.3% | 633.0–660.1 / 327.3–345.0 | 114,296 → 113,984 |
| `collection-to-array-empty-children-100` | 442.8 | 366.8 | −17.2% | 435.8–445.3 / 364.5–370.1 | 78,552 → 78,944 |
| `resource-collection-100` | 603.9 | 474.6 | −21.4% | 595.8–619.9 / 464.3–478.6 | 96,512 → 96,512 |
| `collection-json-15` | 114.0 | 74.3 | −34.8% | 112.1–116.3 / 71.9–75.4 | 16,712 → 16,712 |
| `collection-json-100` | 434.2 | 318.5 | −26.7% | 427.7–446.9 / 314.0–324.7 | 85,008 → 85,008 |
| `model-to-array` | 10.88 | 7.97 | −26.7% | 10.52–11.18 / 7.88–8.13 | 2,104 → 2,104 |
| `model-to-array-plain` | 3.74 | 2.66 | −28.9% | 3.66–3.91 / 2.60–2.68 | 1,240 → 536 |

Every row but `collection-to-array-refused-100` is outside its spread.

The accounts of the six rows after `collection-to-array-plain-100` have a hidden `hashed` password, a `bool` and a `datetime` cast, and an accessor for a value that is not stored. In `collection-to-array-general-100` every account also stores a column with an `array` cast, which the plan leaves to the general cast method.

A model with loaded relations keeps the guard, which is why the 100 chirps that share ten authors gain less than the 100 that have none.

The two rows for changed models matter as much as the gain. A first form of the plan was only used by a model whose settings were still its class's own, and sent every other model through the general methods. Measured the same way, that made a model 5% to 11% slower than before after `makeHidden()`, `append()` or `mergeCasts()`. `withCasts()` and `withExists()` change the casts of every model of a query.

In a zone other than UTC no stored date can be serialized directly, so each of an account's three dates goes through Carbon. That is 16.9 of the 19.6 µs left per model. A form of the plan that sent those dates through the general methods was 7.6% slower than before here.

`collection-to-array-refused-100` is the worst case for a class neither change can serve. It overrides `getArrayableItems()`, which the plan and the relation step both call, so its models keep the guard and the general methods and pay for the two per-class checks that find that out. It measured +3.7% over seven processes and +0.5% over five, with overlapping ranges both times, and +2.4% and +4.0% per model measured on its own. One such check costs 22 ns in a loop and more inside a conversion.

Measured on their own, per model in a collection of 100 accounts (median of five or seven processes each):

- A class the plan refuses that leaves the relation step alone, as a pivot does, skips the guard: 3.90 → 3.17 µs. With a loaded relation it keeps the guard and pays one check: +1.3% to +4.5% over five comparisons (5.69 → 5.84 µs in the last).
- A class with its own `serializeDate()` keeps its plan: 19.8 → 14.4 µs.
- An accessor on a stored column: 5.06 → 3.09 µs. An appended accessor: 5.95 → 3.34 µs.
- A UUID or ULID model compares the same properties as a model with an integer key, in place of calling `getCasts()`: 1.96 → 1.82 µs.
- Reading the connection name from the model's property, for a class that inherits `getConnectionName()`: 5.08 → 4.91 µs for a chirp with its own author.
- Reusing the plan's hidden and visible keys when a model's relations are filtered measured level (4.28 against 4.35 µs, overlapping ranges) and was not kept. Reading the per-class answers through `self::` measured level too, and so did one three-state value in place of the two `toArray()` checks (+2.1% against +2.4% on a refused class without relations, overlapping ranges).

#### Request level

| | Run | Before | After | Change |
| --- | --- | ---: | ---: | ---: |
| Requests per second at capacity | 1 | 670.9 (668.6–692.3) | 715.0 (674.7–715.9) | +6.6% |
| | 2 | 691.1 (684.1–693.9) | 729.8 (725.0–730.4) | +5.6% |
| Application CPU per request at capacity | 1 | 1.490 ms (1.444–1.494) | 1.397 ms (1.396–1.481) | −6.2% |
| | 2 | 1.446 ms (1.440–1.460) | 1.369 ms (1.368–1.378) | −5.3% |
| Application CPU per request at 50 requests per second | 1 | 1.777 ms (1.755–1.802) | 1.733 ms (1.707–1.832) | −2.5% |
| | 2 | 1.771 ms (1.730–1.782) | 1.656 ms (1.653–1.666) | −6.5% |
| p95 at 50 requests per second | 1 | 6.00 ms (5.92–6.11) | 5.75 ms (5.32–6.70) | level |
| | 2 | 5.95 ms (5.88–6.03) | 5.54 ms (5.54–5.58) | −6.9% |

In the first run the last trial of the after image came out low (674.7 requests per second against 715.0 and 715.9), so that run's ranges overlap. In the second run, which ran the after image first, every trial after is better than every trial before on all four figures.

## Collection conversion

A collection that converts its models together, related models first, turns into an array 10% to 36% faster than through the plan alone. The public chirps workload goes from 724 to 756 requests per second. Models a collection leaves to convert themselves are no slower.

### What changed

- `Eloquent\Collection::toArray()` and `jsonSerialize()` hand their models to `Model::serializeModels()`, which converts them in one loop when they are all of one class that inherits the methods the loop does without. A model then needs no `toArray()` call, no recursion guard, and no lookup of its class's plan or of the pass.
- Related models are converted first, one relation at a time and by the same loop, so two classes no longer take turns through the same code. Only related models without loaded relations of their own are converted ahead. One look at the first model sends any other collection, such as the parents of child collections, back to converting each model on its own.
- A model is converted without the guard only when each of its loaded relations is null, already converted, or left out of its array. Any other model converts itself as before.
- A collection converted from inside the first step converts each model on its own, where every parent is guarded. Without that, a related model whose attribute code converts a collection of its parents was converted again without end.
- A collection class that overrides a method the inherited conversions run the models through keeps those conversions.

### Method

- Before: components `3c0ea5130`.
- After: the same code with the changes above.
- Micro: the method above, on PHP 8.5.13, which replaced 8.4.28 as the machine's `php` between the section above and this one. Both revisions ran on it, with five processes per revision, and seven for the six rows that came out under 5% or with overlapping ranges.
- Request level: as above, with one worker and one run per side. Figures are the median of the run's three trials, with the lowest and highest trial.

### Results

#### Micro

Microseconds per conversion. Bytes are the peak heap one conversion adds.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `collection-to-array-2` | 16.17 | 12.13 | −25.0% | 15.82–16.84 / 12.03–12.62 | 5,648 → 5,384 |
| `collection-to-array-15` | 68.7 | 47.8 | −30.5% | 67.8–70.2 / 46.7–49.3 | 16,536 → 16,752 |
| `collection-to-array-100` | 277.1 | 201.1 | −27.4% | 269.5–285.3 / 193.5–202.5 | 62,496 → 60,472 |
| `collection-to-array-plain-100` | 132.6 | 102.9 | −22.3% | 130.9–134.0 / 102.0–106.7 | 55,896 → 52,856 |
| `collection-to-array-casts-100` | 182.9 | 147.5 | −19.4% | 182.0–192.0 / 144.9–153.9 | 61,496 → 58,456 |
| `collection-to-array-general-100` | 360.9 | 323.9 | −10.3% | 357.7–364.3 / 318.4–343.6 | 109,400 → 106,360 |
| `collection-to-array-merged-casts-100` | 207.5 | 176.6 | −14.9% | 203.8–212.5 / 170.2–177.6 | 61,496 → 58,456 |
| `collection-to-array-made-hidden-100` | 192.3 | 157.5 | −18.1% | 188.2–195.7 / 156.8–159.2 | 61,872 → 58,832 |
| `collection-to-array-unshared-100` | 503.4 | 324.6 | −35.5% | 491.8–520.6 / 318.8–326.3 | 113,968 → 127,048 |
| `collection-to-array-pivot-100` | 394.5 | 265.4 | −32.7% | 390.8–397.5 / 261.4–271.1 | 65,168 → 78,248 |
| `collection-to-array-hidden-pivot-100` | 213.8 | 159.5 | −25.4% | 212.8–219.0 / 157.1–163.7 | 56,656 → 53,240 |
| `collection-to-array-nested` | 325.4 | 264.4 | −18.7% | 318.6–332.9 / 255.9–269.3 | 113,984 → 113,168 |
| `collection-json-15` | 73.4 | 56.6 | −22.9% | 71.8–75.7 / 55.4–57.1 | 16,672 → 16,752 |
| `collection-json-100` | 322.9 | 250.3 | −22.5% | 320.8–331.6 / 244.2–259.6 | 84,968 → 84,968 |
| `collection-to-array-zone-100` | 2,130.3 | 2,051.3 | −3.7% | 2,087.8–2,168.1 / 1,992.6–2,133.0 | 193,656 → 190,616 |
| `collection-to-array-refused-100` | 417.2 | 405.5 | −2.8% | 391.3–443.9 / 386.8–425.2 | 62,032 → 62,064 |
| `collection-to-array-empty-children-100` | 372.2 | 377.7 | +1.5% | 365.8–390.2 / 367.7–389.5 | 78,944 → 78,976 |
| `resource-collection-100` | 483.4 | 481.2 | −0.5% | 463.7–552.3 / 467.7–512.0 | 96,512 → 96,512 |
| `model-to-array` | 8.48 | 8.38 | −1.2% | 8.28–9.04 / 8.10–8.48 | 2,104 → 2,104 |
| `model-to-array-plain` | 2.76 | 2.73 | −1.1% | 2.69–2.95 / 2.71–2.82 | 536 → 536 |

The first fourteen rows are outside their spread. The last six, from seven processes each, are inside it, and they are the cases the change does not serve: dates that all take the parser, a class that overrides a method the loop does without, parents of child collections, resources (each converts its own model), and a model on its own. Over five processes the same six rows ranged from −1.4% to +4.1%, with overlapping ranges.

`collection-to-array-unshared-100` and `collection-to-array-pivot-100` add 13 KB to the peak: the related models gathered for a relation and their arrays are held in two short lists until the arrays are in the pass.

Measured on their own, per model in a collection of 100 (median of five processes each):

- Converting the related models by the same loop, in place of each one's own `toArray()`: 3.40 → 3.06 µs for a chirp with its own author, and 5.57 → 4.99 µs with an author and an account. Level elsewhere.
- The guard as one method that `toArray()` and the loop share costs nothing against the guard written out in `toArray()`: 4.34 against 4.43 µs for a model with a child collection, 8.06 against 8.26 µs for a model converted on its own.
- A model that hides a loaded relation, as `$hidden = ['pivot']` does, has to count as converted for that relation. Before it did, each such model failed the loop's check after the loop had skipped its pivot, and ran 6% slower than before the change (2.14 → 2.27 µs). With it: 1.53 µs.
- Not kept: deciding per model, inside `Model::toArray()`, whether the guard can be skipped. Every model with relations pays for that check, and a parent of a child collection can never pass it: +3% to +5% in four runs of five.

#### Request level

| | Before | After | Change |
| --- | ---: | ---: | ---: |
| Requests per second at capacity | 724.0 (720.0–734.2) | 756.0 (748.8–756.7) | +4.4% |
| Application CPU per request at capacity | 1.381 ms (1.361–1.388) | 1.322 ms (1.321–1.334) | −4.3% |
| Application CPU per request at 50 requests per second | 1.718 ms (1.701–1.755) | 1.629 ms (1.626–1.680) | −5.2% |
| p95 at 50 requests per second | 5.34 ms (4.98–5.67) | 5.34 ms (5.19–5.51) | level |

Every trial after is better than every trial before on the first three figures.

## Pass handed to the relation step

Handing the pass to the relation step makes a collection of models that each hold a related model 5% to 11% faster to turn into an array. Everything else is level.

### What changed

- A collection that converts its models together has the pass in hand, but `relationsToArray()` keeps Laravel's signature, so each model with a related model still looked the pass up in the coroutine's context. The body of `relationsToArray()` is now in a private method that takes the pass. The public method calls it without one, and the collection's loop calls it with its own.

### Method

- Before: components `e26c6d916`.
- After: the same code with the change above.
- Micro: as in the section above, with five processes per revision, and seven for the fourteen rows that came out under 5% or with overlapping ranges.
- No request-level run. The change is about 0.2 µs per model, so about 11 µs of the 1.3 ms a chirps request takes, which is below that benchmark's spread.

### Results

Microseconds per conversion. The peak heap is the same before and after on every row.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `collection-to-array-15` | 46.90 | 43.89 | −6.4% | 46.56–49.35 / 43.26–44.44 |
| `collection-to-array-100` | 197.0 | 174.9 | −11.2% | 190.8–199.0 / 173.8–180.9 |
| `collection-to-array-unshared-100` | 317.6 | 298.9 | −5.9% | 315.9–323.1 / 291.5–300.7 |
| `collection-to-array-pivot-100` | 264.7 | 247.3 | −6.6% | 260.9–271.4 / 245.0–253.6 |
| `collection-json-15` | 56.16 | 53.16 | −5.3% | 54.58–59.02 / 51.67–54.10 |
| `collection-json-100` | 249.0 | 228.8 | −8.1% | 242.5–262.4 / 223.7–233.6 |
| `collection-to-array-2` | 12.23 | 11.81 | −3.5% | 11.86–12.59 / 11.43–12.39 |
| `collection-to-array-plain-100` | 105.2 | 103.4 | −1.7% | 100.7–107.4 / 101.2–104.7 |
| `collection-to-array-casts-100` | 151.7 | 149.7 | −1.4% | 149.0–155.3 / 146.6–152.9 |
| `collection-to-array-general-100` | 331.3 | 328.0 | −1.0% | 324.1–342.8 / 325.5–333.2 |
| `collection-to-array-merged-casts-100` | 175.5 | 172.0 | −2.0% | 171.5–184.5 / 169.8–175.8 |
| `collection-to-array-made-hidden-100` | 159.0 | 157.5 | −1.0% | 157.4–162.0 / 154.4–161.5 |
| `collection-to-array-zone-100` | 2,072.8 | 2,085.0 | +0.6% | 1,973.7–2,125.5 / 1,995.6–2,097.5 |
| `collection-to-array-refused-100` | 397.6 | 408.6 | +2.8% | 383.2–421.0 / 401.9–420.5 |
| `collection-to-array-hidden-pivot-100` | 159.8 | 159.3 | −0.3% | 155.5–165.6 / 157.7–162.0 |
| `collection-to-array-nested` | 265.0 | 259.9 | −1.9% | 261.6–279.9 / 255.8–264.1 |
| `collection-to-array-empty-children-100` | 372.0 | 371.4 | −0.2% | 359.5–387.9 / 359.5–379.7 |
| `resource-collection-100` | 480.6 | 480.2 | −0.1% | 462.9–485.4 / 467.0–496.6 |
| `model-to-array` | 8.40 | 8.32 | −1.0% | 8.13–8.55 / 8.12–8.55 |
| `model-to-array-plain` | 2.68 | 2.72 | +1.3% | 2.63–2.75 / 2.60–2.74 |

The first six rows are outside their spread. The other fourteen, from seven processes each, are inside it.

The public `relationsToArray()` now makes one more method call, which every model converted outside a collection's loop goes through. Per model on its own, over seven processes, a class the loop refuses measured 3,940 → 3,918 ns and a model with an empty child collection 4,438 → 4,394 ns, so the call does not show.

Not kept: remembering the pass that started last in a static property, returned only to its own coroutine. One lookup went from 91 to 53 ns when the caller's pass was the newest one, and from 90 to 125 ns when another coroutine's was. That is every lookup of an older pass, and of a model converted on its own, while another coroutine's conversion waits on a query. Whole conversions gained 1% to 3%.

## Hydration and construction without throwaway models

A query no longer builds models that hold no row only to hand their settings on, and a new model of a plain class is assigned what its construction would produce. Hydrating one row is 67% faster, a one-row query 22%, `new Model` 92%, and the public chirps workload gains 8.6%.

### What changed

- `Eloquent\Builder::getModels()` hydrates on its own builder. It used to call `hydrate()` on the model, which went through `__call()` and built another Eloquent builder and base query only to hydrate.
- `Eloquent\Builder::hydrate()` by default hydrates from the query's own model and passes the query connection's writable name (`Connection::getWritableName()`). It used to build another model first, only to carry that name.
- `Model::__construct()` records, once per class, the property values construction leaves and assigns them to later instances, in place of running the trait initializers and the other construction steps again. A class with its own constructor, initializer or `defaults()`, or one that overrides a method those steps call, runs every step for each instance as before.

### Method

- Two steps, each measured against its parent: the first two changes (before: components `8aa57eba4`), then the constructor (before: `9b4818180`).
- The machine, the PHP build and the micro method are the ones above. Five processes per revision, and seven for the rows that came out under 5% or with overlapping ranges.
- Request level: as in the section above, for `8aa57eba4` (before), `9b4818180` (the first two changes) and the code with all three. Each ran twice: before, all three, all three, before, then the first two changes twice. Figures are the median of the six trials, with the lowest and highest trial.

### Results

#### Micro: hydrating from the query's own model

Microseconds per call.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `query-1` | 85.02 | 75.39 | −11.3% | 83.65–86.79 / 72.55–75.53 | 7,440 → 5,368 |
| `query-15` | 103.45 | 90.75 | −12.3% | 99.88–104.52 / 88.96–96.86 | 26,000 → 24,120 |
| `query-100` | 181.8 | 171.3 | −5.8% | 176.9–185.1 / 167.7–174.1 | 144,720 → 142,840 |
| `query-200` | 274.9 | 262.2 | −4.6% | 263.8–277.1 / 257.9–266.9 | 289,592 → 287,712 |
| `hydrate-1` | 10.37 | 6.34 | −38.9% | 10.19–10.61 / 6.13–6.46 | 3,096 → 1,312 |
| `hydrate-2` | 12.40 | 8.91 | −28.1% | 12.26–12.58 / 8.56–8.99 | 4,152 → 3,384 |
| `hydrate-15` | 15.54 | 12.24 | −21.3% | 15.31–15.84 / 11.94–12.39 | 13,432 → 12,664 |
| `hydrate-100` | 36.60 | 33.00 | −9.8% | 36.14–37.36 / 32.93–34.84 | 80,952 → 80,184 |
| `hydrate-1000` | 246.8 | 242.1 | −1.9% | 243.5–249.2 / 239.2–248.3 | 790,072 → 789,304 |
| `hydrate-listener-100` | 171.3 | 167.6 | −2.1% | 169.1–173.6 / 165.7–171.4 | 81,496 → 80,728 |

The saving is a fixed amount per call, about 4 µs for a hydrate and 10 µs for a query, so its share falls as the rows grow: the last two rows are inside their spread.

#### Micro: recorded construction

Microseconds per call. The peak heap is the same before and after on every row.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `model-new` | 2.558 | 0.211 | −91.8% | 2.492–2.583 / 0.210–0.216 |
| `model-new-defaults` | 2.531 | 2.571 | +1.6% | 2.506–2.595 / 2.550–2.635 |
| `query-1` | 75.98 | 66.18 | −12.9% | 73.17–77.13 / 65.00–66.89 |
| `query-15` | 92.78 | 82.39 | −11.2% | 90.54–94.56 / 80.31–83.62 |
| `query-100` | 171.7 | 160.0 | −6.9% | 168.2–172.7 / 157.1–162.9 |
| `query-200` | 265.6 | 256.4 | −3.5% | 259.8–268.5 / 244.4–259.5 |
| `hydrate-1` | 6.22 | 3.45 | −44.6% | 6.09–6.59 / 3.35–3.55 |
| `hydrate-2` | 8.77 | 5.84 | −33.3% | 8.63–9.11 / 5.68–5.98 |
| `hydrate-15` | 12.04 | 9.18 | −23.8% | 11.86–12.35 / 9.05–9.24 |
| `hydrate-100` | 33.13 | 29.98 | −9.5% | 32.83–33.77 / 29.08–30.44 |
| `hydrate-1000` | 245.6 | 241.8 | −1.6% | 244.0–247.0 / 235.1–244.0 |
| `hydrate-listener-100` | 169.5 | 163.6 | −3.5% | 164.8–174.3 / 159.3–167.5 |

Again a fixed amount per call, whatever the row count: about 2.8 µs for a hydrate and 10 µs for a query.

`model-new-defaults` is a class that runs every step for each instance. It pays for the lookup that finds that out, about 40 ns, which is inside its spread.

Not kept: the loop that assigns the recorded values written into the constructor, in place of a method of its own. `model-new` measured 202 ns against 214, and every other row was level. Static analysis reads the constructor's body for the properties it writes, and a write to a name it cannot read counts as a write to every property.

#### Request level

| | Before | First two changes | All three | Change per step | In all |
| --- | ---: | ---: | ---: | ---: | ---: |
| Requests per second at capacity | 750.3 (745.2–751.7) | 775.1 (768.4–790.1) | 814.7 (795.3–817.5) | +3.3%, +5.1% | +8.6% |
| Application CPU per request at capacity | 1.332 ms (1.329–1.341) | 1.289 ms (1.265–1.301) | 1.227 ms (1.222–1.256) | −3.2%, −4.8% | −7.9% |
| Application CPU per request at 50 requests per second | 1.634 ms (1.614–1.680) | 1.615 ms (1.594–1.659) | 1.534 ms (1.516–1.553) | −1.2%, −5.0% | −6.1% |
| p95 at 50 requests per second | 5.50 ms (4.91–5.54) | 5.06 ms (4.31–5.38) | 5.09 ms (4.96–5.15) | | −7.5% |

At capacity, every trial of each step is better than every trial of the step before it, on requests per second and on CPU per request.

## The steps a new instance repeats

`newInstance()` no longer repeats work that changes nothing on a new model. It is 63% faster, hydrating one row 28%, a one-row query 5%, and models with casts turn into arrays 4% to 9% faster.

### What changed

- `Model::getTable()` keeps the table name a class's own name gives, per class. It used to work the name out from the class name on every call for a model without `$table`.
- `mergeCasts()` leaves a model's casts alone when the merge would not change them. A model made by `newInstance()` used to get its own equal copy of its class's casts, so the serialization plan's check that a model still has those casts compared them entry by entry for every model. It now compares one array with itself.
- `newInstance()` does not merge casts the new model already has, and does not fill an empty array, for a class that inherits the methods those two calls run. Any other class keeps both calls.

### Method

- Before: components `4e4b088e3`.
- After: the same code with the changes above.
- The machine, the PHP build and the micro method are the ones above. Five processes per revision, and seven for the rows that came out under 5% or with overlapping ranges.
- Request level: as in the section above. Each side ran three times, in the order before, after, after, before, before, after. Figures are the median of the nine trials, with the lowest and highest trial.

### Results

#### Micro

Microseconds per call. The peak heap is the same before and after except for `model-new-instance` (1,912 → 1,536 bytes) and `collection-to-array-zone-100` (190,616 → 190,240).

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `model-new-instance` | 1.288 | 0.481 | −62.7% | 1.263–1.308 / 0.469–0.483 |
| `hydrate-1` | 3.47 | 2.50 | −27.9% | 3.35–3.71 / 2.50–2.56 |
| `hydrate-2` | 5.85 | 4.91 | −16.1% | 5.80–5.94 / 4.84–4.94 |
| `hydrate-15` | 9.17 | 7.97 | −13.1% | 9.11–9.30 / 7.92–8.03 |
| `hydrate-100` | 29.94 | 27.96 | −6.6% | 29.04–30.76 / 27.54–28.41 |
| `query-1` | 66.06 | 62.51 | −5.4% | 64.58–66.34 / 61.73–63.77 |
| `query-15` | 82.85 | 79.35 | −4.2% | 81.84–85.53 / 77.84–80.79 |
| `collection-to-array-casts-100` | 155.8 | 142.5 | −8.6% | 153.2–159.8 / 140.3–143.0 |
| `collection-to-array-made-hidden-100` | 157.6 | 145.5 | −7.7% | 157.1–159.1 / 142.0–146.8 |
| `collection-to-array-general-100` | 326.4 | 314.4 | −3.7% | 320.9–338.1 / 306.3–319.1 |

These ten rows are outside their spread. Inside it, from seven processes each: `query-100` −2.9%, `query-200` −0.9%, `hydrate-1000` −2.3%, `hydrate-listener-100` −0.5%, `model-new` −1.2%, `model-new-defaults` +0.3%, and the other seventeen serialization scenarios between −3.1% and +3.0%.

A class that overrides one of the methods the two calls run keeps both calls and pays for the lookup that finds that out. Measured with a class that has its own `fill()`, over seven processes: `newInstance()` 3,356 → 3,397 ns (+1.2%, ranges overlapping) with `$table` set, and 3,805 → 3,371 ns (−11.4%) with the table name taken from the class.

#### Request level

| | Before | After | Change |
| --- | ---: | ---: | ---: |
| Requests per second at capacity | 812.4 (800.8–825.1) | 826.9 (805.3–838.3) | +1.8% |
| Application CPU per request at capacity | 1.230 ms (1.211–1.248) | 1.208 ms (1.192–1.241) | −1.8% |
| Application CPU per request at 50 requests per second | 1.535 ms (1.513–1.563) | 1.537 ms (1.523–1.596) | level |
| p95 at 50 requests per second | 5.02 ms (4.63–5.13) | 4.91 ms (4.48–5.16) | −2.2% |

The trials overlap on every figure, and the third pair of runs read level, so this workload neither confirms nor rules out a gain of this size. The change is kept on its micro figures.

## Parent keys read once per eager load

An eager load reads each parent's key once where it read it twice, and a plain attribute read does two fewer comparisons. A `belongsTo` load onto a page of 50 models is 11% faster, the steps of a `hasMany` load around its query 10%, and a plain attribute read 15%.

### What changed

- Every relation read each parent's key twice: once for the `where in` of its query and once to match the results. The keys read for the query are now kept on the relation and used for the match when it gets the same models (`Relation::rememberEagerKeys()` and `takeEagerKeys()`). `BelongsTo`, `HasOne`, `HasMany`, `BelongsToMany`, the through relations and their morph forms all do this. A match for other models, or after keys read under another name, reads them itself as before.
- `BelongsTo::getForeignKeyFrom()` calls `enum_value()` only for an enum.
- `getAttribute()` no longer compares every stored name with the two timestamp column names: that answer is part of the per-class answer it already keeps for each name. Its test for an empty name moved below the direct read, which an empty name never takes.

### Method

- Before: components `9a940db7c`.
- After: the same code with the changes above.
- The machine, the PHP build and the micro method are the ones above. Five processes per revision, and seven for the rows that came out under 5% or with overlapping ranges.
- The attribute reads are from a scratch script that reads one attribute of each of 50 chirps in a loop; its figures are per read and include 31 ns of the loop itself.
- Whole requests: `tests/Benchmarks/Http/benchmark.php`, five processes per revision.

### Results

#### Micro

Microseconds per call.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `eager-load-belongs-to-50` | 165.6 | 147.7 | −10.9% | 160.3–169.2 / 145.9–149.0 |
| `eager-steps-has-many-100` | 283.5 | 254.7 | −10.2% | 278.6–289.4 / 251.2–255.3 |
| `belongs-to-match-50` | 23.97 | 20.99 | −12.4% | 23.49–24.42 / 20.72–21.28 |
| `belongs-to-keys-50` | 14.20 | 12.25 | −13.8% | 14.06–14.52 / 12.20–12.69 |
| `belongs-to-keys-1000` | 303.5 | 258.0 | −15.0% | 301.3–306.9 / 253.6–258.8 |
| `belongs-to-keys-string-100` | 29.89 | 26.09 | −12.7% | 29.82–30.50 / 25.52–26.76 |
| `relation-keys-100` | 26.24 | 23.36 | −11.0% | 25.99–26.71 / 23.19–23.74 |
| `relation-keys-string-100` | 40.46 | 37.11 | −8.3% | 39.93–40.74 / 36.98–38.12 |

Keeping the keys costs memory until the match: the peak heap of `belongs-to-keys-1000` goes from 1,048 to 21,232 bytes, about 20 bytes per parent, and `eager-load-belongs-to-50` from 5,928 to 7,328.

The two parts measured one on top of the other:

- The kept keys and the enum test alone: `eager-load-belongs-to-50` −8.0% (164.7 → 151.4) and `eager-steps-has-many-100` −6.1% (283.3 → 266.1). The key steps on their own were 3% to 8% slower, since they now store each key, and `belongs-to-match-50`, which reads the keys itself, was level (+2.2%, ranges overlapping).
- The attribute read on top turns those rows into the gains above.

Nanoseconds per attribute read:

| Read | Before | After | Change |
| --- | ---: | ---: | ---: |
| `getAttribute()` of a stored value | 178 | 151 | −15.0% |
| The same through `$model->name` | 232 | 202 | −13.0% |
| The key, with its integer cast | 191 | 161 | −16.0% |
| A timestamp column | 4,826 | 4,771 | level |
| A name that is not stored | 878 | 874 | level |
| A loaded relation through `$model->relation` | 693 | 685 | level |

The last three rows are level over seven processes with JIT on as well.

#### Whole request

Microseconds per request.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `request-chirps-page` | 817.9 | 797.4 | −2.5% | 806.1–832.2 / 787.5–800.3 |
| `request-chirp` | 409.3 | 411.1 | level | 405.7–421.0 / 402.1–412.8 |
| `request-plain` | 66.66 | 66.11 | level | 65.94–67.33 / 65.33–66.70 |

### Measured and dropped

- A shortcut in `setRelation()` that skips the call that hands a relation autoload callback on, for a class that inherits it: 1.6% faster for such a class with ranges overlapping, and 31% slower for a class with its own method (5.19 → 6.78 µs for 50 calls). The per-class lookup costs what the two calls it saves cost.
- The test for an empty name kept above the direct read: 3% to 5% slower per read than moving it.

## The changed attributes and timestamps of a save

A save works out which attributes changed once where it did so for every step that asked, and compares stored timestamps without parsing them. Saving a model with one changed attribute is 58% faster, a delete 47%, a save with nothing changed 37%, an insert 21%.

### What changed

- Two date values that differ were each parsed by Carbon to compare them. When both are stored timestamps, null or `''`, they are their own stored form and are not parsed. This holds for a class that inherits the date conversion methods, in UTC, with the default date factory, no test clock and the `Y-m-d H:i:s` format; any other model parses as before.
- An update records the changes it has just written, and no longer works them out again from the attributes. A class with its own `getDirtyForUpdate()` or `refreshSavedAttributes()`, or with `$refreshes`, keeps the second pass.
- `finishSave()` looks for changes only when `touchOwners()` can do something with the answer: the model has touched relations, or its class has its own `touchOwners()`. `touchOwners()` returns before the recursion guard when there are no touched relations.
- `isDirty()` of one name compares that attribute alone, and with no name it stops at the first changed attribute, for a class that inherits `getDirty()` and `hasChanges()`.
- The saved changes are stored directly for a class that inherits `syncChanges()`.
- `originalIsEquivalent()` reads its two values directly.
- The statement: the PostgreSQL and SQLite grammars no longer group an update's columns because one of them carries a table name, as Eloquent's `updated_at` does; `Query\Builder::getFromAlias()` returns a name without whitespace as it is; and `Eloquent\Builder::addUpdatedAtColumn()` looks the caller's timestamp up by its exact key.

### Method

- Before: components `8c553b08b`.
- After: the same code with the changes above.
- The machine, the PHP build and the micro method are the ones above. Five processes per revision.
- The scenarios that write run on a connection that answers every statement at once, with the SQLite grammar, so the database is not in the figures.
- Whole requests: `tests/Benchmarks/Http/benchmark.php`, five processes per revision.

### Results

#### Micro

Microseconds per call.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `save-update` | 112.1 | 47.2 | −57.8% | 111.6–113.5 / 46.9–47.9 |
| `model-update` | 116.9 | 48.9 | −58.1% | 114.6–117.2 / 48.4–50.4 |
| `model-delete` | 16.03 | 8.47 | −47.1% | 15.87–16.21 / 8.41–8.57 |
| `save-unchanged` | 6.76 | 4.24 | −37.2% | 6.65–6.90 / 4.20–4.36 |
| `save-insert` | 57.3 | 45.2 | −21.2% | 54.7–57.6 / 44.1–45.7 |
| `create` | 68.5 | 57.6 | −15.9% | 66.1–70.2 / 57.1–57.9 |
| `builder-update` | 27.88 | 24.34 | −12.7% | 27.48–28.22 / 24.14–24.70 |
| `model-new-filled` | 7.68 | 7.82 | level | 7.60–7.88 / 7.67–7.99 |

`model-new-filled` runs none of the changed code. The peak heap of a save falls with it: `save-update` 11,416 → 10,112 bytes, `save-insert` 8,368 → 6,784.

The worst cases:

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `save-update-customized` | 114.5 | 93.4 | −18.5% | 112.8–114.8 / 91.0–95.1 |
| `save-update-zone` | 114.0 | 60.2 | −47.2% | 113.1–116.4 / 60.0–61.6 |

A class with its own version of every skipped step keeps every general path. It still gains from the changes that are not shortcuts: `touchOwners()` returning before the recursion guard, the direct reads and the statement. Outside UTC the dates are parsed as before and the rest applies.

Read queries, which reach `getFromAlias()`, and the base builder's own writes, with `tests/Benchmarks/QueryBuilder/benchmark.php`:

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `query-1` | 56.07 | 55.18 | level | 54.48–56.37 / 54.37–55.30 |
| `query-15` | 74.27 | 72.13 | level | 71.86–74.72 / 71.83–72.83 |
| `query-100` | 151.9 | 148.6 | level | 151.4–152.3 / 146.8–159.3 |
| `query-200` | 242.3 | 241.6 | level | 237.6–243.9 / 238.3–242.9 |
| `eager-load-belongs-to-50` | 134.9 | 132.5 | level | 134.4–138.4 / 128.6–138.0 |
| `write-update-limit-sqlite` (QueryBuilder) | 7.13 | 6.75 | −5.3% | 7.08–7.15 / 6.69–6.95 |
| `write-delete-limit-pgsql` (QueryBuilder) | 7.19 | 6.86 | −4.6% | 7.08–7.24 / 6.79–7.02 |
| `write-update-limit-pgsql` (QueryBuilder) | 8.67 | 8.38 | −3.3% | 8.52–8.87 / 8.29–8.59 |
| `write-delete-limit-sqlite` (QueryBuilder) | 5.64 | 5.50 | −2.5% | 5.60–5.73 / 5.40–5.64 |

The ranges of the last two overlap. The four limited writes qualify a row identifier with the alias. The other thirteen `write-update*`, `write-upsert*`, `write-increment` and `write-update-or-insert` scenarios of that suite are level, between −1.4% and +1.8% with overlapping ranges: none of them gives the PostgreSQL or SQLite grammar a column with its table name, which the Eloquent scenarios above do.

#### Whole request

Microseconds per request.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `request-chirps-page` | 753.6 | 746.2 | level | 739.5–760.9 / 741.9–789.3 |
| `request-chirp` | 383.1 | 379.8 | level | 377.0–388.3 / 374.7–393.1 |

Both requests only read.

## Direct attribute writes and comparisons

Setting an attribute that has no mutator, and no cast or a common one, stores it without the mutator, date and cast checks, and a changed attribute of that kind is compared the same way. A new model given two attributes is 52% faster to build, an insert 34%, a save with one changed attribute 18%. A model with a UUID or ULID key, which every direct attribute path refused, now takes them all: reading three of its attributes is 80% faster.

### What changed

- `setAttribute()` stores a value directly when the name has no set mutator and is not a JSON path, and its cast is none, `int`, `float`, `string`, `bool`, a date or a JSON cast, by its exact spelling. Dates still go through `fromDateTime()`, booleans are cast and JSON is encoded. Any other cast, and a class with its own version of a check this skips, takes the checks as before.
- `originalIsEquivalent()` compares an attribute with no cast, or an `int`, `string` or `bool` cast, without the date and cast checks, for a class that inherits them.
- `fromDateTime()` returns a stored UTC timestamp string as it is, and formats a date of the framework's own immutable class without copying it first, on the conditions the stored-timestamp comparison above has.
- The key's type and incrementing getters are no longer on the lists that refuse a class. They only decide the cast of the key, so a class with its own (`HasUuids` and `HasUlids` give a model both) is asked for its key's cast and every other attribute does without them.

### Method

- Before: components `90a187e1f`.
- After: the same code with the changes above.
- The machine, the PHP build and the micro method are the ones above. Five processes per revision.
- The scenarios that write run on a connection that answers every statement at once, with the SQLite grammar, so the database is not in the figures.
- Whole requests: `tests/Benchmarks/Http/benchmark.php`, five processes per revision.

### Results

#### Micro

Microseconds per call.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `model-read-uuid` | 3.13 | 0.613 | −80.4% | 3.05–3.22 / 0.602–0.623 |
| `model-new-filled-casts` | 24.59 | 5.77 | −76.6% | 24.46–24.99 / 5.68–5.81 |
| `model-new-filled` | 7.74 | 3.75 | −51.5% | 7.59–7.89 / 3.63–3.95 |
| `save-insert` | 44.59 | 29.63 | −33.6% | 44.11–44.92 / 28.35–29.98 |
| `create` | 57.37 | 41.02 | −28.5% | 55.45–58.82 / 40.83–41.76 |
| `save-update-casts` | 54.24 | 40.26 | −25.8% | 52.89–54.92 / 40.12–41.62 |
| `save-update-uuid` | 48.68 | 39.14 | −19.6% | 47.50–50.13 / 38.98–39.57 |
| `save-update` | 47.00 | 38.41 | −18.3% | 46.17–47.34 / 38.06–38.97 |
| `model-update` | 47.90 | 40.19 | −16.1% | 47.75–48.94 / 39.76–41.55 |
| `save-update-zone` | 60.42 | 54.14 | −10.4% | 59.71–62.44 / 54.10–55.13 |
| `builder-update` | 24.11 | 23.28 | −3.5% | 23.54–25.05 / 22.91–23.67 |
| `model-delete` | 8.32 | 8.33 | level | 8.07–8.75 / 8.27–8.40 |
| `save-unchanged` | 4.25 | 4.36 | level | 4.21–4.37 / 4.29–4.41 |

Outside UTC a date still takes the parser to be stored and compared, and the rest applies. The ranges of `builder-update` overlap.

The cases the change does not serve, and the read it adds a test to:

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `model-new-filled-decimal` | 4.45 | 4.64 | +4.3% | 4.43–4.61 / 4.54–4.69 |
| `model-new-filled-customized` | 8.12 | 8.45 | +4.1% | 8.04–8.18 / 8.28–8.51 |
| `save-update-customized` | 93.57 | 97.43 | +4.1% | 93.37–99.15 / 96.11–99.06 |
| `model-read` | 0.493 | 0.516 | +4.5% | 0.491–0.505 / 0.507–0.526 |

- A cast outside the list, and a class with its own version of a skipped check, pay for finding that out: one lookup per attribute written, about 0.1 to 0.2 µs.
- `model-read` reads an integer key, a plain attribute and a `bool` attribute. The key read tests whether its class has a key getter of its own. With the read written out on its own in one process, an integer key read costs 147 ns against 140 and the other two reads are within 3 ns; with the tracing JIT all three are level.

The scenarios that gather keys, hydrate and convert are level:

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `query-1` | 54.70 | 55.08 | level | 53.40–56.89 / 54.46–56.54 |
| `query-100` | 147.8 | 148.3 | level | 145.3–153.5 / 145.7–152.1 |
| `hydrate-100` | 28.34 | 28.32 | level | 27.83–28.90 / 27.64–28.66 |
| `relation-keys-15` | 3.55 | 3.65 | level | 3.53–3.63 / 3.60–3.68 |
| `relation-keys-100` | 22.62 | 22.88 | level | 22.48–23.48 / 22.53–23.53 |
| `relation-keys-1000` | 270.9 | 262.2 | level | 268.4–272.8 / 252.6–268.1 |
| `belongs-to-keys-100` | 24.20 | 23.89 | level | 23.94–25.02 / 23.55–24.95 |
| `eager-load-belongs-to-50` | 132.5 | 134.0 | level | 128.2–139.0 / 132.4–135.4 |
| `model-to-array` | 8.56 | 8.56 | level | 8.19–8.71 / 8.35–8.94 |
| `collection-to-array-100` | 178.6 | 182.2 | level | 176.4–183.2 / 177.0–188.2 |
| `collection-to-array-casts-100` | 138.5 | 139.9 | level | 135.6–141.5 / 137.3–145.5 |
| `model-new` | 0.214 | 0.215 | level | 0.211–0.217 / 0.214–0.220 |
| `model-new-instance` | 0.477 | 0.484 | level | 0.472–0.482 / 0.475–0.491 |

#### Whole request

Microseconds per request.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `request-chirps-page` | 750.3 | 750.6 | level | 744.6–768.1 / 744.1–763.5 |
| `request-chirp` | 386.2 | 378.2 | level | 373.7–392.5 / 373.0–390.7 |

Both requests only read.

## The construction record of a class first built with attributes

A class had what its construction changes recorded only from an instance built with no attributes. A worker that only ever builds a class as `new Post([...])`, and never queries it, ran every construction step for each instance. The record is now taken before the given attributes are filled in, so the first instance built after the class has booted gives it, with or without attributes. A new model given two attributes is 62% faster for such a class.

### Method

- Before: components `6e4d0fd93`.
- After: the same code with the change above.
- The machine, the PHP build and the micro method are the ones above. Five processes per revision. Each process runs only the scenarios below, so no class in the first four is built without attributes before it is timed.
- Whole requests: `tests/Benchmarks/Http/benchmark.php`, five processes per revision.

### Results

Microseconds per call.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `model-new-filled` | 3.63 | 1.39 | −61.7% | 3.60–3.72 / 1.38–1.41 |
| `model-new-filled-decimal` | 7.25 | 4.57 | −37.0% | 7.18–7.32 / 4.51–4.67 |
| `model-new-filled-casts` | 8.74 | 5.70 | −34.7% | 8.49–8.82 / 5.60–5.78 |
| `model-new-filled-customized` | 8.22 | 5.52 | −32.8% | 8.04–8.41 / 5.41–5.62 |
| `model-new` | 0.216 | 0.215 | level | 0.212–0.216 / 0.212–0.217 |
| `model-new-defaults` | 2.57 | 2.61 | level | 2.52–2.58 / 2.57–2.72 |
| `model-new-instance` | 0.474 | 0.479 | level | 0.469–0.476 / 0.475–0.485 |
| `hydrate-1` | 2.49 | 2.50 | level | 2.46–2.52 / 2.49–2.52 |
| `hydrate-100` | 28.43 | 28.34 | level | 27.94–29.10 / 28.18–28.61 |
| `create` | 40.49 | 40.04 | level | 40.11–41.03 / 39.83–40.95 |
| `request-plain` | 65.05 | 63.96 | level | 64.28–66.79 / 63.75–64.36 |
| `request-chirps-page` | 752.2 | 741.0 | level | 731.5–773.9 / 738.2–761.4 |

`create()` builds its class once without attributes for the query, so it was recorded before too. A class with its own version of a construction step is not recorded and runs every step, as `model-new-defaults` shows.

## Shared cast types

The date and decimal parsing helpers are final so models can safely share a type for each cast string. On a cache miss, Eloquent checks for a class only if trimming and lowercasing would change the string.

Compared with `5f9042dc2` on PHP 8.5.13 with CLI OPcache on and JIT off. Each figure is the median of seven processes per revision, alternating order on one core, with five 100 ms samples per process. Times are in microseconds.

| Operation | Before | After | Range before / after |
| --- | ---: | ---: | --- |
| Uncached type lookup, `array` | 0.847 | 0.447 | 0.838–0.918 / 0.445–0.471 |
| Uncached type lookup, loaded `AsCollection` | 0.414 | 0.463 | 0.410–0.419 / 0.455–0.469 |
| First `AsCollection` read on a fresh model | 3.76 | 3.81 | 3.64–3.86 / 3.76–3.90 |
| First array read with a `getCastType()` override | 1.95 | 1.96 | 1.92–1.99 / 1.95–2.04 |
| First decimal read with the same override | 7.02 | 7.03 | 6.85–7.21 / 6.72–7.21 |
| `request-chirps-page` | 755.7 | 755.3 | 733.8–760.6 / 740.8–775.9 |
| `request-chirp` | 380.2 | 376.1 | 377.5–393.1 / 372.2–388.1 |

The lookup probe cleared both type caches for each call. Lowercasing the class name added 80 bytes of temporary heap and 49 ns once per spelling. The first-read probes cloned a `CastInstantChirp` with the worker cache warm. The override changed a different field and delegated `tags` and `rating` to the parent. Peak heap was unchanged on those reads and the HTTP requests.

## Runtime cast arguments

A worker used to keep a cast string and caster for every distinct set of runtime arguments. It now reuses model declarations, exact primitive names and loaded classes under their canonical names. It resolves other casters on demand.

After warmup, a loop created 20,000 models, each with a different argument to `ParameterizedCaster` supplied through `mergeCasts()`. It read the attribute and released the model each time. After garbage collection the worker retained **12,957,800 bytes before and 3,048 bytes after**. The latter stayed flat from 5,000 through 20,000 models. Repeating one argument retained 3,080 bytes on both revisions.

Compared with `8e6c25154` using the PHP settings and seven-run method above. Times are in microseconds. The single-model cases read a one-element `AsEnumCollection` on a fresh clone or repeatedly on the same model. The batch cases used `withCasts()`, hydrated 100 rows and read the collection on each, excluding database time.

| Operation | Before | After | Range before / after |
| --- | ---: | ---: | --- |
| Declared on the model, first read | 5.69 | 5.63 | 5.45–5.93 / 5.49–5.79 |
| Declared on the model, repeat read | 3.49 | 3.36 | 3.31–3.55 / 3.32–3.53 |
| Added with `mergeCasts()`, first read | 5.69 | 6.49 | 5.65–6.03 / 6.33–6.60 |
| Added with `mergeCasts()`, repeat read | 3.53 | 4.74 | 3.42–3.60 / 4.61–4.86 |
| 100 rows, `AsCollection` without arguments | 423.4 | 419.4 | 412.9–441.0 / 408.2–429.0 |
| 100 rows, `AsEnumCollection` with an enum argument | 628.6 | 703.0 | 606.6–637.7 / 682.0–737.1 |
| `model-new` | 0.217 | 0.214 | 0.215–0.221 / 0.214–0.222 |
| `request-chirps-page` | 764.5 | 767.3 | 744.5–827.0 / 757.9–771.6 |
| `request-chirp` | 387.7 | 387.7 | 383.6–394.9 / 381.1–413.4 |

Peak heap rose by 312 bytes in the three cases with runtime arguments and stayed level elsewhere in the table. In a separate comparison, caching only declarations took 527 µs for 100 rows with `AsCollection`. Reusing loaded class names too took 420 µs.

## Attribute reads, query dispatch and bulk writes

Compared with `d2d41f567` on PHP 8.5.13 with CLI OPcache on and JIT off. Seven fresh processes per side alternated order on one core. Times are medians and ranges of process medians in microseconds, with five 55 ms samples per process. The last column shows the change in peak heap per call in bytes.

The two `model-read-casts` scenarios read an object, a collection and a timestamp together. The individual probes use a fresh clone for each first read or write and one model for repeats. Query probes use an instant connection except for the SQLite cursors and HTTP requests.

| Operation | Before | After | Range before / after | Heap change |
| --- | ---: | ---: | --- | ---: |
| `model-read-casts-first` | 10.91 | 5.49 | 10.49–11.14 / 5.41–5.59 | -1,504 |
| `model-read-casts-repeat` | 8.74 | 5.21 | 8.47–9.06 / 5.10–5.33 | 0 |
| First decimal read | 4.01 | 3.17 | 3.79–4.45 / 3.11–3.23 | 0 |
| First encrypted read | 8.86 | 7.87 | 8.83–11.13 / 7.62–8.12 | 0 |
| First `AsStringable` read | 3.65 | 2.72 | 3.58–3.91 / 2.67–2.74 | 0 |
| First enum read | 1.544 | 1.122 | 1.513–1.636 / 1.103–1.182 | -376 |
| Repeat enum read | 0.463 | 0.496 | 0.453–0.502 / 0.493–0.526 | +80 |
| Object read with `getCasts()` override | 1.199 | 1.259 | 1.184–1.274 / 1.244–1.318 | 0 |
| First `json:unicode` write | 1.493 | 0.948 | 1.480–1.602 / 0.937–1.022 | -1,448 |
| Repeat `json:unicode` write | 0.567 | 0.463 | 0.557–0.624 / 0.455–0.469 | 0 |
| JSON write with `getCasts()` override | 1.979 | 2.06 | 1.940–2.12 / 2.01–2.11 | 0 |
| Check an explicitly guarded field | 2.30 | 2.05 | 2.27–2.38 / 2.02–2.20 | 0 |
| Check an empty guard list | 0.159 | 0.086 | 0.158–0.163 / 0.084–0.088 | 0 |
| Fill two fields with no guards | 1.422 | 1.193 | 1.396–1.453 / 1.175–1.240 | 0 |
| `forceFill()` with 100 fillable fields | 32.18 | 31.84 | 31.81–33.69 / 31.47–32.61 | 0 |
| No registered relations | 0.214 | 0.115 | 0.212–0.223 / 0.114–0.117 | 0 |
| Registered relation | 0.085 | 0.086 | 0.084–0.089 / 0.083–0.089 | 0 |
| Custom resolver calling the parent | 0.368 | 0.446 | 0.364–0.375 / 0.440–0.476 | 0 |
| Check a forwarded query method for a scope | 0.368 | 0.181 | 0.361–0.369 / 0.180–0.185 | -88 |
| Check an attributed scope | 0.393 | 0.297 | 0.387–0.418 / 0.293–0.314 | -80 |
| Check a legacy scope | 0.194 | 0.251 | 0.191–0.196 / 0.246–0.256 | +40 |
| Call a legacy scope | 2.87 | 2.74 | 2.81–2.96 / 2.73–2.81 | -216 |
| Group one new condition | 0.928 | 0.875 | 0.917–0.934 / 0.860–0.893 | -216 |
| Forward `limit()` | 0.777 | 0.552 | 0.764–0.796 / 0.548–0.564 | -88 |
| `Model::limit()` | 4.22 | 3.54 | 4.14–4.34 / 3.44–3.79 | -88 |
| Read two cursor orders | 1.476 | 0.572 | 1.462–1.516 / 0.564–0.616 | -360 |
| Reverse two cursor orders | 3.17 | 0.855 | 3.09–3.30 / 0.836–0.934 | -1,384 |
| `read-cursor-paginate` | 11.40 | 11.59 | 11.13–11.72 / 11.40–12.00 | 0 |
| `cursor-100` | 468.4 | 406.4 | 462.4–490.2 / 392.8–459.7 | +96 |
| `cursor-callback-100` | 473.7 | 485.8 | 467.2–494.7 / 468.7–492.3 | +96 |
| `upsert-1` | 17.86 | 17.65 | 17.68–18.76 / 17.10–18.11 | 0 |
| `upsert-100` | 85.20 | 72.38 | 83.42–87.00 / 71.75–77.30 | 0 |
| `request-chirps-page` | 771.7 | 775.9 | 758.8–815.4 / 758.1–793.4 | 0 |
| `request-chirp` | 396.9 | 393.7 | 390.0–421.9 / 385.2–415.2 | 0 |

- Checking a loaded enum directly saves a per-model lookup entry. Repeating the read costs about 33 ns more. In a separate probe, remembering the result saved 51 ns on repeats but added 151 ns and 752 bytes on the first read.
- Checking for a model method before building a scope cache key favors forwarded calls. Looking up legacy scopes in the cache first cut the isolated legacy check to 196 ns but raised a forwarded `limit()` to 640 ns. The full legacy call includes applying and grouping the condition.
- With no registrations, the first relation lookup checks whether the model supplies its own resolver. In five paired runs, clearing the class decision before each lookup took 245 ns before and 354 ns after. Reusing it took 230 and 133 ns. The third lookup recovers the cost. A custom resolver still visits its parents.
- Cursors keep per-row hydration. The ordinary path skips later one-model collections. With an after-query callback the ranges overlap, as they do for both HTTP requests and a single-row upsert.
- Checking fillable fields before the unguarded flag made a 100-field `forceFill()` scan the list for each field, rising from 32 to 47 µs. Keeping the flag first avoids that cost. A shortcut for model events left unobserved events level and added 75 ns with custom handling, so dispatch stays unchanged.

## Pivot timestamps and defaults

Compared with `138011429` on PHP 8.5.13 with CLI OPcache on and JIT off. A temporary `MicroBenchmark` script checked raw attributes, originals and serialized results before timing. Both revisions used the same valid rows. Cases that previously wrote the wrong column or failed to load are covered by tests.

Single pivots use `newExistingPivot()`. Batches copy 50 related models and extract the pivot fields. The `get()` cases build a fresh relation and query in-memory SQLite with the Swoole SQLite hook off. Both custom cases use timestamps. The related model override delegates to its parent. The HTTP cases are controls and do not load pivots.

Median and range in µs over seven alternating pairs of fresh processes, five for HTTP. Peak heap change in bytes per operation.

| Operation | Before | After | Before / after ranges | Peak change |
| --- | ---: | ---: | --- | ---: |
| Fresh relation and one dated pivot | 43.30 | 43.81 | 42.37–44.22 / 43.08–45.08 | +216 |
| One plain pivot | 7.88 | 8.20 | 7.67–8.29 / 7.99–8.57 | 0 |
| One pivot with a default | 8.19 | 8.53 | 8.05–8.43 / 8.34–8.78 | -376 |
| One custom pivot via `using()` | 2.82 | 2.92 | 2.78–2.87 / 2.85–2.97 | 0 |
| 50 plain pivots | 125.17 | 125.50 | 122.45–130.19 / 123.06–128.07 | 0 |
| 50 with timestamps | 1318.18 | 1300.99 | 1279.54–1341.08 / 1268.99–1317.62 | 0 |
| 50 morph pivots | 128.08 | 127.39 | 126.60–130.09 / 124.44–130.02 | 0 |
| 50 via `using()` | 283.78 | 284.63 | 276.31–293.04 / 279.99–295.02 | 0 |
| 50 via a related model’s `newPivot()` | 1328.66 | 1354.67 | 1307.39–1345.52 / 1304.36–1406.57 | 0 |
| `get()` of 1, plain | 218.77 | 219.70 | 215.05–221.99 / 213.99–224.18 | 0 |
| `get()` of 50, plain | 399.03 | 404.44 | 393.34–487.05 / 391.81–430.56 | 0 |
| `get()` of 1, with timestamps | 265.97 | 263.75 | 258.11–273.57 / 260.80–284.35 | +216 |
| `get()` of 50, with timestamps | 1637.47 | 1651.06 | 1611.05–1668.90 / 1623.29–1772.33 | +216 |
| `get()` of 50, `using()` | 597.19 | 601.87 | 584.51–622.41 / 589.37–660.43 | +216 |
| `get()` of 50, `newPivot()` override | 1646.46 | 1693.06 | 1623.55–1673.07 / 1685.07–1718.63 | +216 |
| `collection-to-array-pivot-100` | 239.36 | 238.57 | 234.57–247.12 / 234.55–242.47 | 0 |
| `request-chirps-page` | 758.85 | 770.36 | 753.82–768.31 / 761.52–790.28 | 0 |
| `request-chirp` | 387.58 | 393.94 | 386.85–393.44 / 389.93–395.50 | 0 |

The timestamp column pair adds 216 bytes once per configured relation. Skipping column lookup on the empty input used to initialize custom pivots reduced the median for one `using()` pivot from 3.04 to 2.91 µs in a separate comparison.

Only the 50-row query with a `newPivot()` override had separate ranges. Swapping worktrees and repeating seven pairs gave 1,675 → 1,683 µs (1,628–1,695 / 1,673–1,773). Its hydration alone cost about 2% more in both comparisons. Plain and `using()` queries of 50 rows took 401 → 401 and 604 → 599 µs on the repeat.

### Compound pivot keys

Compared with `a5a0ac6d6` using the same PHP and OPcache settings and alternating runs as above. The sync cases keep 50 existing links. The save changes one attribute. The queue round trip builds the ID and fetches the row from SQLite. The HTTP case loads 50 bookmarked chirps and returns them with their pivot timestamps. All comparisons use ordinary keys so both versions target the same rows.

| Operation | Before (µs) | After (µs) | Before / after ranges (µs) | Peak change (bytes) |
| --- | ---: | ---: | --- | ---: |
| One plain pivot | 8.02 | 8.17 | 7.92–8.25 / 8.10–8.37 | 0 |
| One timestamped pivot | 20.50 | 21.46 | 20.27–20.90 / 21.32–22.06 | 0 |
| One timestamped pivot with UUID keys | 20.63 | 21.69 | 20.21–21.01 / 20.99–22.16 | 0 |
| `get()` of 50, plain | 400.12 | 400.21 | 391.48–432.21 / 392.43–410.72 | 0 |
| `get()` of 50, with timestamps | 1652.14 | 1685.40 | 1635.87–1672.33 / 1629.90–1693.61 | 0 |
| Sync, plain | 56.86 | 55.90 | 55.75–58.85 / 54.76–58.10 | +32 |
| Sync, `using()` | 398.29 | 317.16 | 390.93–418.16 / 311.59–326.82 | +32 |
| Save | 51.56 | 43.91 | 51.25–52.14 / 43.10–44.48 | 0 |
| Build a compound queue ID | 4.55 | 0.49 | 4.47–4.71 / 0.47–0.50 | −496 |
| Build the restoration query | 2.51 | 2.90 | 2.41–2.59 / 2.85–3.05 | +440 |
| Queue ID and lookup | 52.33 | 46.40 | 51.35–53.52 / 45.82–46.58 | +24 |
| HTTP, 50 bookmarks | 1864.16 | 1895.81 | 1843.44–1911.29 / 1889.67–1914.31 | 0 |

Checking whether a key is a timestamp adds about 1 µs to a dated pivot. The ranges overlap for the full query and HTTP request. Reading the stored keys avoids constructing a model per key on saves and when building the queue ID. Restoring it now decodes the values and prepares binary bindings. Skipping that preparation for models without casts saved 0.24 µs on query setup in a separate comparison, but required a second cast lookup for models with casts.

### Timestamp keys and custom pivot factories

Compared with `2f747d237` using the same settings and run counts. Both versions keep the same rows. The ranges overlap and peak heap was unchanged.

| Operation | Before (µs) | After (µs) | Before / after ranges (µs) |
| --- | ---: | ---: | --- |
| Build a pivot keyed by a timestamp ending in `.123456` | 32.65 | 32.45 | 32.12–35.68 / 31.75–37.47 |
| `get()` of 50 with a delegating factory | 1715.32 | 1717.29 | 1666.59–1809.54 / 1681.74–1787.40 |
| HTTP, 50 bookmarks | 1987.43 | 1903.85 | 1818.24–2018.11 / 1859.98–2046.25 |

Parsing the stored key a second time to check for factory edits took 47.90 µs per fractional pivot in a separate comparison. Checking for a dropped fraction first avoids that parse. Sharing the original and current attributes when the factory made no edits saved 18,424 bytes at peak for 50 timestamp keys.

### Hydrating stored pivot rows

Built-in pivots now keep database values intact and convert dates on read. This replaces the timestamp key repair measured above. New pivots and direct `fromAttributes()` calls still fill attributes. A result can reuse the first pivot's setup for timestamped rows with matching columns. A custom factory still runs for each row.

Compared with `8d441b2e6` on PHP 8.5.13 with CLI OPcache enabled and JIT off. The same temporary scripts checked raw attributes, originals and serialized output on both sides. The query and sync cases use SQLite with its Swoole hook off. The HTTP request returns 50 bookmarked chirps with pivot timestamps. Medians and ranges are from seven alternating pairs of fresh processes, five for HTTP.

| Operation | Before (µs) | After (µs) | Before / after ranges (µs) | Peak change (bytes) |
| --- | ---: | ---: | --- | ---: |
| One plain pivot | 8.32 | 1.52 | 8.03–8.82 / 1.47–1.64 | −3,624 |
| One timestamped pivot | 21.33 | 1.38 | 20.77–23.03 / 1.34–1.55 | −3,816 |
| One pivot with a fractional timestamp key | 32.99 | 1.43 | 32.16–34.88 / 1.41–1.47 | −13,552 |
| One custom pivot via `using()` | 2.97 | 2.90 | 2.86–3.26 / 2.83–3.17 | 0 |
| Hydrate 50 timestamped pivots | 1,312.26 | 139.41 | 1,271.38–1,441.33 / 136.97–144.32 | −128,408 |
| Hydrate 50 timestamped morph pivots | 1,506.32 | 140.73 | 1,410.33–1,585.42 / 138.30–141.56 | −128,784 |
| `get()` of 50, plain | 399.70 | 380.39 | 392.93–449.47 / 373.24–422.86 | −2,368 |
| `get()` of 50, timestamped | 1,666.40 | 442.52 | 1,616.18–1,832.50 / 430.35–491.08 | −128,408 |
| `get()` of 50, delegating factory | 1,680.85 | 506.55 | 1,674.07–1,894.78 / 491.00–545.40 | −119,432 |
| Sync 50 ordinary keys | 55.56 | 56.60 | 54.51–61.88 / 54.50–59.31 | −32 |
| Sync 50 keys via `using()` | 313.38 | 317.32 | 307.80–317.09 / 311.54–321.30 | −32 |
| HTTP, 50 bookmarks | 2,013.82 | 866.76 | 1,851.37–2,052.35 / 855.57–987.79 | −127,416 |

An earlier prototype with raw hydration alone took 191 µs to hydrate 50 timestamped rows. The version that also reused the first pivot took 139 µs. The ranges overlapped between revisions for both ordinary syncs and those with `using()`.

`sync()` no longer matches a whole second to a stored timestamp key with a fraction, an offset or a custom format. A relation keyed by a timestamp column compares the pivot's converted dates, as Laravel does. The matching added about 70 lines for a relation shape with no known use.

## Instance-dependent casts

A custom `getCasts()` can require data that only exists on a loaded model. The class plan starts from declared defaults and checks the live casts before reuse. An empty starting set made alternating between the defaults and one override rebuild the plan on each row (1.31 → 3.51 µs per pair). Assuming every UUID was a primary key had the same cost for a secondary UUID (1.37 → 3.66 µs). Asking the live model whether its key increments avoids both misses.

Compared with `b40789965` on PHP 8.5.13 with CLI OPcache on and JIT off. Medians and ranges in µs across seven alternating pairs of fresh processes. A temporary `MicroBenchmark` script cleared only the class plan for each first conversion. Alternating cases convert two instances of one class, one using the parent casts and one overriding them. The ranges overlap and peak heap was unchanged throughout.

| Operation | Before | After | Before / after ranges |
| --- | ---: | ---: | --- |
| Default casts, first conversion | 7.588 | 7.496 | 7.498–7.933 / 7.442–7.650 |
| Default casts, warm | 0.598 | 0.606 | 0.590–0.613 / 0.597–0.620 |
| Custom getter, first conversion | 7.303 | 7.152 | 7.045–7.568 / 6.931–7.280 |
| Custom getter, warm | 0.688 | 0.694 | 0.678–0.699 / 0.677–0.703 |
| Alternating casts, integer key | 1.299 | 1.335 | 1.275–1.328 / 1.290–1.339 |
| Alternating casts, UUID primary key | 1.287 | 1.302 | 1.272–1.312 / 1.268–1.311 |
| Alternating casts, secondary UUID | 1.365 | 1.374 | 1.344–1.396 / 1.350–1.394 |
| Alternating casts, secondary ULID | 1.373 | 1.360 | 1.347–1.398 / 1.319–1.383 |
| Alternating casts, non-incrementing override | 1.162 | 1.148 | 1.144–1.250 / 1.135–1.165 |
| `collection-to-array-general-100` | 325.321 | 322.124 | 313.770–340.187 / 313.606–337.766 |
| `collection-to-array-100` | 177.532 | 178.405 | 174.752–181.321 / 174.778–179.842 |
| `request-chirps-page` | 773.460 | 771.924 | 758.037–846.813 / 761.645–786.100 |
| `request-chirp` | 392.112 | 391.269 | 384.874–411.881 / 388.667–404.374 |

## Ordered attribute conversion

Compared with `1bcc5fa40` on PHP 8.5.13 with CLI OPcache on and JIT off. The plan applies accessors and the remaining casts directly to the result. It no longer builds a second array, checks every cast again and merges the two arrays. In an earlier probe, direct float and JSON conversion alone cut `collection-to-array-general-100` from 323 to 251 µs. The full change took it from 325 to 199 µs.

The named framework cases use the Eloquent and HTTP harnesses. Temporary `MicroBenchmark` cases use stored values and compare the same output types and values on both revisions. First conversions clear the class plan only. Related-model cases use 100 parents. The general path overrides `getArrayableItems()` and delegates to its parent. The HTTP cases are controls and their ranges overlap.

Median and range in µs across seven alternating pairs of fresh processes, five for HTTP. Peak heap change in bytes per operation.

| Operation | Before | After | Before / after ranges | Peak change |
| --- | ---: | ---: | --- | ---: |
| Three floats | 2.68 | 0.82 | 2.64–2.77 / 0.81–0.86 | -752 |
| Three JSON fields | 3.46 | 1.61 | 3.42–3.49 / 1.61–1.66 | -752 |
| One enum | 2.12 | 1.59 | 2.09–2.22 / 1.56–1.67 | -752 |
| Two collection casts | 5.19 | 3.18 | 5.11–5.25 / 3.11–3.38 | -752 |
| Mixed casts and accessor | 15.98 | 11.68 | 15.53–16.22 / 11.34–13.20 | -752 |
| Fresh clone, three JSON fields | 4.06 | 2.14 | 4.03–4.13 / 2.10–2.18 | -752 |
| Alternating casts via `mergeCasts()` | 6.99 | 2.77 | 6.78–7.14 / 2.68–2.84 | -1,648 |
| 100 models, three floats each | 256.53 | 76.15 | 254.27–263.76 / 74.92–79.66 | -752 |
| 100 models, three JSON fields each | 341.34 | 160.30 | 340.44–355.93 / 158.53–161.60 | -752 |
| 100 models, two collection casts each | 532.09 | 313.83 | 521.31–553.29 / 305.29–319.58 | -752 |
| 100 models, JSON on the general path | 479.99 | 346.67 | 470.63–532.25 / 341.17–357.47 | 0 |
| 100 models, JSON with a `castAttribute()` override | 428.54 | 330.48 | 421.63–441.98 / 325.22–357.77 | 0 |
| 100 parents, timestamped pivots | 294.35 | 257.43 | 290.56–303.87 / 252.66–278.30 | 0 |
| 100 parents, morph pivots | 171.98 | 149.68 | 170.34–173.17 / 146.92–152.93 | 0 |
| Alternating related classes | 580.96 | 341.17 | 576.58–641.15 / 330.30–359.53 | 0 |
| Alternating parent and related classes | 792.41 | 519.43 | 765.75–817.49 / 500.42–543.45 | 0 |
| One shared related model | 92.91 | 90.20 | 92.50–98.31 / 88.98–91.42 | 0 |
| First conversion, standard casts | 7.44 | 6.86 | 7.35–7.62 / 6.73–6.93 | -376 |
| First conversion, custom getter | 7.06 | 6.31 | 6.90–7.15 / 6.25–6.48 | -376 |
| Two fields, `hasCast()` override | 0.55 | 1.49 | 0.55–0.58 / 1.47–1.53 | 0 |
| Four fields, `hasCast()` override | 2.48 | 2.79 | 2.44–2.71 / 2.73–2.83 | -752 |
| Two fields, `castAttribute()` override | 2.13 | 1.56 | 2.11–2.23 / 1.54–1.58 | 0 |
| `collection-to-array-100` | 178.17 | 180.42 | 173.46–183.33 / 177.22–184.12 | 0 |
| `collection-to-array-plain-100` | 104.46 | 104.54 | 101.30–106.63 / 101.78–105.80 | 0 |
| `collection-to-array-casts-100` | 138.80 | 138.48 | 133.75–140.96 / 136.63–146.94 | 0 |
| `collection-to-array-general-100` | 325.42 | 198.64 | 311.82–342.87 / 196.36–202.10 | -752 |
| `collection-to-array-refused-100` | 411.44 | 409.57 | 402.32–420.29 / 398.96–413.09 | 0 |
| `collection-to-array-pivot-100` | 244.87 | 219.59 | 237.12–251.43 / 215.20–223.36 | 0 |
| `collection-to-array-hidden-pivot-100` | 158.37 | 158.55 | 155.73–161.19 / 157.35–168.41 | 0 |
| `collection-json-100` | 227.59 | 227.17 | 222.81–234.83 / 225.19–241.76 | 0 |
| `model-to-array-plain` | 2.81 | 2.81 | 2.74–2.88 / 2.70–2.91 | 0 |
| `request-chirps-page` | 767.83 | 771.17 | 764.74–774.20 / 756.16–775.46 | 0 |
| `request-chirp` | 394.89 | 393.50 | 390.72–402.31 / 387.73–400.89 | 0 |

### Cost of a custom `hasCast()`

An override can tell Eloquent to decrypt a field before converting it. The old shortcut skipped that check. The timing case delegates to the parent and returns the same values on both revisions. It measures the cost of honoring the override even when no decryption is needed.

In five separate pairs, cloning and converting 100 fresh two-field models with that override took 72 → 391 µs and 120,368 → 383,568 bytes at peak. Without the override it took 74 → 74 µs and 120,368 bytes on both revisions. Forcing the general path on the revised code took 582 µs. A simplified loop checking only encryption took 164 µs and 270,768 bytes but omitted the other model behavior. Specializing for that override would require extra checks in the common loops or another implementation of scalar and date conversion.

## Checking the hydration prototype

Each multi-row result still builds its own model to copy. After a full check of one built from recorded state, the worker remembers whether the class uses the standard setup. For those classes only the casts can introduce references on the next query. Other models still get a full check, including private properties.

PHP 8.5.13, CLI OPcache on, JIT off. Both trees used the same collection changes on top of `39bf7472a`. Only the prototype check changed between them. Medians in µs from seven alternating pairs of fresh processes, five for HTTP, with three 40 ms samples per process.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | --- |
| `hydrate-1` | 2.49 | 2.53 | 2.42–2.70 / 2.46–2.62 |
| `hydrate-2` | 4.89 | 2.68 | 4.84–5.24 / 2.60–2.91 |
| `hydrate-15` | 8.04 | 5.75 | 7.86–8.31 / 5.62–6.65 |
| `hydrate-100` | 28.23 | 25.89 | 27.68–29.15 / 25.30–26.86 |
| `hydrate-listener-100` | 161.93 | 156.61 | 159.42–170.05 / 154.38–158.88 |
| `hydrate-defaults-15` | 11.42 | 11.28 | 11.19–11.88 / 11.20–11.95 |
| `query-15` | 70.81 | 67.30 | 68.25–73.33 / 65.79–70.97 |
| `query-100` | 146.94 | 143.88 | 143.51–149.83 / 140.27–182.23 |
| `eager-load-belongs-to-50` | 129.75 | 126.72 | 127.30–132.85 / 122.95–129.13 |
| `request-chirp` | 371.44 | 380.16 | 368.84–392.67 / 364.66–428.94 |
| `request-chirps-page` | 734.70 | 747.47 | 721.89–743.70 / 717.15–883.28 |

Peak heap for two rows fell from 3,384 to 2,520 bytes. It was unchanged for the other rows in the table. Both HTTP ranges overlapped.

In a separate two-row call to `newManyFromBuilder()`, a runtime cast took 3.62 → 1.47 µs. Detecting a cast held by reference and declining to copy took 1.91 → 0.81 µs. With an overridden `setTable()` the full check took 3.43 → 3.44 µs. Booting a model through the first check of a recorded instance took 203 → 205 µs with overlapping ranges.

## Bounded relation names

Lowercase relation names pass through unchanged. For other string names the worker shares up to 1,024 snake-case spellings across models, dropping the older half when it needs space. Previously every new name stayed in the global string cache.

Alternating 16,384 distinct `annualReportN` names between two model classes grew the heap by 8.45 MB before and 0.21 MB after. The new table held 1,024 names and heap usage was the same at 4,096, 8,192 and 16,384 names. Keeping the spelling alongside each model's attribute methods took 1.32 MB and built unused method names on each miss.

Same setup as the prototype comparison above, with the hydration change on both sides. The fresh-name case used three samples of 6,000 new aliases per process. The repeated-name cases converted 50 models sharing ten related models. Times in µs.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | --- |
| Set and serialize one fresh alias | 1.27 | 1.10 | 1.26–1.36 / 1.09–1.12 |
| Repeated `author` | 63.65 | 60.17 | 62.32–68.71 / 59.11–73.66 |
| Repeated `postAuthor` | 65.00 | 61.46 | 62.64–66.89 / 59.98–62.46 |
| Repeated alias `customName` | 63.83 | 62.69 | 61.95–68.53 / 61.36–65.42 |
| `collection-to-array-100` | 177.57 | 169.44 | 174.40–180.47 / 167.09–175.00 |
| `collection-to-array-plain-100` | 103.23 | 104.10 | 100.36–104.36 / 101.30–108.11 |
| `collection-to-array-unshared-100` | 298.10 | 291.15 | 293.46–301.77 / 285.52–309.97 |
| `collection-to-array-pivot-100` | 218.46 | 209.40 | 213.26–219.64 / 207.13–211.26 |
| `collection-json-100` | 228.97 | 216.89 | 223.76–237.17 / 215.81–224.09 |
| `model-to-array` | 8.57 | 8.37 | 8.37–8.77 / 8.10–8.86 |
| `request-chirp` | 370.00 | 366.57 | 366.42–378.65 / 362.67–391.64 |
| `request-chirps-page` | 739.95 | 719.27 | 718.07–769.34 / 708.53–753.15 |

Peak heap for a fresh alias fell from 832 to 456 bytes. It was unchanged on repeated names and the regular suite. The request ranges overlapped.

## References in serialization settings

The worker records declared casts by value and detaches references when building a serialization plan. Otherwise changing an earlier model's inputs could change which casts or visibility settings match a plan without updating the conversions or field lists. A probe with 100 different runtime date formats added 100 entries to the worker's cast type cache before and none after.

Compared with `f8788e205` on PHP 8.5.13, CLI OPcache on and JIT off. Medians in µs across seven alternating pairs of fresh processes, five for HTTP, with three 40 ms samples per process. The timing cases give the same results on both revisions. The temporary cases alternate two sets of query casts either between collections or on every model, forcing the plan to change each time.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | --- |
| First conversion after clearing the class plan | 7.25 | 7.68 | 7.06–7.63 / 7.37–7.89 |
| Repeated query casts | 0.87 | 0.86 | 0.86–0.93 / 0.85–0.91 |
| Alternating casts, 50 extra integers | 5.99 | 5.06 | 5.89–6.25 / 5.03–5.44 |
| Alternating casts, eight dates | 4.33 | 4.40 | 4.20–5.21 / 4.37–4.52 |
| Accessor, changing casts between groups of 15 | 25.37 | 25.34 | 25.17–26.33 / 25.05–27.12 |
| Accessor, changing casts on each of 100 models | 235.09 | 243.91 | 229.35–238.52 / 238.11–265.02 |
| `collection-to-array-merged-casts-100` | 170.17 | 173.24 | 165.46–179.64 / 166.37–174.89 |
| `collection-to-array-made-hidden-100` | 142.68 | 145.52 | 140.98–152.66 / 142.71–155.13 |
| `model-to-array` | 8.29 | 8.31 | 8.16–8.40 / 8.11–8.82 |
| `request-chirp` | 377.84 | 369.85 | 368.19–387.25 / 366.91–376.77 |
| `request-chirps-page` | 716.59 | 714.66 | 710.95–725.06 / 703.78–727.75 |

The temporary accessor lookup added 376 bytes at peak in the 100-model alternating case. Peak heap was unchanged elsewhere in the table. Copying all cast arrays unconditionally slowed repeated conversions with 50 extra casts by 32% because comparing the new array required checking each entry.

## Collection conversion under the recursion guard

When a related model still needs converting, keep the parent's recursion guard and pass in the collection's conversion state and the class plan when available. Walking past the first duplicate to convert more authors in advance saved 41% on pairs without timestamps, but added 10% when ten authors repeated in rotation. Moving later conversions outside the guard also changed the output when an accessor loaded a relation back to its parent.

Compared with `c7b1a6275` plus the numeric visibility fix on both sides. PHP 8.5.13, CLI OPcache on, JIT off. Medians in µs across seven alternating pairs of fresh processes, five for HTTP, with three 40 ms samples per process.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | --- |
| `collection-to-array-2` | 11.90 | 11.43 | 11.79–12.56 / 11.24–11.67 |
| `collection-to-array-100` | 171.93 | 158.15 | 169.64–183.58 / 156.37–163.69 |
| `collection-to-array-pairs-100` | 347.89 | 297.75 | 343.04–402.44 / 292.30–311.28 |
| `collection-to-array-unshared-100` | 293.51 | 291.56 | 290.80–315.27 / 269.82–298.21 |
| `collection-to-array-plain-100` | 105.55 | 101.20 | 103.75–107.29 / 98.46–105.74 |
| `collection-to-array-casts-100` | 140.38 | 138.94 | 136.95–154.44 / 134.23–154.16 |
| `collection-to-array-merged-casts-100` | 176.94 | 172.16 | 170.15–190.39 / 162.20–183.93 |
| `collection-to-array-made-hidden-100` | 146.35 | 150.81 | 143.93–153.65 / 143.16–154.82 |
| `collection-to-array-pivot-100` | 211.64 | 196.35 | 207.53–247.12 / 189.27–222.25 |
| `collection-to-array-hidden-pivot-100` | 168.62 | 160.84 | 164.13–176.91 / 156.57–177.08 |
| `collection-to-array-nested` | 266.50 | 261.23 | 262.89–279.09 / 257.13–276.78 |
| `collection-to-array-empty-children-100` | 363.87 | 364.71 | 358.41–396.44 / 353.53–377.27 |
| `collection-to-array-refused-100` | 403.93 | 413.20 | 398.85–433.29 / 404.07–432.48 |
| `model-to-array` | 8.31 | 8.45 | 8.21–8.98 / 8.24–8.62 |
| `model-to-array-plain` | 2.77 | 2.75 | 2.73–2.94 / 2.69–2.82 |
| `collection-json-100` | 217.93 | 204.31 | 212.93–221.35 / 202.03–209.39 |
| `resource-collection-100` | 471.06 | 465.06 | 458.58–502.03 / 461.33–473.28 |
| `request-chirp` | 376.00 | 374.66 | 373.05–411.93 / 370.21–382.73 |
| `request-chirps-page` | 728.03 | 723.80 | 713.35–781.55 / 717.44–746.21 |

Releasing temporary arrays after each relation saved 16,496 bytes at peak with unshared authors or visible pivots. The two HTTP ranges overlapped.

These temporary cases convert 100 models without timestamps. The last eight cases declare 20 casts in addition to an integer ID.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | --- |
| Five columns, native integer ID | 45.92 | 37.48 | 45.75–51.77 / 37.10–40.74 |
| 31 columns, native integer ID | 56.71 | 38.65 | 56.12–59.57 / 38.25–41.02 |
| Ten authors in rotation, no timestamps | 96.56 | 80.57 | 94.81–101.06 / 79.14–88.01 |
| Authors shared in pairs, no timestamps | 225.76 | 166.40 | 220.18–232.97 / 164.19–175.88 |
| Alternating visibility and relations | 108.62 | 102.65 | 106.99–116.67 / 100.51–110.94 |
| Mixed model classes | 61.91 | 58.88 | 60.92–66.85 / 57.72–62.13 |
| Custom relation filtering | 192.04 | 179.75 | 187.60–203.34 / 176.01–182.06 |
| 20 native integers | 185.41 | 137.33 | 182.52–192.66 / 136.43–145.29 |
| 20 numeric strings to integers | 215.15 | 217.43 | 212.90–218.44 / 215.21–224.74 |
| 20 native strings | 204.86 | 156.09 | 204.12–211.34 / 155.39–159.67 |
| 20 integers to strings | 243.25 | 245.38 | 241.16–257.35 / 243.51–261.66 |
| 20 native booleans | 206.81 | 157.21 | 205.95–208.37 / 156.14–170.23 |
| 20 integers to booleans | 206.12 | 207.58 | 202.10–214.86 / 204.85–219.61 |
| 20 mixed conversions | 227.67 | 230.22 | 224.37–234.97 / 227.51–242.08 |
| 20 missing fields | 102.37 | 96.33 | 101.03–107.15 / 94.97–96.84 |

Skipping writes when a value already has the declared type lets PHP share the stored row. Peak heap fell from 136,856 to 3,256 bytes for 31 columns and for each set of 20 correctly typed values. When all 20 values needed conversion, peak heap stayed the same and the timing ranges overlapped.

## Many-to-many hydration and model writes

Each relation remembers the last row's ordered column names and which belong to the pivot. Matching rows can share the extracted names. When the pivot factory adds defaults or changes the order, copies still merge those attributes. Skipping the merge without sharing column names used about 21 KB more at peak for 100 timestamped pivots.

PHP allocates a table when unsetting a key on an empty array property. Leaving empty cast caches alone saved 224 bytes per related model and 112 bytes on ordinary writes. Checking every key separately slowed three unsets by 5% with both caches populated.

Compared with `edb9ea247` on PHP 8.5.13, CLI OPcache on, JIT off. Medians in µs over seven alternating pairs of fresh processes, five for HTTP, with three 40 ms samples per process. The heap column gives the change in peak bytes per call.

The hydration cases include copying fresh models on a warm relation. Temporary cases also varied the pivot type and reversed the column order with two extra pivot fields on alternate rows. The write and unset probes each start with a clone. The SQLite queries build fresh relations with the Swoole SQLite hook off. Wide rows add 40 related columns. The bookmarks request returns 50 chirps with timestamped pivots.

| Scenario | Before | After | Ranges before / after | Peak heap change |
| --- | ---: | ---: | --- | ---: |
| `hydrate-pivots-2` | 6.81 | 6.06 | 6.71–7.06 / 5.92–6.41 | -1,192 |
| `hydrate-pivots-100` | 246.78 | 190.59 | 242.32–260.05 / 188.54–198.21 | -23,144 |
| `hydrate-pivots-wide-100` | 353.81 | 253.61 | 351.36–382.66 / 252.41–267.73 | -23,080 |
| `model-new-filled` | 1.41 | 1.34 | 1.39–1.42 / 1.31–1.49 | -112 |
| `model-new-filled-casts` | 5.06 | 4.85 | 4.95–5.19 / 4.82–5.08 | -112 |
| `model-new-filled-customized` | 5.62 | 5.54 | 5.50–5.97 / 5.31–5.91 | -112 |
| `save-update-casts` | 40.06 | 40.40 | 39.71–43.75 / 39.24–40.98 | -112 |
| Alias three pivot columns | 1.78 | 0.80 | 1.70–1.88 / 0.79–0.90 | -224 |
| Alias six morph pivot columns | 2.63 | 1.49 | 2.60–2.85 / 1.46–1.50 | -224 |
| Move five pivot columns off 100 models | 144.58 | 108.81 | 143.15–157.89 / 107.54–112.02 | -280 |
| Move five pivot columns off 100 wide models | 247.48 | 166.23 | 245.85–262.22 / 164.69–169.07 | +840 |
| Hydrate 100 morph pivots | 293.12 | 235.70 | 290.51–313.19 / 233.13–244.01 | -23,304 |
| Hydrate 100 custom pivots | 548.71 | 508.84 | 541.57–574.27 / 494.29–623.15 | -44,056 |
| Alternating columns, timestamped pivots | 359.17 | 355.86 | 356.78–380.00 / 353.59–431.95 | -12,072 |
| Alternating columns, morph pivots | 402.59 | 399.94 | 394.76–452.46 / 396.38–416.57 | -22,704 |
| Alternating columns, custom pivots | 584.24 | 593.42 | 573.40–637.49 / 581.75–609.85 | -22,712 |
| Unset three fields with empty caches | 0.66 | 0.46 | 0.65–0.69 / 0.46–0.50 | -280 |
| Unset three fields with both caches populated | 0.73 | 0.72 | 0.71–0.78 / 0.72–0.74 | 0 |
| Set two fields with empty caches | 0.78 | 0.70 | 0.76–0.97 / 0.69–0.72 | -112 |
| Set two fields with both caches populated | 0.81 | 0.84 | 0.80–0.89 / 0.81–0.89 | 0 |
| Get two rows | 235.85 | 233.47 | 233.16–246.55 / 230.01–250.03 | -288 |
| Get 100 rows | 575.44 | 515.79 | 554.26–603.62 / 502.82–540.59 | -22,240 |
| Get 100 rows with timestamps | 664.26 | 599.49 | 650.52–707.74 / 593.80–661.84 | -22,336 |
| Get 100 wide rows with timestamps | 1944.53 | 1892.35 | 1879.92–2031.19 / 1802.04–1909.37 | -21,152 |
| Get 100 rows with morph pivots | 735.24 | 678.03 | 717.49–781.54 / 659.28–716.55 | -22,320 |
| Eager load two rows | 221.52 | 217.66 | 220.34–224.90 / 213.36–233.63 | -184 |
| Eager load 100 rows with timestamps | 780.59 | 745.43 | 764.39–871.48 / 696.45–774.56 | -21,744 |
| Eager load 100 wide rows with timestamps | 1374.03 | 1295.90 | 1339.02–1435.15 / 1229.47–1392.74 | -20,624 |
| Eager load 100 rows with custom pivots | 1081.05 | 1090.83 | 1063.57–1148.25 / 1015.44–1132.95 | -43,128 |
| HTTP, 50 bookmarks | 823.70 | 793.44 | 820.21–839.73 / 784.37–798.40 | -11,200 |
| `request-chirp` | 372.50 | 370.55 | 368.01–379.65 / 366.52–451.39 | 0 |
| `request-chirps-page` | 723.06 | 703.95 | 710.93–770.55 / 700.14–720.51 | 0 |

Extracting fields in isolation keeps an extra list of column names for wide rows. Peak heap fell for the full hydration and query cases. The bookmarks request improved by 3.7%. Both regular chirps request ranges overlapped.

## Parsing eager loads

The base builder adds only missing parent paths to the result as it goes. This avoids copying a growing array and creating a placeholder for a constraint that is already available. Subclasses still receive every name through `addNestedWiths()`.

Compared `efb6b2be6` with the numeric name and argument fixes plus the parser changes. PHP 8.5.13, CLI OPcache on, file protection and JIT off. Medians and ranges over seven alternating pairs of fresh processes on one pinned core, with three 40 ms samples per process. Parsing includes cloning a builder. Separate probes cover two positional arguments and an inherited builder.

| Operation | Before, ns (range) | After, ns (range) | Peak heap, bytes |
| --- | ---: | ---: | ---: |
| `eager-parse-one` | 1,210 (1,197–1,244) | 1,024 (1,012–1,050) | 4,152 → 3,320 |
| `eager-parse-nested` | 1,597 (1,571–1,646) | 1,425 (1,414–1,470) | 5,176 → 4,240 |
| `eager-parse-wide` | 89,182 (87,723–90,899) | 41,369 (40,437–42,347) | 165,736 → 159,216 |
| `eager-parse-parents` | 330,715 (327,708–342,455) | 98,726 (97,029–105,380) | 230,504 → 217,872 |
| `with('author', 'author.chirps')` | 1,955 (1,948–2,068) | 1,596 (1,572–1,622) | 6,048 → 4,784 |
| Subclass, one name | 1,201 (1,182–1,243) | 1,225 (1,209–1,266) | 4,152 → 3,752 |
| Subclass, three levels | 1,574 (1,560–1,655) | 1,561 (1,546–1,634) | 5,176 → 4,640 |
| `query-author-50` | 270,186 (259,196–286,700) | 264,785 (251,859–303,481) | 109,616 |
| `request-chirp` | 379,214 (372,580–403,452) | 383,309 (375,401–413,917) | 42,888 |
| `request-chirps-page` | 694,100 (685,231–731,696) | 701,056 (691,553–750,099) | 172,664 |

In a second comparison with the correctness fixes on both sides, parsing one name took 1,298 → 1,031 ns, a three-level path 1,726 → 1,435 ns and 100 parents with one child each 322,550 → 97,481 ns. The full query and request ranges overlapped in both comparisons.

## Eager loading and relation names

Built-in `BelongsTo` relations read the foreign key as a model property. That keeps casts, accessors and property hooks intact. A prototype that read raw keys in bulk took 13.52 µs instead of 22.64 µs for 100 ordinary models, but needed 32.96 µs instead of 22.89 µs when only the last model overrode `__get()`. Reusing the keys read so far still slowed public properties by 14.7%.

The four to-one relations share default initialization. Built-in `HasMany` and `MorphMany` skip walking the children when there is no inverse to set. Subclasses still get their custom key, default and inverse hooks.

Compared with `fb0bb8b29` on PHP 8.5.13, CLI OPcache on, JIT off. Times in µs are medians of seven alternating pairs of fresh processes, five for the first HTTP comparison. Each process ran three 40 ms samples. The last column shows the change in peak bytes per call.

Temporary key cases use 100 models with nonconsecutive array keys. Matching includes initialization for 100 parents with 200 children unless noted. The authors request loads all 10 authors with their chirps. The regular chirps page loads the relation in the opposite direction.

| Scenario | Before | After | Ranges before / after | Peak heap change |
| --- | ---: | ---: | --- | ---: |
| `belongs-to-keys-15` | 4.04 | 3.72 | 4.01–4.22 / 3.67–3.96 | 0 |
| `belongs-to-keys-50` | 12.44 | 11.07 | 12.26–12.87 / 11.02–11.29 | 0 |
| `belongs-to-keys-1000` | 236.63 | 210.85 | 232.27–240.23 / 207.16–234.06 | 0 |
| `belongs-to-keys-string-100` | 25.92 | 22.82 | 25.21–27.64 / 22.65–23.30 | 0 |
| `eager-load-belongs-to-50` | 127.11 | 124.74 | 123.15–129.00 / 119.25–135.34 | 0 |
| `eager-steps-has-many-100` | 238.07 | 180.20 | 228.85–388.68 / 179.72–184.12 | 0 |
| Integer cast | 25.05 | 22.40 | 24.69–25.61 / 22.04–23.76 | 0 |
| Enum cast | 67.51 | 64.33 | 65.63–69.51 / 63.73–67.80 | 0 |
| Last model overrides `__get()` | 23.17 | 20.00 | 22.28–27.07 / 19.88–20.92 | 0 |
| Public property | 7.60 | 5.35 | 7.46–8.68 / 5.30–5.60 | 0 |
| Property hook | 10.87 | 8.26 | 10.69–11.00 / 8.10–8.85 | 0 |
| Relation returns a constant key | 5.61 | 5.72 | 5.53–5.94 / 5.66–6.14 | 0 |
| Relation delegates to the base key getter | 26.05 | 26.48 | 25.60–26.67 / 25.93–27.83 | 0 |
| Initialize two parents | 0.23 | 0.23 | 0.23–0.24 / 0.23–0.24 | 0 |
| Initialize 100 parents | 10.07 | 8.44 | 10.01–10.78 / 8.00–9.12 | 0 |
| Initialize 100 parents on a subclass | 10.31 | 10.28 | 9.94–10.53 / 9.99–11.18 | 0 |
| Match 200 children | 202.21 | 151.88 | 199.78–204.46 / 149.64–159.20 | 0 |
| Match 1,000 children | 482.99 | 365.10 | 479.02–508.04 / 358.96–397.71 | 0 |
| Match 200 polymorphic children | 200.32 | 148.05 | 198.81–210.03 / 146.85–154.37 | 0 |
| Custom inverse hook | 210.12 | 210.97 | 205.69–212.05 / 207.38–213.74 | 0 |
| With `chaperone()` | 237.37 | 242.66 | 234.80–241.94 / 238.60–252.13 | 0 |
| No matches | 50.08 | 50.14 | 49.00–50.31 / 49.38–51.95 | 0 |
| Has one | 110.01 | 107.71 | 108.21–111.17 / 106.85–110.11 | 0 |
| Foreign key name | 0.24 | 0.09 | 0.24–0.25 / 0.09–0.09 | 0 |
| Joining table name | 0.59 | 0.31 | 0.58–0.62 / 0.31–0.32 | 0 |
| Guess many-to-many relation name | 0.75 | 0.35 | 0.74–0.76 / 0.35–0.38 | -632 |
| Build `belongsToMany` | 15.43 | 13.38 | 15.05–16.84 / 13.13–13.54 | 0 |
| Build `morphToMany` | 16.46 | 14.76 | 16.24–17.61 / 14.45–15.15 | 0 |
| Get morph class with no map | 0.11 | 0.06 | 0.11–0.12 / 0.06–0.06 | 0 |
| Find alias after 100 entries | 0.39 | 0.33 | 0.39–0.41 / 0.33–0.34 | 0 |
| Resolve alias in the same map | 0.08 | 0.04 | 0.08–0.09 / 0.04–0.04 | 0 |
| Choose `whereIn` method for qualified key | 0.19 | 0.14 | 0.18–0.20 / 0.14–0.14 | -264 |
| Strip table from foreign key | 0.10 | 0.08 | 0.10–0.10 / 0.08–0.08 | -264 |
| One-of-many join alias | 0.29 | 0.22 | 0.28–0.29 / 0.22–0.24 | -256 |
| HTTP, 10 authors with 200 chirps | 1015.50 | 958.84 | 1004.32–1036.63 / 956.66–961.86 | 0 |
| HTTP, 50 bookmarks | 809.74 | 799.02 | 800.29–815.20 / 791.48–806.04 | 0 |
| `request-chirp` | 378.30 | 372.87 | 368.90–382.41 / 368.44–380.56 | 0 |
| `request-chirps-page` | 764.29 | 713.11 | 720.63–799.72 / 711.53–731.69 | 0 |
| `request-chirp`, repeat | 372.34 | 373.02 | 363.22–391.00 / 367.77–381.58 | 0 |
| `request-chirps-page`, repeat | 712.05 | 710.46 | 696.53–758.07 / 701.19–715.84 | 0 |

The authors request took 5.6% less time. The regular page ranges overlapped and a repeat showed little change.

The worker keeps one snake-case name per model class. Key names and morph aliases stay live. Across 128 distinct model classes, the first foreign key lookup per class retained 14,392 bytes in total, down from 67,864. Another 500 passes added no memory in either version. First lookup times overlapped (1.09 and 1.00 µs per class). Warm lookups across the same classes fell from 363 to 204 ns.

## Fetching rows for model hydration

PDO can return the arrays Eloquent needs directly. A query with standard hydration can also skip building the base collection when there are no group limit keys to remove or callbacks to run. The fetch choice lasts for one select. Query and statement callbacks, explicit modes, custom processors and custom hydration retain control over the rows they see.

Compared with `e22726318` on PHP 8.5.13, CLI OPcache on, JIT off. Medians in µs over seven alternating pairs of fresh processes, five for HTTP. Each process ran five 100 ms samples, except the database-free QueryBuilder `read-*` cases, which used three 40 ms samples. The last column shows the change in peak bytes per operation.

The temporary SQLite cases reuse a builder for 100 five-column rows unless noted. The builder subclass inherits the framework's hydration methods. The final three cases read one two-column row for each of 128 model classes. Timings include all 128 calls.

| Scenario | Before | After | Ranges before / after | Peak heap change |
| --- | ---: | ---: | --- | ---: |
| `query-1` | 55.07 | 53.65 | 52.70–55.33 / 52.74–56.79 | -40 |
| `query-15` | 68.67 | 66.47 | 66.85–70.47 / 64.51–69.39 | -600 |
| `query-100` | 145.16 | 132.34 | 142.80–147.26 / 130.93–141.76 | -4,000 |
| `query-200` | 235.22 | 211.24 | 229.78–264.64 / 204.02–218.09 | -8,000 |
| `eager-load-belongs-to-50` | 124.21 | 121.48 | 121.20–131.77 / 119.54–135.05 | -400 |
| Reused builder, one row | 20.66 | 20.74 | 20.11–22.59 / 20.28–22.90 | -40 |
| Reused builder, ten rows | 29.61 | 28.93 | 28.96–31.25 / 28.42–31.54 | -400 |
| Reused builder, 100 rows | 106.70 | 92.74 | 103.05–112.05 / 91.26–97.58 | -4,000 |
| Builder subclass inheriting hydration | 106.02 | 93.78 | 102.52–114.82 / 90.52–101.80 | -4,000 |
| Custom select processor | 105.01 | 109.69 | 102.65–114.55 / 104.09–118.12 | 0 |
| Base query callback | 106.82 | 110.43 | 103.13–117.52 / 105.74–117.22 | 0 |
| Custom builder hydration | 105.21 | 108.51 | 102.61–114.49 / 103.78–116.92 | 0 |
| Explicit associative mode | 91.68 | 92.22 | 89.23–100.59 / 91.87–99.48 | 0 |
| Statement listener choosing numeric rows | 93.73 | 94.73 | 92.86–96.10 / 94.09–96.19 | 0 |
| Base query, 100 rows | 72.03 | 75.33 | 71.54–78.63 / 72.67–75.67 | 0 |
| `read-get` | 4.47 | 4.32 | 4.36–4.92 / 4.28–4.49 | 0 |
| `read-get-own-builder` | 5.08 | 5.09 | 5.02–5.27 / 4.94–5.26 | 0 |
| `read-first` | 4.92 | 4.75 | 4.78–4.94 / 4.70–5.74 | 0 |
| `read-value` | 5.12 | 5.08 | 5.06–5.37 / 5.03–5.26 | 0 |
| `read-pluck` | 4.97 | 5.06 | 4.88–5.10 / 4.88–5.46 | 0 |
| `read-paginate` | 17.68 | 17.66 | 17.33–21.02 / 17.26–17.83 | 0 |
| HTTP, 10 authors with 200 chirps | 1027.05 | 986.82 | 985.61–1076.36 / 982.19–1008.00 | 0 |
| HTTP, 50 bookmarks | 807.70 | 802.91 | 802.75–859.39 / 791.28–815.56 | 0 |
| `request-chirp` | 379.35 | 375.32 | 373.12–396.16 / 372.55–381.23 | 0 |
| `request-chirps-page` | 728.78 | 722.93 | 713.45–764.91 / 711.61–753.11 | 0 |
| 128 single-row `getModels()` calls | 2467.18 | 2468.20 | 2294.45–2600.15 / 2369.75–2544.22 | -40 |
| 128 single-row `get()` calls | 2646.10 | 2658.64 | 2501.36–2839.75 / 2541.76–2736.91 | -40 |
| 128 `find()` calls | 5963.35 | 5766.76 | 5658.34–6213.30 / 5735.79–6295.77 | +80 |

Queries for 100 and 200 rows took 8.8% and 10.2% less time and saved 40 bytes per row. Single-row and HTTP ranges overlapped. After swapping worktrees, the base query, processor, callback and custom hydration medians were within 2% of baseline.

The first read after clearing builder and connection metadata took 21.08 µs before and 21.71 µs after per class. For 128 model classes sharing one builder class, processor and connection, retained heap rose from 8,624 to 18,000 bytes. Ten more passes added no memory. Only the inheritance checks are shared. Each query checks its own callbacks and fetch settings.

## JSON resource filtering

Resources stop checking for numeric keys once a named field survives. List merges reindex the remaining fields before filtering them. Single resources and collections share the class attribute lookup for key preservation.

Compared with `4c2218f2b` on PHP 8.5.13 with CLI OPcache on and JIT off. Medians over seven alternating pairs of fresh processes with three 40 ms samples each. Separate probes cover collection construction and sparse keys.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `resource-fields` | 602.0 | 400.9 | 594.3–615.9 / 398.2–417.8 | 0 |
| `resource-merge-named-20` | 27,184.7 | 21,115.7 | 26,826.1–27,626.1 / 20,709.1–22,261.0 | 0 |
| `resource-merge-list-20` | 24,116.8 | 20,185.2 | 23,733.1–24,554.4 / 19,814.5–21,119.2 | -216 |
| `resource-collection-100` | 462,730.2 | 411,588.6 | 444,609.8–468,981.2 / 402,540.5–422,865.1 | 0 |
| `model-to-array` | 8,104.6 | 8,214.4 | 8,029.8–8,327.1 / 8,061.5–8,512.6 | 0 |
| `hydrate-1` | 2,407.6 | 2,369.9 | 2,340.4–2,597.5 / 2,299.4–2,442.3 | 0 |
| Reindex sparse numeric keys | 484.6 | 460.4 | 481.4–504.0 / 456.4–471.2 | 0 |
| Build an empty collection | 1,316.6 | 1,166.1 | 1,302.7–1,352.7 / 1,143.2–1,246.7 | 0 |
| Build one with `#[PreserveKeys]` | 1,316.8 | 1,167.5 | 1,309.2–1,351.0 / 1,131.2–1,220.5 | 0 |
| Build and resolve one item | 3,852.2 | 3,456.3 | 3,756.8–5,103.6 / 3,367.1–3,718.0 | 0 |
| Preserve sparse numeric keys | 313.3 | 300.3 | 309.1–318.7 / 296.1–325.5 | 0 |

Resolving 100 resources took 11% less time. The single-model and hydration controls overlapped. Recursive filtering keeps the order of subclass calls and preserves key precedence. In a separate comparison, combining the two list merges into one three-argument call took 23.18 µs for 20 merges, up from 20.03 µs.

## Mapping resource collections

For a plain collection, `ResourceCollection::toArray()` maps the values directly, keeping their keys without building a separate key array or wrapping the results in another collection. Subclasses still control mapping. Each resource resolves before the next one starts, and the outer resource still filters the result.

Compared `c8674ec52` plus the uninitialized key flag and test cleanup fixes on both sides. PHP 8.5.13, CLI OPcache on, file protection and JIT off. Each row gives the median and range over seven alternating pairs of fresh processes on one pinned core, with three 40 ms samples per process. The empty, sparse and subclass cases used separate probes.

| Operation | Before, µs (range) | After, µs (range) | Peak heap, bytes |
| --- | ---: | ---: | ---: |
| Empty collection | 1.08 (1.05–1.10) | 0.73 (0.70–0.77) | 1,960 → 1,648 |
| `resource-rows-1` | 1.84 (1.79–1.87) | 1.38 (1.37–1.44) | 2,128 → 1,864 |
| `resource-rows-100` | 47.95 (46.28–57.15) | 44.96 (44.54–46.15) | 7,152 → 5,232 |
| 100 rows with sparse keys preserved | 49.10 (48.64–50.27) | 46.48 (45.80–47.68) | 17,912 → 16,496 |
| 100 rows in a collection subclass | 47.87 (46.34–48.50) | 47.09 (46.45–50.32) | 7,152 |
| `resource-wrap-100` | 14.94 (14.69–16.28) | 15.12 (14.78–16.60) | 17,480 |
| `resource-collection-100` | 411.25 (393.31–421.06) | 417.06 (396.80–464.49) | 96,512 |
| `request-resources` | 751.36 (740.14–822.72) | 754.40 (745.56–787.07) | 183,568 |

Resolving one two-field row took 25% less time and 100 took 6% less. The ranges overlapped for wrapping, model-backed resources, the subclass and the complete HTTP request. Separate output checks matched for eight collections, including custom fields and nested authors.

## JSON:API resources

Compare `37da5e33e` plus the numeric name and query selection fixes with direct array assembly. PHP 8.5.13, CLI OPcache on, file protection and JIT off. Medians and ranges from seven alternating pairs of fresh processes, each measuring three 40 ms samples per case. The micro cases wrap fresh resources around models with authors loaded. The HTTP case includes the queries and response encoding.

| Operation | Before, µs (range) | After, µs (range) | Peak heap, bytes |
| --- | ---: | ---: | ---: |
| `json-api-1` | 47.4 (46.6–48.2) | 32.1 (31.8–35.4) | 6,392 → 5,384 |
| `json-api-100` | 3,271 (3,179–3,282) | 2,035 (2,005–2,169) | 243,272 → 133,760 |
| `json-api-sparse-100` | 3,336 (3,282–3,545) | 2,035 (2,011–2,198) | 232,184 → 122,672 |
| `json-api-author-100` | 6,389 (6,270–6,508) | 4,779 (4,630–5,130) | 507,808 → 398,088 |
| `request-json-api` | 7,258 (7,171–7,515) | 5,560 (5,457–5,665) | 398,152 → 340,552 |

The complete request took 23% less time. Eight response bodies matched byte for byte across one and 100 rows, with and without field selection and author inclusion. A separate five-pair check on cloned requests with fields and nested includes took 13.21 → 4.67 µs. Repeating those selections on a warm request took 2.20 → 0.71 µs.

Compared with building a resolver for every declaration, selecting one of ten names took 3.03 → 1.06 µs and selecting all ten took 3.56 → 3.49 µs with overlapping ranges. Selecting one of ten explicit resource classes took 3.37 → 1.36 µs, including validation of all ten classes.

Capturing just the relationship name in the default resolver removed a cycle. With automatic garbage collection disabled, resolving 20 collections of 100 rows left 8,000 objects for the collector before and none after. Sharing one converted request across items in a direct `resolve()` call let one resource's changes affect the next, so each keeps its own conversion.

For ordinary JSON resources, comparing the entire change with `37da5e33e` gave overlapping ranges for 100 rows (45.0 → 45.4 µs) and the HTTP request (732 → 747 µs). One nested resource took 405 → 425 ns. Skipping key preservation checks on intact lists brought 20 list merges from 20.28 to 16.71 µs.

### Repeated work per resource

Compared `7112cb3bd` with the changes below. PHP 8.5.13, CLI OPcache on, file protection and JIT off. Medians and ranges from five alternating pairs of fresh processes on one pinned core, with the default seven 200 ms samples per case. The two `json-api-included-*` cases resolve the included resources and then the data, as a response does.

| Operation | Before, µs (range) | After, µs (range) |
| --- | ---: | ---: |
| `json-api-1` | 32.1 (31.7–32.6) | 24.0 (23.6–25.0) |
| `json-api-100` | 2,020 (1,966–2,041) | 921 (919–934) |
| `json-api-sparse-100` | 2,071 (2,006–2,140) | 918 (910–966) |
| `json-api-author-100` | 4,698 (4,572–4,711) | 1,774 (1,726–1,792) |
| `json-api-included-authors-100` | 8,776 (8,645–9,136) | 2,603 (2,571–2,667) |
| `json-api-included-chirps-200` | 8,139 (8,065–8,211) | 4,447 (4,282–4,514) |
| `request-json-api` | 5,380 (5,235–5,504) | 2,271 (2,213–2,394) |

`resource-collection-100` (417 → 412 µs), `request-resources` (730 → 741 µs) and `request-chirps-page` (678 → 679 µs) had overlapping ranges.

Each step was measured against the one before it, five pairs each:

| Step | Case | Before, µs | After, µs |
| --- | --- | ---: | ---: |
| Skip preparing the relationships of a resource its collection already prepared | `json-api-100` | 2,041 | 1,723 |
| Take the type name from `StrCache` | `json-api-100` | 1,721 | 1,217 |
| Resolve a collection's resources in one serialization pass | `json-api-100` | 1,230 | 906 |
| Call `loadMissing()` only when a relationship is not loaded | `json-api-author-100` | 2,982 | 1,835 |
| Resolve an included resource in full once per response | `request-json-api` | 3,152 | 2,642 |
| Resolve the included resources in one serialization pass | `json-api-included-chirps-200` | 6,122 | 5,287 |
| Skip the batching step when one resource is prepared on its own | `json-api-included-chirps-200` | 5,282 | 4,856 |
| Read an included resource's members without dotted keys | `json-api-included-authors-100` | 3,034 | 2,924 |
| Drop empty linkage for a resource the response already holds | `json-api-included-authors-100` | 2,906 | 2,765 |
| Compile a later copy's relationships without the preparation step | `json-api-included-authors-100` | 2,763 | 2,657 |
| Return at once for a resource with no related resources | 100 chirps, nothing included | 1,136 | 1,083 |

Before these changes each primary resource resolved every resource it included, and all but the first copy's attributes, links and meta were discarded. Later copies now resolve only their relationships. All ranges separated except the dotted-key step on `json-api-included-chirps-200` (4,760 → 4,596 µs).

A model's resource class was looked up again on every `toResource()` call. Remembering the class its `UseResource` attribute names and which guessed name exists gave, per call:

| Model | Before, ns | After, ns |
| --- | ---: | ---: |
| With a `UseResource` attribute | 832 | 259 |
| With a resource class found by name | 480 | 320 |
| In a `Models` namespace, no resource class | 2,186 | 565 |
| Outside a `Models` namespace, no resource class | 832 | 652 |

The first two rows measure the added benefit of caching the `UseResource` lookup once guessed names were already cached. The last two measure both changes together. What is left for a model without a resource class is the exception the fallback catches.

Checked and dropped:

- Removing the two skips once a lone resource no longer runs the batching step: `json-api-100` went from 912 to 1,098 µs.
- Remembering the whole guess per model class: an override of `resolveResourceFromAttribute()` that answers per instance would be ignored.
- Skipping resources the preparation step has already prepared, so a second call does not walk them again: overlapping ranges on every case, including ten authors with `include=chirps.author` (6,969 → 6,953 µs).

## Reading serialized arrays

Compared `get()->toArray()` with `asArray()->get()->all()` on the same queries. The final three micro cases keep their existing calls on both sides. The HTTP controller added `asArray()` before `paginate(50)` and `find($id)`. Both requests produced identical SQL, bindings and response bodies.

Baseline `fa95396b4`, PHP 8.5.13, CLI OPcache on, JIT off. Medians and ranges from seven alternating pairs of fresh processes with three 40 ms samples per case. These are warm reads. The first conversion goes through models so accessor discovery sees the stored row.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| 1 row | 68,420.2 | 62,719.8 | 65,168.0–71,000.9 / 61,249.9–63,610.5 | +2616 |
| 50 rows | 156,011.5 | 123,591.9 | 151,538.0–156,992.9 / 120,592.0–133,721.2 | -33744 |
| 200 rows | 417,211.9 | 294,031.0 | 405,998.1–426,875.2 / 287,323.7–303,230.4 | -148944 |
| 1 row with author | 169,431.4 | 157,494.7 | 165,075.2–179,214.0 / 152,979.8–161,598.3 | +1128 |
| 50 rows with authors | 359,216.7 | 296,031.0 | 354,777.8–382,872.1 / 292,543.3–379,367.0 | -48360 |
| 200 rows with authors | 773,327.8 | 550,527.3 | 764,503.8–782,477.2 / 529,843.8–616,750.2 | -213048 |
| 50 rows with a retrieved listener | 207,536.0 | 217,075.0 | 205,362.5–215,725.5 / 213,105.8–221,174.5 | +3432 |
| Ordinary model query, 1 row | 52,187.3 | 51,311.3 | 49,756.2–57,688.5 / 49,868.4–55,352.1 | 0 |
| Ordinary model query, 100 rows | 131,641.8 | 130,016.5 | 127,947.6–142,397.6 / 128,077.6–135,578.9 | 0 |
| Match 50 parents to 10 authors | 20,985.3 | 21,187.3 | 20,596.3–21,308.8 / 20,565.9–21,481.6 | 0 |
| Page request | 695,480.4 | 631,233.8 | 680,346.8–770,430.5 / 618,438.0–643,344.5 | -59040 |
| Detail request | 363,239.5 | 367,333.0 | 356,453.4–369,111.2 / 363,200.0–405,914.7 | +1392 |

The 200-row read with authors used 213 KB less peak heap and took 29% less time. The page request took 9% less time. The detail request still builds a model and the ranges overlap.

A `retrieved` listener needs models. The reader added about 10 µs for 50 rows in that case, including the cost of copying the query and wrapping the arrays in a collection. A version that always called the ordinary model query still added about 6 µs. Plain `get()` avoids those costs.

### Chirper with array reads

The same controller change on MySQL 8.4, one worker, one application CPU, gzip enabled and JIT off. Each side ran three trials with 40 clients at capacity and 50 requests per second for latency. All trials passed the response and database freshness checks without failed requests or dropped iterations.

| Metric | Before, median (range) | After, median (range) |
| --- | ---: | ---: |
| Requests/s at capacity | 1,098.3 (1,096.1–1,120.8) | 1,207.6 (1,201.4–1,212.6) |
| Application CPU ms/request at capacity | 0.910 (0.892–0.912) | 0.827 (0.824–0.832) |
| Fixed-rate p95 latency, ms | 4.11 (4.05–4.17) | 3.98 (3.95–4.02) |

Throughput rose 10% and application CPU per request fell 9%. This comparison requires opting into array reads. Four out of five requests fetch a page of 50 chirps with their authors.

## Stored dates outside UTC

A stored `Y-m-d H:i:s` timestamp was only serialized without a date object when the default timezone was UTC. In any other zone every date was parsed by Carbon and copied to UTC, about 4.6 µs each. The four date steps now send what the UTC branch does not take to one helper, which converts a stored timestamp with `gmdate(strtotime())` when the model uses the framework's date methods, the default date factory, no test clock and the standard format. Anything else still takes the parser. Writes and the dirty check keep the UTC-only rule, because a clock change can move a stored local time.

Compared with the code just before on PHP 8.5.13, CLI OPcache on and JIT off. Medians in µs across seven alternating pairs of fresh processes.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | --- |
| `collection-to-array-zone-100` | 1,860.7 | 518.6 | 1,815.3–1,892.6 / 508.2–547.0 |
| `collection-to-array-casts-100` | 134.8 | 137.2 | 132.5–140.5 / 135.1–141.2 |
| `collection-to-array-general-100` | 193.1 | 195.4 | 190.1–198.3 / 194.0–200.4 |
| `collection-to-array-refused-100` | 394.9 | 395.5 | 388.6–402.6 / 389.4–400.5 |
| `collection-to-array-merged-casts-100` | 166.7 | 169.8 | 163.4–171.3 / 167.5–173.1 |
| `model-to-array` | 8.05 | 8.16 | 7.90–8.31 / 8.08–8.53 |
| `query-array-author-50` | 303.0 | 300.9 | 299.9–307.5 / 299.0–306.7 |

The UTC rows overlap. Running identical code on both sides gave medians up to 1.7% apart on the same rows, so the table shows no cost in UTC. The native form equaled Carbon's on 971,779 values across every time zone, including the hours around each clock change since 1960.

Two versions were dropped. Reading a zone flag at each of the four steps cost UTC 2–3% on planned models and 9% on `collection-to-array-refused-100` (402 → 439 µs). Sharing the date format rule between the UTC and zoned decisions through one method added a call per model and cost UTC 4–5% on `collection-to-array-refused-100` and `model-to-array`, so the helper repeats the rule.

## Collection arrays, relation writes and date parsing

Three local changes, each compared with the code just before it. Medians in µs across five alternating pairs.

`Collection::toArray()` converts its items with `array_map()` and no longer maps them into a second collection first. Lazy collections keep converting one item at a time. An empty Eloquent collection took 0.83 → 0.15 µs and an empty base collection 0.45 → 0.13 µs in direct timing.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | --- |
| `collection-to-array-empty-children-100` | 359.7 | 248.3 | 355.1–371.4 / 244.6–254.4 |
| `collection-to-array-nested` | 257.2 | 252.8 | 254.2–260.4 / 249.1–254.5 |
| `collection-to-array-100` | 160.0 | 160.5 | 158.6–161.4 / 157.3–162.6 |

`setRelation()` skips the relation autoload callback step when the model has no callback.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | --- |
| `belongs-to-match-50` | 20.8 | 19.2 | 20.6–21.1 / 18.4–19.4 |
| `eager-steps-has-many-100` | 183.7 | 177.1 | 182.3–185.0 / 174.7–178.5 |

`asDateTime()` parses a stored date on `CarbonImmutable` directly when the default date factory is in use, skipping the facade and the factory's forwarding call.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | --- |
| `model-read-casts-first` | 5.41 | 4.99 | 5.26–5.50 / 4.75–5.04 |
| `model-read-casts-repeat` | 5.10 | 4.78 | 5.00–5.16 / 4.50–4.83 |
| `collection-to-array-zone-100` | 1,965 | 1,840 | 1,933–2,016 / 1,781–1,910 |

Removing the cast reference scan from a verified hydration prototype changed nothing measurable on `hydrate-1` to `hydrate-100`, so it stays.

## Timestamp reads

Compared `df4d2d490` with the changes below. PHP 8.5.13, CLI OPcache on, file protection and JIT off. Medians and ranges from five alternating pairs of fresh processes on one pinned core, with the default seven 200 ms samples per case.

A `created_at` or `updated_at` column with no accessor is read straight after the direct attribute check: when it has no cast and the model uses timestamps it goes to `asDateTime()`, without the accessor, cast and `getDates()` lookups of the full path. `isStandardDateFormat()` checks the length before running its pattern, which a stored timestamp is too long to match.

| Scenario | Before, ns (range) | After, ns (range) |
| --- | ---: | ---: |
| `model-read-timestamp` | 4,230 (4,210–4,292) | 3,034 (3,003–3,065) |
| `resource-model-fields-100` | 714,399 (702,051–723,627) | 550,601 (543,938–567,685) |
| `model-read-casts-first` | 4,906 (4,889–5,106) | 4,732 (4,699–4,787) |
| `model-read-casts-repeat` | 4,686 (4,608–4,763) | 4,470 (4,394–4,579) |
| `model-read` | 510.7 (509–512) | 510.2 (507–520) |
| `model-read-uuid` | 623.1 (620–629) | 626.8 (624–642) |
| `hydrate-1` | 2,401 (2,381–2,432) | 2,429 (2,393–2,455) |
| `hydrate-100` | 25,837 (25,553–26,578) | 25,441 (25,219–25,720) |
| `resource-collection-100` | 411,455 (405,939–415,408) | 411,099 (405,917–416,749) |
| `collection-to-array-100` | 158,437 (153,603–161,488) | 157,205 (155,984–157,770) |
| `model-to-array` | 8,135 (8,065–8,290) | 8,210 (8,137–8,498) |

Measured one step at a time, the timestamp read alone took `model-read-timestamp` from 4,337 to 3,220 ns, and the length check took `asDateTime()` on a stored timestamp from 2,681 to 2,563 ns.

A first version marked the timestamp columns as direct reads with a value that is true in a condition, which added a comparison to every read of a plain attribute: 157.9 → 170.0 ns (ranges 156–159 / 170–171). The mark is now one the plain read's own condition already rejects.

What is left of a timestamp read is `asDateTime()`: Carbon's `createFromFormat()` is 1,350 ns against 700 ns for the native call, the connection's date format 420 ns across a chain of eight calls, and the default date factory check about 200 ns. Remembering the date format per class was not tried: the chain is what honors a held connection and a changed default connection.

## Missing attribute checks

Compared with `e8eeeb5db` with its switch off on PHP 8.5.14. Seven fresh processes per version ran in alternating order on one core with CLI OPcache on, file update protection set to zero and JIT off. Times are medians and ranges of process medians in nanoseconds per operation, with five 55 ms samples per process.

| Operation | Switch off | Mandatory |
| --- | ---: | ---: |
| `model-read` | 414 (413–415) | 413 (412–420) |
| `model-read-uuid` | 521 (518–527) | 522 (518–531) |
| `model-read-casts-first` | 4,078 (4,017–4,162) | 4,059 (3,898–4,132) |
| `model-read-casts-repeat` | 3,987 (3,813–4,056) | 3,859 (3,747–3,989) |
| `hydrate-100` | 22,167 (22,068–22,365) | 22,466 (22,202–23,040) |
| `model-isset` | 170 (170–170) | 154 (153–154) |
| `model-isset-relation` | 162 (160–163) | 201 (200–203) |
| `model-isset-accessor` | 1,255 (1,252–1,273) | 1,433 (1,425–1,455) |
| `model-isset-missing` | 768 (767–770) | 979 (963–985) |
| `model-data-get-missing` | 1,641 (1,630–1,653) | 2,083 (2,057–2,108) |
| `model-to-array-null-casts` | 1,773 (1,741–1,784) | 1,619 (1,604–1,638) |

A stored column needs no record of the existence check. For a missing name or a virtual accessor, Eloquent saves the current model and key in the coroutine and restores them after the read. This keeps a nested read of another missing column strict. A missing name costs twice that overhead in `data_get()` because it checks the array offset and then the property.

The missing cast case checks both a primitive and an enum. The virtual cast reads the account name from a different column. The override forwards to the parent. First reads use fresh clones.

| Operation | Switch off | Mandatory | Mandatory with extra cache |
| --- | ---: | ---: | ---: |
| `model-isset-missing-cast` | 1,582 (1,561–1,594) | 1,861 (1,838–1,869) | 1,725 (1,713–1,728) |
| `model-isset-virtual-cast` | 1,258 (1,236–1,267) | 1,336 (1,323–1,351) | 1,240 (1,235–1,283) |
| `model-read-virtual-cast` | 1,174 (1,168–1,241) | 1,086 (1,079–1,095) | 993 (986–1,017) |
| `model-isset-missing-cast-first` | 2,726 (2,704–2,741) | 2,918 (2,880–3,013) | 3,127 (3,092–3,216) |
| `model-isset-virtual-cast-first` | 2,660 (2,596–2,736) | 2,514 (2,482–2,557) | 2,646 (2,595–2,670) |
| `model-read-virtual-cast-first` | 2,606 (2,560–2,661) | 2,296 (2,262–2,356) | 2,356 (2,345–2,421) |
| `model-isset-missing-cast-override` | 1,639 (1,623–1,668) | 1,836 (1,819–1,866) | 1,734 (1,721–1,765) |
| `model-isset-virtual-cast-override` | 1,267 (1,252–1,308) | 1,369 (1,359–1,412) | 1,300 (1,267–1,307) |
| `model-read-virtual-cast-override` | 1,229 (1,202–1,252) | 1,173 (1,138–1,205) | 1,043 (1,035–1,059) |
| `model-isset-missing-cast-override-first` | 2,800 (2,789–2,830) | 2,952 (2,922–3,023) | 3,132 (3,089–3,275) |
| `model-isset-virtual-cast-override-first` | 2,685 (2,660–2,822) | 2,584 (2,521–2,691) | 2,685 (2,595–2,718) |
| `model-read-virtual-cast-override-first` | 2,625 (2,589–2,657) | 2,333 (2,317–2,374) | 2,400 (2,381–2,457) |

A separate `requiresAttribute` entry in the model's cast metadata saved time on repeat reads but added 376 bytes of peak heap on first use and slowed first reads. The existing class and enum checks already cache their results.

Skipping primitive conversion for an omitted column avoids checking encryption on a virtual cast. Peak heap on first use fell by 376 bytes. A loaded null still goes through type resolution so malformed decimal scales fail. Serialization stops when the cast returns null.

In an earlier comparison with the switch on, a missing name took 1,104 ns, a virtual accessor 1,063 ns and a loaded relation 367 ns. The coroutine-local design took 1,035, 1,008 and 226 ns respectively in that run. The accessor fixture differs from the one above.

- Storing the probe on the model took 864 ns for a miss but let concurrent coroutines see each other's checks.
- Catching the exception took about 1,500–6,000 ns per miss depending on stack depth.
- A separate lookup for existence checks took 745 ns for a miss but duplicated attribute resolution. Overriding `getAttribute()` forced a fallback that took 1,826–3,301 ns.
