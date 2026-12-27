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

## Fresh builds and builds with parameters

A second pass, over the resolutions the map above never answers: a `bind()` binding, a class built with parameters, `makeTransient()` and a scoped service. A `bind()` binding resolves 50% to 60% faster, a build with parameters 30% to 38% faster, and a scoped lookup 21% faster. A query's `paginate()`, which builds its paginator through the container, takes 8% to 14% less time.

### What changed

What each resolution returns is the same, and so are the callbacks it runs.

- A name whose resolution cached nothing is remembered with the concrete it built, per kind of call (with or without parameters, with or without events). `resolve()` then goes straight to the build for that name. Before, every call asked again for the alias, the before-resolving callbacks, a contextual binding, the lifetime, the concrete, whether to coordinate with other coroutines, the extenders and what to cache. Anything that can change an answer forgets them all.
- Whether a typed resolving or after-resolving callback applies is remembered per name and class of the resolved value. Before, every build compared its object with each registered type by name, which costs 12 ns for a loaded class, 23 ns for a name that is no class and 43 ns for a class that is not loaded.
- A build reads its resolution state from coroutine context once in place of twice, and the state's context key and each scoped service's key are kept in place of being built from strings on every read.
- A class's build recipe records whether it builds itself, in place of an `is_a()` call per build.
- `resolve()` looks an alias up only for a name that is one, and asks `isScoped()` only for a name not already recorded as scoped.
- A build with parameters no longer works out a lifetime it never uses.
- Each shortcut skips methods a container class may override, so a container class with its own version of one keeps every step. That is decided once per container.

### Method

Measured December 12, 2026, on the same machine, with PHP 8.5.13 and the other settings as above.

- Before: components `4f5653e77`.
- After: the same code with the changes of this section.

Each figure is the median of five processes per revision. Eight scenarios had seven: the five that a remembered shared instance answers, `make-contextual-target`, `make-before-resolving` and `make-bound-custom-container`.

### Results

Nanoseconds per call.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `make-bound` | 1,786.0 | 818.3 | −54.2% | 1,748.8–1,798.8 / 807.9–822.5 | 56 → 40 |
| `make-bound-alias` | 1,800.1 | 889.6 | −50.6% | 1,732.8–1,804.8 / 876.3–905.5 | 56 → 40 |
| `make-bound-after-resolving` | 2,162.5 | 864.5 | −60.0% | 2,120.3–2,228.3 / 842.7–880.7 | 80 → 40 |
| `make-bound-resolving-match` | 2,260.0 | 1,424.4 | −37.0% | 2,216.8–2,306.9 / 1,402.9–1,428.4 | 80 → 80 |
| `make-with-parameters` | 1,764.0 | 1,229.5 | −30.3% | 1,757.8–1,804.1 / 1,218.5–1,252.7 | 344 → 344 |
| `make-with-parameters-bound` | 3,036.8 | 1,890.8 | −37.7% | 2,935.6–3,056.6 / 1,876.3–1,951.8 | 344 → 344 |
| `make-with-dependency` | 1,732.2 | 1,188.7 | −31.4% | 1,719.1–1,773.5 / 1,175.0–1,198.9 | 296 → 296 |
| `build-with-parameters` | 1,118.5 | 888.6 | −20.6% | 1,096.6–1,130.4 / 883.8–898.1 | 344 → 344 |
| `make-transient` | 1,527.1 | 1,182.4 | −22.6% | 1,483.1–1,541.8 / 1,169.2–1,202.1 | 80 → 40 |
| `make-scoped` | 422.1 | 331.7 | −21.4% | 403.5–425.3 / 329.4–335.4 | 96 → 0 |

