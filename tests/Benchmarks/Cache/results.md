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

## Redis tag membership and batch writes

Compared with `c8a976887` on PHP 8.5.13, CLI OPcache on, JIT off. A separate probe used seven alternating pairs of fresh processes with three 40 ms samples per case. Standalone Redis used a local Unix socket. The three-node Cluster used loopback TCP. Compare each setup with its own baseline.

Each batch held 100 small arrays with an ID, title and two categories unless marked otherwise. Tagged operations used two shared tags in `any` mode unless marked `all`. A cycle flushed both tags and repopulated them. The table measures valid memberships. Earlier code could list or delete unrelated values after key reuse.

| Operation | Median µs before → after | Ranges before / after (µs) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Tagged single put | 80.0 → 81.8 | 78.9–103.7 / 78.9–98.3 | 6,512 → 6,512 |
| Tagged batch of one | 112.7 → 86.6 | 109.9–116.0 / 85.9–121.3 | 9,376 → 7,560 |
| Tagged batch | 1,036.6 → 1,011.3 | 1,021.0–1,067.9 / 982.7–1,177.0 | 114,384 → 87,432 |
| Plain batch | 327.7 → 264.8 | 323.8–344.5 / 255.2–286.6 | 50,816 → 50,816 |
| Plain batch of one | 55.9 → 63.6 | 55.5–62.9 / 54.4–72.2 | 2,088 → 2,088 |
| List values | 399.0 → 535.6 | 378.7–444.4 / 523.9–602.3 | 143,984 → 158,840 |
| List keys | 231.2 → 401.5 | 224.7–270.7 / 395.6–514.1 | 25,728 → 36,312 |
| First value | 210.5 → 401.2 | 204.8–235.8 / 340.8–424.7 | 48,520 → 67,632 |
| Prune | 676.0 → 877.4 | 603.0–739.5 / 855.9–1,060.2 | 36,048 → 58,096 |
| Flush and refill | 1,602.8 → 1,797.6 | 1,576.3–1,866.0 / 1,669.7–1,999.7 | 84,728 → 87,432 |
| Flush and refill (`all`) | 1,158.5 → 1,165.6 | 1,131.2–1,261.9 / 1,140.7–1,315.2 | 87,640 → 87,640 |
| Increment | 71.2 → 70.1 | 67.7–88.8 / 68.4–96.9 | 6,376 → 3,656 |
| Cluster, List values | 6,016.5 → 12,544.1 | 5,755.6–6,883.7 / 11,248.8–14,362.4 | 143,184 → 158,040 |
| Cluster, List keys | 344.3 → 6,367.6 | 307.9–395.5 / 6,181.1–7,905.9 | 24,928 → 30,080 |
| Cluster, Prune | 13,102.4 → 24,994.5 | 12,095.8–14,389.9 / 23,451.1–29,269.4 | 17,240 → 19,184 |
| Cluster, Flush and refill | 65,108.3 → 65,912.8 | 59,690.9–67,222.4 / 62,341.7–70,792.9 | 40,096 → 37,056 |
| Cluster, Tagged batch | 38,916.1 → 38,713.8 | 38,210.7–45,255.3 / 36,849.6–46,471.1 | 64,152 → 61,056 |
| Cluster, Increment | 651.3 → 631.5 | 590.2–767.4 / 597.3–730.6 | 2,768 → 3,024 |
| Native PHP, Plain batch | 314.7 → 275.9 | 303.8–318.3 / 265.3–289.3 | 50,816 → 50,816 |
| Native PHP, Plain batch of one | 58.8 → 56.8 | 55.0–71.2 / 55.1–71.1 | 2,592 → 2,592 |
| LZF, Plain batch | 932.0 → 873.7 | 920.0–994.6 / 824.6–942.7 | 50,816 → 50,816 |
| LZF, Plain batch of one | 63.4 → 61.4 | 62.5–80.1 / 60.4–66.6 | 2,736 → 2,736 |

