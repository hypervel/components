# Eloquent measurements

Three changes are measured here: one serialization pass per collection, a shorter per-row loop when the rows of a query are hydrated, and relation keys gathered in one loop.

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
