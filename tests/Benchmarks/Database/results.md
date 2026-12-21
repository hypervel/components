# Database lease measurements

An ended database connection no longer waits for PHP's cycle collector, so a request that uses the database leaves nothing for it. Before, the collector ran once per 2,000 such requests, and each run walked everything the worker holds: 1.3 ms in a bare application, 19 ms with 100,000 held objects and 165 ms with 1,000,000, with every coroutine in the worker stopped while it ran.

## What changed

- When a lease ends, its connection drops what tied the two together: both grammars, which point back at the connection, the reconnector, and the handles or resolvers that reach the lease. The connection, its lease and their closures are then freed as soon as the coroutine lets go of them.
- A connection whose slot is already connected receives the open handles directly. The lease builds its resolvers only when the connection has to borrow a session again.
- A `LeasableConnection` driver's resolver closure holds its lease weakly.

## Method

Measured December 10, 2026, on an idle Linux x86-64 machine with six logical processors reporting Intel Core i7-7700 at 3.60 GHz. PHP 8.4.28, CLI OPcache enabled, JIT disabled, each process pinned to one core.

- Before: components `9d956ec46`, running this revision's `benchmark.php`.
- After: the same code with the changes above.
- Both worktrees had independent installs with equal dependency versions.

```shell
taskset -c 2 php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Database/benchmark.php --samples=1 --concurrency=1 --queries=0 --held-objects=N
```

Each process measured one sample of 10,000 requests that resolve the connection and end. Each figure is the median of five processes per revision, seven with no held objects, alternating which revision ran first.

## Results

| Held objects | Time per request, before → after | Change | Range before / after | Collector runs | Collector time | Peak heap |
| ---: | --- | ---: | --- | --- | --- | --- |
| 0 | 22.93 → 22.64 µs | −1.3% | 22.45–27.53 / 22.42–23.57 | 5 → 0 | 6.5 ms → 0 | 11.7 → 7.9 MB |
| 100,000 | 31.71 → 22.88 µs | −27.9% | 31.19–32.90 / 22.29–24.33 | 5 → 0 | 92.8 ms → 0 | 98.7 → 94.3 MB |
| 1,000,000 | 105.08 → 22.71 µs | −78.4% | 103.50–106.55 / 22.28–23.84 | 5 → 0 | 823.1 ms → 0 | 876.8 → 865.1 MB |

Collector time is the total for the sample's 10,000 requests. Before, the collector freed 49,825 objects per sample, five per request; after, none.

With nothing held, the time per request is level: the ranges overlap. The gain is the collector run that no longer happens. Its cost grows with what the worker holds, because a run walks everything its garbage can reach, and a dead connection reached the container.

Counted per request through the HTTP kernel, with the collector off for 500 requests and then run once: a plain, session, validation, view and cache request left it nothing before or after. A select, a model query, an eager load and a transaction each left five objects before and none after.

## Reverb subscriber

A Reverb listener that queried the database held its session while waiting for the next message. With one pool slot, a second coroutine timed out. Returning idle sessions when the buffer empties let the second query finish while the subscriber was still waiting. A weak reference also confirmed that both Reverb and the Redis callback API released the last message before waiting.

Time per burst in `subscriber.php`, comparing `d586bf5dc` with the subscriber changes. PHP 8.5.13, CLI OPcache on, file update protection zero, JIT off, pinned to CPU 2. Medians and ranges across ten alternating pairs of fresh processes, one 120 ms target sample per scenario.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `plain-1` | 1,296.8 | 1,539.3 | 1,230.2–1,474.7 / 1,508.2–1,641.4 | 0 |
| `plain-100` | 58,359.7 | 59,594.4 | 56,539.1–61,405.6 / 58,732.8–63,353.9 | 0 |
| `query-1` | 10,076.0 | 22,048.0 | 9,727.9–10,509.7 / 21,155.0–24,145.8 | +352 |
| `query-100` | 859,743.0 | 909,225.6 | 828,295.5–932,703.9 / 885,589.1–1,083,424.3 | +352 |

For isolated messages the extra work cost about 0.24 µs without a query and 12 µs with a query. The latter includes returning and borrowing the session. When both versions returned it after each burst, one query took 22.2 and 22.5 µs. The ranges overlap for both 100-message cases. Returning the session after every message, even with more buffered, took 1.92 ms for 100 queries in a separate trial.

## Checking for idle sessions while streaming

Compared `ConnectionResolver::releaseIdleConnections()` at `56462d1c6` with a direct lookup in the current Swoole coroutine. A detached lease has already returned its physical session. These checks run before streamed writes and provider waits. They exclude pool and network I/O.

| Coroutine state | Median ns before → after | Ranges before / after |
| --- | ---: | --- |
| No leases | 81 → 57 | 78–89 / 56–71 |
| One detached lease | 129 → 106 | 126–166 / 102–113 |
| Four detached leases | 198 → 172 | 194–247 / 166–195 |

Ten alternating process pairs on CPU 2, one 120 ms sample per case, PHP 8.5.13, Swoole 6.3.1, CLI OPcache on, file update protection zero and JIT off. No additional peak heap. See the [combined HTTPS measurements](../HttpTransport/results.md#reading-streamed-chunks).