Plain batches read the connection settings once. A tagged batch uses one cached script per 1,000 items on standalone Redis. With the order reversed and 125 ms samples, a tagged batch of one took 117.7 → 89.7 µs. Plain batches of one took 56.9 → 54.9 µs with overlapping ranges.

The reverse index confirms current membership before listing, deleting or pruning. Standalone Redis checks a whole chunk in one script. Cluster requires separate checks across slots. A local comparison of 100 values took 81 µs for an unchecked MGET, 186 µs with a scripted check and 3,458 µs with sequential checks. The checks affect tag operations only. Cluster cannot make changes across slots atomic.

### Redis Cluster tag batches

Compared with `10dd72fa1`, which already checked membership. The same 100 small arrays belonged to two cache tags. Each sample timed a flush of one tag separately from the writes. Listing ran before the flush. Pruning ran separately and checked both tags. The stale case flushed the other tag first and reused one key without tags.

The probe used PHP 8.5.13 with CLI OPcache on and JIT off, PhpRedis 6.3.0 and Redis 8.12.2. Standalone used a Unix socket and the three Cluster nodes used loopback TCP. Seven alternating pairs of fresh processes each ran one warmup followed by three samples on Cluster or 25 on standalone. Times are medians of process medians.

| Flush one tag | Median ms before → after | Ranges before / after (ms) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Standalone | 0.479 → 0.463 | 0.466–0.554 / 0.450–0.487 | 56,400 → 56,496 |
| Cluster, ordinary keys | 19.00 → 13.35 | 17.57–20.85 / 12.64–15.51 | 31,696 → 30,904 |
| Cluster, ordinary keys, all stale | 6.37 → 7.11 | 6.18–7.99 / 6.79–7.58 | 30,808 → 30,904 |
| Cluster, ten Redis hash tags | 18.61 → 1.67 | 17.49–20.85 / 1.57–1.89 | 34,984 → 38,152 |
| Cluster, distinct hash tag per key | 17.75 → 8.47 | 17.40–21.37 / 7.58–9.30 | 34,992 → 63,072 |
| Cluster, hash tag in the store prefix | 5.51 → 0.60 | 5.45–6.24 / 0.55–0.64 | 37,632 → 59,848 |
| Cluster, 500 keys across ten hash tags | 88.61 → 3.55 | 84.88–94.48 / 3.39–4.57 | 188,208 → 183,560 |

For ordinary keys, the membership check and index deletion share one script. A match still needs a separate value deletion. A stale index saves no calls and pays for the script. Reversing the starting order with five samples per process gave 6.43 → 7.15 ms for stale entries.

Redis hash tags such as `{account:42}` put related keys in one slot. Grouping existing tags within each batch lets a script handle several pairs without moving keys. With ten groups, listing keys took 6.65 → 1.23 ms, listing values 12.52 → 1.40 ms and pruning 23.66 → 2.61 ms. With one group per key, listing keys still uses native membership checks. Its ranges overlapped, as did pruning ordinary keys, and the direction reversed on the second run for both.

## Swoole table reads and cached class policy

Compared with `bbe4a1ee3` on PHP 8.5.13, CLI OPcache on, JIT off. Seven alternating pairs of fresh processes ran three 40 ms samples each. The batch cases read strings via `Repository::many()`. A separate probe read a small array with an ID, title and two categories. It used the default LRU policy unless marked otherwise.

