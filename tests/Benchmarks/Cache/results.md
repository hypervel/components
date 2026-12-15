# Batch cache measurements

Compared with `7f8b4d8c2` on PHP 8.5.13 with CLI OPcache on and JIT off. Median nanoseconds over seven alternating pairs of fresh processes with three 40 ms samples per process. The first 18 rows use the benchmark script. Redis ran locally on a Unix socket. SQLite used an in-memory table. Separate probes cover single operations, defaults, misses, an override and an event listener.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `array-1` | 6,691.6 | 1,255.5 | 6,413.1–7,439.4 / 1,227.4–1,260.1 | -1304 |
| `array-10` | 35,114.9 | 9,160.1 | 34,349.1–48,833.9 / 9,049.0–9,296.8 | -1448 |
| `array-100` | 305,717.0 | 86,253.9 | 297,856.8–316,846.3 / 85,729.9–87,662.3 | -3544 |
| `worker-1` | 6,527.2 | 1,149.4 | 6,242.1–6,827.6 / 1,130.3–1,239.2 | -1304 |
| `worker-10` | 33,134.3 | 8,031.3 | 32,427.5–34,708.1 / 7,974.1–8,277.3 | -1448 |
| `worker-100` | 292,020.7 | 78,041.5 | 278,656.4–324,034.0 / 75,845.6–80,814.2 | -3544 |
| `swoole-1` | 4,484.5 | 1,682.0 | 4,382.8–4,572.9 / 1,623.3–1,729.7 | -712 |
| `swoole-10` | 17,917.3 | 12,543.7 | 17,584.9–18,874.5 / 12,427.7–12,813.3 | -1248 |
| `swoole-100` | 148,317.4 | 121,272.6 | 144,932.6–151,119.4 / 119,533.9–122,542.1 | -3488 |
| `database-1` | 95,865.1 | 80,747.9 | 91,775.1–98,651.0 / 78,914.3–83,343.9 | -2048 |
| `database-10` | 246,333.0 | 198,268.1 | 233,353.9–255,869.4 / 194,265.6–214,742.4 | -5056 |
| `database-100` | 2,197,498.4 | 1,196,925.0 | 2,160,356.1–2,242,930.1 / 1,169,453.3–1,278,484.7 | -2616 |
| `redis-1` | 56,407.7 | 47,055.6 | 52,314.0–67,376.6 / 46,135.3–49,023.3 | -272 |
| `redis-10` | 64,314.6 | 57,709.7 | 62,673.0–66,728.8 / 56,326.2–65,477.2 | -432 |
| `redis-100` | 153,347.1 | 133,604.8 | 149,479.0–173,714.0 / 124,931.6–136,386.3 | -2672 |
| `native-1` | 53,188.4 | 47,220.5 | 51,222.6–55,648.6 / 46,823.7–66,019.4 | -272 |
| `native-10` | 64,731.9 | 56,517.3 | 62,305.3–77,123.2 / 55,373.3–63,368.4 | -432 |
| `native-100` | 158,378.1 | 123,885.4 | 147,698.3–171,763.9 / 120,630.1–128,674.6 | -2672 |
| Array `get` | 2,713.3 | 773.1 | 2,687.5–2,832.6 / 755.2–789.6 | -640 |
| Array `put` | 2,972.3 | 952.3 | 2,882.8–3,045.5 / 936.4–982.5 | -640 |
| 100 array misses | 58,328.1 | 33,507.5 | 57,601.4–60,418.8 / 32,902.6–35,681.9 | -3544 |
| 100 permanent worker hits | 54,231.1 | 30,027.4 | 54,059.5–62,402.1 / 29,068.7–30,894.1 | -3544 |
| 100 raw reads with `itemKey` override | 36,843.4 | 24,605.8 | 36,463.3–44,162.2 / 23,961.0–25,022.3 | 0 |
| 100 worker hits with hit listener | 145,007.1 | 119,862.9 | 140,250.1–151,577.4 / 117,428.1–126,867.0 | -3544 |
| 100 worker misses via `getMultiple` | 57,686.8 | 27,248.9 | 56,159.1–59,644.8 / 26,586.9–28,008.5 | -4320 |
| 100 worker misses with defaults | 53,448.3 | 29,296.6 | 53,196.8–56,582.8 / 28,689.5–30,059.1 | -3544 |

