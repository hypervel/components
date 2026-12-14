# HTTP request measurements

## Coroutine and request context

The context helpers call Swoole directly and only convert enum keys. The HTTP server sets the current request before middleware runs. The kernel sets it again in case middleware replaced it. When the object is unchanged, the second call now skips the write.

A string read took 21% less time and setting the same request took 48% less. Before the change, a warm plain request made 21 context lookups and a chirps page made 56. The page resolved the request through the container once. The timing ranges overlapped for container resolution and all six whole requests.

Compared with `f8b3bba91` on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache enabled and JIT disabled. Times are median nanoseconds across seven alternating process pairs for individual calls and five for [whole requests](README.md). Each process took three 40 ms samples on one CPU. Peak heap was unchanged.

The individual calls used temporary `MicroBenchmark` loops inside one coroutine. The explicit ID was the current coroutine’s ID. The request cases used a booted Testbench application and two prebuilt requests for replacement.

| Operation | Before (ns) | After (ns) | Ranges before / after |
| --- | ---: | ---: | --- |
| Read a string key | 67.8 | 53.6 | 66.9–77.5 / 53.3–58.5 |
| Read a missing key | 71.2 | 57.1 | 70.1–76.8 / 56.9–62.0 |
| Read an enum key | 107.0 | 93.1 | 104.9–117.9 / 92.2–103.7 |
| Read by coroutine ID | 83.2 | 71.8 | 82.1–88.5 / 66.8–76.8 |
| Read with ID `-1` | 64.4 | 48.7 | 64.2–68.2 / 48.3–51.4 |
| Write a value | 64.7 | 51.6 | 63.7–71.3 / 50.1–58.2 |
| Check a present key | 63.0 | 52.0 | 62.0–71.2 / 47.8–57.3 |
| Write and remove a value | 148.4 | 116.5 | 144.8–163.9 / 115.3–124.2 |
| Increment with `override()` | 217.6 | 185.9 | 212.8–235.0 / 182.2–205.4 |
| `getOrSet()` hit | 100.9 | 84.1 | 97.5–109.3 / 82.7–95.3 |
| `getOrSet()` miss and removal | 316.1 | 267.1 | 312.5–341.4 / 262.7–286.6 |
| `Coroutine::id()` | 31.0 | 18.9 | 30.3–32.9 / 18.7–20.2 |
| `Coroutine::inCoroutine()` | 30.4 | 21.6 | 30.1–32.5 / 20.5–22.1 |
| Read non-coroutine storage | 59.5 | 35.9 | 58.4–66.0 / 34.7–38.3 |
| Read the current request | 92.1 | 74.1 | 91.3–98.6 / 73.9–79.9 |
| Set the same request | 221.6 | 115.6 | 219.1–237.9 / 113.6–125.7 |
| Replace the request | 325.0 | 277.8 | 318.4–343.9 / 270.6–305.7 |
| Set twice and forget the request | 729.9 | 524.5 | 704.1–744.0 / 519.1–574.8 |
| Read a request value | 108.6 | 90.6 | 106.4–111.3 / 89.0–96.3 |
| Write a request value | 117.2 | 99.4 | 115.8–135.9 / 97.9–111.6 |
| Write and remove a request value | 264.7 | 214.8 | 242.1–269.4 / 208.9–224.8 |
| Remove without a value map | 96.9 | 78.6 | 93.5–104.4 / 76.3–82.4 |
| Resolve `Request::class` through the container | 1,021.2 | 986.6 | 989.0–1,102.2 / 972.3–1,041.7 |
| `request-plain` | 63,601.5 | 62,306.0 | 60,283.8–65,114.3 / 61,874.7–68,034.0 |
| `request-browser` | 68,029.4 | 68,222.4 | 67,396.1–72,815.2 / 68,045.8–68,489.6 |
| `request-cors` | 65,089.4 | 65,201.8 | 64,495.2–65,555.7 / 64,317.6–66,707.8 |
| `request-json-post` | 72,508.1 | 73,264.0 | 71,463.2–72,917.7 / 71,908.6–75,521.8 |
| `request-chirp` | 371,657.1 | 371,343.3 | 364,368.3–380,078.2 / 369,659.1–435,501.5 |
| `request-chirps-page` | 705,307.7 | 706,384.4 | 690,721.4–733,963.6 / 695,682.9–738,200.4 |

## Input transformations

`TrimStrings` and `ConvertEmptyStringsToNull` count the bytes in nested field names as they walk the input. Each middleware uses one local counter across the query and body. Subclasses keep the existing hooks and coroutine-local counter. Both paths skip rebuilding an unchanged Symfony `InputBag`.

