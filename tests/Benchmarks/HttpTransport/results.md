# Native receive-buffer measurements

Measured on October 15, 2026, using the unchanged [HTTP transport harness](README.md) at `41d8bff2a`. The comparison substitutes only `CurlStreamingBody` from baseline `c5303a340`; both processes use the same installed dependencies. It isolates receive-buffer copying, without AI response aggregation or lifecycle changes.

The revised body drains each received buffer once and keeps an offset into the resulting string. A small read no longer copies the entire unread remainder.

## Method

PHP 8.4.25, Swoole 6.3.0RC1, CLI OPcache enabled and JIT disabled. A separate local HTTPS origin supplies complete SSE records, with TLS verification enabled. Each case has ten alternating fresh-process pairs, a warmup and two measured samples per process. Samples contain four requests at concurrency two, with no gap between bursts. Both sides use `--bytewise`.

The host was Linux x86-64 on an Intel Core i7-7700 at 3.60 GHz with six logical CPUs exposed.

The small case uses `--chunks=32 --bytes=128 --pace-us=1000`. The large case uses `--chunks=256 --bytes=4096 --pace-us=0`. Response count and contents are checked. CPU covers the calling PHP process, not the origin. Values are medians of process sample medians; paired changes and spread were checked separately.

## Results

| Case | CPU ms/request, before | After | Requests/s, before | After |
| --- | ---: | ---: | ---: | ---: |
| Small paced stream | 3.158 | 2.925 | 55.83 | 55.36 |
| Unpaced 1 MiB, bytewise reader | 394.92 | 219.61 | 2.53 | 4.54 |

The large case reduces CPU by 44.3% and increases throughput by 81.2% in median paired comparisons. The small case reduces CPU by 8.0%, with a −0.3% paired throughput change. Heap peaks and warm connection counts are effectively unchanged.

The large case deliberately stresses bytewise consumption. These figures aren't general HTTP capacity estimates, and the small paced case remains limited by its sender. No timing value is a CI assertion. Connection reuse and database occupancy measurements are recorded separately in [PooledConnections/results.md](../PooledConnections/results.md).

## Streaming response ownership

Holding 24 closed responses with request-specific DNS pins kept 80 file descriptors open, including the eight the client started with. Releasing the transport when the transfer ends brought that back to eight. Closing before the second chunk arrived went from 56 to eight. The probe sent two 128-byte chunks over verified loopback HTTPS, used `CURLOPT_RESOLVE` for localhost and kept the responses alive through garbage collection.

With a shared transport, the client kept one warm connection in both builds. After `forgetConnectionHandlers()`, the descriptor count went from 11 to eight with the change and stayed at 11 before it. Weak references also showed that keeping 12 drained PSR-7 bodies alive retained 12 requests and 12 progress callbacks before and none after.

The receive buffer now owns its pause state and drops the native handle at detachment. A focused comparison created a sink, wrote 128-byte chunks and drained it with a preallocated handle. One write took 2.94 → 0.48 µs and added 8,568 → 1,472 bytes of peak heap. For 32 writes those figures were 8.64 → 4.12 µs and 16,120 → 9,664 bytes. Both timings exclude network I/O and pauses.

### Full HTTPS requests

Compared `cd04dd958` with the streaming and request statistics changes using the [HTTP transport harness](README.md). PHP 8.5.13, Swoole 6.3.1, libcurl 8.5.0, OpenSSL 3.0.13, CLI OPcache enabled, file update protection zero, JIT disabled, GC enabled, client pinned to CPU 2. Ten alternating pairs of fresh processes per case, one warm sample each. The focused comparison used the same settings and ten pairs with a 120 ms sample target.

Use a named connection and `--burst-gap-us=0`. Set `--pace-us=0` except for the paced case (1,000 µs). The slow reader uses `--consumer-us=1000`. Only the control uses `--buffered`. Values are medians with timing ranges. Peak heap is the increase over the start of the sample, including harness data.

