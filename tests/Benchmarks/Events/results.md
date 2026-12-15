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