The lookups no remembered build answers:

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `make-bound-extended` | 1,878.5 | 1,675.5 | −10.8% | 1,856.5–1,907.2 / 1,649.2–1,692.1 | 56 → 40 |
| `make-bound-custom-container` | 1,787.7 | 1,810.5 | +1.3% | 1,769.4–1,811.7 / 1,777.0–1,871.6 | 56 → 40 |
| `make-contextual-target` | 564.4 | 538.5 | −4.6% | 557.6–573.5 / 533.4–540.8 | 88 → 88 |
| `make-before-resolving` | 308.5 | 333.5 | +8.1% | 306.7–316.2 / 331.5–341.3 | 0 → 0 |
| `make-singleton` | 38.8 | 38.5 | −0.6% | 38.1–40.4 / 38.2–39.5 | 0 → 0 |
| `make-alias` | 38.8 | 38.8 | −0.2% | 38.3–40.2 / 38.1–39.7 | 0 → 0 |
| `make-auto-singleton` | 38.7 | 38.7 | 0.0% | 38.1–39.3 / 38.2–39.4 | 0 → 0 |
| `get-singleton` | 35.9 | 35.5 | −1.1% | 35.6–36.1 / 35.3–36.6 | 0 → 0 |
| `make-singleton-with-contextual` | 38.5 | 38.4 | −0.3% | 38.3–39.0 / 38.2–39.3 | 0 → 0 |

A binding with an extender is never remembered, and still gains from the other changes. A container class that overrides a step of the resolution keeps every step and is level. The five lookups a remembered shared instance answers never enter `resolve()`.

One case is slower. A resolved singleton in a container that holds a before-resolving callback goes through `resolve()` on every call so the callback can run, and returns the cached instance from there. Every call that enters `resolve()` now reads the map of fresh builds first, and this one finds nothing: about 25 ns. A scoped lookup and a contextual target pay for the same read and come out ahead through the other changes. No framework package registers a before-resolving callback.

With the JIT in function mode (three processes per revision) the ten scenarios of the first table change by −22% to −63%, `make-bound-extended` by −24%, `make-bound-custom-container` by −11%, `make-contextual-target` by −16% and `make-before-resolving` by +6.5%.

Whole statements and requests, with the QueryBuilder and Http suites, in microseconds:

| Scenario | Before | After | Change |
|---|---:|---:|---:|
| `read-paginate` (QueryBuilder) | 19.70 (19.41–20.22) | 18.18 (17.76–18.74) | −7.7% |
| `read-simple-paginate` (QueryBuilder) | 11.39 (11.08–11.75) | 9.79 (9.70–9.88) | −14.0% |
| `read-cursor-paginate` (QueryBuilder) | 12.77 (12.63–13.33) | 11.38 (11.30–11.64) | −10.9% |
| `request-chirps-page` (Http) | 771.74 (753.45–778.68) | 749.63 (744.57–751.22) | −2.9% |
| `request-plain` (Http) | 65.75 (64.82–66.94) | 66.25 (65.89–67.42) | +0.8% |

A chirps page builds its paginator with parameters and resolves the `request` binding for its controller. A plain request makes 13 container lookups, and remembered shared instances answer all of them, so it runs none of the changed code. It had seven processes per revision; with the two revisions in each other's worktree it measured 66.06 before and 66.09 after.

### Checked and dropped

- The remembered build as a block of its own at the top of `resolve()`, in place of a branch inside the one body: 4% to 8% faster on the calls it serves (40 to 70 ns), for a second copy of the depth guard, the cycle check, the stacks and the unwinding.
- A truthiness test of the remembered value in place of two strict comparisons: level on seven scenarios (−1.2% to +3.3%, with no direction).
- The lifetime check written into the scoped test, so a lookup that returns a cached instance never sets the transient flag: level for those lookups, and 121 ns slower for `makeTransient()` (+10.4%), which then asks for the lifetime twice.
- A guard around each callback list in `fireResolvingCallbacks()`: about 50 ns, no larger than the difference on scenarios it cannot touch.

## Callable dispatch and parameter defaults

The base `BoundMethod` invokes callbacks directly and still checks method bindings on array calls. Subclasses keep their lazy default closure. Class strings such as `Job@handle` now resolve the target before selecting its contextual bindings. Both first-class and array callables use the same stack handling.

Compared `8d2546292` with the dispatch and default changes using the same harness in independently installed trees. PHP 8.5.13, CLI OPcache enabled, file update protection zero, JIT disabled, one CPU. Seven fresh process pairs alternated order. Times are the median and range of process medians from five 55 ms samples each. Heap is the peak added in bytes by one warm call.