| Case | Requests / concurrency | Chunks × bytes | Client CPU µs/request | Requests/s | Peak heap increase (bytes) |
| --- | ---: | ---: | --- | --- | ---: |
| Single | 320 / 1 | 1 × 128 | 498.1 (480.9–552.5) → 491.6 (477.9–508.3) | 1,716 (1,571–1,787) → 1,742 (1,692–1,800) | 107,432 → 101,208 |
| Buffered control | 320 / 8 | 1 × 128 | 477.3 (446.7–647.6) → 464.3 (453.5–496.2) | 2,091 (1,444–2,239) → 2,154 (2,015–2,205) | 449,240 → 449,240 |
| Burst | 320 / 8 | 32 × 128 | 537.2 (526.1–629.9) → 529.4 (514.9–588.1) | 1,861 (1,581–1,901) → 1,889 (1,696–1,942) | 537,312 → 485,112 |
| Paced | 48 / 8 | 32 × 128 | 1,301.6 (1,275.6–1,430.3) → 1,282.0 (1,269.5–1,486.0) | 208 (204–212) → 207 (200–211) | 503,568 → 451,024 |
| Bulk | 24 / 8 | 48 × 4,096 | 809.3 (793.2–929.6) → 779.9 (742.1–922.6) | 1,236 (1,076–1,261) → 1,283 (1,084–1,348) | 521,664 → 469,120 |
| Slow reader | 16 / 8 | 48 × 4,096 | 1,216.7 (1,114.1–1,336.2) → 1,110.4 (1,067.7–1,263.9) | 127 (123–131) → 129 (125–130) | 679,760 → 617,864 |

All warm samples reused the existing connections. With eight concurrent streams, peak heap fell by 52–62 KB per sample. CPU and throughput ranges overlapped in every case.

## Reading streamed chunks

Compared `56462d1c6` plus the empty-write correction with direct reads and the idle database lookup change. PHP 8.5.13, Swoole 6.3.1, CLI OPcache on, file update protection zero, JIT off, client on CPU 2. Ten alternating pairs of fresh processes, one warm sample each. The focused cases used a 120 ms sample target.

| Operation | Median ns before → after | Ranges before / after |
| --- | ---: | --- |
| Read a 64-byte event supplied by a simulated transfer | 537 → 419 | 523–623 / 412–458 |
| Write 64 bytes to a detached sink and read up to 8 KiB | 413 → 296 | 406–491 / 289–305 |
| Write and read exactly 8 KiB | 419 → 292 | 409–450 / 288–318 |
| Read 16 KiB in two 8 KiB chunks, including the sink write | 1,068 → 1,021 | 1,054–1,175 / 1,014–1,030 |

Peak heap was unchanged. The [HTTPS harness](README.md) used eight concurrent requests and no burst gap. For 32 events of 128 bytes spaced 1 ms apart, median client CPU was 1,363 → 1,271 µs per request (48 requests). With no delay it was 556 → 537 µs (256 requests). With 48 chunks of 4 KiB and a 1 ms consumer delay it was 1,139 → 1,141 µs (16 requests). All warm samples reused their connections. CPU and throughput ranges overlapped in each case.

## Guzzle task queues

Compared `512a0b160` plus the cancellation fix with a single coroutine context lookup for queue operations. PHP 8.5.13, Swoole 6.3.1, CLI OPcache on, file update protection zero, JIT off, CPU 2. Ten alternating pairs of fresh processes with a 90 ms sample target. The first-use case includes creating and finishing a coroutine. The other cases reuse the same coroutine.

| Operation | Median µs before → after | Ranges before / after |
| --- | ---: | --- |
| First add and drain | 2.59 → 2.36 | 2.45–3.07 / 2.31–2.55 |
| Check and drain an empty queue | 0.393 → 0.328 | 0.382–0.403 / 0.322–0.334 |
| Add and drain one callback | 0.518 → 0.448 | 0.508–0.569 / 0.439–0.483 |
| Add 32 callbacks and drain once | 9.99 → 8.71 | 9.61–11.12 / 8.65–9.68 |
| Add 1,024 callbacks and drain once | 310.5 → 273.5 | 301.4–320.2 / 267.8–307.0 |
| Mocked async GET and wait | 28.52 → 27.78 | 27.26–29.79 / 27.02–31.56 |
| 32 mocked GETs through `Pool::batch()`, concurrency 5 | 1,020 → 983 | 976–1,187 / 956–1,361 |

Peak heap was unchanged. The mocked HTTP timings overlapped. A separate comparison of the cancellation fix alone measured creating, tracking and canceling 32 pending promises at 98.44 → 98.86 µs (95.67–108.85 / 96.01–116.08). Peak heap grew by 24 bytes per promise to distinguish callbacks from earlier batches when PHP reuses an object ID.
