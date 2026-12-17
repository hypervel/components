# Hypervel performance optimizations

This plan records how we looked for repeated work in Hypervel 0.4, which changes paid off and why we rejected others. The main question was how often each decision had to be made. A worker can prepare a controller signature once. A request still has to resolve the controller, and a model still owns its current attributes.

On the one-core Chirper workload, batches 3–8 raised throughput by 7.2% and 7.4% in opposite run orders with the standard Eloquent controller and JIT off. The 26.9% result also used two optional changes, `asArray()` and tracing JIT. The [full comparison](#chirper-comparison-for-batches-38) separates their effects and shows the memory and latency costs. Each measurement has its own baseline. Adding gains from different comparisons would count some of the same work twice.

## Finding a decision

| Question | Where to look |
| --- | --- |
| How did we isolate a cost and decide whether to keep a change? | [Method](#how-we-evaluated-changes), [measurement pitfalls](#what-changed-the-measurements), [rejected alternatives](#alternatives-that-did-not-earn-their-cost) |
| Which work belongs in a query, a connection or a model? | [A. Query builder](#a-query-builder-and-grammar), [B. Relations and collections](#b-eloquent-relations-and-collections), [E. Database waits](#e-fewer-database-waits), [F. Connections](#f-database-connections), [H. Models](#h-models) |
| What can a worker prepare or reuse? | [C. Helpers](#c-support-helpers), [D. Queue and bus](#d-queue-and-bus), [G. Container, routing and events](#g-container-pipeline-routing-and-events), [K. Closures](#k-other) |
| Where does the time go in a request? | [I. HTTP bridge](#i-http-bridge), [J. Blade](#j-views-and-blade), [L. Runtime and pools](#l-runtime-and-pool-behavior), [other changes](#other-small-changes) |
| How do runtime settings, contention and external I/O affect the result? | [L3. JIT and preloading](#l3-jit-and-php-runtime-settings), [L15. Profiling](#l15-request-callback-attribution), [L17. Streaming](#l17-streaming-reads-and-idle-database-sessions), [L18. Guzzle](#l18-guzzle-request-preparation), [L19. Promises](#l19-pending-promise-chains-and-cancellation) |

The original item IDs group related investigations. For example, the model write tests in H also cover C6 and L5. Paths such as `Eloquent/results.md` refer to suites under [tests/Benchmarks](../../tests/Benchmarks). Other source paths start at the components repository root.

## How we evaluated changes

### Start with a workload

1. Profile a real operation from entry to cleanup. For Chirper, we collected 60 seconds of Excimer CPU samples from a server worker under load. We looked at callers and inclusive costs, then varied the available pool slots to check whether a wakeup was being charged for work done by another coroutine. [L15](#l15-request-callback-attribution) shows why that control mattered.
2. Look for work to remove before making an individual call faster. Count queries, repeated traversals, conversions, temporary objects and copies. Compare a different design with the simplest change to the existing path. A single joined read, for example, can remove a database wait without borrowing a second connection. [E3](#e3-joined-eager-loads-and-pagination-totals) explains when it costs more.
3. Separate decisions that are stable for a worker or a class from values owned by a request, operation or instance. For any retained state, identify what bounds the keys, what invalidates it and how it behaves across yields, copied contexts and test resets. Measure retained memory as well as the peak during the operation.
4. Check the contract against actual callers, wrappers, subclasses and overrides. Compare public behavior, signatures and named arguments with Laravel. For the Guzzle forks, third-party packages also depend on the protected hooks. Check failures, early exits and cleanup. Fix correctness issues separately so a faster result cannot come from silently skipping required work.
5. Prefer one implementation. Before keeping a second path, compare both on identical inputs and keep shared behavior in one place. Test eligibility per method or name when rejecting an entire subclass would be needlessly expensive. Measure the cost for callers who cannot use the shortcut.

A small repeatable saving can justify a simple deletion even when it disappears in a whole request. Require stronger evidence for extra state, a second implementation or a change to an extension point. We compared the best compatible alternative, the cost to applications and the maintenance burden of keeping both paths correct. An override still has to run when callers depend on it. Silently bypassing a hook can make a benchmark faster by changing the result. The [performance guide](../ai/performance.md) covers the general approach.

### Compare equivalent work

- Start with a benchmark of the unchanged implementation. Use the immediate predecessor as the baseline for an individual change. Run the same harness in two independently installed worktrees on an idle machine, with matching dependencies, PHP settings, services and data. Check the modified tree against the intended diff and confirm that both sides produce equivalent results. Exercise affected callers and run the relevant tests before timing.
- Use [MicroBenchmark](../../tests/Benchmarks/MicroBenchmark.php) for time per operation and extra peak heap. Include a typical hit, a miss or first use, a case that requires the general path and one or two callers of a widely shared helper. Check retained memory after many operations in the same worker. The [date benchmarks](../../tests/Benchmarks/Dates/README.md) and [database comparison guide](../../tests/Benchmarks/Database/README.md) give examples.
- For [in-process HTTP](../../tests/Benchmarks/Http/README.md), enter through `Server::onRequest()` in a fresh coroutine and join it before the next request. Use `request-chirps-page` and `request-chirp` for database work, `request-plain` and an affected browser, JSON POST or CORS request for middleware, and a plain request and page for shared code. Choose a different caller when those miss the changed path. Measure Blade compilation separately from warm rendering and check that OPcache actually cached the compiled file.
- The usual comparison used `php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable`. The default was five alternating runs per side for both microbenchmarks and in-process HTTP. For close microbenchmarks, including differences under 5% or overlapping ranges, use seven or the suite's stricter protocol. Swap worktrees when location could explain the result. Record the ranges and any regression on less common inputs.
- When tracing could reverse a result, for example after replacing a native call with a PHP loop, repeat the affected microbenchmarks for three alternating runs per side with `opcache.jit=tracing` and `opcache.jit_buffer_size=64M`, keeping file protection at zero. Investigate slowdowns beyond the 4.5% variation seen with identical code. This check was unnecessary for simple call or allocation removal. Unless a comparison says otherwise, the reported microbenchmarks used JIT off.

### Check live requests

The Chirper workload exercised sockets, gzip, real database waits and contention. Forty clients ran a closed loop on one CPU core. The data set held 200 chirps and 10 authors. Of the requests, 80% fetched the newest 50 chirps with authors using `Chirp::with('author')->orderByDesc('id')->paginate(50)`. The rest fetched one chirp with its author using `Chirp::with('author')->find($id)`. The response checks required gzip and `Vary: Accept-Encoding`.

The Hypervel 0.4 application used one Swoole worker in `SWOOLE_BASE` mode. For unreleased changes we built each comparison image from the same application with the corresponding component sources installed as individual Composer path packages at `0.4.x-dev`, with symlinks off. Keeping `hypervel/framework ^0.4` avoided installing development dependencies or registering providers that a normal application would never load.

The k6 runner used Docker and cgroup v2 with CPU pinning. The host layout needed four cores even though the application had one. Each trial used a 15-second warmup, 60 seconds at capacity and 60 seconds at a fixed 50 requests/s. We compared three trials per build, recording throughput, application CPU per request and fixed-rate p95 latency. MySQL 8.4 was the standard database. For driver-specific changes in E and F, the comparison protocol called for a second run on PostgreSQL with the same seed and workload.

The threshold for testing a single change on Chirper was a predicted effect above 4% of request time. Trials of one revision varied by up to 3.5%. For the combined batches 3–8 comparison, we ran both orders. A regression in the combined result would have called for testing individual batches. Where ranges overlapped, we reported the uncertainty. A local speedup alone gives no estimate of an application's throughput.

## Revision history

[PR #859](https://github.com/hypervel/components/pull/859) covers the initial framework changes. [PR #861](https://github.com/hypervel/components/pull/861) covers the query sweep, model and container work and request costs. [PR #862](https://github.com/hypervel/components/pull/862) was developed in parallel. [PR #865](https://github.com/hypervel/components/pull/865) covers Eloquent, database writes, ClickHouse, container resolution, routing, pagination and translation. The linked PRs and benchmark suites give the scenario details and costs for the general paths.

The branch name `performance-optimizations-2` was used for both #861 and #865. Use the revision IDs above each table to distinguish the comparisons. See [the integration of #862](#what-pr-862-added-on-top-of-861) for the parts that overlapped. The combined comparison ends at batch 8. Batch 9 covered streaming and coroutine queue cleanup. The HTTP client and promise changes are in [Guzzle #12](https://github.com/hypervel/guzzle/pull/12) and [Guzzle Promises #6](https://github.com/hypervel/guzzle-promises/pull/6).

## What changed the measurements

- Standalone benchmarks release the application exception handler at teardown so failed runs return a nonzero status. `MicroBenchmark::runInCoroutine()` propagates failures to the caller for cleanup outside timed iterations.
- The benchmark used the 0.4 skeleton, `hypervel/framework ^0.4` at dev stability, `artisan serve`, the required PHP extensions and `swoole.use_shortname=Off`. The controller set `Vary` with `header()`.
- On one CPU core, one Swoole worker in base mode delivered 652 requests/s against 579 in process mode. Two base workers lost about 9%. That determined the workload configuration. It says little about the best worker count on a larger machine.
- Alternating a plain request (65 µs) with a single-chirp read (213 µs) cost 344 µs per pair, close to running the read inside a request (343 µs). That is 24% above their isolated sum. The cause was unresolved. Whole-request checks catch costs missed by isolated loops.
- Profiles initially attributed 3.3% of worker CPU to `Channel::push`. With enough pool slots to remove waiters, that share fell to zero and PDO rose from 11% to 14%. The releasing coroutine woke a waiter that issued its query before yielding. Tuning the release call would have targeted the wrong cost.
- Identical code in two comparison trees sometimes differed by 2–4.5%. Swapping trees exposed location effects. Function JIT produced shifts around 10% on a cursor test even for negligible code changes. JIT off and tracing were stable there.

### Chirps comparison for `performance-optimizations-2`

Compared `5f9042dc2` with `e4964d09f` using the same dependencies, PHP 8.5.13, Swoole 6.3.1, one worker, MySQL 8.4 and JIT off. Each row gives medians of three valid trials. Capacity used 40 clients. Latency used 50 requests per second.

| Run order | Revision | Requests/s (range) | App CPU ms/request | Fixed-rate p95 ms |
| --- | --- | ---: | ---: | ---: |
| First | 0.4 | 1,015.1 (967.4–1,037.1) | 0.984 | 4.32 |
| Second | Branch | 1,022.5 (1,017.4–1,024.4) | 0.978 | 4.31 |
| First in reverse order | Branch | 1,024.4 (1,023.2–1,040.9) | 0.976 | 4.12 |
| Second in reverse order | 0.4 | 1,009.9 (1,007.2–1,028.5) | 0.990 | 3.83 |

Throughput and CPU medians favored the branch in both orders. Both ranges overlapped in each comparison and the latency difference changed direction. The workload did not establish an end-to-end speedup.

### Chirps comparison for `performance-optimizations-3`

Compared `f8b8cc750` with `cc99f105e` using the same dependencies, PHP 8.5.13, Swoole 6.3.1, one worker, MySQL 8.4 and JIT off. Each row gives medians of three valid trials. Capacity used 40 clients. Latency used 50 requests per second.

| Run order | Revision | Requests/s (range) | App CPU ms/request | Fixed-rate p95 ms (range) |
| --- | --- | ---: | ---: | ---: |
| First | 0.4 | 1,015.4 (1,008.5–1,024.4) | 0.984 | 4.38 (4.24–4.41) |
| Second | Branch | 1,076.8 (1,076.1–1,079.9) | 0.928 | 4.15 (4.07–4.25) |
| First in reverse order | Branch | 1,088.5 (1,079.3–1,091.1) | 0.918 | 4.12 (4.11–4.13) |
| Second in reverse order | 0.4 | 1,022.8 (1,015.4–1,032.6) | 0.977 | 4.33 (4.30–4.37) |

Throughput rose 6.0% and 6.4% while application CPU time per request fell 5.7% and 6.0%. The ranges for both measures stayed separate in both orders. Fixed-rate p95 fell about 5% in both orders, with slight overlap in the first comparison.

The next batch’s 60-second CPU profile at `cc99f105e` again showed work attributed to pool wakeups. With 48 slots instead of 10 for 40 clients, `Channel::push` fell from 4.4% to zero and statement execution rose from 11.7% to 15.8% (self time). Connection resolution took 4.1% inclusive with the normal pool, SELECT compilation 3.2% and listener checks 0.9%. The wider pool isolated the cost of waking waiters. It gives no sizing recommendation.

### Chirper comparison for batches 3–8

Compared `0.4` at `8bdb22602` with the full stack at `29e968196`. Both ran the same standard Eloquent controller with JIT off. The images used the same PHP 8.5.13 and Swoole 6.3.1 binaries, one worker, MySQL 8.4 and matching dependencies. Each row shows medians and ranges from three valid trials. Capacity used 40 clients. Latency used 50 requests per second.

| Run order | Revision | Requests/s at capacity | App CPU ms/request | Fixed-rate p95 ms |
| --- | --- | ---: | ---: | ---: |
| First | 0.4 | 1,031.4 (1,023.1–1,037.0) | 0.969 (0.964–0.977) | 4.28 (3.94–4.39) |
| Second | Stack | 1,105.8 (1,103.5–1,106.0) | 0.904 (0.903–0.905) | 4.12 (4.02–4.25) |
| First in reverse order | Stack | 1,102.0 (1,101.8–1,102.1) | 0.907 (0.907–0.907) | 4.12 (3.60–4.14) |
| Second in reverse order | 0.4 | 1,026.1 (1,016.4–1,026.2) | 0.974 (0.974–0.983) | 4.43 (4.33–4.43) |

Throughput rose 7.2% and 7.4% in the two orders. Application CPU time per request fell 6.7% and 6.9%. Fixed-rate p95 fell 3.7% and 7.0%, with overlapping ranges on the first run. Peak memory at capacity stayed within the observed variation.

#### Optional array reads and tracing compared with stock 0.4

CLI OPcache was enabled in every image. The temporary array controller added `asArray()` before `paginate()` and `find()`. The tracing images used a 64 MiB JIT buffer. The first two rows reuse the first comparison above. All rows after stock `0.4` use the full stack. Each row gives medians from three valid trials.

| Controller | JIT | Requests/s at capacity (range) | CPU ms/request | Fixed-rate p95 ms (range) | Peak MiB at capacity |
| --- | --- | ---: | ---: | ---: | ---: |
| Stock `0.4` | Off | 1,031.4 (1,023.1–1,037.0) | 0.969 | 4.28 (3.94–4.39) | 76.3 |
| Standard | Off | 1,105.8 (1,103.5–1,106.0) | 0.904 | 4.12 (4.02–4.25) | 76.4 |
| Array | Off | 1,212.0 (1,200.7–1,225.1) | 0.825 | 3.92 (3.85–3.95) | 76.1 |
| Standard | Tracing | 1,200.0 (1,197.8–1,207.0) | 0.832 | 3.83 (3.44–3.89) | 97.8 |
| Array | Tracing | 1,309.0 (1,299.9–1,310.3) | 0.763 | 3.72 (3.67–3.78) | 97.7 |

Compared with stock `0.4` with JIT off, throughput rose 7.2% with the framework changes alone, 17.5% with array reads, 16.4% with tracing and 26.9% with both options. With both options, CPU time per request fell 21.3%.

On the full stack, array reads increased throughput by 9.6% with JIT off and 9.1% with tracing. With tracing, the latency ranges overlapped. Tracing increased throughput by 8.5% on the standard controller and 8.0% on the array controller, using about 21 MiB more at capacity.

One initial array run failed before seeding because the MySQL health check could pass on the temporary local socket before TCP was ready. We discarded that entire run and waited for a successful TCP query before restarting the runner for each of the three extra configurations. All 21 reported trials passed response checks, including fresh database reads, without request failures or dropped iterations.

### L3. JIT and PHP runtime settings

In-process HTTP, three alternating runs per mode, µs per request.

| Scenario | JIT off | `function` | `tracing` |
|---|---:|---:|---:|
| `request-plain` | 65.7 | 60.9 | 43.0 |
| `request-browser` | 72.1 | 67.1 | 48.2 |
| `request-json-post` | 76.7 | 71.4 | 50.9 |
| `request-cors` | 68.1 | 64.4 | 45.0 |
| `request-chirps-page` | 807.1 | 841.5 | 806.2 |
| `request-chirp` | 405.0 | 449.0 | 368.7 |

Live chirps workload, three trials per mode.

| Metric | `function` | JIT off | `tracing` |
|---|---:|---:|---:|
| Requests per second at capacity | 839.4 (823.0–839.7) | 919.2 (913.9–923.2) | 992.2 (984.3–1,000.0) |
| CPU per request at capacity | 1.191 ms | 1.087 ms | 1.007 ms |
| p95 at 50 requests per second | 4.96 ms | 4.65 ms | 4.28 ms |

The entry switched from function mode to JIT off to isolate framework changes. Earlier live comparisons used function mode on both sides. The tracing result is specific to the benchmark.

The PHP crash in the 0.3 entry occurred when a class inherited a method to satisfy a new interface and OPcache kept the method copy private. A shared trace could point into another worker’s memory. A two-worker inspection of the 0.4 workload found no such pointer, with 200 clean starts across seven CPU models. Application classes can differ. Tracing stayed a benchmark setting. We left it out of production recommendations and Doctor checks pending a PHP fix and validation with real application classes.

#### Final benchmark entry, tracing only

The two-worker check served 79,923 requests across warmup and capacity with no failures or dropped iterations. The manager and both workers reported 889 traces, including 649 roots. Each had zero private method copies marked immutable and zero root traces pointing outside shared memory. This check covers the benchmark application on PHP 8.5.13 and Swoole 6.3.1. It does not establish safety for arbitrary applications.

With the same final framework build, one worker and no recycling, only the server command changed. The benchmark ran three trials per setting. All passed the response and live database checks.

| Metric | JIT off | Tracing, 64 MiB buffer |
|---|---:|---:|
| Requests per second at capacity | 1,086.9 (1,072.0–1,095.8) | 1,181.2 (1,177.3–1,188.0) |
| Application CPU ms per request at capacity | 0.919 (0.912–0.932) | 0.846 (0.841–0.849) |
| p95 ms at 50 requests per second | 4.13 (3.54–4.19) | 3.86 (3.46–3.92) |
| Peak application memory at capacity, MiB | 76.5 (76.5–76.9) | 97.9 (97.7–98.2) |

Throughput rose 8.7% and CPU time per request fell 8.0%. Peak application memory at capacity rose by 21.3 MiB. The latency ranges overlapped. Report the setting separately from framework changes.

#### Runtime settings and preloading

In the final live `asArray()` workload, the worker used 0.872 MiB of a 64 MiB JIT buffer and 0.876 MiB of a 128 MiB buffer. After warmup, 60 seconds of load added only 16 and 124 bytes respectively. OPcache had about 81 MiB free, 1,923 of 16,229 keys in use and no restarts. These were capacity checks with a temporary diagnostic route and one run per buffer size. Keep 64 MiB.

The [deployment guide](../../src/docs/deployment.md) recommends CLI OPcache in production. Doctor fails the production check if CLI OPcache is unavailable or disabled. It warns when settings differ from `opcache.validate_timestamps=0`, `opcache.file_update_protection=0` or `zend.assertions=-1`. These checks are independent of tracing.

In seven alternating pairs of in-process HTTP runs on PHP 8.5.13, huge code pages took the 4:1 chirps mix from 630 to 628 µs per request. Alternating plain requests with pages or details still cost about 3% or 5% more than isolated runs. The cause remains open. Doubling the interned strings buffer to 16 MiB stored the same 52,315 strings. With tracing, 8 and 128 MiB JIT buffers overlapped 64 MiB. Compiling sooner slowed the mix from 572 to 604 µs. Compiling later gave no clear gain.

With four Swoole workers, the first worker added 207 scripts to shared OPcache. Other workers still loaded their own classes. Loading 211 types before the fork cut the time to serve four simultaneous first page requests after readiness from 104 to 9 ms. Launch through the last response took 395 ms either way. Total settled proportional memory was 101.4 → 101.5 MiB, or 104.1 MiB with PHP preloading.

With JIT off, preloading a list tailored to the application took the warm in-process mix from 645 to 605 µs. Live MySQL capacity rose from 1,083 (1,073–1,088) to 1,130 (1,129–1,132) requests/s. CPU fell from 0.922 to 0.884 ms/request and p95 at 50 requests/s was 4.10 → 4.14 ms.

The live list preloaded 897 classes. It needed extra parent classes for anonymous subclasses and exclusions for mutually dependent Carbon and cache types. A shorter list of 14 entry classes gave overlapping in-process ranges. Preloading original classes can prevent AOP proxy generation or class map overrides. A global preload file also runs for short CLI commands and must exist before PHP starts. Leave preloading to individual deployments that can test their own class list and isolate it to the server command.

## Alternatives that did not earn their cost

- Freezing the container would add a second mode because boot, tests and self-created containers all need the mutators. Item G1 gets the same lookup cost with one code path.
- The lookup to cache `Pipeline`’s handler-method check cost about as much as `method_exists()` itself.
- Caching service copies at each caller would duplicate the container’s one-lookup map and add invalidation.
- Caching `supportsSkipLocked` on the physical session would save only a PDO attribute read for skip-locked queries. The read requires no round trip.
- Static counts of open scopes to skip the context reads in `eventsDisabled()`, `isIgnoringTimestamps()` and `shouldDeferEvent()`. These flags are plain values, so a child coroutine that copies context keeps them after the parent's scope has ended and its count is back at zero. The child would then fire events that are disabled. `SerializationPass::$running` is sound only because a pass is not copied into children. B4 and H1 do these reads once per batch instead.
- `Date::isDefaultRoot()` would add a public method to a Laravel facade to save one call per pass or single model.
- Moving `precognitive_dispatch` to a request property would break callers that remove the attribute. `PrecognitionTest` removes it in `prepareForPrecognition()` to make the dispatchers run normally.
- A per-path cache for `Compiler::getCompiledPath()`. `Blade::render()` compiles each string under a new random path, so the keys are not a limited set.
- A connection-wide `PDO::FETCH_ASSOC` would change the rows returned by `DB::table()` and `DB::select()`. Eloquent still builds models, and the database drivers for sessions, cache entries, locks, queues and job batches expect objects. A global "Eloquent returns arrays" switch breaks authentication, route model binding, relations and saving because all require models. Per query, `toBase()` and `fetchUsing(PDO::FETCH_ASSOC)` already exist.
- The old `project()` reader had field and relation lists parallel to `select()` and `with()` and returned different data because it skipped casts, visibility, accessors and date formatting. A raw `asArrays()` alias would confuse projection with fetch mode. A data class cannot replace relation matching or model casts. Flagging `get()->toArray()` in PHPStan would flag correct code and suggest a different result type.
- Skipping the second `prepareResponse()` the router runs after a route's middleware. Middleware can change or replace the response after the first one, so the second cannot be skipped by comparing objects.
- Setting Symfony’s request bags through a bound closure would depend on its private `$writingBags` flag.

## A. Query builder and grammar

See `QueryBuilder/results.md`. Builder scenarios use a connection that answers immediately. The connection scenarios use real SQLite statements.

- **A1–A6 and A9–A11.** Plain loops replaced collection pipelines in clause compilation and binding preparation. Only new bindings need casting. Flat lists avoid flattening, bound rows can emit placeholders together and custom grammar overrides still run. `select-where-id` went from 6.86 to 4.21 µs and `where-in-1000` from 214.52 to 71.53 µs.
- **A7.** A single `match` for standard component names kept subclass components available and cut one compile from 2.84 to 2.45 µs. A special simple-select path saved another 0.4 µs but duplicated assembly. Two alternatives within the common loop saved at most 20 ns. Bulk placeholder generation cut 100 rows from 71.6 to 22.7 µs without a separate tuple-reuse path.
- **A7 wrapping.** Avoiding `explode()` alone still built an array and broke even. Calling `wrapValue()` directly for plain names when the grammar inherits `wrapSegments()` cut a ten-column SELECT from 6.51 to 6.04 µs. A qualified name cost 15 ns more. Keep the expression and JSON checks live so subclasses overriding either still benefit. See `QueryBuilder/results.md`.
- **Sweep 1.** Direct binding traversal, simpler JSON and join handling and a shortcut for plain `where()` calls reduced `select-three-wheres` from 8.17 to 7.02 µs. Limiting the shortcut to `Builder` and `JoinClause` avoided charging subclasses 0.1 µs per call. An extra alias path would have served only aliased names for 0.3 µs.
- **Sweep 2.** Base `get()` and `pluckWithColumn()` prepare once, `cursor()` avoids a collection without callbacks and clearing clauses needs one clone. Subclasses keep the overridable steps. `read-get` went from 5.16 to 4.47 µs. `stripTableForPluck()` cuts after the last ` as `, which differs for overlapping delimiters.

### A8. SELECT compilation

Compiling a SELECT restores temporary columns and aggregates even if a nested query fails. This keeps later projections and repeated union aggregates intact. Appending separators separately saved 32–48 bytes of peak heap when joining clauses.

The bounded SQL cache cut a repeated ID lookup from 2.32 to 0.88 µs, but 512 shapes rotating through 256 entries cost 45–51% more. Rejected queries still paid to build part of the key, and keeping eligibility correct would duplicate driver rules. HTTP ranges overlapped. A map of compiler method names also lost 8–26% to the existing `match`.

A single-column shortcut saved about 30 ns but added a check to each column in longer lists. Building the column string incrementally slowed 100-column inputs by 12–17%. See `QueryBuilder/results.md`.

### Query sweep, slice 3: the builder's write methods and their grammar code

See `QueryBuilder/results.md`. One pass builds updated values and bindings. Direct loops prepare record bindings and JSON paths. `write-update` fell from 11.95 to 4.29 µs. Subclasses retain overridable binding preparation. `PostgresGrammar::prepareBindingsForUpdateFrom()` merges raw groups before `array_values()` because `setBindings()` can supply string keys.

- The protected `groupJsonColumnsForUpdate()` can now return null when no grouping is needed. This avoids another dispatch path and per-class checks. A plain update alone went from 5.31 to 4.23 µs on PostgreSQL and 5.26 to 4.28 µs on SQLite. JSON updates were level on this comparison. Numeric JSON paths still need to recover a string column name from an integer PHP array key.
- Each nested `whereIn()` entry must flatten to exactly one value. Checking only the total let one empty entry cancel out another with two values. The same rule applies in ClickHouse.
- Measurements that ruled out further changes
  - Rebuilding records in sorted key order instead of calling `ksort()` took 31.9 → 29.9 µs for 100 rows and 382 → 757 ns for one.
  - Adding a `str_ends_with()` guard before the regular expression in `parseJsonPathArrayKeys()` took 130 ns against 125 without it. The expression’s `$` also matches before a trailing newline.
  - Of the 406 ns for `forNestedWhere()` and 529 ns for `newJoinClause()`, `new Builder` alone took 277 ns for the object and its property defaults. Compiling the subquery accounted for `parseSub()`.
  - Wrapping a dotted name with `wrap()` took 589 ns. Caching names from request input would leave the set of keys unbounded.
  - `Str::replaceFirst()` in `compileInsertOrIgnore()` cost 0.2 µs on a 100-row statement.

### Numeric column names

Sorting batch column names as strings prevents rows from swapping values for `1` and `01`. On ordinary 100-row inputs, inserts fell from 65.56 to 59.59 µs and upserts from 67.38 to 61.29 µs. See `QueryBuilder/results.md`.

Column maps preserve numeric keys and distinguish `0` from a missing name. Relationship keys and polymorphic tables keep Laravel’s empty-string defaults while accepting `'0'` as a literal identifier. Model `toArray()` retains Laravel’s reindexing. Reuse the nonempty input when merging cast or attribute maps. Copying a shared cast list added 376 bytes per model. The temporary key array in `getCasts()` is already reused by PHP.

Cursor encoding and pivot casts preserve numeric names. Collecting the two keys of a model cursor in one pass cut construction and encoding from 4.26 to 2.07 µs. Numeric query names and the fragment `0` survive URL generation. See `QueryBuilder/results.md`.

### ClickHouse

Writes and cursor bindings honor numeric timestamp names and Eloquent date casts. Reusing Eloquent’s write check brought preparation of a fresh model with four scalar casts from 1.08 to 0.81 µs. Resolving every cast instead added 536 bytes per model. See `ClickHouse/results.md`.

The driver lives in `src/clickhouse`. See the [components measurements](https://github.com/hypervel/components/commit/94e048d30da98627d214ccec5da9faacd90d4162). Removing repeated flattening, query copies, closures and collection passes brought `whereIn()` with 100 integers from 10.90 to 7.47 µs, `result()` from 11.03 to 9.85 µs and a three-column update from 10.69 to 7.16 µs. These are in-process timings on a connection that returns immediately.

- In a separate prototype, inlining column handling saved 3.7–4.7% on `result()` and 7.2% on `streamFormat()` when comparison trees were swapped. Skipping repeated query preparation saved another 0.2–0.3 µs at the cost of bypassing overridable methods.
- `stream()` kept `onceWithColumns()` because the inline variant lost the generic result type under PHPStan. The shared builder no longer needs `withoutFetchUsing()`.

See `ClickHouse/results.md` for the buffered reads and compiler follow-up. `result()` went from 9.80 to 8.53 µs. The three callback checks run one registered callback once. Keep the preparation hooks and reduce the cost of checking fill orders. Release the original rows before callbacks can allocate another collection. Retaining them added 4.4 MB on 10,000 rows with a custom processor and a replacement callback.

Scanning positional SQL directly, reusing immutable defaults and simplifying binding resolution reduced compilation of 101 bindings from 204 to 129 µs. Keep the binding snapshot by value. Reusing a list directly lets an earlier conversion change a later binding through a reference.

### Query sweep, slice 4: the connection

See `QueryBuilder/results.md`. `PdoConnection::runStatement()` removes per-statement closures for classes inheriting both runner methods. The shared `executeStatement()` keeps the SQL operation identical on the subclass path. `connection-select` went from 9.53 to 8.26 µs. Binding checks prefer common types, the cursor yields from its statement and inactive logging and event work is skipped.

An existing PDO can be returned directly only while the worker has neither a registered session configurator nor a physical-session state map. Once created, that map keeps synchronization active even after the last configurator disappears.

- For `hasListeners()`, the grouped expression cut a miss from 54.6 to 44.2 ns while keeping hits level. Branching by class reached 42.4 ns but cost 17.7% on a hit and 5.6% on a subclass.
- `selectResultSets()`, `unprepared()`, `setWorkload()` and `MySqlConnection::insert()` stayed on `run()`. The last reads the insert ID inside the frame.
- Inlining the statement saved another 0.12–0.26 µs but duplicated the implementation and required seven more override checks. Inlining session synchronization in both getters saved 22 ns at the cost of a second copy of session ownership logic.
- The `PDO::FETCH_KEY_PAIR` cursor crash on PHP 8.5.13 belongs to PDO. A special case in Hypervel would mask the dependency defect.

## B. Eloquent relations and collections

Numeric names on loaded relations survive serialization, autoloading, factory cleanup and JSON:API loading. Only declared relationship methods are queued. Model `toArray()` keeps Laravel’s final renumbering. `withoutEagerLoad()` removes exclusions from the active query and restores other loaded relationships without replacing existing constraints.

One shared table bounds snake-case relation names. With 16,384 aliases, retained heap growth fell from 8.45 to 0.21 MB. Reusing per-class attribute lookups took 1.32 MB and doubled the cost of a new alias by building unused method names. See `Eloquent/results.md`.

Collection conversion and model inspection match visibility names to PHP array keys. Guarded conversions reuse the pass and class plan. Converting 100 chirps took 8% less time with ten shared authors and 14% less with authors shared in pairs. Scanning past the first duplicate slowed rotating authors by 10%. Skipping unchanged scalar writes cut peak heap for 100 rows with 20 native integers from 136,856 to 3,256 bytes. See `Eloquent/results.md`.

### B1/B2. Relation keys

See `Eloquent/results.md`. The relation key loop uses separate integer and string lookups to preserve strict identity and compares other types directly. For 1,000 keys it took 284 µs instead of 1,080, at about 20 KB more peak heap. Deduplicating foreign keys while gathering them in `BelongsTo` cut 100 children of ten parents from 35.07 to 28.77 µs and 11,856 to 1,048 bytes. PHP can order mixed numeric and nonnumeric strings inconsistently (`'9'`, `'10'`, `'5a'`). The key set stays intact.

Keeping parent keys from constraint building for matching the same models and key name later reduced `eager-load-belongs-to-50` by 10.9%. A shortcut around handing on the autoload callback in `setRelation()` saved 1.6% but cost a customized class 31%. Direct reads from stored attributes broke real public-property access despite a 10% improvement in a prototype.

Built-in `BelongsTo` reads normal model properties. Gathering 50 keys fell from 12.44 to 11.07 µs. Reading raw keys in bulk cost 44% more when only the last model overrode `__get()`. Reusing the prefix still slowed public properties by 15%.

To-one relations share default initialization. Skipping the child walk without an inverse reduced the eager-load steps around a `hasMany` query for 100 parents from 238 to 180 µs. Subclasses keep their hooks. Reusing one snake-case name per model class, with live key names and morph aliases, reduced retained heap for 128 classes from 68 to 14 KB. See `Eloquent/results.md`.

### B3. `unique()` in linear time

See `Collections/results.md`. Replacing repeated linear searches with lookups reduced strict uniqueness on 1,000 values from 459 to 26 µs. Loose equality across integers, floats and decimal strings is not transitive. Those cases still need comparisons. The eager and lazy loops avoid paying for a shared helper on each item.

Keeping `reject()` and changing the closure took twice as long. A shared object or generator added 5–25% to the eager case and the object also slowed small lazy collections.

Removing repeated shifts cut `duplicates-1000` from 926 to 127 µs and `shift-half-1000` from 547 to 6.88 µs. Integer collection keys and model offsets must survive the same calls as string keys.

Skipping override lookups on the base collection saved 26 ns on two-item strict uniqueness and 56–89 ns on strict duplicates. A subclass paid about 40 ns more per duplicates call. Similar checks on Eloquent collection conversion and builder hydration had overlapping ranges.

### B4. Tighter per-row loop in `Model::newManyFromBuilder()`

See `Eloquent/results.md`. Eligible rows already shared a prototype. Checking retrieval listeners once per batch and assigning attributes and originals directly when hooks permit cut hydration of 100 rows from 128.6 to 38.3 µs. `HasEvents::ignoresModelEvent()` checks whether any observer can receive the event. A shared dispatcher helper added 40 ns to every unlistened dispatch, so the dispatcher keeps its own coarser inline check.

Model factories, custom hydration, retrieved listeners, eager loading and lazy-loading policy can require per-row work. Collection hydration tests compare the shortcut with individual construction.

After a successful full scan of a prototype built from recorded state, models with standard setup only need their casts checked for runtime references. Custom setup still requires the full scan. Hydrating 15 rows fell from 8.04 to 5.75 µs.

### Pivot timestamps and defaults

Built-in pivots keep database values intact, convert dates on read and reuse the first row’s setup for matching columns, including timestamps. New pivots still fill attributes. Writes and queued restores use the stored key. A whole-second sync can match a stored date or timestamp without losing fractional precision or ignoring an offset. Exact matches take precedence.

Writes, including bulk permission updates, respect disabled columns. Relation touches skip missing update columns. Named pivot defaults are separate from predicates. The relation shares the factory inheritance check and reads `using()` live. Hydrating 50 timestamped pivots fell from 1,312 to 139 µs and the 50-bookmark HTTP request from 2.01 to 0.87 ms. See `Eloquent/results.md`.

Reusing pivot aliases on each relation and skipping redundant merges and empty cache allocations cut hydration of 100 timestamped pivots from 247 to 191 µs and the bookmarks request from 824 to 793 µs. The last ordered column list determines when to rebuild the aliases. Skipping merges without sharing the names cost 21 KB per 100 rows. See `Eloquent/results.md`.

## C. Support helpers

### C1. Recursive traits

[PR #862](https://github.com/hypervel/components/pull/862) stores the ordered result of `class_uses_recursive()` in the helper. A direct hit avoids reflection. Aliases and other spellings resolve to the declared name, bounding storage by loaded classes and traits. This avoids a second table in `ClassMetadataCache`. The original repeated-object comparison was 1,945 → 93 ns. The alternate-case measurement predates the alias fix.

### C2–C5. Paths, flattening, string searches and comparisons

- **C2.** Read plain keys directly and copy the remaining path only at a wildcard. An array lookup took 189 → 53 ns and collecting 100 ids took 17.8 → 10.0 µs.
- **C3.** Iterate nested values directly at depth one and only convert enumerables. Flattening 100 rows one level took 9.79 → 5.81 µs. A separate by-reference helper improved deep inputs but slowed small flat arrays by 67%.
- **C4.** Single substring, prefix, suffix and regex searches skip creating an array. They took 34–48% less time and saved 216 peak bytes. See `Strings/results.md`.
- **C5.** Normalize the comparison value once, unwrap enum fields directly and check types without filtered arrays. With C2 already applied, filtering 100 rows took 58.88 → 17.04 µs. See `Collections/results.md` for C2, C3 and C5.

### C7 and C11. Paginator links and translations

Encode filters once per page range and build links in order. Reuse the previous and next URLs and encode each cursor once on built-in response paths. Custom paginators keep their overrides. A filtered window took 21.97 → 14.37 µs and a model cursor page 8.99 → 5.90 µs. Empty cursor pages cost 17 ns more.

Build default locales directly and simplify key parsing and lookup in `getLine()`. This keeps the same path for nested and fallback translations. A page label took 1.63 → 1.17 µs. The whole-request ranges overlapped. See `Pagination/results.md`.

### C8–C10. JSON resources, wildcard values and retry delays

- **C8.** Skip list and key-preservation work for named fields. Keep recursive merge hooks and reindex string keys after list merges. Combining the nested list merges slowed 20 merges from 20.03 to 23.18 µs. Resolving 100 resources took 463 → 412 µs. See `Eloquent/results.md`.
- **C9.** Gather each wildcard match once, including null values. Gathering 250 rows took 415 → 360 µs and saved 90,152 peak bytes. See `Validation/results.md`.
- **C10.** Format single delays directly and join schedules after converting dates to seconds. Building the whole payload with a three-delay schedule took 10.62 → 8.82 µs. See `Queue/results.md`.

### C13. Batch cache reads

Index database rows by exact key, keep request order and release rows before decoding. Native Redis serializers distinguish cached false from a miss. Direct loops preserve default callback errors, enum keys, raw reads and tagged keys. Expiring array entries read the default clock directly while keeping custom and frozen clocks live.

For 100 hits the array store took 306 → 86 µs, Swoole 148 → 121 µs, SQLite 2.20 → 1.20 ms and local Redis 153 → 134 µs. Prepare prefixed keys before Redis checkout. See `Cache/results.md` and L6.

### C14. Small auth costs

The session guard stopped fetching the same user twice and rebuilding its logged-out context key. The gate dispatches the evaluated event without `tap()` and avoids building a policy callback only to invoke it. The seven measured cases improved by 13–57% (PR #861).

Only the exact base gate can skip `resolveAuthCallback()` and `resolvePolicyCallback()`. A per-class eligibility check would cost every call another lookup. `resolveAbilityCallback()` handles shared logic. `AuthAccessGateTest` checks both paths for policy ordering.

Signed-in base gate checks skip guest callback parsing. A class callback took 1.50 → 1.03 µs. The live dispatcher and listener lookup costs 119 ns and preserves event fakes and rebinding. Guest checks follow the current definition and never share custom eligibility decisions.

Keep only declared guest method spellings and up to 1,024 dashed name conversions. Compute query aliases locally. With 20,480 changing suffixes, retained heap fell from 18.7 MB to 125 KB. Repeated checks still benefit from reuse. After C15, cycling through 2,048 dashed names costs about 0.5 µs extra per check compared with retaining every name. See `Auth/results.md` and `Strings/results.md`.

### C15. ASCII case conversion

`Str::studly()` and `Str::camel()` share native ASCII word conversion. Unicode names split once and subclasses keep their hooks. Three-word ASCII names took 78–79% less time and Eloquent guarded key checks took 47–53% less. See `Strings/results.md`.

Leave `Str::snake()` alone. Skipping conversion for `edit_post_21` saved 80% but added 15–16% to camel and Pascal names. A separate ASCII implementation still slowed Unicode by 16%.

### C16. Mapping callback errors

`Arr::map()` and buffered lazy operations retry without keys only when a built-in callable takes one argument. A user callback can no longer run twice or hide its original error. Checking the signature on failure added 0.17–0.30 µs per affected map, independent of row count. Ordinary callbacks and HTTP timings stayed within noise.

## D. Queue and bus

### D1. Redis polling

The base queue migrates due jobs and reserves one in a single cached script. Warm empty and ready polls took 63% and 61% less time. Migration batches keep one notification per job.

Keep subclasses on their migration and retrieval hooks. A Horizon listener can throw even on an empty migration. Reserving first would consume an attempt and could strand the job when retries are disabled. Horizon builds one collection per event and skips empty repository writes. See `Queue/results.md`.

### D2 and D3. Dispatch

Jobs without middleware skip the queue pipeline. Both paths share the destination and lock cleanup. A queued call without middleware took 21% less time with the bus unchanged.

The base bus invokes commands and handlers directly without pipes. It prepares the self-handling chain once per pipe configuration and resolves middleware services and mapped handlers live. The stock pipeline releases the command even after failure or a short circuit. Custom pipelines keep their dispatch hooks. One to three prepared pipes saved 40–44% per self-handling command and retained 2.3–3.8 KB per dispatcher. See `Queue/results.md`.

## E. Fewer database waits

### E0–E2. Parallel reads

Keep pagination and sibling eager loads serial. A second connection helps a lone caller but competes with other requests under load. Checking for a spare slot at the start didn't solve this. At eight requests with ten slots it cut page throughput from 1,379 to 991 requests/s.

The prototypes overlapped the count with the page or loaded two belongs-to relations in children. MySQL 8.4, 200 rows, pages of 50, 2 ms added per statement. Medians over ten alternating runs, serial → overlapping. Checkout sums the time spent acquiring connections per request, including simultaneous waits.

| Read | Pool | Requests at once | Requests/s | p50 ms | p99 ms | Checkout ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Page | 10 | 1 | 192 → 364 | 5.19 → 2.72 | 5.42 → 2.89 | 0.005 → 0.007 |
| Page | 10 | 8 | 1379 → 1307 | 4.97 → 3.24 | 5.41 → 5.08 | 0.004 → 0.84 |
| Page | 10 | 64 | 1811 → 1858 | 19.05 → 25.05 | 33.6 → 32.48 | 13.135 → 21.317 |
| Page | 32 | 1 | 192 → 361 | 5.17 → 2.75 | 5.45 → 2.91 | 0.005 → 0.007 |
| Page | 32 | 8 | 1363 → 1942 | 4.98 → 2.55 | 5.46 → 2.84 | 0.004 → 0.007 |
| Page | 32 | 64 | 3858 → 2808 | 9.44 → 16.33 | 14.13 → 19.88 | 2.726 → 9.865 |
| Relations | 10 | 1 | 125 → 178 | 7.96 → 5.56 | 8.24 → 5.95 | 0.006 → 0.015 |
| Relations | 10 | 8 | 871 → 862 | 7.96 → 6.87 | 8.44 → 8.77 | 0.005 → 1.036 |
| Relations | 10 | 64 | 1177 → 1196 | 29.75 → 35.69 | 52.44 → 52.48 | 20.543 → 52.857 |
| Relations | 32 | 1 | 124 → 175 | 8.02 → 5.61 | 8.71 → 6.23 | 0.006 → 0.015 |
| Relations | 32 | 8 | 865 → 928 | 7.98 → 6.62 | 8.56 → 7.97 | 0.005 → 0.013 |
| Relations | 32 | 64 | 1489 → 1300 | 23.05 → 36.93 | 39.26 → 46.0 | 8.951 → 35.565 |

A copied context drops the tenant scope bypass. Child connections can also run connection listeners and PDO fetch callbacks there. Staging only the SQL would require splitting query execution, events, retries and hydration while changing callback order. An empty count skips the page query and its callbacks entirely. Use the existing coroutine concurrency driver for explicitly independent tasks.

### E3. Joined eager loads and pagination totals

`withJoined('author:id,name')` can save one query for a same-connection `BelongsTo` with unchanged stored keys. Loading 50 distinct foreign keys took 985 → 775 µs on MySQL and 1,027 → 881 µs on PostgreSQL. Ordinary HTTP timings overlapped. See `Eloquent/results.md`.

Keep ordinary eager loading for offsets and incompatible reads. Joining before a deep offset looked up skipped rows. Reject ordering inside the join because PostgreSQL sorted the entire related table for a 50-row page. Counts and writes use the original query.

Keep the separate count. On 80,000 MySQL rows without added delay, a window count took 178.61 ms against 4.14 ms for serial pagination. An uncorrelated scalar count took 3.92 ms, with overlapping ranges. It duplicates filters and bindings and still needs a separate count past the last page.

## F. Database connections

### F1. Less allocation per request for database leases

See `Database/results.md`. A dead connection still reached the container through its grammar, lease and closures. Detaching those references at lease end cut five collector runs per 10,000 requests to zero. With 100,000 live objects, total collector time fell from 92.8 ms to zero. With nothing held, request times overlapped. This is why worker size matters.

- Simpler name handling, configuration copying, slot cleanup and shared default post processors reduced per-lease time from 5.9 to 5.6 µs. The logical connection remains fresh for each borrower. Resetting and sharing it risks carrying one borrower’s state into the next.
- Pinning only for rollback or listeners would save 129 ns but allow a driver reset to release the same slot twice. Keeping bound cleanup callbacks on the slot saved 126 ns but formed a cycle. A nullable grammar lets the lease break the cycle without unsetting a typed property.
- Cloning a pristine logical connection saved 0.18 µs per lease but required another stateful object to invalidate. Sharing one grammar saved only 80 ns and required changing method signatures because escaping, prefixes and server features depend on the connection. Capturing container services would also miss event dispatcher swaps.
- At `cc99f105e`, warm named and default lookups took 289 and 743 ns. The manager must read live config after `usingConnection()` ends. The pooled resolver captures its default at construction and the simple resolver owns a separate default. Reusing either can select the wrong database.
- File-backed SQLite with its hook off, ten processes, chirps with authors and array conversion. A single read took 219 µs in a fresh coroutine and 174 µs warm. A page took 522 and 464 µs. Timing two consecutive reads within each fresh coroutine separately showed 19–21 µs for connection acquisition and 12–14 µs for cleanup. The second read itself saved only 2–7 µs. An isolated lease loop (14 µs including cleanup) understates the cost around real reads.

#### SQLite coroutine hook

Keep the hook and `SQLiteConnector` build check. Swoole 6.3.1 sends each `sqlite3_step()` to a background thread, including during PDO's `fetchAll()`. Across ten processes, reading 100 rows with the hook on, off and outside a coroutine took 950, 45 and 48 µs for a file and 957, 38 and 37 µs in memory. Reusing the statement still took 944 µs for the file.

The flag affects the entire worker. With the hook off, a competing write timed out in all ten runs because the coroutine due to release the lock after 5 ms could not resume. With it on, all ten succeeded. The test used an 80 ms timeout. The default is 60 seconds. Even an in-memory aggregate delayed a 5 ms timer to 66 ms with the hook off, versus 5.5 ms with it on.

### F2. Eloquent reads rows as arrays

Standard hydration uses associative PDO rows for one select. Custom hydration, processors, runners, statement listeners, query callbacks and explicit modes retain their row formats. The base query skips its collection when there are no group limits or after-query callbacks. Cursors and ordinary query builder reads keep their behavior.

Queries for 100 and 200 models took 8.8% and 10.2% less time, saving 40 bytes per row. Single-row and HTTP ranges overlapped. The inheritance checks retained 9 KB more for 128 model classes. See `Eloquent/results.md`.

### F3. Native prepared statement reuse

Keep the current defaults. A disposable eight-statement cache gave the following median times in µs for a one-row query across ten processes. Rotating through 32 statements exhausted the cache.

| Database | Default | Fresh native | Reused native | Rotating, default | Rotating, cached native |
| --- | ---: | ---: | ---: | ---: | ---: |
| MySQL 8.4 | 138 | 272 | 126 | 139 | 266 |
| MariaDB 10.11 | 146 | 272 | 134 | 136 | 261 |
| PostgreSQL 17 | 157 | 357 | 109 | 160 | 366 |

Rebinding too few parameters silently reused old values on all three. Closing the cursor retained bound data. PostgreSQL also retained buffered results and rejected a cached `select *` after a column was added. Storing statements in the physical session map kept disconnected PDOs alive until cyclic garbage collection. For known loops, batch the work or reuse a statement inside `withPinnedSession()`.

## G. Container, pipeline, routing and events

### G1. One-lookup path in `Container::make()` for resolved shared services

See `Container/results.md`. Remembering the result under the requested name cut warm singleton lookup from 203 to 41 ns. A null entry marks names that still need resolution. A miss costs about 25 ns. Scoped, contextual and in-flight instances cannot be treated as shared hits. Writes invalidate remembered decisions, including misses.

Checking live arrays took 144 ns per hit and added about 120 ns to scoped or bound resolution. A second table for refused names duplicated null entries. Inlining the callback-list check was level. A second shortcut for scoped calls would tax every other miss for a path that accounted for 0.11% of sampled worker CPU.

### Fresh builds

For services that always build fresh, remembering which resolution steps can be skipped reduced `make-bound` from 1,786 to 818 ns. Builds share cycle detection, stack handling and cleanup. A second copy saved 40–70 ns on some paths. It was dropped because both copies would have to stay in sync. The resolution revision lets a warm build see an extender registered during construction. A shared service with before-resolving callbacks still pays about 25 ns more (+8.1%).

Folding the lifetime check into the scoped test cost `makeTransient()` 121 ns. Additional callback-list guards and testing the live arrays again did not pay for themselves.

### G2. Middleware pipelines

Prepare plain service names, route descriptors and callable objects when building the pipeline. Keep resolution, parameter parsing and checks that may autoload classes inside the invoked layer so a short circuit skips them and failures run cleanup. Skip the outer wrapper when no transaction or final callback is configured.

Five reused class pipes took 1.85 → 1.19 µs. A plain HTTP request fell from 64.38 to 62.51 µs, with a similar gain after swapping trees. Caching middleware instances would require tracking lifetime and binding changes to save a fraction of the 290 ns spent on five lookups and method checks. A third closure duplicated dispatch and error handling for about 30 ns across five calls. See `Pipeline/results.md`.

### G3. Route action parameters

Prepare only positions that need resolution in the existing dispatcher caches. Subclasses see the full signature. Keep defaults, attribute callbacks and bound values live. Resolve the method visible to the caller so a hidden helper cannot supply dependencies or middleware exclusions to a magic action. Preserve class middleware even when the method is missing.

Reuse the route’s parameter context keys while its identity matches. Grouping the two arrays in a mutable object sped writes but slowed reads. A separate map for `callAction()` saved only 40–60 ns. I2 covers the request factory.

Scalar controller dispatch fell from 1.64 to 0.86 µs and binding an object and dispatching from 3.97 to 2.28 µs. Plans added 80 bytes per scalar callable and 296 for a seven-parameter example. Whole-request ranges overlapped. See `Routing/results.md`.

### G4. Prepared event callbacks

Parse class strings once per prepared callback in the base dispatcher. Preserve the original listener for reflection and resolve the handler on every call. Use `is_a()` for queue eligibility. When only exact names can match, read the prepared callbacks directly. Leave subclass hooks live. Class-method dispatch fell from 1.68 to 1.11 µs, at 296 extra bytes per prepared registration in the measured case. See `Events/results.md`.

Queued listener hooks receive the first value when present, including an explicit null. An empty payload leaves their defaults intact. Previously `shouldQueue()` read a missing argument and the connection, queue and delay hooks dropped null.

Only canonical interface names participate in interface lookup. A string event like `countable` otherwise enabled interface resolution for unrelated events and reported listeners that dispatch would never call. Checking the name once cost about 93 ns on first registration of an interface.

Prepare trailing-star prefixes at registration and keep the regex for PHPStan. Reuse the first matching callback list and skip active listener lookup on observer-only events. A single prefix hit fell from 1,022 to 717 ns and a catch-all observer from 762 to 517 ns. Combining regexes slowed hits and caching callbacks by event class slowed ordinary dispatches. See `Events/results.md`.

### G5 and C12. Callable dispatch and defaults

See `Container/results.md`. Use the resolved target’s class for contextual bindings on class-string calls. Direct dispatch cut a three-dependency array call from 2.05 to 1.80 µs and saved 800 peak bytes. Keep method binding lookups live. A flag for containers without bindings saved little and made bound calls slower. Direct `BoundMethod` subclasses keep the lazy default hook and pay about 100 ns more.

Reading a default can construct objects, even inside arrays. Evaluate it only when needed, keep immutable values and release reflection unless a contextual attribute still needs it. Never retain a constructed object default.

Append arguments directly and skip unnecessary reflection. The three-service array call fell from 1.83 to 1.66 µs and the first-class form from 3.03 to 2.27 µs. Keep positional conversion for keyed variadic bindings. Reflect scheduled closures by instance for correct injection, argument order and class context. Prepare missing-argument messages only for parameters that need them.

Building a closure recipe and adding it to a `WeakMap` cost more than a complete one-shot call. A reflected closure or parameter in its own entry kept the closure and bound object alive until cycle collection on PHP 8.4 and 8.5. A class and method name alone can give the wrong signature for first-class callables dispatched through `__call`.

### G5.2 and G2. Binding discovery and controller reuse

Keep missing names out of worker caches, publish binding decisions only after successful discovery and recheck shared builds after a yield. Repeated failures cost about 1.1 µs more, but first failures are faster and later class definitions work. Generated binding closures no longer retain the container.

Ask `Container::canReuseSharedInstance()` about the actual result and check `resolutionRevision()` on shared hits. This preserves scoped and contextual controllers in either request order. Shared controller hits fell from 243 to 114 ns, scoped hits from 562 to 243 ns. Rechecking the map on every shared hit took 291 ns. See `Container/results.md`.

Reset a local controller when its route binds to a new request. A container-wide revision change can come from a sibling route and must not discard that controller. Gather instance middleware from the current controller before reusing matching names. Keep closures bound to a local controller out of worker caches.

### G5.2. Constructor dependencies and attributes

For plain class dependencies without overrides, loop through `resolveClass()` directly. Three-service builds fell from 2.00 to 1.85 µs. Bypassing that hook and excluding overriding containers from remembered resolutions cost those containers nearly sixfold on shared hits. Keep the inner resolution for class bindings. Splitting their closures at registration gave no repeatable gain.

Skip primitive lookups when the map is empty and the lookup methods are inherited. Call attribute resolvers directly and construct fresh attributes for actual hooks and listeners only. Builds with attributes took 17–19% less time and 208 fewer peak bytes. See `Container/results.md`.

### G5.3. Contextual lookups and aliases

Index canonical target names and read the active consumer once. Late aliases work through the whole chain. Contextual bindings take precedence over optional class defaults in constructors and method calls. PHPStan follows the same rules.

With three aliases, a consumer build fell from 3.45 to 2.54 µs on a miss and from 4.28 to 3.50 µs on a hit. Rebuilding after registration costs about 1 µs extra with 61 consumers. A second table of binding values used ten times the extra peak heap of the name set. An optional method argument costs about 0.34 µs more when another consumer overrides that service. See `Container/results.md`.

## H. Models

### H1. One serialization pass per collection

See `Eloquent/results.md` for H1, H2 and H5. A coroutine-local `SerializationPass` resolves common date settings once and reuses converted shared relations. For 100 models with a shared relation, conversion went from 1,183 to 389 µs. The pass and recursion guard stay out of copied child contexts. A child inheriting the active guard could mistake its own first conversion for recursion.

- Reuse assumes an unchanged model gives the same result throughout a conversion. Mutating a shared model or its settings from a conversion hook is outside that contract.
- Only models without loaded relations can reuse a converted array. Otherwise the result depends on which ancestors are being converted, because the recursion guard reduces those ancestors to their attributes.
- Other options considered
  - We considered a recursion-cache check before storing a related array, clearing the pass from `withoutTimestampsOn()` or `DatabaseManager::usingConnection()`, and skipping reuse under a test clock. Each needs an accessor, cast or overridden `toArray()` to do that work in the middle of a conversion.
  - Keeping `isIgnoringTimestamps()` or the recursion cache on the pass would still require a context read to reach the pass.
  - A single `Model::toArray()` has nothing to share. Nested collections start their own passes.
  - Arrays keyed by `spl_object_id()` measured the same as the `WeakMap` but kept models alive.

### H2. Per-class serialization plan

A plain conversion took about 2.5 µs against 0.53 µs for the equivalent hand-written array. Compiling stable class choices once while reading instance settings live cut 100 plain models from 271 to 133 µs. A refused class still pays about 0.1 µs per model. Pivots can have different timestamp rules per instance. The plan records a refusal before constructing the first model so a constructor that serializes itself uses the general path.

Converting a collection together reduced the 100-model shared-relation case from 277 to 201 µs. Passing its active pass into relation conversion reduced it from 197 to 175 µs in a separate comparison. This permits converting a related model before the parent. An accessor that loads a relation during an unguarded conversion can also change the order of work.

- An alternative retaining the existing methods but sharing date facts gained about half as much. Freezing per-object settings with an opt-in attribute would add a public contract just to skip comparisons. Checking every setting to reject changed instances would penalize all models.
- Reusing the plan’s flipped arrays in `getArrayableItems()` for relations gave overlapping ranges (4,284 against 4,352 ns per model) and was slower in a second case.
- Remembering the last pass in a static cut the newest lookup from 91 to 53 ns but raised an older coroutine’s lookup from 90 to 125 ns. Passing the active value down was faster on whole collections and added no shared state.
- Caching the recursion map with a coroutine ID was level. Memoizing dates across models saved 30% on identical dates but cost 11% on distinct dates. Even within a model the distinct case lost 3.6%.
- The plan reads casts through `getCasts()`, which adds the key's type for an incrementing key. The general path preserves special cases. A `date` cast zeroes the time, `object` gives a `stdClass` and enum casts validate the stored value.

### Instance-dependent casts and model inspection

Compare custom cast definitions on the live model against the class defaults, using the live incrementing decision. An empty base plan made alternating between the defaults and one override cost 3.51 µs per pair instead of 1.31 µs. See `Eloquent/results.md`. Model inspection preserves numeric names and combines both visibility lists.

Detach references when recording visibility, casts and declared cast types. Otherwise an earlier input can change which fields a later model exposes or which casts the worker retains. Copying every cast list slowed repeated wide conversions by 32%. Checking for references during classification keeps ordinary lists shared.

### H1/H2. Ordered attribute conversion

The plan applies accessors and the remaining casts in order without a per-row subset and merge. Dynamic dates, including pivot columns, are resolved on the instance. Models with custom cast checks can share the rest of the plan. Direct conversion keeps float handling, JSON decoder hooks and collection output.

See `Eloquent/results.md`. Converting 100 accounts with JSON settings fell from 325 to 199 µs, and 100 models with visible pivots from 245 to 220 µs. Honoring a custom `hasCast()` for encryption checks raised 100 fresh two-field models from 72 to 391 µs. A third path would add branches to common loops or duplicate conversions.

### H3. Array reads from Eloquent queries

`asArray()` returns a read-only snapshot of a query or relationship. It preserves Eloquent serialization, including visibility, casts and eager loads. The first conversion uses real models for accessor discovery. Eligible batches then reuse one prototype and match owners by the stored foreign keys. Custom behavior still runs through models.

See `Eloquent/results.md`. Reading 200 rows with authors took 29% less time and used 213 KB less peak heap. Opting in on Chirper raised throughput from 1,098 to 1,208 requests/s and cut application CPU per request by 9%. A retrieved listener cost about 10 µs extra per 50 rows through the reader.

### H4. Model and database overrides

Keep the hooks. Across seven alternating pairs with JIT off, bypassing model, builder and processor checks saved 38 ns per `newInstance()` and 0.20 µs per two-row hydration. Larger batches, complete queries, attribute reads and updates overlapped. A second loop for rows without listeners gave no repeatable gain. Class checks preserve custom hydration, live key getters and ClickHouse insert destinations. Attribute and relation names remain bounded separately from class decisions.

Removing the PDO runner check alone made no clear difference. Going through `Connection::run()` for every statement slowed SQLite reads, writes and cursors by 8–10%. Moving the fallback into `runStatement()` kept both execution paths and added 360 bytes to peak heap for custom updates. See the connection and model scenarios in `QueryBuilder/` and `Eloquent/`.

### H5. Cheaper construction of plain models

Hydrating on the existing builder removes throwaway models. Hydrating 100 rows fell from 36.6 to 33.0 µs. A custom `hydrate()` or `__call()` still runs. An override of `newFromBuilder()` needs to forward the query’s connection name to preserve model identity.

- Reusing the initialized state of eligible classes brought plain construction from 2.558 to 0.211 µs. A full constructor paid 26–40 ns for the lookup. A pristine clone and a separate shortcut just for `fill()` were unnecessary. `newInstance()` can skip steps that would repeat the same setup.
- A model with a property hook needs full construction because `get_object_vars()` can invoke the hook or expose virtual properties. Keeping the assignment loop outside the constructor also prevents the static analyzer treating every property as assigned.
- `casts()` defines stable class defaults. Runtime additions use `mergeCasts()` or `withCasts()`. Per-instance side effects in `casts()` cannot be relied on.

### The construction record of a class first built with attributes

Earlier benchmark results varied with scenario order. Constructing an empty model first recorded its defaults, but an application that always supplied attributes never got the shortcut.

- Recording defaults immediately after `syncOriginal()`, before `fill($attributes)`, made the shortcut independent of the first call. The construction checks protect classes with custom filling or guarding behavior.
- Isolating the affected cases reduced `model-new-filled` from 3.63 to 1.39 µs and `model-new-filled-casts` from 8.74 to 5.70 µs. Plain construction and whole requests stayed level.

### Query sweep, slice 5, part 1: the changed attributes and timestamps of a save

See `Eloquent/results.md`. L5 covered `save()`, `create()`, `update()` and `delete()` on an instant connection, excluding database latency. C6 reads comparison values directly. Reusing the changed set where hooks permit, comparing stored UTC timestamps without parsing and skipping redundant touch and update work brought `save-update` from 112.1 to 47.2 µs and `save-unchanged` from 6.76 to 4.24 µs. The null attribute-list fix preserved the no-name behavior of change checks.

- Changes in behavior documented in the code
  - `finishSave()` no longer merges the cached cast objects for a save without touched relations (`syncOriginal()` right after does it anyway), so `EloquentModelEncryptedCastingTest` counts one `encryptString()` call fewer in three tests (9 → 8, 11 → 10, 9 → 8).
  - `isDirty()` with no name does not reach a comparison that would throw for an attribute after the first changed one.
  - An update that names one plain column both plain and qualified compiles two assignments on PostgreSQL and SQLite where it previously produced one placeholder and two bindings. Eloquent never sends both, and PostgreSQL rejects the statement either way.

An early breakdown of a 47.75 µs update attributed 8.2 µs to timestamps and 4.45 µs to `getDirtyForUpdate()`. Four `fireModelEvent()` calls cost about 0.86 µs each without listeners. These were individual sizing measurements.

### Query sweep, slice 5, part 2: direct attribute writes and comparisons

Exact spellings in `DIRECT_CASTS` let common writes and comparisons skip repeated metadata checks. The key’s type and incrementing getters still decide the cast on UUID and ULID models. Refusing these models would leave a roughly 1 µs key read. Checking only the properties would cast some UUIDs as integers.

- `model-new-filled-casts` went from 24.59 to 5.77 µs and `save-update-casts` from 54.24 to 40.26 µs. Decimal and customized construction lost 4.3% and 4.1% respectively to the extra lookup. A plain integer key read moved from 140 to 147 ns with JIT off and stayed level under tracing.
- Reading the remembered key decision twice took 198 ns. A nested test looked level in isolation but cost 4–6% on 100 relation keys. A separate per-class lookup added about 30 ns. The chosen expression keeps getters live for classes that need them.
- Before the new read shortcuts, a first array read cost 2,152 ns against 1,271 ns repeated. Datetime took 6,226 vs 4,869 ns. These measurements predate #862.

### Query sweep, slice 5, part 3: Eloquent reads and remaining L5 writes

See `Eloquent/results.md`. Reading an object, collection and timestamp on a fresh model fell from 10.91 to 5.49 µs. Forwarded methods skip missing scope keys and an empty relation registry skips the parent walk for inherited resolvers. Legacy scope checks, repeat enum reads and custom resolvers cost slightly more. Sharing cursor ordering, skipping redundant scope slices and avoiding later one-model collections cut work in the builders. A 100-row cursor fell from 468 to 406 µs. Combining timestamp defaults cut a 100-row upsert from 85 to 72 µs.

- Keep per-row hydration in `cursor()` and `pluck()` for live settings, listeners and accessors. A pluck loop overlapped `map()` and would need another path for custom collections.
- Keep the unguarded check first. Scanning the fillable list first slowed a 100-field `forceFill()` from 32 to 47 µs. Reuse the guarded list within each check. Skipping custom event handling gave no clear gain without listeners.
- Keep date formats connection-specific and unique ID generation in column order. Cached class casts still need the current caster’s object caching policy.

### Shared cast types

The date and decimal parsing helpers are final so one model cannot change how another reads a cached cast. Customize conversion through `getCastType()` or a custom cast. Skipping redundant class lookups cut uncached `array` parsing from 847 to 447 ns and added 49 ns once per loaded class spelling. Warm reads and HTTP stayed level. See `Eloquent/results.md`.

### Runtime cast arguments

Worker caches reuse declared casts, exact primitive names and canonical loaded class names. Resolving other casters per use cut retention from 13 MB to 3 KB across 20,000 distinct arguments. A 100-row runtime enum collection took 703 instead of 629 µs. Declared casts stayed level. Reusing loaded class names saved 107 µs on 100 rows with a runtime collection cast without arguments. See `Eloquent/results.md`.

## I. HTTP bridge

### I1. Request copies and HTTP bridge

Copies keep decoded input local and preserve the link between JSON and POST bags when they shared one. File conversions follow live uploads. JSON:API selections reset when input is replaced through duplication or initialization. Rechecking files adds 5–7 ns per repeated read. Converting every time costs up to 882 ns and loses wrapper identity. HTTP timings overlapped.

Keep HttpFoundation and eager bags. Lazy hooks saved 18% building a plain request but cost 7% overall with repeated bag reads. Sharing common header names and skipping redundant resets cut browser request construction by 30%. Reusing decoded input for POST saved 41% on a 100-item JSON list. Shared header dispatch cut ordinary JSON sends by 7% without a separate JSON path. Whole-request ranges overlapped. See `Http/results.md`.

### I2. Coroutine and request context

Native Swoole lookups cut a string read from 68 to 54 ns. Setting the same request skips the write (222 to 116 ns). Middleware can replace the request, so the kernel still calls the setter. Keep container resolution for injection. The chirps page resolved the request once and bypassing the container would skip application hooks for less than 1 µs. Whole-request ranges overlapped. See `Http/results.md`.

The two built-in input transforms share one traversal with a local key budget. Subclasses keep their hooks. Skip rebuilding unchanged input bags and index global trim exclusions at registration. A small form took 5.25 → 2.75 µs and 100 nested numeric fields took 148 → 57 µs. Ten exact exclusions added 696 bytes per worker.

`SessionState` groups the ID, started flag and attributes per store and coroutine. Read-only stays request-local in HTTP tests. In-place writes avoided copying 8 KB on a 100-field session and cut the update from 896 to 178 ns. Web requests with that payload took 5–6% less time. Capturing one session added 145 ns. Keeping separate slots was faster for custom stores but still copied the full array. See `Http/results.md`.

`Store::pull()` removes the key from live data after evaluating the default. `Arr::set()` and `Arr::forget()` release traversal references before calling nested objects so child writes cannot leak through copied sessions or Inertia props.

Direct initial array lookups in `Arr::get()` cut a session config read from 132 to 85 ns without caching mutable settings. A custom `exists()` miss added 11 ns. Reading normalized prefetch headers together, removing closures and repeated route resolution, and using whole seconds for live cookie expiry cut `StartSession` from 35.1 to 31.4 µs. Web GETs with 100 session fields improved about 2.5% in both worktree orders. See `Http/results.md`.

XSRF, remember-me, cookie session data and OIDC cookies now follow the request’s session settings on creation and expiry. A started session is unnecessary. Standalone calls retain jar defaults, JavaScript can still read XSRF, and OIDC keeps its fixed lifetime, Lax and production Secure rules.

`SessionGuard` reads the existing context keys together. A cached user lookup took 157 → 108 ns. A state object saved another 8 ns but raised context copy cost by 40%. Keeping the keys separate preserves copied request behavior. Removing duplicate reads in `AuthenticateSession` cut the existing-hash case from 13.99 to 10.43 µs. Whole-request ranges overlapped. See `Http/results.md`.

### I3. HTTP compression

Swoole applies HTTP compression server-wide. The gRPC listener opts out per response so only gRPC message compression applies. A shared-server test caught an extra `Vary` metadata field and a 113-byte frame compressed to 40 bytes. The HTTP listener still compresses normally.

The HTTP/1.1 and HTTP/2 tests verify compression at the configured minimum, explicit lengths, caching headers, preencoded bodies, streams and files. Compression remains off by default. Swoole 6.3.1 mishandled empty responses when the compression threshold was zero. The default threshold avoided this.

### I4. Small per-request costs in the bridge

The bridge recognizes common server keys, reads headers together and clones empty bag prototypes. `isJson()` avoids lowercasing the whole header. `JsonResponse` clones headers with the JSON content type already set, visible to a custom `update()`. `HandleCors` reuses a service built in its constructor while configuration matches. On a CORS path the middleware fell from 10.6 to 8.0 µs and the whole request from 75.1 to 68.1 µs.

- With JIT off, `createFromSwoole()` went from 4,992 to 4,289 ns, `isJson()` from 513 to 248 ns and `new JsonResponse` from 1,499 to 1,261 ns. A plain request went from 70.6 to 66.8 µs. Browser and JSON POST requests improved by 7.1% and 6.4% respectively.
- Alternatives we dropped
  - Storing a `CorsService` on the middleware during a request violates `hypervel.workerSharedState`. Constructing it during middleware setup avoids that write.
  - Skipping `array_merge()` for empty static exception lists in `TrimStrings::transform()` and its three sibling middleware saved 7 ns per call.

### I4. Trusted proxies and forwarded headers

Each request keeps its last proxy match and one parsed result per header type. A GET returning the scheme and host took 94.86 → 74.59 µs through a trusted proxy and 120.70 → 72.04 µs outside the configured private ranges. Peak heap rose by 216–728 bytes on proxy cases. Without proxy configuration, timings overlapped and heap stayed level. See `Http/results.md`.

Private proxy shortcuts use the dedicated trust ranges. Client IP parsing preserves dotted IPv6 addresses and drops unclosed brackets. A numeric host no longer selects a CORS path by index. Proxy registration detaches caller references, and forwarded values follow changes to the address, headers and inferred scheme.

### I4. Path matching and file checks

Check the start of a pattern before searching for a wildcard inside the scheme. Host and forwarded-header validation still runs for path-only patterns. Eight-pattern CORS matching fell from 4.29 to 4.02 µs on a hit and 4.27 to 3.95 µs on a miss. Maintenance middleware with eight exclusions took 5.02 → 4.68 µs. Whole-request timings overlapped. See `Http/results.md`.

- Filtering CORS paths by removing host entries copied the whole array. With 100 hosts it took 2.25 instead of 1.02 µs and added 8 KB. Preparing a second set of default paths would complicate dynamic configuration for a 111 ns lookup.
- A literal shortcut in `Str::is()` slowed wildcard matches by 12%. A per-pattern helper slowed short lists by up to 62%. Sharing only the regex step still slowed wildcard lists by 8.5%.
- Maintenance already checks the file once per five seconds by default. Warm checks took 0.28 µs. Without a JSON translation file, pagination checked two paths per request. Skipping the empty path merge made no clear difference (2.00 → 1.98 µs). Keep misses local to the execution so later requests can discover new translations.

## J. Views and Blade

### J1. Blade component data and construction

Remember which public methods take arguments and bind them to the current component on each render. Keep reflections only for custom variable factories. A private binding helper can shadow a component method of the same name. Exclusions stay class-level. Constructor resolution shares signature discovery with attribute filtering, passes complete arguments directly and preserves container injection.

Warm renders with five and twenty helpers took 20% and 28% less time. An HTTP request rendering ten badges fell from 313 to 275 µs. Twenty helpers retained about 1.8 KB per class, or 11.9 KB with a custom reflection hook. See `View/results.md`.

### J2. Blade render state

The factory updates one coroutine-local `RenderState`. Copied contexts get independent stacks, nested translation blocks keep their own replacements and a caught rendering failure restores the parent. Save only the number of `@once` IDs to avoid copying the growing set on each include. The compiler's separate path stack showed no clear gain from an object.

A single view took 14.5% less time and a 500-row loop took 15.7% less. Most cases used a few hundred extra peak bytes. Including 500 distinct `@once` blocks used about 13 KB less. Whole-request timings overlapped. See `View/results.md`.

## Other small changes

Eloquent, PHPStan and notification routing require a nonempty method name after converting separators. A field named `_` could read another field or fail on write. Preserve null reads for the empty name by excluding it during direct read discovery. Checking every warm read instead cost 5–6% in isolation.

[PR #859](https://github.com/hypervel/components/pull/859) also records small changes. Looking up the grammar’s date format only for dates saved 20 ns without a date and cost up to 15 ns with one. PostgreSQL binding preparation for three booleans fell from 365 to 214 ns. `Router::toResponse()` for ready JSON went from 687 to 655 ns, `JsonResponse::setData()` from 838 to 738 ns, inline `Component::resolveView()` from 415 to 301 ns and `StartSession::saveSession()` from 5.19 to 4.71 µs.

## K. Other

### K1. Reusing compiled closures

Keep `laravel/serializable-closure`. In seven alternating pairs, FastLara’s serializer cut a repeated capture-free arrow from 26.6 to 13.7 µs through the queue handler and 136 to 111 µs through the sync queue. Captured jobs showed no clear gain. A named job took about 40 µs through the sync queue.

The narrow gain does not justify maintaining a fork. The reference implementation overwrote captured `$template` and `$templateKey` values after extracting them. A simpler prototype let an anonymous class share static state between jobs. Routes already reuse restored action and missing-model callbacks.

## L. Runtime and pool behavior

### L1. Pool architecture

With a slow client, 32 one-megabyte writes took 2,004 ms, compared with 16 ms for a buffered `end()` and an immediate `sendfile()`. A stream can reacquire a session while producing output. The bridge releases idle sessions before producing streamed content and before each streamed write. A file sent in chunks needs a release before its first chunk. The buffered case supplied no additional useful release point.

- Scanning coroutine context on every write added 72–104% on small writes. A dedicated `ConnectionLeaseState` brought an empty check to about 87 ns. Reading the coroutine context once recovered the initial registration cost. `setMany()` alone did not. Cleanup checks identity because callbacks and non-coroutine replacement can install a new owner under the same name.
- `Redis::subscribe()` and `psubscribe()` waited for messages without releasing. `RedisProxy::handleSubscribe()` now releases before it connects and after each callback.
- Reverb returns idle sessions before waiting for messages or retrying. A second borrower that timed out now succeeds. Returning and reacquiring a slot added about 12 µs for one SQLite query. Reusing it for buffered messages kept 100 queries at 0.91 ms versus 1.92 ms with per-message release. Both subscribers drop spent messages before waiting. See `Database/results.md`.
- Reverb stops on cancellation and worker exit. Shared fallback logging keeps distinct errors without duplicating a rethrown exception.
- Streamed HTTP bodies release the transport on completion or close. Keeping 24 closed responses with isolated DNS pins left eight file descriptors open instead of 80. The typed sink cut peak heap by 52–62 KB at eight concurrent streams. Header callbacks can read or close a body without losing statistics or delivering trailers before success. Statistics reset per attempt. See `HttpTransport/results.md`.
- Popping the newest match in a full streaming pool took 532 → 375 ns including return. HTTPS throughput ranges overlapped. Keep the bounded list and its eviction order. Guzzle already clears callbacks and reuses buffered and asynchronous handles.

### L2. Response compression level

For the 13,755-byte page, `gzencode()` level 1 took 20.5 µs and produced 864 bytes, against 65.1 µs and 760 bytes at level 6. The 252-byte response took roughly the same time at every level. Live level 1 and 6 results overlapped (956 and 945 requests/s). `SERVER_HTTP_COMPRESSION_LEVEL` exposes the choice and defaults to Swoole’s 1.

### L4. Stateful requests

`InteractsWithTime` uses the system clock for integer deadlines with the default date factory and no test clock. A timestamp took 1,424 → 396 ns and a small session-backed GET took 6–7% less time. Frozen clock reads added about 0.5 µs with overlapping ranges. Updating the original response directly and using the injected application cut `PreventRequestForgery` from 3.32 to 2.92 µs. Keep cookie creation on one path to preserve custom jars and clocks. See `Http/results.md` for cookie costs with and without callbacks.

The `request-web` Blade form with encrypted cookies and an array session took 270 → 257 µs and 280 → 252 µs with the trees swapped, saving 720 bytes at peak. Build URLs without redundant query processing, leave the URI available for middleware rewrites, and skip copying empty flash lists while still saving the session. Reuse fixed IV lengths in the cipher table. Caching cipher metadata on the instance broke subclass initialization. See `Http/results.md` for header, cookie and fallback costs.

Inertia resolves plain page and broadcast values during the existing traversal and skips child filters on wholly selected branches without exclusions. A 50-row visit took 520 → 378 µs. Count-only reload ranges overlapped. A separate recursive copy rescanned nested rows after late callbacks and regressed on deep inputs. Keep host validation in the default URL, injection for custom resolvers and live version callbacks. Null filter headers behave like missing ones. See `Inertia/results.md`.

### L6. Cache and Redis calls

Return temporary Redis connections before PHP restores cached objects so a wakeup hook can read another key even with one pool slot. Take the live serializer setting with each reply and decode tagged items as consumed. A 100-array read held its connection for 155 → 92 µs. Reading only the first tagged item took 279 → 206 µs. See `Cache/results.md`. Explicit pins, native serializers and writes still use the active connection. This addresses pool contention. The separate native serialization failure in PhpRedis 6.3.0 remained a driver issue.

Use the current reverse set to check any-mode tag membership before listing, flushing or pruning. A stale index could expose or delete a new value that reused the same key. Keep tag encodings consistent between scripts and native commands. Standalone tagged batches publish up to 1,000 items per script. Counters retain exact integers and millisecond deadlines. Packing 100 plain values together cut writes from 328 to 265 µs. Checking 100 tag keys raised listing time from 0.23 to 0.40 ms locally and 0.34 to 6.37 ms on Cluster with separate checks.

On Cluster, check membership and remove the reverse index in one script. If keys already share a Redis hash tag such as `{account:42}`, batch their values and indexes together. This keeps key placement unchanged. Flushing one cache tag with 100 live entries took 19.00 → 13.35 ms with ordinary keys and 18.61 → 1.67 ms across ten account groups. With only stale entries, ordinary keys took 6.37 → 7.11 ms. Standalone flush times overlapped. See [Redis tag measurements](../../tests/Benchmarks/Cache/results.md#redis-cluster-tag-batches).

Keep Redis checkout explicit. A local socket read took 31 µs directly, 34 µs through a held connection, 36 µs pinned, 43 µs through the ordinary proxy and about 47 µs through the store or a remember hit. Checkout alone cost 2.35 µs. A lock cycle took 111 µs with one command on each side of the protected work and no slot held during it. Combining the commands would defeat the lock.

Prepare seeded hash options once per Swoole store, share one timestamp across expiry and LRU accounting, and freeze PHP unserialize options after provider boot. One hit took 1.71 → 1.51 µs and 100 keys took 156 → 130 µs. A store adds 65 ns and 408 bytes at construction. With 128 coroutines on one worker, all 65,536 increments were accounted for on both shared and separate keys. See `Cache/results.md`.

### L7. Queue worker

Count a missing runtime as zero so Redis records the completion. The built-in Horizon repository updates the queue and job metrics with one cached script. Custom repositories still receive both calls. The listener took 123 → 63 µs locally and 160 → 78 µs on Cluster. A worker running empty jobs processed 1,092 → 1,185 jobs/s in the longer comparison. See `Queue/results.md`.

Horizon shares job fields and indexes across native batches and a cached Cluster script. Keep native writes for standalone Redis, subclasses and over 64 KiB of field values. A push and completion took 187 → 147 µs locally and 713 → 183 µs on Cluster, with about 2 KiB more temporary heap on Cluster. Reusing migration, reservation and release scripts preserved listener order and transaction replies. The standalone Horizon worker processed 1,190 → 1,254 jobs/s. See `Queue/results.md`.

Restore the recorded Eloquent collection class for nonempty queued collections too. Pass an array of models, preserving original keys, order and duplicates after deleted rows drop out. Keep pivot ordering and relation loading. Warm restoration times overlapped.

Share stored property names per class across queue serialization and Horizon and Telescope inspection. Leave property values on the job. Observers skip getters so they cannot run application code or reveal masked values. A populated job took 4.35 → 2.68 µs to serialize and 2.21 → 1.30 µs to restore. The first restore cost 0.58 µs more. A separate cache for defaults and relation flags raised setup costs. Redis worker throughput ranges overlapped. See `Queue/results.md`.

Release the last job before a blocking poll and outbox batches before pauses or retry waits. A 1 MiB job left about 3 MiB less live heap at idle with or without Horizon. A worker-local sequence keeps attempts distinct even with frozen UUIDs. With one timeout read and one context snapshot, processing an empty job took 2.31 → 1.37 µs. Throughput ranges overlapped for both Redis workers and the MySQL outbox relay. See `Queue/results.md`.

### L8. Authentication per request

Sanctum checks guard names by value, preserves numeric names as strings and reads each stored password hash once. A signed-in guard took 6.83 → 5.84 µs. Matching a literal domain directly preserves UTF-8 and host checks. Wildcards keep using `Str::is()`. The last of 50 domains took 24.04 → 4.66 µs. Session and bearer request timing ranges overlapped. See `Auth/results.md`.

Built-in session stores read the ID and started flag together without generating an ID. Ignoring the ID after save hid newly loaded users. A fresh guest check took 6.36 → 4.14 µs. Repeated misses on started sessions took 323 → 293 ns with 216 extra temporary bytes. Sanctum resolves the auth factory only for session guards and skips the key-type check for valid integer IDs. Isolated positive token lookup took 1.75 → 1.38 µs. Keep container request resolution for decorators and live guard selection across middleware hooks. See `Auth/results.md`.

Permission checks now distinguish numeric guard names and role keys, count each exact assignment once, and use the same guard for grants and denials. A partial record must supply the fields the operation uses. Unsaved models build their own wildcard indexes and unknown guard lookups no longer accumulate in workers. Checking four names took 41.77 → 19.25 µs with a local set. The request with four checks took 1,431 → 1,346 µs with 376 more bytes of peak heap. See `Permission/results.md`.

The permission catalog stores positions by key and by guard and name. This keeps lookups in catalog order when a key accessor changes and prevents collisions between guard and name pairs. The 3,005-permission catalog retained 5,283,712 → 4,421,608 bytes. Looking up 36 IDs took 80.41 → 4.20 µs and mixed checks for 36 roles took 761 → 409 µs. HTTP ranges overlapped. See `Permission/results.md`.

Model cache invalidation during a read now uses the coroutine's own lock, avoiding a ten-second wait. Permission reads update only the current entry and respect changes during callbacks, including inside transactions. Clearing and filling one entry took 3.61 → 4.20 µs. At 4,000 users the cost fell from 19.51 to 3.69 µs per user. Passport checks that the same request still owns a lookup before storing its result. Clearing and refilling a client memo with a constant callback took 3.56 → 4.25 µs. Database and HTTP timings overlapped. See `Permission/results.md`.

Role checks stop on a match and empty assignments skip the catalog. A direct grant with no role denials skips the role query. In-process requests for a direct grant took 2,094 → 1,555 µs and a user without roles took 1,444 → 573 µs. Mixed request ranges overlapped. Keep the raw assignment map for transactions and live key accessors. A second hydrated map raised retained heap from 100,536 to 357,072 bytes for 500 users. Preserve public recursion on arrays and both wildcard index reads across callbacks. See `Permission/results.md`.

### L9. Route registration, matching, binding and URL generation

Reuse Symfony matchers by HTTP method on unconstrained parameterized tables and share fixed contexts across ports. Keep request-specific contexts for constrained tables and custom verbs. Skip unnecessary binding copies. The last of 500 plain parameter routes took 3.87 → 3.30 µs and 504 fewer peak bytes. An ordinary table retained 3,744 extra bytes. Whole HTTP ranges overlapped. See [routing results](../../tests/Benchmarks/Routing/results.md#reusing-compiled-matchers).

Keep the server's in-memory compiled matcher. Index a route after fluent configuration, validate all verbs together and preserve distinct method lists and domain and path pairs. Separate live scans avoid copying both route lists. The first of 500 parameter routes took 11.06 → 2.58 µs to match and peak heap fell from 32,824 to 1,360 bytes. Compiled matching, whole HTTP requests and total startup ranges overlapped. See `Routing/results.md`.

Preserve defaults through binding and route lookups. The implicit resolver caches parameter names and classes for each action and still resolves each request's values and parent. With a single binding, time fell from 2.97 to 2.30 µs and the cache used 52 KB more for 501 closures. Whole HTTP timings overlapped. Checking scope before looking up the parent slowed explicitly scoped routes and skipped overrides. See `Routing/results.md`.

Eloquent checks integer route keys with PHP's validator before stripping leading zeros. Checking `150` took 173 → 63 ns and rejecting `12a` took 71 → 123 ns. Keep model forwarding so overrides still run. See `Routing/results.md`.

Preserve binding fields when configuring routes. Reserve positional values for required parameters and skip redundant URL parsing. Filling every default from the left changed valid URLs. The final formatter preserves those choices without new worker state. A request generating 20 links took 312 → 194 µs. Chirper pagination builds its own links. See `Routing/results.md`.

When the entire hostname was `0`, Symfony Routing 8.2.1 treated it as empty during compilation. The compiled matcher dropped the host check and matched a request the regular matcher rejected. This remained open. The path fixes left host handling unchanged.

### L10. Logging inside a request

Seed cached channels with the current request's context on first use. Weak keys let discarded loggers, buffering handlers and UID processors release their state. Discarding 5,000 on-demand channels left 1.3 MB → 0 B of additional heap. Named channel lookup took 242 → 128 ns.

Check the actual file against the path on each write. Keep detached files open until the last writer finishes. The old handler kept writing to an archive after an external rename. Fresh checks cost about 3 µs per message with concurrent writers. Reopening every time was slower. Whole HTTP ranges overlapped. See `Log/results.md`.

### L11. Form requests and validation

Preserve rule order across per-item callbacks, gather values from complete path segments and isolate custom string parsers. Accept omitted input during compilation. Reuse the initial parsed rule map, skip unnecessary key conversions and presence checks, and compare integer sizes directly against integer bounds. The HTTP form with 50 rows took 1,423 → 1,004 µs and nested orders took 118 → 75 ms. Existing caches kept compilation near 11 µs for 50 rows. Avoid caching request-dependent declarations. See `Validation/results.md`.

### L12. WebSocket and broadcast fan-out

Use the owning Swoole server, check active sockets with `isEstablished()`, and report rejected writes and disconnects. Stop timer callbacks on cancellation carried by cleanup errors. Ordinary failures leave other maintenance tasks running. Local, pipe and Redis deliveries share a loop and resolve exclusions within target channels. Broadcasting to 100 loopback clients took 713 → 463 µs. A remote exclusion across 5,003 channels took 349 → 2.88 µs.

Prune listeners look up the socket's subscriptions. That saves a scan across unrelated channels but costs more when a socket subscribes to every channel. The full lifecycle ranges overlapped in that case. See `Reverb/results.md`.

### L13. Telescope recording

Keep hydration counts in the coroutine's recording state and store update-only queues. Preserve cancellation and clear consumed batches on failure. Match Eloquent actions by name, check literal and nested fields independently, resolve proxy sources once per stack and upsert unique tag pairs. With Telescope enabled and SQLite on tmpfs the plain request took 521 → 474 µs and the chirps page took 2,353 → 1,938 µs. See `Http/results.md`.

### L13. Sentry

Let children inherit the active trace while keeping cleanup and unfinished operations with their owning coroutine. Use the outer transaction and original nesting level to match events even when a callback opens another transaction. Read the original request timestamp in seconds and skip redundant PSR-7 copies. A plain sampled request fell from 321 to 299 µs and a traced cache hit from 10.57 to 8.66 µs. Correct ownership added about 2 µs per sampled SQLite transaction. With tracing disabled the request ranges overlapped. See [HTTP results](../../tests/Benchmarks/Http/results.md#sentry-tracing-and-request-conversion).

### L13. OpenTelemetry

Keep nested operations in their owning coroutine and publish state before callbacks can fail. Preserve database name `0`. Skip disabled query and header capture, build attributes directly and read coroutine context once. Keep UTF-8 validation and separate span updates to preserve sanitization and attribute precedence. Sampled plain requests with metrics took 149 → 133 µs. Page and unsampled ranges overlapped. The SDK held 3.24 MiB for 2,000 queued spans on both revisions and heap settled after flushing. See [HTTP results](../../tests/Benchmarks/Http/results.md#opentelemetry).

### L13. Debug query recording

Append in place to the coroutine's query list and skip scanning for placeholders when prepared bindings are empty. Keep driver-specific preparation and truncation at query time to preserve mutable values and bound retained input. Formatting already runs on display. Recording 100 queries took 48.5 → 28.0 µs. A forwarding subclass paid 38 ns more per query in isolation. SQLite and HTTP ranges overlapped. See [HTTP results](../../tests/Benchmarks/Http/results.md#debug-exception-queries).

### L14. Memory per request and per worker

Keep garbage collection unchanged. Across 60,000 operations per revision, forced collection freed zero cycles and the last block of every workload had zero heap growth. Close live SMTP, interactive sendmail and FTP connections in a coroutine to avoid exit 255 after successful work. Keep ordinary pool callbacks synchronous because starting a loop can drain other timers. Release idle SSH sessions before fork. See [HTTP results](../../tests/Benchmarks/Http/results.md#worker-memory-and-connection-cleanup).

### L15. Request callback attribution

Keep the server callback guard. It added 46 ns in isolation. A thread CPU timer paired native samples with the next PHP interrupt on a live Chirper worker. Of the 5.68% of samples charged to callback entry, 88% were in libc or Swoole. Releasing a page response explicitly moved about 13.5 µs from return to cleanup without saving work. With 48 database slots and static file checks off, entry still accounted for 4.83%. Channel push fell from 4.38% to zero as PDO rose from 14.0% to 17.1%. The control explains where the profiler charges the work.

### L16. Mailables, broadcast payloads and queue options

Keep only the list of public view properties per mailable class. Read live values on each render. Broadcast jobs reuse existing reflection metadata. Defer queue attribute lookups until needed, preserving getter calls. Handle uninitialized queue and model broadcast options without treating magic fields as configuration. Warm renders took 25.94 → 22.50 µs and broadcast preparation 2.87 → 1.88 µs. See [View results](../../tests/Benchmarks/View/results.md#mail-rendering) and [Events results](../../tests/Benchmarks/Events/results.md#broadcast-jobs-and-queue-options).

### L16. Resource collections

Map values directly on the base collection and keep custom mapping on subclasses. An unset key preservation flag defaults to false. Test cleanup clears cached collection attributes. Resolving 100 two-field rows took 47.95 → 44.96 µs and saved 1,920 peak bytes. Whole-request timings overlapped. Batching the models exposed a name hidden by a parent accessor. Skipping the outer filter retained missing fields, and skipping equal replacements kept references to live values. See [Eloquent results](../../tests/Benchmarks/Eloquent/results.md#mapping-resource-collections).

### L16. Eloquent relationship names and parsing

Normalize positional arguments before numeric keys can turn a callback into a separate relationship. Keep explicit maps, custom builder hooks, morph constraints and numeric names through counts, eager loading and refresh. Build missing parent paths in place. Parsing one name took 1.21 → 1.02 µs and 100 nested groups took 331 → 99 µs. Whole requests overlapped. See [Eloquent results](../../tests/Benchmarks/Eloquent/results.md#parsing-eager-loads).

### L16. JSON:API resources

Keep numeric member names and nested list indexing. Honor the field and include opt-out on framework-created children. Build only selected resolvers, validate all class mappings and skip empty loads. Capturing the relationship name removed a reference cycle. Sharing a converted request across items leaked writes between them. Direct assembly took 3.27 → 2.03 ms for 100 resources and 7.26 → 5.56 ms for the HTTP request. See [Eloquent results](../../tests/Benchmarks/Eloquent/results.md#jsonapi-resources).

### L17. Fewer requests in flight per worker

Forty pool slots lost to ten (934 vs 992 requests/s) despite removing waits. Limiting concurrency is workload-dependent. A limit can strand the CPU when requests wait on I/O. Another comparison on the same benchmark varied the limits independently.

| | Requests per second | CPU per request |
|---|---:|---:|
| Baseline (10 slots, no limit) | 956.4 (943.1–956.6) | 1.045 ms |
| 4 pool slots | 939.4 (925.7–949.6) | 1.062 ms |
| At most 4 requests in flight | 974.7 (974.1–994.2) | 1.022 ms |

Four slots gave no clear gain. Four requests in flight gained about 2% on this machine alone. Neither justified a change to the benchmark entry or a recommended framework limit.

### L17. Streaming reads and idle database sessions

An empty sink write could pause a live transfer. Ignore it before checking the high-water mark. Return chunks that fit directly and check for bytes supplied during resume. Read the current coroutine's lease state directly before waits. Simulated event reads fell from 537 to 419 ns and checking one detached lease from 129 to 106 ns. See [HTTP transport](../../tests/Benchmarks/HttpTransport/results.md#reading-streamed-chunks) and [database results](../../tests/Benchmarks/Database/results.md#checking-for-idle-sessions-while-streaming).

The single-worker chat comparison measured 204 → 207 streams/s and first-event p95 of 2,992 → 2,934 ms at 1,000 simultaneous starts. Ranges overlapped. A separate application experiment joined the author query and sent complete events already in hand together. That took 205 → 231 streams/s. Keep those choices with the application because they affect projection and generator timing.

For 100 simultaneous one-second MySQL waits, a 20-slot pool took five seconds with a six-second checkout deadline. The three-second default produced 32 timeouts. Releasing the idle session earlier in the chat route did not improve first-event latency. Keep the configured limits.

With four workers on Linux, `enable_reuse_port` reduced the busiest worker's median share of 1,000 new chat connections from 429 to 268. First-event p95 fell from 1,323 to 822 ms but the p95 longest gap rose from 122 to 169 ms. Keep the default listener.

We kept `swoole.enable_preemptive_scheduler` disabled. On a cold worker, switching coroutines during nested autoloading could let a concurrent request look up a class before PHP finished linking it. That request failed with a missing-class error.

### L18. Guzzle request preparation

Guzzle `17b00636` sets the protocol version during construction for the built-in factory and adds missing headers directly. The body middleware still restores a missing `Host` header from the URI when it adds body headers. Repeated values keep their order. Logs can show distinct header names in a different order. Combining all header changes early made repeated sends share an initially empty body, so the initial option pass stays in place.

Seven alternating comparisons with 8.7.0.3 reduced GET setup from 33.38 to 26.30 µs and an eight-header JSON POST from 73.33 to 50.37 µs. Hypervel’s HTTP client through middleware to a stub took 150.69 → 127.36 µs for the chat POST and 205.93 → 151.67 µs with eight extra headers. Live timings overlapped. A longer direct HTTP check measured 265.36 → 259.87 µs of CPU.

Guzzle `a36320c5` preserves request order in `Pool::batch()` even when responses arrive in reverse and keys sort differently. Reserving array keys directly avoids an extra generator for ordinary lists. Lazy sources still advance only as capacity allows. Timings overlapped.

### L18. Mixed request delays

Guzzle’s multi handler sleeps only when all pending requests are delayed and the queue is empty. Previously a newly attached ready request could sit idle for 160 ms while its delayed sibling became due and reached the server before the ready response could cancel it. Ordinary async timings overlapped.

### L18. Stream callbacks and transport costs

Guzzle keeps `on_stats` exceptions local to the transfer. A nested request during stream cleanup used to invoke the callback twice and wrap its failure. With exception arguments enabled, a surviving client could also retain the exception, request, response, stream and an open descriptor. The fix released all five. Public streaming CPU was 260.3 → 261.5 µs with overlapping ranges and unchanged peak heap.

Keep the existing connection ownership. Creating 200 fresh clients used 200 connections. A shared client or Hypervel HTTP factory reused one. Repeated bursts of 32 parallel requests used 32 ports on both builds. Handler stack resolution accounted for 0.1–0.3% of mock samples. Dynamic option checks, URI parsing and redirect message changes depend on live input. Duplicating that work in a second implementation would add merge costs without a clear win. Live timing ranges overlapped for middleware, sync and async requests, parallel reuse and cancellation.

### L19. Pending promise chains and cancellation

Guzzle Promises `d2ea533` keeps short wait lists flat and shares groups of 16 across descendants. A live parent walk missed earlier waits when an intermediate promise settled early. A linked snapshot overflowed the coroutine stack during destruction. Cancellation now follows internal parent links iteratively to avoid capturing the whole stack for each exception.

Eight links took 10.66 → 9.62 µs. At 2,048 links, time fell from 16.43 to 2.45 ms and peak heap from 54.48 to 2.51 MB. Canceling 512 links took 14.13 → 0.99 ms and 55.83 → 2.03 MB. Standalone cancellation and mock HTTP request ranges overlapped.

### L19. Promise groups and settled callbacks

Callback and refill failures reject the group. A changing concurrency limit or nested queue drain cannot skip an item. `some()` respects input positions and zero winners. Keep one refill loop and use the upstream callback scheduler and `Create::promiseFor()` for all inputs.

Removing the separate settled shortcuts increased the time for 32 fulfilled wrappers from 55.4 to 70.6 µs and peak heap from 51.4 to 75.6 KB. Pending groups took 84.3 → 85.4 µs and mocked successful HTTP pools 768 → 759 µs with overlapping ranges. The settled-only gains did not justify maintaining a second scheduler.

### L19. Coroutine task queues

Hypervel cancels all tracked transfers and drains callbacks before reporting failures. A late callback cannot discard a retry when PHP reuses an object ID. Keeping cancellation batches distinct added 24 bytes per pending promise. Timings overlapped.

Resolving the queue from the live coroutine context reduced a warm add and drain from 518 to 448 ns. Mock HTTP timings overlapped. Keep Guzzle’s FIFO queue, the original delegate outside coroutines and the existing override points. See [Guzzle task queue measurements](../../tests/Benchmarks/HttpTransport/results.md#guzzle-task-queues).

## What PR #862 added on top of #861

The [integration commit](https://github.com/hypervel/components/commit/12b7fe0ad9f475395173e75d3b3293076ec0b43d) retained the 0.4 query grammars, builder `update()`, `cleanBindings()`, base `cursor()`, `isJson()` and `originalIsEquivalent()` comparison. The [PR’s benchmarks](https://github.com/hypervel/components/pull/862) were local PHP 8.4 runs on an M1 Pro with JIT off. The main table predates review fixes and integration. Its gains cannot be counted again against the merged baseline.

- **Attribute and relation reads.** Direct dispatch handles eligible float, array/JSON, date and enum reads. Loaded relations skip rediscovery when no competing attribute or custom lookup takes precedence. A loaded relation went from 940 to 150 ns. Enum facts still populate per instance. Stored timestamps and customized methods can require the general path.
- **Many-to-many hydration.** For matching ordered columns, default unchanged pivots reuse a prototype with independent raw attributes and originals. Eager loading for 50 models fell from 1.68 to 0.70 ms. Timestamped pivots stayed on the full path (3.29 vs 3.18 ms, within reported noise). These workloads differ, so the gap between them does not predict a timestamp optimization’s gain.
- **Validation.** Loops replaced collection pipelines in `setRules()` and `filterConditionalRules()`. A fresh array prevents overwriting caller-held references. Three string rules took 6.42 → 4.25 µs to build and 44.39 → 38.73 µs to build and run. The latter does not isolate parsing. The reference fix cost 4.2% for a 20-rule build against the earlier shortcut.
- **Deployment.** With the default protection window, views compiled after a persistent process starts can stay uncached throughout its lifetime. Atomic view writes allow `opcache.file_update_protection=0`. Deployment guidance and Doctor’s production warning cover this setting independently of JIT.

## Dependency follow-up

The benchmarked tree used `nesbot/carbon ^3.15.3@dev`. Once a stable release covers that requirement, update the root constraint with `composer require`, align the split manifests and run `PackageManifestConsistencyTest`. This dependency change was separate from the measurements.

## Future follow up

Which rarely used Laravel features impose a measurable cost on applications that never use them, and does their value justify that cost?
