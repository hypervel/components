# Queue measurements

## Queue middleware and bus dispatch

PHP 8.5.13 with CLI OPcache on and JIT off. Medians over seven alternating pairs of fresh processes, each using three 40 ms samples. The [dispatch benchmark](README.md#dispatch) includes decoding the job in the queue cases. Neither HTTP control dispatches a command.

### Queue middleware

Compared with `0e5d8d7d7`, keeping the bus unchanged. Jobs without middleware skip the pipeline. Both paths use the same lock cleanup.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `queue-plain` | 7,262.0 | 5,758.3 | 7,035.3–7,920.8 / 5,483.3–6,155.3 | 0 |
| `queue-declared` | 8,158.2 | 7,571.3 | 7,987.9–8,619.4 / 7,487.9–8,240.6 | 0 |
| `queue-attached` | 8,298.1 | 7,827.5 | 8,153.9–8,744.4 / 7,469.5–8,344.0 | 0 |
| `queue-both` | 8,883.5 | 8,415.1 | 8,763.5–9,156.3 / 8,308.1–9,160.5 | 0 |
| `request-plain` | 58,984.3 | 60,462.4 | 57,965.5–60,821.6 / 58,928.4–63,984.8 | 0 |
| `request-chirps-page` | 692,774.9 | 698,470.7 | 685,451.8–744,321.5 / 681,038.9–750,744.8 | 0 |

The full queued call without middleware took 21% less time. With middleware the medians improved by 5–7%, with overlapping ranges.

### Bus dispatch

The queue change is present on both sides. A self-handling command reuses the prepared pipes. A mapped or explicit handler is resolved for each dispatch. Separate probes used a dispatcher subclass, a pipe that stops dispatch and a handler object in place of the benchmark’s closure.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `bus-self` | 2,192.9 | 1,459.3 | 2,149.5–2,493.4 / 1,430.2–1,627.1 | -1408 |
| `bus-handler` | 787.1 | 247.8 | 776.2–920.8 / 245.7–267.1 | -1872 |
| `bus-pipe` | 2,953.2 | 1,766.2 | 2,902.1–3,174.3 / 1,733.4–1,857.5 | -2456 |
| `bus-handler-pipe` | 1,295.6 | 1,377.1 | 1,269.3–1,404.6 / 1,342.8–1,497.5 | 0 |
| `bus-three` | 3,854.4 | 2,143.7 | 3,758.0–4,533.1 / 2,095.5–2,342.5 | -4232 |
| `bus-first` | 3,457.3 | 3,432.4 | 3,378.8–3,545.2 / 3,417.1–3,779.4 | +344 |
| `queue-plain` | 5,828.1 | 4,737.7 | 5,619.1–6,264.4 / 4,552.9–5,058.7 | 0 |
| `queue-declared` | 7,614.5 | 6,935.3 | 7,529.6–7,934.8 / 6,830.6–7,230.3 | 0 |
| `queue-attached` | 7,824.8 | 7,050.6 | 7,657.5–8,204.0 / 6,921.0–7,375.9 | 0 |
| `queue-both` | 8,610.2 | 7,780.4 | 8,455.6–8,822.4 / 7,627.3–8,142.4 | 0 |
| Dispatcher subclass | 2,193.7 | 2,174.0 | 2,148.3–2,274.2 / 2,133.3–2,264.8 | -8 |
| Pipe stops dispatch | 1,119.2 | 297.3 | 1,111.6–1,130.0 / 293.4–319.7 | -2832 |
| Handler object and one pipe | 1,278.6 | 1,284.8 | 1,263.6–1,338.9 / 1,270.2–1,293.2 | 0 |
| `request-plain` | 59,484.5 | 59,175.1 | 59,146.5–62,979.3 / 58,242.1–63,175.6 | 0 |
| `request-chirps-page` | 695,072.8 | 704,315.1 | 681,540.9–722,146.8 / 685,772.2–739,956.7 | 0 |

Self-handling commands took 34% less time without pipes and 40–44% less with one or three pipes. A separate handler with one pipe appeared 6% slower. Swapping the trees gave 1,309 → 1,319 ns, with overlapping ranges. The first dispatch and HTTP controls also overlapped.

The previous dispatcher retained the last command even after an exception or a short circuit. The stock pipeline now releases it in all three cases. The prepared chain retained 2,280 bytes for one pipe and 3,800 for three. Neither grew over 5,000 further commands.

## Redis polling

The base Redis queue now migrates due jobs and reserves the next job in one script. A warm poll sends the script hash. Redis receives the script itself on a cache miss. Subclasses retain the separate calls so Horizon can finish dispatching each migration event before reservation. A failed listener leaves the job ready for another poll.

Compared with `1a8e59334` on PHP 8.5.13 and Redis 8.12.2 over a local Unix socket, CLI OPcache on and JIT off. Medians over seven alternating pairs of fresh processes with three samples each. The first six rows used 500 polls per sample. Other samples targeted 40 ms. Separate probes measured preparing a delayed set and calling `migrateExpiredJobs()`, and constructing a Horizon migration event.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `empty` | 178,000.8 | 65,478.2 | 175,676.1–217,193.2 / 61,741.4–69,969.1 | -64 |
| `ready` | 198,894.5 | 76,752.6 | 189,037.8–227,405.2 / 74,427.5–94,330.9 | -64 |
| `no-retry` | 120,539.1 | 62,121.5 | 114,505.5–141,681.9 / 60,026.4–80,013.1 | -64 |
| `expired` | 202,198.5 | 80,061.4 | 192,411.0–219,132.3 / 78,600.8–88,506.6 | -64 |
| `horizon-empty` | 247,323.1 | 197,790.2 | 229,053.6–297,908.4 / 195,792.2–232,696.1 | 0 |
| `horizon-ready` | 267,591.5 | 223,335.6 | 243,382.6–284,695.3 / 211,329.9–245,065.3 | 0 |
| Set up and migrate 1 job | 120,131.2 | 119,549.8 | 115,704.1–133,956.1 / 118,188.4–165,291.0 | 0 |
| Set up and migrate 100 jobs | 392,200.0 | 343,627.2 | 366,829.5–451,822.0 / 331,804.6–404,065.9 | 0 |
| Set up and migrate 201 jobs | 671,476.6 | 562,581.5 | 664,609.1–730,572.0 / 554,110.2–591,132.9 | 0 |
| Set up and migrate 1,000 jobs | 2,096,834.3 | 1,634,200.8 | 2,073,183.0–2,137,274.9 / 1,600,869.6–1,737,632.6 | 0 |
| `JobsMigrated`, empty | 944.8 | 192.4 | 940.9–962.5 / 190.3–196.9 | -712 |
| `JobsMigrated`, 1 job | 1,699.0 | 699.1 | 1,670.4–1,784.3 / 692.2–711.4 | -664 |
| `JobsMigrated`, 100 jobs | 52,371.2 | 45,924.9 | 51,957.8–53,059.7 / 44,871.2–47,470.8 | -3064 |
| `request-plain` | 59,266.1 | 58,232.8 | 58,039.9–63,805.2 / 57,654.4–59,622.7 | 0 |
| `request-chirps-page` | 694,234.3 | 691,685.7 | 687,099.0–705,625.0 / 680,988.4–716,099.5 | 0 |

Ready and empty base queue polls took 61–63% less time. Batching notifications cut the time to prepare and migrate 1,000 jobs by 22%. With retries disabled, only the delayed set needs migration and the poll took 48% less time.

Horizon avoids opening an empty Redis pipeline and builds one collection per event. The first poll ranges overlapped. Swapping the trees gave 259 → 219 µs for ready jobs and 231 → 201 µs for empty polls. Neither HTTP case polls Redis and their ranges overlapped.

## Retry delays

Scalar delays and dates go directly into the payload as strings. Schedules convert dates to seconds in one loop before joining the values. Jobs without a backoff keep the same path.

Compared with `4c2218f2b` plus the unrelated resource and validation changes on both sides. PHP 8.5.13 with CLI OPcache on and JIT off. Medians over seven alternating pairs of fresh processes with three 40 ms samples each.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `backoff-none` | 389.6 | 395.9 | 387.1–396.7 / 387.9–398.7 | 0 |
| `payload-none` | 8,369.4 | 8,417.7 | 8,156.4–8,642.8 / 8,320.5–8,927.9 | 0 |
| `backoff-scalar` | 1,194.7 | 289.3 | 1,186.2–1,216.2 / 283.0–298.2 | -1168 |
| `payload-scalar` | 10,362.0 | 8,527.6 | 10,170.1–10,879.2 / 8,242.9–9,043.6 | 0 |
| `backoff-date` | 1,934.9 | 823.4 | 1,890.9–1,978.9 / 807.9–859.8 | -1168 |
| `payload-date` | 13,203.2 | 10,548.0 | 12,992.9–13,424.7 / 10,278.9–11,228.1 | 0 |
| `backoff-schedule` | 1,260.3 | 414.3 | 1,226.8–1,289.0 / 406.0–439.5 | -728 |
| `payload-schedule` | 10,621.6 | 8,823.6 | 10,267.8–11,664.4 / 8,732.3–9,939.5 | 0 |
| `backoff-mixed` | 2,022.9 | 964.9 | 1,989.8–2,054.1 / 954.8–984.8 | -720 |
| `payload-mixed` | 13,633.8 | 11,145.6 | 13,316.2–14,326.8 / 10,923.3–11,262.6 | 0 |
| `backoff-collection` | 1,222.7 | 433.6 | 1,201.6–1,396.9 / 429.0–437.6 | -728 |
| `payload-collection` | 10,891.8 | 9,258.9 | 10,823.8–11,371.9 / 9,122.3–9,432.2 | 0 |

Formatting a three-delay schedule took 67% less time and saved 728 peak bytes. Building the whole payload took 17% less time. The results for jobs without a delay overlapped.

## Horizon completion metrics

The built-in Redis repository updates the queue and job counters with one cached script. Custom repositories and Redis subclasses still receive both calls in order. A missing runtime counts as zero on both sides of this comparison.

Compared with `ff7aecb8c` plus the missing-runtime fix on PHP 8.5.13 and Redis 8.12.2 with CLI OPcache on and JIT off. Seven alternating pairs of fresh processes ran three samples of 500 operations each. The standalone server used a local Unix socket. A separate probe also checked a Redis subclass, a single job increment and a three-node Cluster over loopback TCP.

| Operation | Median µs before → after | Ranges before / after (µs) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| `horizon-metrics` | 123.3 → 63.2 | 119.0–134.4 / 60.9–74.5 | 5,344 → 1,432 |
| Redis subclass | 132.8 → 114.3 | 116.2–149.3 / 110.4–148.2 | 5,328 → 1,360 |
| Single job increment | 57.9 → 54.7 | 56.0–70.8 / 52.8–70.3 | 5,320 → 1,352 |
| Cluster, both metrics | 159.9 → 78.2 | 152.2–174.4 / 76.8–90.4 | 5,544 → 1,400 |
| Cluster, Redis subclass | 153.1 → 154.6 | 149.4–176.7 / 144.6–199.4 | 5,544 → 1,360 |
| Cluster, single job increment | 76.4 → 73.5 | 72.2–84.1 / 70.8–90.9 | 5,536 → 1,352 |

A separate `Worker::daemon()` probe consumed 2,400 preloaded jobs with empty handlers, one at a time. It used Horizon's listeners, the local Redis socket and the worker-array store for interruption checks. Each run verified the handler count, empty queue, both throughput counters and timer cleanup. Median throughput rose from 1,086 to 1,155 jobs/s across seven pairs. The ranges overlapped (1,039–1,120 / 1,098–1,211).

With the trees and starting order reversed, seven pairs of 4,000 jobs reached 1,092 → 1,185 jobs/s (1,055–1,129 / 1,169–1,221). The paired metrics call took 119.4 → 62.7 µs locally and 164.1 → 81.2 µs on Cluster. The single increment and subclass ranges overlapped in both comparisons.

## Horizon job status and queue scripts

Compared with `0250c3f5c` on PHP 8.5.13 and Redis 8.12.2, with CLI OPcache on and JIT off. Seven alternating pairs of fresh processes ran three samples of 500 operations each. The standalone server used a Unix socket and the three-node Cluster used loopback TCP. The table shows median times and the highest observed peak heap above the starting level.

| Operation | Median µs before → after | Ranges before / after (µs) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| `horizon-status`, push and complete | 186.7 → 146.5 | 176.8–202.4 / 137.4–166.5 | 9,832 → 9,592 |
| Cluster, push and complete | 713.2 → 182.5 | 697.1–776.3 / 175.8–192.3 | 5,664 → 7,872 |
| `horizon-empty` | 203.1 → 193.7 | 198.3–218.3 / 185.1–218.4 | 5,504 → 1,752 |
| Cluster, empty | 261.9 → 252.3 | 253.2–272.5 / 244.5–287.0 | 5,744 → 2,000 |
| `horizon-ready` | 214.9 → 213.7 | 206.6–288.8 / 203.3–232.7 | 5,504 → 1,752 |
| Cluster, ready | 282.6 → 262.2 | 270.7–300.8 / 258.9–290.1 | 5,744 → 2,160 |

Horizon now calculates minute offsets from the current timestamp and shares a deadline across a batch. On Cluster, one cached script updates the hash and sorted sets together. Passing the fields through Lua adds about 2 KiB of temporary PHP heap for the small job above. On standalone Redis, the script took 83 µs to record a push against 71 µs for a pipeline with the same clock change, so standalone keeps the pipeline.

Separate repository probes used three 40 ms samples per process over seven pairs.

| Operation | Median µs before → after | Ranges before / after (µs) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Count recent jobs | 70.6 → 50.6 | 69.6–87.8 / 49.7–58.3 | 4,552 → 1,376 |
| Trim recent jobs | 136.7 → 59.8 | 124.3–151.1 / 58.2–64.4 | 9,576 → 5,736 |
| Set expiration on 25 monitored jobs | 351.9 → 97.3 | 343.2–384.4 / 88.9–110.7 | 10,120 → 6,320 |
| Cluster, record a failure | 516.2 → 108.3 | 492.7–611.9 / 98.5–135.6 | 12,472 → 11,424 |
| Cluster, push through a subclass | 366.8 → 320.9 | 350.1–420.4 / 314.5–415.4 | 5,664 → 5,384 |
| Cluster, push with 256 KiB of data | 461.2 → 394.3 | 421.6–516.2 / 386.2–489.6 | 267,688 → 267,528 |

Cluster uses a transaction for subclasses and for writes over 64 KiB of field values. Both fallback ranges overlapped. In a separate comparison with the same clock on both sides, a 64 KiB payload took 382 µs by transaction and 219 µs by script. By 256 KiB the cost of copying data through Lua outweighed the saved round trips (431 vs. 550 µs).

Polling ranges overlapped. Reusing the migration, reservation and release scripts reduced the amount sent to Redis. In a standalone `Worker::daemon()` run with 2,000 preloaded jobs, Redis received three full scripts during consumption, down from 6,001. Each run checked the empty handlers ran once per job, the queue drained, both Horizon counters matched and no timers remained. Median throughput across seven pairs rose from 1,190 to 1,254 jobs/s (1,137–1,204 / 1,207–1,282).

## Queue serialization and automatic inspection

Compared with `e550e1ecc` on PHP 8.5.13, CLI OPcache on and JIT off. Seven alternating pairs of fresh processes ran three 40 ms samples per case. The first three cases use `benchmark.php`. Separate probes measured empty jobs, an overridden property reader and inspection of a job containing one model or a collection of ten.

| Operation | Median ns before → after | Ranges before / after (ns) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| `serialize-job` | 4,352 → 2,684 | 4,252–4,996 / 2,654–3,331 | 1,424 → 1,336 |
| `restore-job` | 2,207 → 1,296 | 2,196–2,317 / 1,289–1,308 | 17,608 → 17,560 |
| `payload-job` | 14,016 → 12,209 | 13,713–14,812 / 12,080–12,622 | 5,440 → 5,440 |
| Serialize empty job | 2,014 → 1,729 | 1,992–2,080 / 1,706–1,733 | 960 → 960 |
| Restore empty job | 1,177 → 262 | 1,168–1,260 / 260–265 | 17,080 → 17,080 |
| Serialize with custom reader | 4,106 → 2,677 | 4,068–4,187 / 2,642–2,685 | 1,416 → 1,336 |
| Horizon tags, one model | 6,887 → 4,646 | 6,808–7,028 / 4,563–4,926 | 2,792 → 1,272 |
| Horizon tags, ten models | 14,076 → 11,690 | 13,980–14,552 / 11,475–12,477 | 2,672 → 2,144 |
| Telescope tags, one model | 7,961 → 5,487 | 7,641–8,166 / 5,362–5,656 | 3,912 → 2,080 |
| Telescope tags, ten models | 17,781 → 16,808 | 17,236–18,618 / 16,482–16,938 | 4,168 → 2,992 |
| Telescope data, one model | 9,695 → 5,408 | 9,468–10,290 / 5,324–5,617 | 3,424 → 1,064 |

The worker prepares one map of stored properties per class. A separate setup probe cleared reflection metadata before each operation on a populated job. Serialization took 7.79 → 6.59 µs and restoration took 4.18 → 4.76 µs. The next restore saved more than the initial cost. Heap retained after the first serialization fell from 8,560 to 6,272 bytes. A separate cache of defaults and relation flags raised first restore time to 7.69 µs for little extra benefit.

Seven alternating pairs of standalone Redis runs processed 2,000 preloaded jobs with empty handlers. Worker throughput ranges overlapped both without Horizon (2,830 → 2,769 jobs/s, ranges 2,656–2,859 / 2,627–2,917) and with Horizon (1,248 → 1,236 jobs/s, ranges 1,186–1,277 / 1,166–1,269).

## Worker attempts and idle memory

Compared with `9bbbefbe3` on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache on and JIT off. Seven alternating pairs of fresh processes ran three 40 ms samples per case. The probes measured context setup and restoration, registering and removing an attempt, and processing a job with an empty handler and no listeners.

| Operation | Median ns before → after | Ranges before / after (ns) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Empty context | 164.7 → 161.0 | 162.5–167.6 / 158.0–170.8 | 384 → 384 |
| Two command context entries | 835.0 → 622.9 | 820.0–875.8 / 617.0–672.1 | 1,136 → 760 |
| Register with worker timeout | 1,111.5 → 357.4 | 1,088.3–1,141.3 / 344.7–368.9 | 456 → 416 |
| Register with job timeout | 1,159.9 → 350.8 | 1,147.1–1,192.0 / 345.4–362.8 | 456 → 416 |
| Process with worker timeout | 2,314.9 → 1,368.9 | 2,222.0–2,362.0 / 1,339.8–1,636.1 | 488 → 448 |
| Process with job timeout | 2,329.5 → 1,348.4 | 2,267.1–2,430.3 / 1,345.3–1,373.5 | 488 → 448 |

After one Redis job carrying a 1 MiB string, live PHP heap at `WorkerIdle` fell from 12,536,176 to 9,374,824 bytes without Horizon and from 12,838,192 to 9,675,968 bytes with Horizon. A weak reference confirmed the worker had released the last job. The saving depends on the size of that job and does not accumulate with each poll. The outbox worker also released its last batch before pausing or waiting to retry.

The Redis runs processed 2,000 preloaded jobs with empty handlers at concurrency one. The [outbox relay](../QueueOutbox/README.md) delivered 1,000 jobs from MySQL 8.4.13 to Redis in batches of 50 with concurrency and pool size set to four. All throughput ranges overlapped.

| Workload | Alternating pairs | Median jobs/s before → after | Ranges before / after (jobs/s) |
| --- | ---: | ---: | --- |
| Redis worker | 7 | 2,850 → 2,913 | 2,630–2,889 / 2,760–3,062 |
| Redis worker with Horizon | 7 | 1,272 → 1,273 | 1,216–1,291 / 1,243–1,287 |
| Outbox relay | 10 | 12,324 → 12,550 | 11,738–12,996 / 10,452–13,132 |

## Worker lifecycle waits

Compared with `2619f7a82` on PHP 8.5.13, Swoole 6.3.1 and Redis 8.12.2 over a local Unix socket, with CLI OPcache on and JIT off. Besides each job's own coroutine, the daemon runs its run check, stop check and pop in short-lived coroutines through `Waiter::wait()`, five per job at concurrency one. The waiter now joins the child instead of receiving the result through a channel, and a child coroutine only clears the detached marker when it was given one.

Nine alternating pairs of a tight loop inside a booted application, 15 samples of 5,000 operations each:

| Operation | Median µs before → after | Ranges before / after (µs) |
| --- | ---: | --- |
| `Coroutine::create()` and join | 1.71 → 1.40 | 1.58–1.79 / 1.30–1.51 |
| `Waiter::wait()` | 3.80 → 1.84 | 3.48–3.90 / 1.77–1.91 |
| `WaitConcurrent::create()` | 3.29 → 2.98 | 3.15–3.44 / 2.89–3.07 |

A bare Swoole create and join took 0.70 µs on both sides. A separate `Worker::daemon()` probe consumed 5,000 preloaded jobs with empty handlers at concurrency one, over eleven alternating pairs:

| Measure | Median before → after | Ranges before / after |
| --- | ---: | --- |
| Wall time per job (µs) | 258.1 → 232.9 | 237.5–277.5 / 221.0–237.7 |
| CPU time per job (µs) | 213.9 → 190.6 | 198.6–229.7 / 182.3–195.0 |
| Jobs/s | 3,874 → 4,294 | 3,604–4,211 / 4,207–4,525 |

In the loop a waiter costs about three times its tight-loop time. Replacing the waiters with a bare create and join, which handles neither errors nor cancellation, measured 265 → 230 µs per job as the bound.

Checked and dropped: having a full worker wait for its slot right after starting a job, so that each job costs one run check, one pop and one stop check. CPU time fell 4.5% and wall time rose 2% over eleven pairs with overlapping ranges, because the checks otherwise run while the job waits on Redis. Guarding `CoroutineContext::setMany()` for an empty context as well measured 1.47 → 1.45 µs with overlapping ranges.

## Horizon pop in one script

Compared with the code above. Horizon's queue now uses the base queue's script, which migrates due jobs and reserves the next one in one round trip. With a `JobsMigrated` listener the script also returns the jobs it moved, and Horizon dispatches both migration events before `JobReserved`. Subclasses of Horizon's queue keep the separate migration and retrieval calls.

Five alternating pairs of `redis.php --operations=500 --samples=3`:

| Scenario | Median µs before → after | Ranges before / after (µs) |
| --- | ---: | --- |
| `empty` | 58.1 → 58.4 | 56.4–67.0 / 56.5–69.9 |
| `ready` | 71.2 → 70.1 | 70.6–79.0 / 69.3–76.4 |
| `no-retry` | 56.6 → 58.3 | 56.4–62.9 / 55.9–69.6 |
| `expired` | 73.8 → 75.9 | 72.2–75.7 / 73.9–87.3 |
| `horizon-empty` | 183.3 → 73.9 | 179.7–203.3 / 73.1–90.2 |
| `horizon-ready` | 198.3 → 88.0 | 194.1–227.5 / 85.7–117.7 |

The `Worker::daemon()` probe with Horizon's listeners processed 3,000 preloaded jobs over nine alternating pairs. Without Horizon it processed 5,000 over thirteen:

| Workload | Median µs per job before → after | Ranges before / after (µs) | Median jobs/s before → after |
| --- | ---: | --- | ---: |
| Redis worker with Horizon | 746.3 → 613.9 | 731.3–809.0 / 588.2–637.9 | 1,340 → 1,629 |
| Redis worker | 234.6 → 234.8 | 222.7–254.7 / 228.5–254.3 | 4,263 → 4,258 |

A Horizon job still makes five round trips against two on the base queue: the pop, the reserved listener's write, the delete, the completion write and the metrics script. With those three listeners doing nothing the same probe took 505 µs per job, and Horizon's own PHP was flat, with no frame above 2% of a profile.