| Scenario | Before (ns) | After (ns) | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| `call-closure-empty` | 144.6 (143.3–153.5) | 149.0 (146.8–157.1) | 96 | 96 |
| `call-closure` | 1365.8 (1349.5–1407.8) | 1112.0 (1096.4–1122.1) | 1,512 | 712 |
| `call-closure-new` | 1447.5 (1435.2–1522.8) | 1208.3 (1198.5–1224.8) | 2,272 | 1,472 |
| `call-array` | 1397.6 (1374.8–1578.1) | 1153.7 (1126.2–1373.9) | 992 | 192 |
| `call-array-three` | 2052.7 (2029.2–2187.6) | 1796.5 (1773.8–1991.9) | 1,576 | 776 |
| `call-string` | 2493.0 (2426.9–2532.7) | 2382.4 (2347.3–2494.2) | 2,144 | 1,344 |
| `call-bound` | 911.4 (907.0–948.4) | 689.9 (680.0–695.0) | 896 | 96 |
| `call-bound-string` | 1218.6 (1200.5–1231.9) | 1175.5 (1153.5–1196.1) | 1,464 | 664 |
| `call-first-class` | 3264.2 (3242.5–3316.1) | 2998.2 (2950.4–3111.7) | 2,184 | 1,384 |

With the trees swapped, the three-dependency string call took 2,459 → 2,400 ns and the bound string call 1,220 → 1,158 ns, both with overlapping ranges. A separate probe calling a `BoundMethod` subclass directly took 1,266 → 1,379 ns and 1,279 → 1,380 ns with trees swapped. The subclass still receives the default closure and now makes one more call to share invocation logic. A container overriding the binding lookup still uses direct dispatch and took 882 → 663 ns.

Five alternating pairs of whole requests showed overlapping ranges. The plain request took 65.70 → 64.65 µs and the chirps page 771.99 → 768.30 µs. Both call one zero-parameter Testbench cleanup closure. The page also builds a paginator with explicit arguments.

Reading a default can construct objects. Deferring it until needed avoids running constructors for overridden defaults and running them twice on first use. In a separate check, reading a cached scalar took 38 → 37 ns. Preparing a scalar parameter and reading its default for the first time took 955 → 1,077 ns. Each unused scalar default retained about 128 extra bytes until first use. Three remained after boot and the six HTTP scenarios.

## Callable dependencies

Append ordinary arguments directly and expand arrays only for variadic class bindings. Keep the final positional conversion because a binding can return services keyed by name. Only look up the declaring class for a type named `self` or `parent`. Prepare a missing-argument message only for parameters that can raise it.

Compared with `a44ac4490` using the settings and seven alternating pairs above. The rows after `call-first-class` are separate probes. The recipe rebuild includes `BoundMethod::flushState()` with class reflection already warm. The route probe calls `resolveMethodDependencies()` and the job uses `Dispatcher::dispatchNow()`.

| Scenario | Before (ns) | After (ns) | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| `call-closure-empty` | 148.5 (147.5–149.3) | 148.3 (146.3–153.1) | 96 | 96 |
| `call-closure` | 1115.7 (1098.6–1135.4) | 950.1 (938.8–1002.9) | 712 | 712 |
| `call-closure-new` | 1226.2 (1214.0–1288.2) | 1060.2 (1045.3–1096.1) | 1,472 | 1,472 |
| `call-array` | 1162.1 (1143.3–1176.4) | 1155.2 (1134.0–1163.9) | 192 | 192 |
| `call-array-three` | 1831.3 (1783.5–1866.6) | 1656.7 (1617.1–1760.3) | 776 | 344 |
| `call-string` | 2410.1 (2352.1–2525.0) | 2213.0 (2139.9–2260.4) | 1,344 | 912 |
| `call-bound` | 684.9 (675.8–700.2) | 696.8 (681.8–703.6) | 96 | 96 |
| `call-bound-string` | 1191.3 (1179.3–1200.9) | 1220.0 (1197.5–1240.9) | 664 | 664 |
| `call-first-class` | 3034.8 (2995.3–3098.5) | 2267.6 (2223.5–2284.0) | 1,384 | 1,056 |
| Scheduled closure form, no parameters | 1332.5 (1313.2–1340.3) | 1102.8 (1090.2–1194.4) | 304 | 304 |
| Scheduled closure form, one named argument | 1402.4 (1355.7–1433.8) | 1448.7 (1435.2–1468.5) | 520 | 1,136 |
| Rebuild recipes for three services and call | 6630.3 (6555.6–6748.5) | 5255.7 (5187.7–5394.3) | 936 | 552 |
| First-class callable with `#[Give]` | 2674.3 (2644.7–2726.1) | 2664.1 (2602.6–2981.8) | 1,312 | 1,464 |
| Method with three keyed variadic services | 3378.1 (3338.4–3543.5) | 3275.2 (3256.0–3354.9) | 1,792 | 1,072 |
| Resolve three route dependencies | 3181.4 (3156.4–3262.9) | 3019.7 (3008.3–3043.1) | 1,064 | 1,064 |
| Dispatch a job with three dependencies | 3127.2 (3030.9–3181.7) | 3034.8 (2943.3–3129.3) | 3,024 | 2,592 |

