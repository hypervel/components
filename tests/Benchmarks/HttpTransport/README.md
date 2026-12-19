# HTTP transport benchmark

This developer harness compares the public HTTP client against separate local origins. TLS verification stays enabled. It measures cold startup and repeated bursts, named and default transport reuse, buffered requests, Inertia SSR, incremental event delivery and slow consumers. Results describe local workloads and aren't CI thresholds.

Measurements cover [buffered HTTP and Inertia SSR](native-results.md), [receive-buffer copying](results.md) and [pausing reads at the buffer's high-water mark](high-water-results.md).

Run measurements on an idle machine. Use independently installed baseline and modified worktrees with identical dependencies, PHP settings, opcache, JIT and GC. Copy this harness into an older checkout when necessary; do not change its production source.

## Buffered transfers and Inertia SSR

Run the Node origin from an application with `@inertiajs/react`, `react` and `react-dom` installed. Set `root` to the absolute path of this components checkout. The origin prints two loopback ports, HTTP followed by HTTPS. It renders `/render` through Inertia and React's `renderToString`. The other routes echo a payload or deliberately end a response early.

```shell
tls="$root/tests/Integration/HttpServer/Fixtures/Tls"
node --input-type=module - "$tls/server.crt" "$tls/server.key" \
  < "$root/tests/Benchmarks/HttpTransport/Fixtures/origin.mjs"
```

In the components checkout, substitute the HTTP port and run:

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable \
  tests/Benchmarks/HttpTransport/buffered.php --endpoint=http://127.0.0.1:PORT \
  --ssr --swoole --bytes=256 --requests=512 --concurrency=8
```

Use `--check` for a single untimed request. Omit `--swoole` to measure the default transport. Each SSR call configures the real `inertia-ssr` connection in its own coroutine. Omit `--ssr` for a buffered POST. For HTTPS, use the second port and pass `--ca=tests/Integration/HttpServer/Fixtures/Tls/ca.crt`.

Use `--delay=2` for a two-millisecond server wait, `--alternate=URL` to alternate origins, `--copies=5` to return five copies of the message, `--truncated` for a failed transfer or `--sentry` to include the Sentry HTTP integration. The client verifies transport selection, propagation and response content. Compare the output digest across processes. Truncated responses must fail and have no digest or returned connection ID.

The first sample covers one cold burst. The following `--samples` batches run on the same worker. Reports include client CPU, throughput, request latency, connections, heap, RSS, descriptors and GC. Connection IDs come from the Node socket, so a reused handler that reconnects still counts as a new connection. Stop the origin after the comparison.

## Streaming and buffered event delivery

Create a temporary certificate trusted only by the benchmark client:

```shell
mkdir -p /tmp/hypervel-http-benchmark
openssl req -x509 -newkey rsa:2048 -nodes \
  -keyout /tmp/hypervel-http-benchmark/key.pem \
  -out /tmp/hypervel-http-benchmark/ca.pem -days 2 \
  -subj '/CN=127.0.0.1' -addext 'subjectAltName=IP:127.0.0.1'
php tests/Benchmarks/HttpTransport/Fixtures/server.php \
  /tmp/hypervel-http-benchmark/ca.pem /tmp/hypervel-http-benchmark/key.pem
```

The origin listens on an automatically assigned loopback port and prints `READY <port>`. Keep it running in a separate terminal, then use that port below. Stop it when measurements finish and remove the temporary certificate and key.

```shell
php -d opcache.enable_cli=1 -d opcache.jit=disable \
  tests/Benchmarks/HttpTransport/benchmark.php \
  --endpoint=https://127.0.0.1:PORT --ca=/tmp/hypervel-http-benchmark/ca.pem \
  --requests=256 --samples=1 --concurrency=8 > /tmp/http-benchmark.json
```

Alternate baseline/current order within each scenario for at least ten pairs and report median and spread. Each process reports its initial cold burst separately; that burst includes lazy PHP initialization as well as new TLS connections. Measured samples follow that warmup. Throughput includes the configured gap between bursts. CPU measures the client process, excluding the separate origin.

Useful scenarios:

| Scenario | Options |
|---|---|
| Paced events | Defaults: 32 events of 128 bytes, 1 ms between events, 5 ms between bursts |
| Unpaced response | `--pace-us=0` |
| Serial warm reuse | `--concurrency=1 --pace-us=0` |
| Default transport | `--unnamed` |
| Ordinary buffered request | `--buffered` |
| Slow consumer, 1 MiB per response | `--chunks=256 --bytes=4096 --pace-us=0 --consumer-us=1000` |
| Sustained high concurrency | `--concurrency=128 --requests=512 --samples=10` |

The default reader is `Response::lines()`. On older StreamHandler implementations it can withhold paced events until the response finishes. Compare that API behavior directly, but do not describe its lower CPU as equivalent incremental delivery. `--bytewise` reproduces the byte-at-a-time reader used by applications to avoid that batching; compare baseline bytewise delivery with current `lines()` separately. The origin emits complete ASCII SSE records, and the harness checks their count and length.

Reports include start-to-first-event and complete-request p50, p95 and maximum latency, client CPU, throughput, actual peak client and origin requests, and distinct/new connection IDs assigned by the origin at accept time. Both named and default streaming transports can retain 32 idle connections, so larger bursts still create new connections; this does not cap active requests. Buffered requests retain up to 256 idle easy handles by default, controlled by `max_idle_handles`. The `--unnamed` mode remains useful when comparing older checkouts where default requests did not share a transport. Handle counts are not physical connection counts. Per-request credentials change to exercise transport reuse without retaining a single credential identity.

Linux `/proc` supplies current RSS and open descriptors before and after each sample and after explicit handler cleanup. On the measured Linux build, each idle streaming transport retains three descriptors: a connection socket and both ends of a wakeup pipe. Include this cost when comparing retention bounds and sizing worker descriptor limits. Heap peaks and GC counts cover the client. The latency arrays and cumulative set of observed connection IDs also consume memory; account for that bookkeeping when comparing samples rather than treating total process memory as transport-only allocation. No collection runs inside the measured request loop. Keep raw reports outside the repository, and do not turn timing values into test assertions.
