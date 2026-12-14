# ClickHouse measurements

See [README.md](README.md) for the workloads and reproduction commands. These observations are not CI thresholds or production sizing recommendations.

## Model dates and cursor bindings

ClickHouse uses Eloquent’s existing check for standard casts when preparing writes and cursor values. Resolving every scalar cast through `getCastType()` added 536 bytes and 0.37 µs to a fresh model with four scalar casts. Reusing the write check avoids filling that model’s cast cache. A class with casts that first reaches storage through a cursor can pay the check earlier. Forcing a fresh check on one key took 2.16 µs versus 0.22 µs before, once per class per worker.

Temporary probes compared identical rows against `914789ee8`. PHP 8.5.13, CLI OPcache on, file update protection zero, JIT off. Seven pairs of fresh processes alternated order on one CPU. Each process took five 50 ms samples for storage and five 45 ms samples for paging. The storage cases use eight fields. Cursor queries use a connection that immediately returns two rows for a page of one.

| Operation | Before (µs) | After (µs) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | ---: | ---: |
| No casts or timestamps | 0.75 | 0.08 | 0.75–0.78 / 0.08–0.08 | -216 |
| Four scalar casts | 0.81 | 0.57 | 0.80–0.83 / 0.56–0.58 | -216 |
| New model with those casts | 1.08 | 0.81 | 1.06–1.11 / 0.80–0.82 | -216 |
| Formatted date and datetime | 11.02 | 11.24 | 10.91–11.36 / 10.46–11.55 | 0 |
| Float, date and datetime | 10.83 | 10.84 | 10.64–11.33 / 10.02–11.06 | 0 |
| Fill and prepare one insert | 6.34 | 6.06 | 6.30–7.09 / 5.99–6.14 | -216 |
| Prepare 50 rows | 283.39 | 267.86 | 281.36–287.57 / 262.02–283.51 | 0 |
| Cursor query | 50.35 | 50.63 | 49.80–52.06 / 50.16–52.73 | 0 |
| Cursor query and page array | 81.69 | 70.82 | 79.87–85.37 / 69.75–74.14 | 0 |
| Custom key getter, query | 50.08 | 51.77 | 49.79–51.99 / 50.38–55.89 | +752 |
| Custom key getter, query and page array | 95.33 | 84.61 | 93.27–97.66 / 81.65–88.80 | +752 |

