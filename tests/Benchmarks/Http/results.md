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
