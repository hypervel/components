# HTTP request benchmarks

This developer-only harness times whole requests inside one process. Each request goes through the real `Server::onRequest()` in a coroutine of its own: the request bridge, the kernel and its global middleware, the router, the route's middleware, the action, and the response bridge. It shows what a change costs or saves across a request, including in code outside the change's own benchmark. It is not an application command or part of the PHPUnit suite.

See [recorded measurements](results.md).

Run from the components root on an idle machine:

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Http/benchmark.php
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Http/benchmark.php --scenarios=request-plain,request-chirps-page --json
```

The script builds each Swoole request by parsing raw bytes, as a connection delivers them, and hands the server a response that sends nothing. It creates a temporary SQLite database with 10 authors and 200 chirps, the data of the public chirps workload, and removes it when it finishes. Before timing, it sends each request once and checks the status and body, since a request that fails early would look like a fast one.

`--scenarios` accepts comma-separated names. `--samples` sets the number of timed samples (default 7) and `--sample-ms` their length (default 200); `--operations` fixes the loop count instead. The table shows nanoseconds per request (median, minimum and maximum of the samples) and the peak heap one request adds. `--json` prints the same figures as JSON.

## Coverage

| Scenario | Purpose |
|---|---|
| `request-plain` | A GET with five headers and one query parameter to a closure route that returns an array |
| `request-browser` | The same route with a browser's 17 headers, cookies and forwarded headers |
| `request-json-post` | A JSON POST with a bearer token to a closure route |
| `request-json-list` | A POST with a JSON list of 100 strings |
| `request-custom` | A GET with a host and 24 custom headers |
| `request-cors` | A GET with an `Origin` header to a closure route under `cors.paths` |
| `request-components` | A GET rendering ten class-based Blade components with five public helper methods each |
| `request-web` | A returning visitor’s GET through the `web` group with encrypted session and XSRF cookies, an array-backed session and a Blade form that renders the visitor’s name, current URL and CSRF token |
| `request-chirps-page` | The public chirps workload's page request: a controller action in the `api` group that returns `Chirp::with('author')->orderByDesc('id')->paginate(50)` as JSON |
| `request-resources` | Return the latest 50 chirps with their authors through `JsonResource::collection()` |
| `request-json-api` | Return the latest 50 chirps as JSON:API resources with only their text field, author identifiers and ten included authors |
| `request-chirp` | The workload's single-chirp request: a controller action with a route parameter that returns `Chirp::with('author')->find($id)` |
| `request-direct`, `request-bound` | Fetch the same chirp without its author, using `findOrFail` in the controller or implicit model binding in the `api` group |
| `request-links` | Generate 20 links to the named chirp route and return them as JSON without querying the database |

The `bridge-plain`, `bridge-browser`, `bridge-json-post`, `bridge-json-list` and `bridge-custom` cases time only request construction from the same parsed inputs. `response-0` and `response-20` time sending a prepared JSON response with its default headers and with 20 extra headers.

With CLI OPcache enabled, use `opcache.file_update_protection=0` so PHP caches freshly compiled templates. The harness checks the compiled form, outgoing cookies and saved session before timing.

## What it leaves out

Nothing crosses a socket: there is no database wire, no response compression and no write to a client, and requests run one at a time. Swoole's SQLite hook is off while requests run. Inside a coroutine it sends every row step to a thread pool, which would bury what the framework itself costs. Use a request benchmark against a real server and database for those parts.

## Comparing revisions

Run the same script in independently installed baseline and modified worktrees with the same PHP build and settings. Start a new process for each run, alternate which worktree goes first, and compare the medians of at least five runs each.

## Telescope recording

Set `BENCHMARK_TELESCOPE=1` to enable the provider and its default watchers. Each request includes deferred storage in the temporary SQLite database. The warmup checks the stored requests, queries and model counts. Use a memory-backed temporary directory for both revisions to keep disk sync time out of the comparison.

```shell
TMPDIR=/dev/shm BENCHMARK_TELESCOPE=1 taskset -c 2 php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Http/benchmark.php --samples=3 --sample-ms=40 --scenarios=request-plain,request-chirps-page,request-chirp,request-browser,request-web,request-json-post --json
taskset -c 2 php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Http/telescope.php --samples=3 --sample-ms=40 --json
```

The second command isolates individual watcher operations. The deep stack case adds 30 ignored frames. The hydration case counts repeated reads of one model class. The write cases build and store one untagged entry (`write-0`), one tagged entry or 100 tagged entries. Each tagged entry has two tags. The in-memory database rolls back after each sample.

## Sentry

Set `BENCHMARK_SENTRY` to `default` for error reporting with tracing disabled, `unsampled` for a zero sample rate or `sampled` to record every request. The SDK runs with a local transport that counts transactions and spans without keeping events or sending them over the network. The warmup verifies that only sampled requests produce transactions.

```shell
TMPDIR=/dev/shm BENCHMARK_SENTRY=sampled taskset -c 2 php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Http/benchmark.php --samples=3 --sample-ms=40 --scenarios=request-plain,request-chirps-page,request-chirp,request-browser,request-json-post --json
```

In sampled mode, use `--scenarios=sentry-cache,sentry-transaction,sentry-fetch-plain,sentry-fetch-browser,sentry-fetch-json-post` to isolate a cache hit's tracing callbacks, an in-memory SQLite transaction with one logged query, and PSR-7 conversion of the three requests. The parent span has no recorder so repeated samples do not fill the SDK's span buffer.

## OpenTelemetry

Leave `BENCHMARK_OTEL` unset for the baseline. Use `disabled` to register the provider with the SDK disabled, `metrics` for metrics alone, `traces` for sampled traces alone, or `sampled` and `unsampled` to collect metrics with all or no requests sampled.

```shell
TMPDIR=/dev/shm BENCHMARK_OTEL=sampled taskset -c 2 php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Http/benchmark.php --samples=3 --sample-ms=40 --scenarios=request-plain,request-chirps-page,request-browser,request-chirp,request-json-post,request-components --json
taskset -c 2 php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Http/opentelemetry.php --samples=3 --sample-ms=40 --json
```

Warmup checks server span counts and metric output. Sampled runs include draining the SDK's span queue to an in-memory exporter every 64 requests or at the end of a shorter block. Metrics are collected outside the timed loop. Logs and counters that require a listening server are off.

The second command isolates HTTP attributes, log context, database attributes, query text and coroutine context. The query cases use zero, one or 40 fields and add a changing ID to nonempty queries. Capture enables query strings and one header in each direction.