The scheduler passes `[$closure, '__invoke']`. The old lookup saw no parameters, so a single supplied value reached the callback by position alone. Reading the actual signature costs about 40–46 ns more in that case and fixes missing injections and out-of-order named arguments. With the trees swapped, this case took 1,413 → 1,453 ns, route dependencies 3,171 → 2,984 ns and job dispatch 3,195 → 2,958 ns. The ranges for bound calls overlapped in both comparisons.

Five alternating pairs of whole requests showed overlapping ranges. The plain request took 65.05 → 65.09 µs and the chirps page 767.16 → 768.04 µs.

## Binding discovery and controller reuse

A route asks the container whether it can reuse the controller it actually received. A shared hit checks the container revision. Other controllers stay in coroutine context for middleware and dispatch. In a separate comparison, checking the shared instance lookup on every hit took 291 ns against 114 ns for the revision.

Compared with `5ee30724a` using seven alternating process pairs and the settings above. These probes time `Route::getController()` on an existing route or include creating a new route and setting its container. A class binding maps a contract to a concrete class. The custom container overrides `isBuildable()`. First resolutions include `flush()` and the constructor probe clears the build recipes before building a class with one dependency.

| Probe | Before (ns) | After (ns) | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| Shared controller | 242.5 (241.1–249.1) | 113.8 (111.0–119.2) | 0 | 0 |
| Scoped controller | 562.0 (557.2–573.7) | 242.6 (238.7–244.0) | 848 | 80 |
| Bound controller | 563.4 (549.0–569.2) | 242.0 (238.4–242.8) | 848 | 80 |
| Explicit singleton controller | 243.6 (241.8–246.0) | 111.5 (110.3–115.9) | 0 | 0 |
| New route, shared controller | 5094.0 (4979.8–5133.6) | 3909.6 (3823.0–3944.9) | 1,736 | 1,704 |
| New route, bound controller | 7127.8 (6923.8–7331.3) | 6460.0 (6411.5–6584.8) | 2,456 | 1,680 |
| First attribute singleton | 10947.8 (10747.1–11257.4) | 11761.5 (11487.3–12558.0) | 128 | 128 |
| First auto-singleton | 5209.4 (5078.2–5415.6) | 5348.3 (5247.8–5497.6) | 128 | 128 |
| Register and resolve a class binding | 7294.1 (7038.5–7394.7) | 7403.3 (7296.2–7681.8) | 40 | 40 |
| Warm class binding | 1567.1 (1548.9–1662.3) | 1673.6 (1616.5–1737.6) | 40 | 40 |
| Warm class binding, custom container | 3901.6 (3873.6–3967.2) | 4045.6 (3989.6–4147.4) | 40 | 40 |
| Rebuild a constructor recipe and build | 2884.1 (2836.9–2924.2) | 2823.0 (2752.2–2917.7) | 272 | 272 |
| Repeated missing name | 5159.6 (5104.1–5300.4) | 6254.7 (6124.6–6525.8) | 5,896 | 6,432 |
| First missing name | 9281.7 (9022.5–9738.0) | 6843.0 (6700.0–7115.1) | 5,896 | 6,432 |

First resolution of a singleton selected by `#[Bind]` costs about 0.8 µs more. Discovery now handles overlapping checks and honors the binding's lifetime from the first call. With the trees swapped, a warm class binding took 1,596 → 1,637 ns and the custom container took 3,978 → 4,102 ns, both with overlapping ranges.

Each distinct missing name previously left a build recipe and an attribute lookup entry in the worker. Neither survives now. Checking the same missing name again costs about 1.1 µs more, but the first failure is faster. Both comparisons held with the trees swapped.