| Operation | Median ns before → after | Ranges before / after (ns) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Construct store with existing table | 205 → 270 | 198–213 / 266–297 | 160 → 568 |
| Store hit | 1,710 → 1,512 | 1,692–1,817 / 1,491–1,563 | 14,352 → 13,976 |
| Miss | 387 → 321 | 381–395 / 315–341 | 1,320 → 944 |
| Repository hit | 1,932 → 1,717 | 1,901–2,292 / 1,685–1,825 | 14,352 → 13,976 |
| LFU hit | 1,512 → 1,480 | 1,465–1,552 / 1,433–1,579 | 14,352 → 13,976 |
| TTL hit | 1,367 → 1,343 | 1,346–1,395 / 1,322–1,429 | 14,352 → 13,976 |
| Write | 2,297 → 2,268 | 2,224–2,450 / 2,199–2,351 | 1,376 → 1,376 |
| `swoole-lru-1` | 1,980 → 1,726 | 1,952–2,045 / 1,700–1,749 | 13,608 → 13,232 |
| `swoole-lru-10` | 16,047 → 13,455 | 15,791–16,839 / 13,159–14,128 | 14,824 → 14,448 |
| `swoole-lru-100` | 156,284 → 129,794 | 153,772–160,479 / 126,931–131,127 | 28,216 → 27,840 |
| `swoole-100` | 118,246 → 115,175 | 115,998–127,509 / 113,214–119,474 | 27,784 → 27,784 |

The store prepares one seeded hash options array at construction. One LRU hit recovers the extra setup time. Expiry and last use share one timestamp per read. With the class policy change alone, decoding the small array took 472 → 441 ns and peak heap fell from 13,600 to 13,224 bytes. Passing an empty options array slowed unrestricted reads, so they still call `unserialize()` with one argument.

With the trees swapped and 85 ms samples, decoding an allowed object took 675 → 644 ns and a refused object took 594 → 567 ns. Unrestricted reads after boot (405 → 410 ns) and with a directly constructed policy (421 → 434 ns) had overlapping ranges. The LFU, TTL and write ranges also overlapped in both comparisons.

## Script digests and pool checkout

Compared with `a3aa64787` using the same PHP settings, a local Redis 8.12.2 on a Unix socket and a temporary probe. Each case ran 200 times per sample; numbers are medians of seven alternating pairs of fresh processes, in µs.

`RedisConnection::evalWithShaCache()` hashed its script with `sha1()` on every call. The hash costs 0.4 µs for a 150-byte script, 3.2 µs for the fixed-window rate limiter script, 7.0 µs for the sliding-window one, 5.1 µs for the Redis session write and 16 µs for the rate limiter's group script. The worker now keeps up to 256 digests for scripts of at most 16 KiB. A lookup by a constant takes 13 ns. The two tagged counter scripts were joined on every call, which made the lookup hash 1.5 KB each time (0.5 µs); they are class constants now.

| Operation | Before → after (µs) | Ranges before / after | CPU before → after |
| --- | ---: | --- | ---: |
| 3 KB script on a held connection | 41.0 → 34.8 | 40.6–41.7 / 34.2–35.3 | 23.1 → 16.8 |
| Short script on a held connection | 34.8 → 33.9 | 34.2–35.4 / 33.8–35.1 | 17.5 → 16.9 |
| Fixed-window `consume()` | 70.2 → 64.6 | 67.6–79.2 / 63.1–65.4 | 45.3 → 38.2 |
| Sliding-window `consume()` | 75.9 → 67.4 | 75.1–88.2 / 66.7–75.0 | 47.8 → 37.5 |
| Pool borrow and release, no command | 0.78 → 0.68 | 0.76–0.79 / 0.66–0.79 | 0.82 → 0.70 |
| `withConnection()` with no command | 2.35 → 2.23 | 2.22–2.41 / 2.14–3.75 | 2.38 → 2.23 |
| `withConnection()` with one `GET` | 41.4 → 41.7 | 40.4–44.4 / 40.4–42.3 | 26.2 → 26.9 |

The pool now works out its wait deadline when it first has to wait. Most borrows find an idle connection and never need it. The gain shows in a tight loop and is too small to separate around a real command.

### A checkout between real commands

A `GET` took 31.0 µs on the native client, 33.4 µs on a held `RedisConnection` and 41.4 µs through the pool, with the same system calls per command. A checkout and release alone took 2.35 µs in a tight loop. Putting pieces of it between commands on a held connection showed where the rest goes:

| Added between commands | Alone, in a tight loop | Added per command |
| --- | ---: | ---: |
| Empty loop | 2.5 | 2.5–3.4 |
| Getter calls | 1.6 | 2.3–3.5 |
| Channel push and pop | 0.3 | 0.3 |
| Pool borrow and release | 0.8 | 2.5–3.0 |
| Borrow, connection check and release | 1.5 | 5 |
| Whole `withConnection()` checkout | 2.4 | 8 |

Call-heavy code that runs once between two waits cost about three times its tight-loop time. The rate limiter's PHP showed the same: 3.1 µs in a tight loop and 11 µs around a real script call.

Holding a connection for the coroutine, as the database does, would save about 7 µs a command after the first. A request with a Redis session reads at its start and writes at its end, so every request would hold a pool slot for its whole life. `withPinnedConnection()` covers a burst of commands.

Also measured and left: a two-key `many()` through a memoized repository over the array store took 3.7 µs cold against 2.8 µs for two `get()` calls, and 1.0 against 0.6 µs warm. The Redis store adds 3.5 µs to a read and the repository 1.5 µs.

## Redis tag indexes

Compared with `dcba603472` using its plain store and `any` mode. Run [tags.php](README.md#tag-indexes) with `--samples=3 --sample-ms=40 --json`. On the baseline reuse a tagged repository for tagged writes and increments, and use the ordinary repository for reads and touch. PHP 8.5.14, PhpRedis 6.4.0, OPcache on, JIT off, one pool slot. Each standalone server used a Unix socket. Redis Cluster used three primaries on a local Docker bridge. Each process had a separate CPU. Persistence was off.

Times are the two process medians in µs, rounded and shown as a range. The baseline ran first and last. Each batch had 100 keys. Short runs varied, especially single calls on Valkey. Use command counts to interpret small differences.

| Operation | Redis 8.0.6 before → after | Valkey 9.0.9 before → after | Redis Cluster 8.0.6 before → after |
| --- | --- | --- | --- |
| Plain get | 42–43 → 42–47 | 44–52 → 43–127 | 59–60 → 58–59 |
| Plain putMany | 217–218 → 217–220 | 231–254 → 234–236 | 6613–6767 → 6545–6566 |
| Indexed putMany, no tags | 218–219 → 318–340 | 232–243 → 325–332 | 6644–6795 → 1685–1757 |
| Indexed putMany, one tag | 903–937 → 750 | 838–840 → 563–586 | 44519–47450 → 2228–2353 |
| Indexed putMany, three tags | 1594–1620 → 1569–1616 | 946–963 → 787–812 | 42803–45730 → 2881–2897 |
| Indexed putMany, ten tags | 3631–3722 → 3862–3925 | 1438–1479 → 1478–1480 | 45135–47150 → 3955–4157 |
| Indexed getMany, three tags | 112–114 → 120–129 | 109–137 → 119–138 | 6348–7103 → 966–1091 |
| Indexed increment, three tags | 69–70 → 70–72 | 68–96 → 66–87 | 739–751 → 85 |
| Indexed touch, three tags | 71 → 117–118 | 68–94 → 109–110 | 478–576 → 173–207 |

Indexed writes without tags clear prior reverse membership. A tagged touch takes two script calls so the second can declare every index key and verify the current tags before extending any deadline. The three-tag Cluster batch wrote about 34,500 entries/s, up from 2,200–2,340 in this single-client workload.

Server command counts for the same 100 keys show one standalone `MGET` with three or ten tags. Neither read fetched any index fields. The timing difference on Redis remains unexplained. Standalone writes previously used one script for up to 1,000 entries regardless of tag count. To bound the time other clients wait, each script handles at most 256 entry-tag pairs, or a single entry if it has more than 256 tags. That splits three-tag batches into groups of up to 85 entries and ten-tag batches into groups of up to 25. That took two and four warm `EVALSHA` calls respectively. Cluster needed 12 scripts and 12 `MGET` calls in both cases.

### Distribution and cleanup

Write 50,000 batches of 20 consecutive decimal keys with a shared tag per batch, 32-byte values and a one-day TTL. Compare changes in total server `used_memory` and warm `EVALSHA` counts, including data and indexes. Each row is one run. A fixed hash tag in the prefix pins the store to one slot.

| Redis layout | Entries per primary | Bytes per entry | Write scripts | Seconds |
| --- | --- | ---: | ---: | ---: |
| Standalone | 1,000,000 | 391 | 50,000 | 13.2 |
| Cluster, pinned | 0 / 1,000,000 / 0 | 391 | 50,000 | 15.0 |
| Cluster, distributed | 333,057 / 333,981 / 332,962 | 514 | 494,610 | 74.0 |

The distributed case stored 494,610 forward hashes because most tags covered several buckets. A separate 100-key batch with one tag issued 12 scripts and read back with 12 MGETs, four per primary. Standalone and pinned each needed one of each. These are sequential calls. The pinned case trades distribution for fewer calls and smaller indexes.

With `CACHE_BENCHMARK_INVALIDATE` set to 1, 1000 and 100000, the five-sample median times on Redis were 0.23, 3.74 and 473 ms, versus 0.20, 2.68 and 467 ms before. Worker-array took 0.001, 0.063 and 21.6 ms. Its scan occupies the worker until it finishes.

For a separate contention check, give 100,000 entries two shared tags, 128-byte values and a one-day TTL. Invalidate one tag and prune the other. Each prune removed all 100,000 stale fields. A second coroutine on a separate socket read a warm key on the first primary, sleeping 150 µs between replies. Each row shows one run, including scheduling delays.

| Server | Invalidate / prune (ms) | Competing GET p99, idle / invalidate / prune (µs) |
| --- | --- | --- |
| Redis | 664 / 450 | 190 / 1662 / 966 |
| Valkey | 525 / 453 | 170 / 1205 / 948 |
| Redis Cluster | 658 / 510 | 244 / 1927 / 955 |

With three pool slots, splitting bucket traversal across three coroutines cut 150 empty invalidations from 315 to 202 ms and 150 single-entry invalidations from 352 to 201 ms. Competing GET medians rose from 78 to 200 µs and 85 to 178 µs. With one slot, empty invalidations took 272 and 274 ms. Serial traversal keeps the caller's pinned connection and leaves other slots available.

## Conditional inserts and replica reads

Count statements with the connection query log before and inside an explicit transaction. Use a new key, repeat the add, then set its expiry in the past and add again. The cache table has a primary key on `key`. SQLite, PostgreSQL 17, MySQL 8.4 and MariaDB 11.8 gave the same counts for the first two strategies.

| Strategy | New | Live | Expired |
| --- | ---: | ---: | ---: |
| Read expiry first | 2 | 1 | 2 |
| Try insert first, then update if expired | 1 | 2 | 2 |
| PostgreSQL conditional upsert | 1 | 1 | 1 |

While the live duplicate's transaction was still open, another session could take `FOR UPDATE NOWAIT` after the expiry read on all three network drivers. The insert-first path blocked that lock on MySQL and MariaDB. PostgreSQL allowed it after insert-first but blocked it after conditional upsert. Reading expiry first also avoids serializing a rejected value. If pruning wins a race against an expired-row update, the store makes one more insert attempt.

With separate read and write handles, ordinary and explicit replica reads each took one statement for a live key or a two-key batch with one miss. Both paths shared one borrowed logical connection. Ordinary reads used the writer. This shifts read load to the writer on split databases.

For JWT storage, add a revocation twice without changing its key. The first call on SQL read expiry and inserted the record. The repeat read expiry and verified the existing record. On Redis 8.0.6 with indexing enabled, warm script and server command counts showed one `EVALSHA` on the first call and one `EVALSHA` plus one `GET` on the repeat.
