# Event dispatch results

## Preparing class listeners and looking up exact names

A prepared callback keeps the parsed class and method. It still resolves the handler from the container on every call. Queue eligibility uses `is_a()`. When only exact names can match, the base dispatcher reads the prepared callbacks directly. Subclasses retain their lookup and parsing hooks.

Compared with `52aa262a5` on PHP 8.5.13, CLI OPcache on, JIT off. Median nanoseconds over seven alternating pairs of fresh processes with three 40 ms samples per process. The last five rows use the Eloquent and HTTP suites.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `unhandled` | 237.4 | 235.7 | 233.3–246.7 / 233.4–240.6 | 0 |
| `first-dispatch` | 2,742.7 | 2,696.4 | 2,683.9–3,096.8 / 2,610.2–2,796.7 | +216 |
| `class` | 1,453.1 | 978.5 | 1,438.4–1,487.9 / 947.6–993.8 | 0 |
| `class-method` | 1,678.7 | 1,113.1 | 1,647.1–2,035.9 / 1,082.7–1,166.7 | -120 |
| `class-array` | 1,125.9 | 976.6 | 1,114.8–1,155.3 / 969.0–1,013.5 | 0 |
| `closure` | 632.4 | 534.7 | 629.9–645.1 / 528.4–537.6 | 0 |
| `wildcard` | 2,126.4 | 1,703.5 | 2,066.1–2,261.8 / 1,677.6–2,060.6 | -88 |
| `observer` | 1,086.8 | 586.6 | 1,080.5–1,091.4 / 577.5–597.1 | -120 |
| `observe-all` | 759.5 | 758.2 | 754.9–802.3 / 749.2–788.2 | 0 |
| `save-update-observer` | 44,111.7 | 40,664.4 | 43,659.1–44,848.0 / 39,649.7–41,211.7 | 0 |
| `save-update` | 36,807.0 | 36,697.8 | 35,886.8–38,921.3 / 36,096.9–37,943.0 | 0 |
| `hydrate-listener-100` | 160,857.7 | 135,300.6 | 158,118.8–169,607.8 / 131,563.1–140,688.1 | 0 |
| `request-plain` | 58,994.7 | 59,214.4 | 58,071.0–60,692.4 / 57,127.3–61,118.1 | 0 |
| `request-chirps-page` | 697,441.2 | 698,020.1 | 688,491.1–772,668.7 / 681,175.9–707,436.8 | 0 |

Dispatch to a class method took 34% less time. The first dispatch including registration and removal had overlapping ranges. Preparing 1,000 distinct event registrations for the same `Class@method` retained an additional 296,000 bytes. This cost scales with registrations. Dispatching 20,000 different names through one wildcard left the registry sizes unchanged and released each payload.

Saving a model with one `saved` observer took 7.8% less time. The benchmark uses an anonymous observer, whose name takes extra work to parse. Hydrating 100 models with a closure listening for retrieval took 16% less time. Neither HTTP scenario showed a clear change.

## Wildcard matching and observer dispatch

The base dispatcher compares trailing-star patterns as literal prefixes and retains the UTF-8 check on matches. Complex patterns and custom wildcard compilers still use the compiled regex. The first group of matching callbacks can be reused until another group matches. Events with only passive observers skip active listener resolution.