Five alternating pairs of whole requests had overlapping ranges. The plain request took 66.15 → 65.75 µs and the chirps page 772.16 → 775.97 µs.

### Middleware on the current controller

Compared with `3a223f93c` on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache enabled and JIT off. Both trees used the same HTTP fixture with the 6.3.1 header signature. Each process took five 55 ms samples. Times are medians and ranges in µs across seven alternating pairs of processes, five for the standard HTTP controls.

The dispatch probe uses a fresh coroutine per request. The HTTP probe runs the plain JSON response through a controller with one middleware registered in its constructor. The named middleware calls the next handler. The closure does the same and is bound to the controller. The earlier code reused the first controller's middleware on subsequent requests, even when it belonged to a different instance.

| Operation | Before | After |
| --- | ---: | ---: |
| Dispatch, shared | 17.26 (16.86–17.54) | 17.73 (17.43–18.46) |
| Dispatch, scoped | 28.04 (27.25–28.27) | 31.88 (30.82–32.05) |
| Dispatch, bound | 25.05 (24.76–26.04) | 29.41 (28.85–30.30) |
| HTTP, shared | 68.69 (67.74–70.98) | 71.80 (68.71–75.33) |
| HTTP, scoped | 81.41 (79.40–84.21) | 92.14 (88.51–93.53) |
| HTTP, bound | 78.68 (77.80–84.69) | 87.67 (85.79–90.14) |
| HTTP, bound with closure | 78.36 (76.60–79.99) | 105.19 (103.31–106.74) |
| `request-plain` | 64.89 (64.31–65.67) | 66.12 (64.89–66.48) |
| `request-chirps-page` | 747.46 (744.22–757.67) | 751.53 (740.32–755.77) |
| `request-chirp` | 384.14 (379.55–387.79) | 386.73 (379.80–395.69) |

Resolving all instance middleware from scratch took 55.50 µs per scoped dispatch and 53.02 µs per bound dispatch. Reusing the controller's attributes and checking the current list before reusing resolved names kept peak heap level for both dispatches. A closure tied to a local controller needs its own pipeline and added 4,056 peak bytes per HTTP request. Sharing the attribute traversal and expanding middleware groups directly brought this case down from 118.93 to 105.19 µs.

With the worktrees swapped, HTTP requests took 68.72 → 70.27 µs for shared controllers, 81.44 → 91.10 µs for scoped controllers, 79.45 → 88.04 µs for bound controllers and 77.97 → 106.31 µs for bound controllers with a closure. The shared-controller ranges overlapped in both comparisons.

## Constructor dependencies and attribute callbacks

A build recipe records whether all constructor parameters have class types and none are variadic or carry attributes. With no overrides, the container resolves those parameters through `resolveClass()` in one loop. Primitive parameters skip the contextual lookup when there are no registrations and the container inherits the standard lookup. Attribute resolvers run directly. Each hook and registered listener still gets a fresh attribute, but checking for an absent `after()` method no longer constructs one.

Compared with `584bca033` using seven alternating process pairs and the settings above. The last seven rows are separate probes. The queue rows resolve `CallQueuedHandler` in Testbench by its own class and by the name stored in a job payload. Rebuilding the recipe includes clearing the container's static recipes with reflection already warm.