## Where the time went

- The repository processes keys and results directly. The base repository can pass the keys through unchanged. Forcing it to run the identity mapping took 14% longer for 100 raw reads. Subclasses still format every key.
- Reading 100 expiring array entries took 72% less time. Most of the saving came from reading the default clock directly with millisecond rounding. Custom and frozen clocks still go through the date factory.
- Database reads index live rows by the exact stored key, then decode in request order. This distinguishes keys such as `1` and `01` and removes a scan per key. Releasing the queried rows before decoding saved 11,648 peak bytes at 100 keys in a separate comparison.
- Preparing 100 prefixed Redis keys took 4.47 → 2.89 µs in isolation and now runs before checkout.

The Redis timings use string values. Native serialization now also distinguishes a stored `false` from a miss. The default serializer already handled this. Repeated reads of affected values were incorrect before the fix, so they are excluded from the comparison.

## Releasing Redis connections before restoring objects

An allowed object's `__wakeup()` could time out reading another key when the pool had only one connection. Single, batch and tagged reads now finish the temporary checkout before PHP restores values. An explicit pin still belongs to its caller. Native PhpRedis serializers still run inside the command.

Compared with `3c9adf51f` on PHP 8.5.13, CLI OPcache on, JIT off, local Redis over a Unix socket. A separate probe used 100 keys holding small arrays with an ID, title and two categories. It timed the interval from successful checkout to return to the pool, summed across all commands per operation. Ten alternating pairs of fresh processes, 1,000 operations per process and case.

| Operation | Median time holding a connection (µs) | Ranges before / after (µs) | Median paired change (µs) |
| --- | ---: | --- | ---: |
| Single hit | 42.73 → 41.45 | 40.38–56.98 / 38.18–56.15 | −2.28 |
| Single miss | 38.67 → 38.45 | 37.87–48.33 / 37.75–54.95 | −0.39 |
| `remember` hit | 41.41 → 40.76 | 39.44–52.46 / 39.30–52.63 | −0.44 |
| `many` | 155.28 → 91.53 | 148.81–176.74 / 87.71–100.84 | −64.56 |
| All tagged items | 249.88 → 186.74 | 243.86–310.51 / 172.79–193.30 | −66.18 |
| First tagged item | 252.89 → 178.66 | 230.63–274.54 / 167.91–210.58 | −73.66 |

End-to-end medians from seven alternating pairs with three 40 ms samples per process. Only the first-item times separated. Stopping early still fetches the chunk, but skips decoding the remaining arrays.

| Operation | Before → after (µs) | Ranges before / after (µs) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Single hit | 48.4 → 49.7 | 47.6–52.7 / 47.2–61.2 | 14,616 → 13,760 |
| Single miss | 46.8 → 45.6 | 43.7–48.3 / 43.7–53.0 | 1,392 → 1,376 |
| `remember` hit | 50.6 → 52.9 | 46.0–56.6 / 46.4–59.0 | 14,616 → 13,760 |
| `many` | 190.2 → 176.5 | 186.8–198.2 / 171.2–197.0 | 137,632 → 130,200 |
| All tagged items | 283.2 → 276.1 | 273.1–329.8 / 269.1–572.5 | 151,408 → 143,984 |
| First tagged item | 278.5 → 206.0 | 273.6–333.4 / 203.8–224.9 | 151,256 → 48,520 |
| `redis-100` strings | 130.6 → 125.9 | 126.0–141.7 / 119.3–140.3 | 44,400 → 34,568 |
| `native-100` strings | 128.5 → 123.0 | 123.2–134.4 / 114.3–128.2 | 31,592 → 31,568 |

With eight coroutines each reading 150 batches of 100 arrays, throughput with one slot was 6,942 → 7,310 batches/s and with eight slots 7,182 → 7,719. Ranges overlapped over ten alternating pairs. The reliable benefit is shorter connection use for batches.