Compared with `6e570e566` on PHP 8.5.13, CLI OPcache on, JIT off. Median nanoseconds over seven alternating pairs of fresh processes with three 40 ms samples per process. Separate probes dispatched an object with or without a matching interface, and called a class method through a dispatcher subclass.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `unhandled` | 241.1 | 240.6 | 234.1–263.4 / 236.7–299.3 | 0 |
| `first-dispatch` | 2,675.6 | 2,614.5 | 2,636.9–2,981.4 / 2,490.1–2,940.0 | +64 |
| `class-method` | 1,138.7 | 1,013.7 | 1,084.7–1,297.3 / 989.8–1,062.1 | 0 |
| `closure` | 562.3 | 482.0 | 529.6–664.1 / 466.8–595.1 | 0 |
| `wildcard` | 1,747.1 | 1,298.4 | 1,633.8–2,007.2 / 1,270.0–1,812.1 | -248 |
| `observer` | 584.6 | 504.1 | 575.7–635.6 / 476.9–646.7 | 0 |
| `observe-all` | 762.0 | 517.0 | 744.2–823.5 / 503.4–650.1 | -248 |
| `observe-overlap` | 1,045.3 | 785.7 | 1,022.2–1,071.5 / 759.5–933.6 | -216 |
| `prefix-miss-1` | 624.6 | 517.5 | 598.6–660.5 / 496.7–549.7 | 0 |
| `prefix-hit-1` | 1,021.6 | 717.4 | 959.5–1,030.9 / 673.3–786.2 | -248 |
| `has-prefix-1` | 172.4 | 131.7 | 166.6–192.3 / 131.0–150.1 | 0 |
| `prefix-miss-12` | 1,820.3 | 978.3 | 1,732.5–2,169.9 / 930.6–1,203.8 | 0 |
| `prefix-hit-12` | 2,254.0 | 1,214.8 | 2,162.7–2,630.8 / 1,132.0–1,729.4 | -248 |
| `has-prefix-12` | 1,274.5 | 583.2 | 1,235.0–1,665.6 / 556.1–620.8 | 0 |
| `overlap` | 1,358.9 | 1,213.9 | 1,301.3–1,487.8 / 1,107.6–1,284.1 | -32 |
| Interface match | 1,031.5 | 893.3 | 1,020.1–1,100.1 / 889.4–954.1 | -248 |
| Interface miss | 689.5 | 622.1 | 684.1–733.9 / 612.1–647.9 | 0 |
| Dispatcher subclass | 1,660.5 | 1,701.3 | 1,640.4–1,709.5 / 1,647.5–1,759.1 | 0 |
| `request-plain` | 59,237.8 | 59,839.2 | 57,169.6–76,268.7 / 57,840.1–64,748.6 | 0 |
| `request-chirps-page` | 704,550.6 | 699,891.7 | 683,031.5–819,108.3 / 681,475.9–757,506.4 | 0 |

One matching prefix took 30% less time. With twelve prefixes, both a hit and a miss took 46% less time. The HTTP and subclass ranges overlapped.

Registering both a listener and an observer for each prefix retained 416 extra bytes for one prefix, 1,176 for twelve and 81,016 for 1,000. Dispatching 20,000 matching and 20,000 unrelated names left the registration counts unchanged and released the payloads. Forgetting the patterns cleared the stored prefixes.

Combining patterns into one regex sped up misses but added 10–15% to hits with four or twelve patterns. Caching the resolved listeners per object class sped up repeated interface dispatches but added 8–16% to common class and closure listeners in the version that kept the cache separate from public listener lookup.

## Broadcast jobs and queue options

Broadcast jobs reuse class metadata to find public properties. Queue option reads look up defaults only when the object has a value and check inheritance only when an attribute is present. Seven alternating pairs of fresh processes on PHP 8.5.13 ran three 40 ms samples each with CLI OPcache on and JIT off. Both revisions include the fixes for uninitialized queue options.

| Scenario | Median ns before → after | Ranges before / after | Peak bytes before → after |
| --- | ---: | ---: | ---: |
| `broadcast` | 2,873 → 1,884 | 2,823–3,120 / 1,866–2,097 | 1,584 → 760 |
| [Queue](../Queue/README.md) `payload-none` | 8,512 → 7,364 | 8,313–8,872 / 6,966–7,736 | 5,328 → 5,328 |
| Queue `payload-schedule` | 8,950 → 7,937 | 8,816–9,238 / 7,415–8,388 | 5,400 → 5,400 |
| Queue `payload-job` | 12,428 → 11,116 | 11,877–13,161 / 10,710–11,765 | 5,440 → 5,440 |

Separate probes measured broadcast construction with no queue attributes (2,039 → 1,337 ns), one inherited attribute with a child property (2,464 → 1,881 ns) and all five attributes present (4,382 → 4,368 ns, overlapping ranges). Preparing the payload alone took 886 → 554 ns, or 913 → 821 ns with 16 private fields. Using the reflection cache to instantiate a queued listener took 94 ns versus 80 ns for direct reflection, so that path stayed unchanged.

For 128 loaded event classes, retained heap after building jobs and reading payloads rose from 181,416 to 431,272 bytes. Ten more passes added no memory and all event instances were released. The HTTP controls had overlapping ranges for plain JSON (59.8 → 58.1 µs) and the chirps page (677.6 → 678.2 µs).