| Scenario | Before (ns) | After (ns) | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| `make-bound-class` | 1562.6 (1546.6–1765.0) | 1585.9 (1563.8–1737.3) | 40 | 40 |
| `make-bound-three` | 1996.1 (1983.3–2036.2) | 1854.0 (1833.2–2141.3) | 312 | 312 |
| `make-bound-three-miss` | 2708.9 (2659.0–3094.8) | 2510.4 (2466.8–2527.4) | 312 | 312 |
| `make-bound-three-hit` | 3467.8 (3418.3–3830.8) | 3276.7 (3258.0–3319.9) | 352 | 352 |
| `make-bound-default` | 1672.2 (1640.6–1714.9) | 1638.8 (1618.3–1950.5) | 272 | 272 |
| `make-bound-default-miss` | 2058.5 (2015.8–2271.3) | 2067.6 (1992.9–2103.6) | 280 | 280 |
| `make-bound-default-hit` | 2081.2 (2070.0–2371.1) | 2136.5 (2061.5–2294.6) | 280 | 280 |
| `build-attributes` | 1882.6 (1872.9–2115.2) | 1561.3 (1543.6–1780.1) | 480 | 272 |
| `build-attributes-listener` | 2320.0 (2267.9–2550.8) | 1870.7 (1843.2–2166.1) | 480 | 272 |
| Queue handler, direct | 1977.2 (1938.0–2151.4) | 1839.9 (1814.8–2022.3) | 312 | 312 |
| Queue handler, payload name | 2806.8 (2753.0–2834.9) | 2622.3 (2550.5–2954.4) | 312 | 312 |
| Three primitive defaults | 1068.5 (1044.2–1205.5) | 959.3 (939.7–1065.4) | 312 | 312 |
| Three supplied services | 1624.5 (1606.7–1704.9) | 1641.9 (1604.9–1801.5) | 312 | 312 |
| Direct build, three services | 1072.4 (1055.0–1182.8) | 960.2 (936.2–1161.7) | 312 | 312 |
| Three services, custom `resolveClass()` | 2151.1 (2126.9–2203.2) | 2073.8 (2022.6–2135.2) | 312 | 312 |
| Rebuild recipe and build, three services | 5023.7 (4938.9–5564.4) | 5044.8 (4974.4–5224.8) | 312 | 312 |

With the trees swapped, the three-service build took 1,987 → 1,860 ns. Queue handler resolution took 1,958 → 1,811 ns directly and 2,736 → 2,604 ns by payload name. Three primitive defaults took 1,071 → 954 ns. The single-default results with contextual bindings overlapped in both comparisons.

Five alternating pairs of whole requests had overlapping ranges. The plain request took 65.17 → 64.76 µs and the chirps page 780.15 → 774.72 µs. The page supplies all five arguments to its paginator. Neither warm request exercises the class-only loop.

## Contextual bindings and alias lookup

The container indexes the canonical names of services with contextual bindings. Other services skip the coroutine lookup. For a matching name the standard lookup reads the active consumer once, checks the name and then follows aliases in breadth-first order. A custom lookup still runs for each name. The index holds no service instances or request data.

Compared with `a280389d6` using seven alternating process pairs. The first five rows use the container harness. Separate probes cover individual checks, a custom container, registration changes and Testbench callers. The registration probes build a consumer with one dependency and three aliases for it. The job and queue handler probes register a contextual dispatcher for another consumer. The optional argument is an unbound service on a form request’s `rules()` method.

| Scenario | Before (ns) | After (ns) | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| `make-bound-three` | 1875.8 (1838.3–1917.3) | 1864.1 (1850.1–1979.2) | 312 | 312 |
| `make-bound-three-alias-miss` | 3448.1 (3386.8–3531.8) | 2544.1 (2493.2–2601.6) | 312 | 312 |
| `make-bound-three-alias-hit` | 4281.9 (4221.3–4298.5) | 3503.2 (3439.9–3736.0) | 352 | 352 |
| `make-bound-default-unrelated` | 2070.0 (2034.9–2128.7) | 1766.8 (1731.8–1806.3) | 280 | 272 |
| `make-scoped-with-contextual` | 633.5 (620.9–639.6) | 401.7 (399.6–419.5) | 88 | 0 |
| `bound()` miss | 90.7 (89.4–94.6) | 82.1 (79.1–90.6) | 0 | 0 |
| `isShared()` on a plain class | 265.1 (263.7–268.2) | 190.2 (189.6–190.9) | 0 | 0 |
| `isScoped()` on a plain class | 245.4 (241.7–248.2) | 167.5 (165.0–180.2) | 0 | 0 |
| `getAlias()`, one hop | 83.8 (82.4–84.5) | 71.0 (70.6–76.5) | 0 | 0 |
| `getAlias()`, three hops | 154.2 (151.2–156.1) | 119.5 (116.1–122.5) | 0 | 0 |
| `callMethodBinding()` | 89.3 (88.2–91.9) | 80.6 (79.2–81.6) | 0 | 0 |
| Three aliases, custom container | 5027.9 (4893.5–5155.4) | 4875.4 (4784.5–5080.6) | 272 | 272 |
| Register an alias again and build, 61 consumers | 7645.9 (7545.0–8382.8) | 8606.0 (8447.7–8799.8) | 752 | 376 |
| First build after `forgetInstance()` | 5579.7 (5413.8–5636.3) | 4453.1 (4353.3–4895.5) | 56 | 56 |
| Optional argument, no contextual bindings | 1646.4 (1611.7–1669.0) | 1652.5 (1636.8–1717.3) | 696 | 696 |
| Optional argument, unrelated binding | 1650.5 (1605.1–1678.7) | 1729.4 (1703.6–1756.8) | 696 | 696 |
| Optional argument, same service for another consumer | 1648.5 (1628.3–1680.8) | 1992.5 (1917.3–2054.7) | 696 | 696 |
| Job method, dispatcher argument | 2631.5 (2527.2–2751.5) | 2179.8 (2133.9–2189.3) | 536 | 504 |
| Queue handler, direct | 2978.4 (2871.6–3003.8) | 2544.7 (2466.4–2626.7) | 312 | 312 |
| Queue handler, payload name | 3760.5 (3610.6–3883.6) | 3391.9 (3266.8–3653.9) | 312 | 312 |