Compared with `23fcf3237` on PHP 8.5.13 and Swoole 6.3.1, CLI OPcache on and JIT off. Median nanoseconds from seven alternating pairs of fresh processes, five for registration and HTTP. Each process ran three 40 ms samples on one CPU. The whole-request ranges overlapped.

The temporary `MicroBenchmark` cases run both middleware in order on a prepared request. Cases that change values restore the input each iteration. The custom case counts calls in a `TrimStrings` subclass. The exclusion cases use 100 rows with two string fields each. Exact exclusions miss and the wildcard matches one field per row.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| Empty query and body | 1,234.0 | 866.0 | 1,216.6–1,324.2 / 851.2–986.0 | 0 |
| One page parameter | 2,888.2 | 1,655.9 | 2,851.7–3,153.6 / 1,613.8–1,694.5 | -304 |
| One query field and three form fields | 5,250.0 | 2,747.1 | 5,198.6–5,528.9 / 2,681.5–2,766.7 | -304 |
| 100 numbers | 33,862.7 | 9,987.8 | 33,755.3–35,460.7 / 9,943.5–10,580.5 | -2,584 |
| 100 strings | 64,538.6 | 36,385.1 | 63,280.4–65,300.8 / 35,570.6–36,936.2 | -2,584 |
| 100 rows of three fields | 152,799.7 | 74,187.7 | 151,153.9–159,909.3 / 73,235.3–75,333.5 | -224 |
| 100 doubly nested numeric fields | 148,110.9 | 57,406.9 | 145,516.4–150,123.1 / 56,936.5–61,668.9 | -216 |
| 100 rows with custom trimming middleware | 163,672.3 | 132,763.4 | 161,136.8–172,453.1 / 131,136.4–138,675.3 | -224 |
| Three fields to trim or convert | 4,361.9 | 3,133.3 | 4,250.1–4,390.8 / 3,068.1–3,368.8 | +32 |
| 100 strings to trim | 76,192.3 | 53,448.6 | 75,190.9–80,742.7 / 52,539.0–54,849.2 | +32 |
| Only the last of 100 strings needs trimming | 71,703.1 | 50,971.0 | 70,714.9–73,068.4 / 50,584.5–55,822.6 | +32 |
| 100 rows with whitespace and empty strings | 197,844.9 | 115,567.8 | 195,311.8–200,060.0 / 113,883.1–120,410.4 | +32 |
| 100 pairs of strings, default exclusions | 165,121.2 | 96,414.2 | 161,424.5–167,517.6 / 95,942.3–97,824.5 | -224 |
| One extra exact exclusion | 183,260.6 | 96,802.3 | 180,222.0–189,686.4 / 96,346.4–98,361.0 | -224 |
| Ten extra exact exclusions | 248,728.4 | 96,963.7 | 247,095.6–254,358.7 / 96,508.0–106,813.6 | -376 |
| One extra exact exclusion and one wildcard | 242,864.9 | 170,651.1 | 239,258.1–249,908.1 / 167,448.4–173,827.0 | -216 |
| Reset and register one exclusion | 124.0 | 289.9 | 122.7–125.2 / 286.3–291.3 | +376 |
| Reset and register ten exclusions | 327.1 | 812.6 | 323.9–330.1 / 800.1–838.2 | +376 |
| Reset and register 100 exclusions | 1,671.4 | 5,207.8 | 1,659.1–1,759.6 / 5,172.1–5,275.3 | +2,616 |
| `request-plain` | 61,909.3 | 60,414.2 | 60,956.2–64,338.2 / 59,218.0–64,300.5 | -376 |
| `request-browser` | 68,634.0 | 65,831.7 | 66,793.4–75,313.9 / 65,027.9–67,863.5 | -376 |
| `request-cors` | 65,199.3 | 62,998.1 | 64,086.0–70,198.3 / 62,376.5–64,943.5 | -376 |
| `request-json-post` | 72,833.2 | 69,154.3 | 70,705.4–74,220.8 / 67,954.2–71,038.1 | 0 |
| `request-chirp` | 374,497.6 | 375,831.6 | 364,562.9–399,322.9 / 368,648.9–408,117.2 | -376 |
| `request-chirps-page` | 702,602.1 | 710,242.8 | 698,950.4–713,207.0 / 701,858.6–715,696.1 | -376 |

Registration timings include the reset. Peak heap for those rows was measured separately from an empty exclusion list. Ten exact names retained 696 extra bytes per worker and 100 retained 8,248 extra bytes. After 1,000 warmup requests, 4,000 more distinct field names added no retained heap. The index holds only the registered exclusions.

Cloning each middleware added 96 peak bytes even for empty requests. Separate recursive implementations for the two middleware saved a few more microseconds on 100 strings but duplicated the size limit and traversal.
