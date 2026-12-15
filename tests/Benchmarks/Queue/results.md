# Queue measurements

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