With the trees swapped, the three-alias miss took 3,474 → 2,550 ns and the hit took 4,250 → 3,503 ns. The scoped lookup with an unrelated binding took 637 → 405 ns. The five shared-instance checks and the before-resolving check stayed within 4% of their previous medians.

Rebuilding the index after a registration change cost an extra 0.8–1.0 µs with 61 consumers. A second table of binding values used about 26 KB more peak heap when rebuilding on a cloned container, compared with 2.6 KB for the names alone.

An optional class argument now checks for a contextual binding before taking its default. This added about 0.34 µs when another consumer had a binding for that same service. All timed calls returned the same results on both sides. Cases where the old lookup missed an explicit replacement are covered by regression tests.

Five alternating pairs of whole requests had overlapping ranges. The plain request took 64.90 → 65.62 µs and the chirps page 788.59 → 779.86 µs. Neither warm request has contextual bindings.

## Checking for a resolved scoped service

`resolvedScoped()` reads the context key that resolving the service already cached instead of building the key again. A check for a service resolved earlier in the worker took 200 → 145 ns across three alternating runs. The check never writes the cache.

## Scoped dependencies of worker services

The baseline used the same container logic as `f7534a20cf` on PHP 8.5.14 with CLI OPcache on and JIT off. Each value is the median of five alternating process pairs, seven 120 ms samples per process. The first two rows time `forgetInstance()` and `make()` together on a registered closure with class metadata already warm.

| Scenario | Before (ns) | After (ns) |
| --- | ---: | ---: |
| Rebuild singleton | 1875 (1847–1890) | 1953 (1920–1979) |
| Rebuild scoped service | 1654 (1628–1690) | 1647 (1623–1666) |
| `make-singleton` | 29 (29–29) | 30 (30–30) |
| `make-scoped` | 285 (279–286) | 276 (273–276) |
| `make-scoped-with-contextual` | 323 (321–323) | 331 (328–332) |
| `make-before-resolving` | 277 (275–277) | 295 (292–297) |
| `make-bound` | 648 (644–665) | 662 (653–676) |
| `make-bound-three` | 1473 (1472–1506) | 1485 (1479–1551) |
| `make-transient` | 987 (973–1003) | 967 (956–984) |
| `make-with-dependency` | 952 (942–959) | 977 (974–990) |
| `build-attributes` | 1221 (1196–1232) | 1280 (1271–1296) |
| `build-attributes-listener` | 1483 (1475–1490) | 1544 (1528–1556) |

The lifetime check alone took a warm scoped lookup from 282 to 305 ns, or 321 to 356 ns with an unrelated contextual binding. Skipping empty callback dispatch and singleton lookups for known scoped services recovered most of that cost. The global before-resolving callback case still takes the dispatch path. It resolves a singleton and never reads the scoped slot.

The shared build marker added 56 bytes of peak heap when rebuilding a singleton. Peak heap was unchanged on the warm paths. A worker-wide counter added bookkeeping and left scoped reads about 7 ns slower than the baseline. Deciding whether to check attributes before every parameter loop added work to builds without attributes and gave no consistent gain over restoring the marker only on builds that set it.