With a custom key getter, preparing a single ID on a fresh model took 0.44 → 0.67 µs. This includes resolving its cast. The ranges for filling and preparing complete inserts overlapped. Both models benefit from [collecting cursor parameters in one pass](../QueryBuilder/results.md#cursor-parameters) when returning the page.

## Buffered reads and SQL compilation

[query.php](query.php) measures PHP work without network or server time. The connection returns one buffered row immediately. Compiler cases run separately. `compile-list` binds a tenant and 100 IDs individually. `compile-array` and `compile-typed` send the IDs as one inferred or explicitly typed array.

Compared `2ff41ae59` with the buffered read and compiler changes, using the same script in independent worktrees. PHP 8.5.13, CLI OPcache on, file update protection zero, JIT off. Seven fresh process pairs alternated order on one CPU. Times are the median and range of process medians, each from five 65 ms samples. Heap is the peak added by one warm operation in bytes.

| Scenario | Before (µs) | After (µs) | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| `options` | 0.224 (0.222–0.233) | 0.023 (0.023–0.024) | 192 | 0 |
| `result` | 9.796 (9.514–9.877) | 8.530 (8.113–8.657) | 3,832 | 3,424 |
| `result-callbacks` | 11.691 (11.423–12.303) | 10.638 (10.293–11.084) | 4,936 | 4,600 |
| `result-page` | 19.250 (18.992–20.116) | 16.787 (16.533–17.557) | 5,336 | 5,144 |
| `result-fill` | 51.302 (50.397–51.879) | 48.903 (48.094–50.387) | 13,328 | 12,944 |
| `eloquent-result` | 9.964 (9.653–10.161) | 8.647 (8.342–8.789) | 2,432 | 1,560 |
| `compile-count` | 2.326 (2.293–2.447) | 0.653 (0.644–0.673) | 1,432 | 696 |
| `compile-tenant` | 5.232 (5.158–5.340) | 3.076 (3.016–3.147) | 2,376 | 1,512 |
| `compile-page` | 9.078 (8.932–9.171) | 4.519 (4.400–4.622) | 3,352 | 2,376 |
| `compile-list` | 204.243 (200.666–206.965) | 128.537 (125.316–131.684) | 115,048 | 95,112 |
| `compile-array` | 85.557 (84.357–86.913) | 51.432 (49.862–52.833) | 10,048 | 9,936 |
| `compile-typed` | 57.656 (57.079–58.366) | 58.747 (56.606–59.530) | 10,144 | 10,144 |
| `compile-comment` | 5.469 (5.432–5.587) | 5.320 (5.119–5.489) | 2,376 | 2,008 |
| `compile-mixed` | 15.981 (15.897–16.767) | 15.793 (15.188–16.327) | 6,664 | 6,552 |

Typed arrays, comments and mixed bindings had overlapping time ranges. The lexer keeps its full token stream for these statements. The positional scan skips ordinary SQL text and uses the same quote handling. Neither path retains SQL or bindings between calls.

A separate check building a tenant query and compiling its bindings took 17.50 → 13.79 µs. Calling `Result::mapRows()` directly to reverse one row took 0.542 → 0.563 µs, or 0.536 → 0.566 µs with the trees swapped. It now delegates to the same metadata copy method as both builders. That adds one call per collection. Neither builder passes a closure to `mapRows()` anymore.

In a separate 10,000-row check, a custom processor and a callback each replaced every row. Holding the original buffer through the callback raised peak heap from 9.44 to 13.87 MB. Releasing it before the callback kept the peak at 9.44 MB. With an Eloquent callback mapping models to arrays, peak heap fell from 16.67 to 16.00 MB.

## Initial measurements

Historical package-maintainer measurements accompanying [benchmark.php](benchmark.php).

Measured with PHP 8.4.23, Swoole 6.2.2, libcurl 8.5, and ClickHouse 26.8.2.7 on a six-vCPU development VM. The dedicated server had a two-CPU/2 GiB limit, without the lean development profile. Server CPU includes its background work.

For complex 10,000-row operations, four concurrent workers, and 20 operations per worker:

| Mode | Rows/second | p50 / p95 / p99 (ms) | Client / server CPU (seconds) | Client peak (MiB) |
| --- | ---: | --- | --- | ---: |
| Buffered | 151,465 | 260 / 442 / 483 | 4.79 / 2.93 | 76 |
| Raw buffered | 179,675 | 211 / 369 / 462 | 3.94 / 2.89 | 94 |
| Streamed | 163,225 | 243 / 408 / 432 | 4.39 / 2.86 | 22 |
| Raw streamed | 207,737 | 190 / 277 / 309 | 3.34 / 2.72 | 22 |
| Synchronous insert | 158,981 | 247 / 300 / 322 | 4.86 / 6.14 | 44 |
| Raw synchronous insert | 390,678 | 97 / 149 / 182 | 1.15 / 3.96 | 56 |
| Awaited async insert | 104,403 | 383 / 432 / 462 | 4.52 / 3.41 | 44 |
| Raw awaited async insert | 172,441 | 228 / 270 / 286 | 1.10 / 3.57 | 56 |

Streaming held the client at 22 MiB as results increased from 1,000 to 10,000 rows; buffering intentionally grew with retained results. Synchronous scalar ingestion at four workers increased from about 29,000 rows/second with 100-row batches to 464,000 with 10,000-row batches. Complex 1,000-row reads reached about 103,000 rows/second at four workers and 124,000 at sixteen, while median latency rose from 37 to 126 ms: increasing concurrency past the server's capacity isn't free throughput.

The initial encoder pass removed repeated column-name escaping, unnecessary scalar normalization checks, and repeated fixed Map-label encoding, and added an integer fast path. A six-pass CPU comparison over 100,000 rows reduced combined preparation/encoding time by about 29–46% across scalar, complex, Unicode, binary, and pair-Map shapes, with byte-identical output. These historical end-to-end runs included batch construction inside the timed window; the current fixture excludes it.

Sustained runs covered 1,200 operations per mode at four workers. Client memory stayed bounded, and container memory remained within its limit; reported container values are start/end working memory, not a sampled peak. A header-only network capture of 400 warmed reads found one POST per query and no new connections after warmup. Initial version checks and setup/cleanup requests were counted separately. Use the fixture's CPU, latency, memory, and pool statistics to repeat these checks on deployment hardware and representative application rows.

## Whole-row encoding and upload compression

Measured on October 11, 2026 with PHP 8.4.25, Swoole 6.2.2, libcurl 8.5, and ClickHouse 26.8.2.7 on the same six-vCPU VM. The dedicated test container had four CPUs and 2 GiB of memory, with the fixture's `max_threads=2`. CLI OPcache was disabled. No tests or competing benchmark jobs ran during these comparisons.

The following are medians of five runs per variant, alternating which variant ran first. Each run used four workers and 30 operations per worker. Batches were prepared before timing, and every acknowledged row was counted afterwards. The baseline used the original two encoder classes with the same current fixture and remaining package code. These runs retained Testbench's debug query recorder; the fixture now disables it. Its measured cost was about 2 µs/query, too small to affect the conclusions here.

| Synchronous insert shape | Rows/batch | Before rows/s | After rows/s | Before / after client CPU (ms/batch) | Peak allocation, both (MiB) |
| --- | ---: | ---: | ---: | --- | ---: |
| Scalar | 10,000 | 544,759 | 624,068 | 17.60 / 14.82 | 46 |
| Complex | 10,000 | 178,919 | 318,909 | 54.89 / 29.92 | 46 |
| Unicode | 1,000 | 278,108 | 276,616 | 3.13 / 3.30 | 32 |
| Unicode, longer batch | 10,000 | 463,045 | 456,914 | 20.77 / 20.93 | 46 |
| Binary | 1,000 | 223,491 | 240,104 | 4.13 / 3.85 | 32 |

The complex workload gained 78% throughput with 45% less client CPU. Unicode-only rows were effectively flat: the longer batch's CPU difference was under 1%, within the observed variation. The gain depends on row shape; native encoding is not universally faster. Earlier exploratory runs with five-column date/Map rows also reproduced the gain with CLI OPcache enabled (276k to 382k rows/s), but included batch construction and are not directly comparable to this table.

The Parquet fixture generated a 270,237-byte file. Using the same five-run method and 10,000 rows per operation:

| Upload compression | Rows/s | Client CPU (ms/batch) | p50 / p95 (ms) | Peak allocation (MiB) |
| --- | ---: | ---: | --- | ---: |
| Automatic gzip | 989,176 | 9.20 | 39.85 / 50.85 | 32 |
| Disabled | 1,839,056 | 2.08 | 20.24 / 31.30 | 30 |

Disabling gzip saved 77% client CPU and increased local throughput by 86%. An earlier generated Parquet sample shrank only 0.6% under gzip. This is why `compressUploads(false)` is explicit and per query; automatic gzip remains useful for compressible text and remains the default. Network bandwidth and file contents can change the tradeoff.

## Read costs and other experiments

A CPU-time Excimer profile before the fixed-pattern correction below sampled 4,000 warmed bound point reads per variant at a 100 µs interval. Package reads used 0.90 ms client CPU per query against 0.51 ms for the raw multipart baseline; median wall times were 8.01 and 6.58 ms. The profiling server had two CPUs. These are diagnostic runs, not production latency promises.

Native work and coroutine switches can be charged to the next sampled PHP frame. The frame percentages therefore do not reliably divide the request's CPU cost, including outside the callbacks. The profile served as a lead for inspecting `readFailure()`, not as proof of the cost of individual PHP methods.

Inspection of `readFailure()` found that each response's random exception tag created a single-use regex, including on successful queries. Isolated pattern matching cost about 10 µs with unique patterns and JIT versus 0.15 µs with a reused pattern. A fixed pattern now captures the trailer tag and compares it exactly with the header, removing repeated compilation and worker-wide PCRE cache churn without changing error detection.

Five alternating unprofiled runs of the maintained bound-read fixture, each with one worker and 1,000 one-row queries on the two-CPU service, compared only the old and fixed-pattern Transport. Median client CPU fell from 0.842 to 0.794 ms/query (about 6%); p50 latency was 5.85 versus 5.77 ms, and peak PHP allocation stayed at 30 MiB. These are a separate comparison from the diagnostic profile above.

To separate the remaining costs, a local Swoole HTTP server returned a fixed three-column ClickHouse response, without involving ClickHouse. With debug mode disabled and CLI OPcache off, each result below is the median client CPU per bound point read from three rounds of 2,000 operations. Ranges cover two independent runs of the harness; stub-transport cases used 5,000 operations per round.

| Path | Client CPU (µs/query) |
| --- | ---: |
| Raw curl, native multipart and PHP write callback | 193–195 |
| Direct `Transport::send()`, including compilation and multipart encoding | 245–253 |
| Transport in a child coroutine without joining | 255 |
| Transport after a plain deferred resume | 280 |
| Transport through `ChunkStream`, including child and join | 298–304 |
| Full query-builder `get()` | 443 |
| Stub transport: `ChunkStream` with a trivial producer | 4.5 |
| Stub transport: `selectResult()` | 69 |
| Stub transport: query-builder `get()` | 118 |

The stub removes network and curl work, isolating roughly 118 µs above the transport, including about 49 µs for the query-builder path. Direct transport adds about 52–58 µs over raw curl. A plain deferred resume added about 35 µs CPU and 1.13 ms wall time; a child without joining added about 11 µs CPU. These separate measurements are not an additive accounting of every instruction, but show why another PHP cache or decoder mechanism was not justified. The underlying native cause of the deferred-context CPU difference has not been traced.

Separate local reproductions identified two Swoole 6.2.2 timer defects: hooked curl turns an immediate timeout into a 1 ms timer, and a timer started after a deferred resume can wait an extra timer cycle. The raw baseline pays the first cost too; the joined producer also encounters the second. Together they added about 2.2 ms in the isolated reproductions, explaining part, not all, of the package's point-read latency. The deferred-context measurement also accounts for part of the observed CPU gap, without proving that the timer defect causes that CPU cost. The package retains correct producer cleanup and joining rather than working around these defects.

The broader exploratory pass also exercised Eloquent hydration and insert preparation, external tables, raw formats, pagination, wide results, compression-threshold boundaries and slow stream consumers. Its single-node scalability checks included:

| Check | Observation |
| --- | --- |
| Verified HTTPS keep-alive | 2,000 warmed requests; no new connections |
| Sustained short queries | 16,000 queries; 26 MiB peak allocation, 2 MiB retained after warmup, no extra coroutines |
| Pool contention | 16 workers sharing four slots; all slots returned idle, no remaining waiters |
| Repeated early stream close | 1,200 cancellations; bounded allocation and no extra coroutines |
| Socket cleanup | Descriptor count returned to its baseline after the outer coroutine ended |
| Schema metadata | 22, 202 and 1,002 objects each required two requests; client CPU grew approximately linearly |
| Portable schema dump | 202 objects; five requests and 30 MiB peak allocation |

These checks used temporary diagnostic harnesses, not additional maintained benchmark modes. They do not establish distributed-cluster capacity. The generated-row workload yielded from a prebuilt array, so it measured that path's CPU rather than fully lazy input-generation memory; native streaming tests cover generated large inputs. The maintained fixture above covers the repeatable read and ingestion comparisons.

Smaller experiments measured:

| Experiment | Observation |
| --- | --- |
| Per-column decoder closures | About 1% faster on ordinary large reads and 8% on a wide synthetic result |
| Model cast-classification cache | Date-heavy insert CPU without / with cache: 65.234 / 65.097 ms per batch |
| Type parsing | Roughly 0.6–6.7 µs per declaration, depending on complexity |
| Native encoding attempted on every binary row | Existing encoder / repeated native attempts: about 5.8 / 14.2 ms per 1,000 rows with an invalid byte near each row's end |
| Encoder chunk coalescing | About 0.6 ms saved per 10,000 rows |
