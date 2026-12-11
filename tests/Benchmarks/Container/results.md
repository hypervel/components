# Container measurements

Remembering resolved shared instances by the name they are requested under makes `make()` and `get()` of a resolved singleton, alias or unbound class about 80% faster, and 93% faster in a container that has contextual bindings. Every lookup that cannot be answered that way pays about 25 ns for the failed check. On the public chirps workload the change is within the run-to-run spread.

## What changed

- `Container::make()` and `get()` return a resolved worker-shared instance from a map keyed by the requested name, without entering `resolve()`.
- `resolve()` adds an instance to the map where it returns one that already exists, and anything that can change what a name resolves to clears the map.
- A name that has to keep going through `resolve()` is remembered as such, so it is not worked out again on every lookup: a contextual target, a name a before-resolving callback runs for, and every name of a container class that overrides a method the shortcut skips.

## Method

Measured December 10, 2026, on an idle Linux x86-64 machine with six logical processors reporting Intel Core i7-7700 at 3.60 GHz.

- Before: components `7560c2062`.
- After: the same code with the changes above.
- Both worktrees had independent installs with equal dependency versions.

### Micro

PHP 8.4.28, CLI OPcache enabled, JIT disabled, each process pinned to one core. Each figure is the median of seven processes per revision, alternating which revision ran first. Each process took seven 200 ms samples per scenario and reported their median. Ranges are the lowest and highest process medians.

### Request level

The chirps workload of the public framework benchmark, run with its own runner (`k6/run-ci.py`): 40 clients, 80% page requests (`Chirp::with('author')->orderByDesc('id')->paginate(50)` as JSON) and 20% single chirps, on MySQL 8.4. The application has one CPU and one worker, and PHP runs with `opcache.jit=function`. Both images were built from the same application, each with the framework packages of its revision. Each side ran twice, alternating and starting with the side before. A run is three trials of a 60-second capacity phase and a 60-second phase at a fixed 50 requests per second. Figures are the median of the six trials, with the lowest and highest trial.

## Results

### Micro

Nanoseconds per call. Bytes are the peak heap one call adds. `make-singleton-with-contextual` was measured the same way in a run of its own.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `make-singleton` | 203.3 | 40.9 | −79.9% | 201.4–221.4 / 40.3–41.8 | 0 → 0 |
| `make-alias` | 241.9 | 40.6 | −83.2% | 240.3–245.2 / 40.0–41.0 | 0 → 0 |
| `make-auto-singleton` | 170.1 | 41.1 | −75.9% | 168.5–172.8 / 40.7–41.6 | 0 → 0 |
| `get-singleton` | 198.4 | 38.1 | −80.8% | 197.0–215.2 / 37.8–38.4 | 0 → 0 |
| `make-singleton-with-contextual` | 521.4 | 38.4 | −92.6% | 515.8–537.6 / 37.4–40.3 | 88 → 0 |
| `make-scoped` | 374.5 | 400.5 | +7.0% | 365.1–392.9 / 396.5–411.6 | 96 → 96 |
| `make-bound` | 1,789.0 | 1,777.8 | −0.6% | 1,775.5–1,799.9 / 1,769.1–1,807.7 | 56 → 56 |
| `make-contextual-target` | 525.7 | 550.2 | +4.7% | 513.2–529.7 / 542.1–559.0 | 88 → 88 |
| `make-before-resolving` | 276.5 | 302.2 | +9.3% | 276.3–285.2 / 293.7–308.6 | 0 → 0 |

Once a container has any contextual binding, every resolution asks whether one applies to what is being built, which reads the build stack from coroutine context. That is why a singleton no binding touches cost 521 ns before, and why it gains the most: a remembered instance skips the question.

The four rows that are not faster show what the map costs a lookup it cannot answer: the failed check in `make()`, about 25 ns. Added on its own to the code before, that check made a scoped lookup 23 to 25 ns slower. A built service costs enough that the check does not show.

Before refused names were remembered, a contextual target was 22.7% slower and a service with a before-resolving callback 29.1% slower, because each lookup asked again whether it could be remembered.

Checking the container's own arrays in `make()`, with no map, was tried first. In single-process readings it made a resolved singleton 47% faster, where the map made it 85% faster in the same readings, and a scoped lookup about 27% slower.

### Request level

| | Before | After | Change |
| --- | ---: | ---: | ---: |
| Requests per second at capacity | 669.4 (662.0–678.0) | 674.7 (665.7–680.9) | +0.8% |
| Application CPU per request at capacity | 1.493 ms (1.474–1.510) | 1.481 ms (1.467–1.501) | −0.8% |
| Application CPU per request at 50 requests per second | 1.810 ms (1.779–1.855) | 1.807 ms (1.779–1.841) | level |
| p95 at 50 requests per second | 6.07 ms (5.48–6.12) | 6.00 ms (5.48–6.05) | level |

The ranges overlap, so this workload does not separate the change from its run-to-run spread. Its application registers no contextual bindings, so its lookups are the 200 ns kind, not the 520 ns kind.
