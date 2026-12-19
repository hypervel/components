# Buffered HTTP and Inertia SSR

Swoole improved throughput most when one PHP worker sent concurrent HTTP/1.1 requests to a fast local service. With a single request and a 2 ms server wait, neither client had a consistent throughput advantage. These measurements include Hypervel's normal deadlines, child coroutine, statistics and middleware.

## Warm results

Each change is the median of ten paired percentage changes from current cURL to explicit Swoole. Brackets give the full range. The [complete measurements](native-metrics.md) include cold bursts, latency, CPU, heap, process memory, descriptors, GC and socket reuse for every client and workload.

| Workload | Concurrent | Throughput change | CPU per request change |
|---|---:|---:|---:|
| HTTP, 256 bytes | 32 | +34.3% [+11.6, +39.4] | −25.5% |
| HTTPS, 256 bytes | 32 | +21.6% [+7.9, +35.8] | −17.8% |
| SSR, 256 bytes | 8 | +21.8% [+2.2, +37.1] | −18.0% |
| SSR, 256 bytes | 32 | +32.3% [+21.5, +44.4] | −24.4% |
| SSR, 64 KiB | 32 | +11.8% [+1.4, +24.5] | −9.9% |
| SSR, 2 ms wait | 1 | −0.4% [−6.2, +5.0] | −6.7% |
| SSR, 2 ms wait | 32 | +30.3% [+7.7, +44.9] | −23.6% |
| Alternating HTTP and HTTPS | 8 | +19.8% [+5.5, +28.4] | −16.8% |

A second set of ten rounds after the SSR configuration and request cleanup changes gave +20.8% [+4.9, +30.6] for small pages at eight concurrent renders. At 32, the gains were +31.8% [+20.2, +55.5] for small pages and +9.9% [−0.2, +16.1] for 64 KiB pages. All warmed SSR cases reused their sockets.

The median across the 32 primary workloads for current cURL versus baseline was +0.5% throughput and −0.4% CPU per request in the first warm sample. Cold changes were −0.2% for both. Changing only Guzzle from 8.8.1.1 to 8.8.1.2 gave −0.2% warm throughput [−7.6, +6.9] without Sentry and −0.6% [−7.3, +8.9] with it. No consistent regression appeared.

## Reuse and memory

At 32 concurrent small SSR requests, both clients reused all 32 sockets. Swoole used 42 open descriptors versus 106 for cURL. Its idle PHP heap was 12.04 versus 7.90 MiB, while total RSS was 78.6 versus 79.8 MiB. With 64 KiB pages, peak PHP heap was 22.55 versus 12.20 MiB and RSS was 89.7 versus 85.2 MiB. The mixed workload opened eight more sockets on warm cURL and none on Swoole.

Swoole retains the allocation of its largest response on each idle client. At exactly 1 MiB, all eight sockets were reused. First warm throughput improved 28.5% [20.1, 40.4] and median RSS stayed at 91 MiB across six batches. At 1.25 MiB each native request opened a new connection. First warm throughput fell 27.0% [−30.5, −21.9].

To isolate that cost, the retention comparison repeated the 1.25 MiB case with a 2 MiB cutoff as well. Taking the median of twelve warm batches per process before pairing, reopening was 16.1% slower than cURL [−22.7, −10.5]. Reuse was 27.8% faster than cURL [+17.5, +42.9] but kept RSS at 93.1 MiB versus 80.9 MiB for cURL. Raising the cutoff doubles the response data that 32 idle clients can retain before eviction.

Closing sockets does not guarantee an immediate drop in RSS. With reopening, final RSS ranged from 77.6 to 117.0 MiB. A separate 64-batch run finished with 116.9–119.0 MiB over the last 16 batches. The harness retains sample reports and socket IDs. PHP heap rose from 7.87 to 8.29 MiB over 4,096 warm transfers, with ten descriptors between batches and seven after cleanup. No timed sample triggered GC.

## Reproduction

Follow the [harness instructions](README.md#buffered-transfers-and-inertia-ssr). The comparison used Linux on an Intel Core i7-7700, PHP 8.5.14 with CLI opcache, JIT disabled, file update protection zero, 768 MiB memory limit and Swoole 6.3.2. The client ran on CPU 4 and the separate Node 26.15.1 origin on CPU 2 with Inertia React 3.7.1 and React 19.3.0. Use the fixture CA for every client. The renderer runs a small React page through Inertia. Payload sizes describe the message inside the page, excluding JSON and markup.

Run each comparison ten times, reversing the client order each round. Start a fresh PHP process per client. Compare the output digests across clients. The cold sample includes one burst and lazy initialization after application boot.

- Use components `30fde11bc` with Guzzle 8.8.1.2 as `baseline`, then the modified checkout with identical dependencies as `curl` and with `--swoole` as `swoole`.
- For each of HTTP, HTTPS and HTTP Inertia SSR, use concurrency 1, 8 and 32. Run 512 requests with 256 bytes, 128 with 65,536 bytes and a separate 256-byte case with `--delay=2` (`wait`, 128 requests at concurrency 1 and 512 otherwise).
- Remaining cases use concurrency 8. Use 512 HTTP requests of 256 bytes for `mixed` with `--alternate` pointing to HTTPS. Use 128 with `--truncated` for early EOF. Every truncated transfer must fail.
- For `large`, use HTTP with `--bytes=262144 --requests=64 --samples=6 --copies=5`. For `boundary`, change only the copies to four.
- For `fork` and `sentry`, use 512 HTTP requests of 256 bytes, adding `--sentry` only for the latter. Compare baseline with Guzzle 8.8.1.1 (`guzzle`), then `baseline` and `curl`. The origin reports whether it received the expected trace.
- For `retention`, use `large` with twelve samples. Compare `curl`, `swoole` and an experimental `swoole` with only `MAX_IDLE_RESPONSE_SIZE` raised to 2 MiB (`reuse`). The experiment loaded a copy via PHP's `auto_prepend_file`, with one extra descriptor from startup through cleanup. Every process ended three descriptors below its pre-burst count.
