# Eloquent measurements

Converting a collection through one serialization pass makes a page of 100 models with a shared relation 67% faster to turn into an array, and raises the public chirps workload from 481 to 593 requests per second. A model converted on its own is no slower.

## What changed

- `Eloquent\Collection::toArray()` and `jsonSerialize()`, and `ResourceCollection::toArray()`, run inside a `SerializationPass`.
- Inside a pass, the checks behind the stored-date shortcut are made once, and each connection's date format is read once, where every model made them before.
- A related model that several parents share is converted once per pass.
- `Model::toArray()` no longer creates a closure per model for its recursion guard.

## Method

Measured December 10, 2026, on an idle Linux x86-64 machine with six logical processors reporting Intel Core i7-7700 at 3.60 GHz.

- Before: components `3c31d6788`.
- After: the same code with the changes above.
- Both worktrees had independent installs with equal dependency versions.

### Micro

PHP 8.4.28, CLI OPcache enabled, JIT disabled, each process pinned to one core. Each figure is the median of seven processes per revision, alternating which revision ran first. Each process took seven 200 ms samples per scenario and reported their median. Ranges are the lowest and highest process medians.

### Request level

The chirps workload of the public framework benchmark, run with its own runner (`k6/run-ci.py`): 40 clients, 80% page requests (`Chirp::with('author')->orderByDesc('id')->paginate(50)` as JSON) and 20% single chirps, on MySQL 8.4. The application has one CPU and two workers, and PHP runs with `opcache.jit=function`. Each run is three trials of a 60-second capacity phase and a 60-second phase at a fixed 50 requests per second. Both images were built from the same application, each with the framework packages of its revision.

## Results

### Micro

Microseconds per conversion. Bytes are the peak heap one conversion adds.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `collection-to-array-15` | 182.2 | 109.6 | −39.9% | 176.7–188.1 / 104.6–112.5 | 17,744 → 16,144 |
| `collection-to-array-100` | 1,183.2 | 388.8 | −67.1% | 1,165.8–1,218.1 / 379.6–394.6 | 105,184 → 62,104 |
| `collection-to-array-plain-100` | 437.5 | 267.5 | −38.8% | 429.4–450.7 / 262.7–271.0 | 55,624 → 56,208 |
| `collection-to-array-unshared-100` | 1,203.7 | 844.5 | −29.8% | 1,161.5–1,254.9 / 836.4–877.7 | 105,184 → 113,576 |
| `collection-to-array-nested` | 996.2 | 646.1 | −35.1% | 974.8–1,047.1 / 619.9–661.7 | 113,696 → 114,296 |
| `collection-to-array-empty-children-100` | 622.3 | 441.2 | −29.1% | 614.5–643.0 / 436.1–454.0 | 77,968 → 78,552 |
| `resource-collection-100` | 1,440.0 | 595.4 | −58.7% | 1,421.8–1,483.2 / 588.9–605.6 | 158,760 → 114,840 |
| `collection-json-15` | 187.4 | 113.5 | −39.5% | 181.3–193.3 / 110.9–116.7 | 19,152 → 16,712 |
| `collection-json-100` | 1,230.4 | 439.1 | −64.3% | 1,219.4–1,264.9 / 430.4–442.1 | 128,928 → 85,008 |
| `model-to-array` | 11.64 | 11.65 | 0.0% | 11.39–11.91 / 11.41–12.15 | 2,872 → 2,104 |
| `model-to-array-plain` | 4.21 | 4.05 | −3.9% | 4.10–4.27 / 3.93–4.28 | 1,624 → 1,240 |

Reuse of shared related models, measured on its own by switching it off (median of five processes each): with reuse off, the shared and the unshared 100-chirp cases take the same time. Reuse makes the shared case 53% faster. It costs the unshared case about 6%: 0.15 µs per parent to look up the pass and 0.35 µs per related model to keep its array. Keeping the arrays in a `WeakMap` and in arrays keyed by object id measured the same.

### Request level

| | Before | After | Change |
| --- | ---: | ---: | ---: |
| Capacity, requests per second (three trials) | 477.6, 481.3, 526.2 | 591.6, 599.8, 593.1 | |
| Capacity, median | 481.3 | 593.1 | +23.2% |
| Application CPU per request at capacity, median | 2.076 ms | 1.685 ms | −18.8% |
| Application CPU per request at 50 requests per second, median | 2.217 ms | 1.847 ms | −16.7% |
| p95 at 50 requests per second, median | 7.66 ms | 6.25 ms | −18.4% |
| p95 at capacity (three trials) | 174.2, 126.8, 86.9 ms | 79.1, 135.7, 141.3 ms | |

The p95 at capacity does not compare the revisions. It moves between trials of one revision by more than it moves between revisions, at near-equal throughput. Use the fixed-rate p95.
