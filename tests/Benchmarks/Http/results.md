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

## Session reads, writes and copied contexts

The built-in stores update attributes in place in one session state per store and coroutine. Key checks stop at the first decisive value. A custom store still gets its attribute hooks. Saving still prepares a separate copy so a failed write can be retried with the original flash data.

The first six rows isolate the change to `Arr::set()` and `Arr::forget()` against `d96684d9b`. Both release temporary references before calling an object’s offset methods. The cases use three path segments and an array or `ArrayObject`. Removal includes restoring the key unless it is a miss. The session comparison includes the array fix on both sides and starts with the fix for `pull()` losing changes made by a default callback.

PHP 8.5.13 and Swoole 6.3.1, CLI OPcache on, JIT off. Medians over seven alternating pairs of fresh processes for individual operations and five for [whole requests](README.md), with three 40 ms samples per process on one CPU. Peak heap changes compare one invocation. Temporary `MicroBenchmark` cases used a no-op session handler. The subclass forwards both attribute hooks. The fresh session cycle clears context and sets the ID before starting in the same coroutine.

The web cases used the array session driver and a valid encrypted session cookie. Field counts exclude the token, marker and framework bookkeeping. The write case adds two values and flashes a message. Each child reads the marker from a copy of the request context. Response checks ran before timing.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| Set a nested array key | 463.4 | 457.6 | 453.7–478.2 / 451.6–470.7 | 0 |
| Set an object offset | 631.5 | 639.4 | 609.7–848.0 / 620.7–688.9 | 0 |
| Remove a nested array key | 571.9 | 532.9 | 561.3–598.7 / 527.3–542.3 | 0 |
| Remove an object offset | 570.3 | 550.0 | 559.9–653.8 / 527.8–596.4 | 0 |
| Remove a missing nested key | 506.6 | 470.8 | 498.9–513.0 / 466.3–475.7 | +8 |
| Remove a key inside an object’s array | 705.5 | 659.1 | 683.5–759.6 / 649.7–665.0 | -24 |
| Read the session ID | 77.8 | 85.2 | 77.0–81.3 / 83.2–87.8 | 0 |
| Read one key | 229.4 | 116.5 | 223.5–237.7 / 114.5–118.5 | 0 |
| Read a missing key | 259.6 | 151.7 | 256.6–268.1 / 149.0–154.0 | 0 |
| Read a nested key | 427.7 | 414.6 | 421.0–454.0 / 408.4–425.4 | 0 |
| `has` on one key | 703.0 | 135.0 | 687.6–710.2 / 132.2–145.3 | -928 |
| `has` on two keys | 1,259.7 | 614.0 | 1,231.1–1,309.6 / 606.4–643.5 | -496 |
| `hasAny` on two keys | 987.4 | 353.8 | 969.4–1,019.6 / 349.2–360.9 | -496 |
| `exists` on a null value | 807.3 | 179.1 | 769.8–888.3 / 177.4–187.8 | -1,304 |
| Set a valid ID | 209.1 | 245.7 | 207.1–210.6 / 238.9–248.9 | 0 |
| Update one key | 503.5 | 178.7 | 496.9–544.6 / 176.5–187.1 | -1,032 |
| Write two keys together | 654.9 | 510.6 | 640.9–667.9 / 505.4–537.6 | -408 |
| Update one key with 100 extra fields | 896.2 | 177.8 | 881.2–946.2 / 176.2–183.8 | -8,904 |
| Update one key through a subclass | 543.6 | 415.3 | 539.6–550.3 / 409.7–418.5 | -624 |
| Set previous URL and route with 100 extra fields | 2,398.6 | 1,070.6 | 2,361.9–2,505.9 / 1,062.9–1,115.7 | -8,832 |
| Flash and age twice | 7,013.3 | 4,987.1 | 6,904.0–7,470.1 / 4,858.2–5,339.2 | -880 |
| Write and pull with 100 extra fields | 2,148.0 | 361.9 | 2,107.6–2,230.1 / 356.2–364.2 | -8,904 |
| Pull a missing key | 791.0 | 150.0 | 774.1–819.7 / 146.7–161.3 | -840 |
| Write and pull a nested key | 2,088.7 | 1,616.3 | 2,047.9–2,189.9 / 1,556.8–1,679.1 | -928 |
| Pull with a default that writes a sibling | 1,423.0 | 971.4 | 1,389.9–1,592.4 / 959.2–1,029.1 | -656 |
| Write and forget one key | 1,173.9 | 506.2 | 1,161.0–1,216.4 / 499.5–532.5 | -1,136 |
| Start, record previous page and save | 6,030.6 | 4,274.8 | 5,952.8–6,274.9 / 4,212.8–4,492.7 | 0 |
| Same cycle with a cleared context and new token | 8,321.7 | 6,710.8 | 8,187.4–8,731.3 / 6,582.0–7,116.1 | -216 |
| Capture a context with one session | 171.8 | 317.0 | 169.8–173.7 / 316.0–323.2 | +472 |
| Set a key and update it in a child | 2,656.4 | 2,343.9 | 2,569.2–3,040.9 / 2,282.4–2,531.7 | -528 |
| Fork one child that reads | 2,351.3 | 2,121.1 | 2,211.8–2,534.7 / 2,076.5–2,311.6 | +96 |
| Capture a context with three stores | 270.6 | 723.7 | 268.5–279.3 / 712.8–748.3 | +664 |
| Three stores, set a nested key and update it in a child | 3,272.2 | 3,554.5 | 3,215.6–3,517.1 / 3,504.5–3,922.3 | -88 |
| GET without session middleware | 60,631.0 | 59,907.2 | 58,751.9–63,566.5 / 58,997.8–59,981.3 | 0 |
| Web GET, 3 fields | 249,590.9 | 240,552.6 | 246,011.3–267,464.3 / 232,462.2–259,027.2 | +96 |
| Web GET, 100 fields | 272,750.1 | 258,352.8 | 266,371.0–276,171.5 / 251,657.1–263,330.3 | +96 |
| Web GET with writes, 100 fields | 284,651.1 | 268,421.1 | 280,787.0–292,449.9 / 263,997.0–272,715.0 | +160 |
| Read-only GET, 3 fields | 144,738.1 | 142,478.8 | 142,331.9–147,652.6 / 138,068.8–153,724.1 | +96 |
| Web GET with 10 child reads, 3 fields | 295,970.6 | 289,165.4 | 291,283.5–311,827.9 / 288,135.0–292,647.7 | +192 |

With 100 extra fields the two previous-page writes added 520 peak bytes, down from 9,352. The web requests with that payload took 5–6% less time. The other request ranges overlapped.

Capturing a context now makes a separate state object for each session store. With one store this added 145 ns. With three, the median for a parent and child write rose 282 ns, though the ranges overlapped. Reading and setting the ID added 7 and 37 ns respectively.

A separate comparison kept the simpler reads, key checks and flash handling but left attributes in their own context slot. With 100 extra fields that version still copied 8,248 bytes per update and took 670 ns against 178 ns in place. It was faster on a subclass write (331 vs 421 ns) and the fresh session cycle (6.34 vs 6.66 µs, overlapping ranges). Both remained faster than the original implementation.

## Config reads and session middleware

A warm web GET made nine config reads. Six asked for the session array, including five in `StartSession`. The middleware still reads live configuration across driver resolution, application code and cookie callbacks. A shortcut in the config repository saved 60 ns per top-level hit but added 23 ns to `session.driver`. Improving the first lookup in `Arr::get()` helped both.

Compared with `1fa4590f4` using PHP 8.5.13, Swoole 6.3.1, CLI OPcache on and JIT off. Temporary `MicroBenchmark` cases ran in seven alternating pairs of fresh processes, with three 40 ms samples per process on one CPU. Times are medians. The first table isolates `Arr::get()`. Peak heap was unchanged. A subclass that overrides `exists()` still uses that hook and paid about 11 ns more for a miss.

| Operation | Before (ns) | After (ns) | Ranges before / after |
| --- | ---: | ---: | --- |
| Top-level key | 83.7 | 41.0 | 82.6–98.5 / 40.6–43.1 |
| Nested key | 261.2 | 210.3 | 259.9–262.9 / 208.4–215.5 |
| Missing key | 111.0 | 72.9 | 110.1–113.8 / 72.3–73.8 |
| Missing nested key | 268.1 | 217.6 | 266.3–271.2 / 215.6–247.0 |
| Literal dotted key | 82.3 | 40.0 | 81.4–100.5 / 39.6–44.7 |
| Decimal key | 246.5 | 121.0 | 243.1–267.4 / 120.1–135.9 |
| `ArrayObject` key | 166.4 | 167.6 | 163.8–168.6 / 164.9–192.1 |
| Nested `ArrayObject` lookup | 477.7 | 479.2 | 475.7–482.6 / 475.5–544.9 |
| Miss with a custom `exists()` | 105.8 | 116.4 | 104.2–109.8 / 113.8–129.1 |
| Read the session config array | 131.7 | 85.2 | 129.9–145.7 / 83.5–94.0 |
| Read `session.driver` | 311.0 | 260.7 | 308.6–316.5 / 257.0–298.5 |
| Change `session.block` and read it back | 782.8 | 728.4 | 770.2–820.5 / 721.9–958.8 |

### Starting a session

Both sides include the array change. The request checks the normalized headers together. Session startup drops two closures and reads the route once per decision. Cookie expiration uses whole seconds from the system clock unless Carbon has a test clock. The middleware cases use a prepared GET, the array driver and a response with no application work.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| No prefetch headers | 416.2 | 103.2 | 410.1–444.5 / 100.2–108.4 | -216 |
| `X-Moz` match | 71.4 | 71.6 | 70.5–72.7 / 70.6–77.2 | 0 |
| `Purpose` match | 214.8 | 102.5 | 210.9–228.4 / 97.6–108.3 | -32 |
| `Sec-Purpose` with a parameter | 472.6 | 229.0 | 468.2–494.1 / 227.7–240.0 | 0 |
| `Sec-Purpose` with a different first token | 456.1 | 214.5 | 453.2–460.3 / 212.4–217.4 | 0 |
| Resolve the session and set its ID | 1,096.2 | 801.8 | 1,069.0–1,139.5 / 796.6–849.1 | -544 |
| Start the session | 4,425.9 | 3,924.4 | 4,199.3–4,556.8 / 3,780.3–3,994.1 | -872 |
| Record the previous URL and route | 4,408.4 | 3,918.1 | 4,320.4–4,701.0 / 3,872.7–4,188.0 | 0 |
| Compute cookie expiration | 1,375.4 | 492.3 | 1,304.9–1,563.5 / 479.5–511.9 | -960 |
| Add the session cookie | 3,669.2 | 2,354.1 | 3,496.2–4,120.1 / 2,334.5–2,465.7 | -736 |
| Run `StartSession` | 35,134.7 | 31,432.8 | 34,603.8–35,573.8 / 30,411.5–34,253.0 | -440 |
| Run `StartSession` on a read-only route | 11,782.5 | 9,774.1 | 11,456.2–12,161.3 / 9,664.8–10,287.6 | -872 |

Expiration on browser close took 152 → 157 ns. With a test clock the ranges overlapped at 7.45 → 7.37 µs. Reusing the lifetime setting directly saved another 134 ns in a prototype but would duplicate the lifetime calculation to preserve subclass overrides.

### Whole requests

The [HTTP harness](README.md) used the same web cases as the session store measurements above. The first comparison ran five alternating pairs. The second swapped the worktrees and ran seven pairs. Each row compares the same code change in both runs.

| Change and request | Before (µs) | After (µs) | Swapped before (µs) | Swapped after (µs) |
| --- | ---: | ---: | ---: | ---: |
| Array lookup, Plain GET | 59.72 | 61.67 | 60.43 | 59.78 |
| Array lookup, Chirps page | 719.91 | 754.35 | 707.74 | 710.87 |
| Array lookup, One chirp | 374.46 | 374.84 | 372.57 | 369.08 |
| Array lookup, Web GET, 3 fields | 240.61 | 241.50 | 242.08 | 238.19 |
| Session middleware, Plain GET | 59.30 | 58.91 | 59.68 | 60.05 |
| Session middleware, Web GET, 3 fields | 248.49 | 229.04 | 237.72 | 229.10 |
| Session middleware, Web GET, 100 fields | 255.45 | 248.62 | 256.96 | 250.85 |
| Session middleware, Read-only GET, 3 fields | 139.89 | 134.72 | 139.29 | 137.14 |
| Session middleware, Web GET with writes, 100 fields | 266.82 | 260.70 | 268.37 | 263.19 |

All request ranges overlapped for the array lookup. For the middleware and prefetch changes, the web GET with 100 fields took about 2.5% less time with separate ranges in both comparisons. The other request ranges overlapped in at least one comparison.

## Session cookies and integer deadlines

The session ID already used the current request’s cookie settings. Applying them to related cookies adds work, especially when the cookie jar would otherwise use its defaults. The first two columns compare `259481410` with `14d38ff01` on settings that produce identical cookies. The last two isolate the clock change against `22bef2a28`. Each comparison used the same temporary `MicroBenchmark` cases, PHP 8.5.13, Swoole 6.3.1, CLI OPcache on, JIT off and one CPU. Times are medians of seven alternating process pairs with three 40 ms samples per process.

| Operation (µs) | Before cookie fix | After cookie fix | Before clock change | After clock change |
| --- | ---: | ---: | ---: | ---: |
| Create XSRF cookie | 3.54 | 3.79 | 3.80 | 1.86 |
| Write cookie session data | 6.66 | 8.48 | 9.06 | 4.54 |
| Expire cookie session data | 3.50 | 5.25 | 5.36 | 3.65 |
| Create remember-me cookie | 3.45 | 5.46 | 5.46 | 3.33 |
| Write cookie session data with a domain callback | 6.51 | 9.29 | 9.58 | 5.17 |

The callback returned the configured domain. Before the fix, these cookies skipped it. A separate shortcut for the built-in jar cut a payload write from 4.76 to 2.78 µs in five pairs, but duplicated cookie construction and changed how often custom clocks ran.

### Reading the clock

`InteractsWithTime` reads the system clock directly for integer delays when the application uses the default date factory and no test clock. The live timestamp and integer deadline cases each saved 960 bytes of peak heap. The cache case computes a file entry’s expiration. The queue case builds a delayed job record without inserting it.

| Operation | Before (ns) | After (ns) | Ranges before / after |
| --- | ---: | ---: | --- |
| Current timestamp | 1,423.5 | 395.5 | 1,325.3–1,592.7 / 366.6–418.8 |
| Immediate deadline | 1,463.4 | 414.5 | 1,386.3–1,545.3 / 403.1–457.4 |
| Two-hour delay | 1,855.3 | 436.1 | 1,819.4–1,887.5 / 427.4–482.8 |
| Negative delay | 1,457.0 | 423.7 | 1,402.6–1,554.1 / 405.8–444.2 |
| Absolute deadline | 19,703.8 | 20,334.9 | 19,114.5–21,272.2 / 19,334.2–22,671.4 |
| Cache expiration | 1,934.7 | 474.6 | 1,827.0–2,202.3 / 471.5–524.7 |
| Queue record | 3,578.5 | 955.9 | 3,388.2–3,865.3 / 938.0–1,049.8 |
| Current timestamp with a date callback | 1,593.9 | 1,545.3 | 1,493.7–1,768.6 / 1,499.0–1,599.1 |
| Current timestamp with a frozen clock | 7,883.3 | 8,493.1 | 7,576.9–9,020.9 / 7,809.2–8,880.7 |

Frozen clock reads were slower in both orders, by 0.61 and 0.51 µs, with overlapping ranges. The positive delay with a frozen clock took 8.79 → 8.71 µs.

### Request forgery middleware

With the clock change on both sides, handling the response directly and reading config from the injected application cut the middleware from 3,319 to 2,919 ns and saved 824 bytes. On a read-only session it took 514 → 296 ns and saved 736 bytes. The response callback removal alone took 3,426 → 2,946 ns. In seven processes alternating the order of the two lookups, reading session config took 199 → 154 ns.

### Whole requests

The web GETs used the array session driver and a valid encrypted ID. A regular GET used the clock helper twice in the session handler and once for XSRF. A read-only GET used it once. The plain and chirps requests never called it. The middleware comparison includes the clock change on both sides.

| Change and request | Before (µs) | After (µs) | Swapped before (µs) | Swapped after (µs) |
| --- | ---: | ---: | ---: | ---: |
| Clock, web GET, 3 fields | 231.25 | 216.29 | 231.99 | 215.89 |
| Clock, web GET, 100 fields | 251.82 | 239.73 | 250.73 | 233.52 |
| Clock, read-only GET, 3 fields | 138.34 | 132.34 | 136.00 | 129.84 |
| Clock, plain GET | 60.36 | 60.10 | 60.43 | 60.41 |
| Clock, chirps page | 706.76 | 741.53 | 726.05 | 702.04 |
| Middleware, web GET, 3 fields | 209.60 | 213.90 | 210.16 | 210.42 |
| Middleware, read-only GET, 3 fields | 127.57 | 128.30 | 127.27 | 128.80 |
| Middleware, plain GET | 59.02 | 60.31 | 59.75 | 59.96 |

The clock change reduced the median time of the small web GET by 6–7% in both orders. The ranges separated only in the swapped comparison. The middleware’s whole-request ranges overlapped in both orders.

## Session authentication

`SessionGuard` reads the current context once for the logout flag, user and failed lookup. The remember-cookie key is built once per guard. The existing keys keep failed lookups local to the coroutine and let HTTP tests carry only the user and logout flag back to the parent.

Compared with `28f32902d` on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache on and JIT off. Temporary `MicroBenchmark` cases used seven alternating pairs of fresh processes, three 40 ms samples per process and one CPU. Fresh reads include resetting the context and seeding the session. An in-memory user provider isolates guard work from database I/O.

| Guard operation | Before (ns) | After (ns) | Ranges before / after |
| --- | ---: | ---: | --- |
| Cached user | 156.8 | 108.3 | 153.6–174.7 / 104.5–113.7 |
| Cached user ID | 293.4 | 223.8 | 287.2–326.2 / 221.3–227.9 |
| Cached miss | 436.5 | 329.7 | 431.1–476.2 / 326.9–335.5 |
| User after logout | 83.6 | 73.2 | 82.5–94.1 / 72.1–74.0 |
| Read remember-cookie flag | 152.3 | 84.8 | 150.4–153.2 / 82.8–94.2 |
| Fresh user | 2,096.4 | 2,017.6 | 2,069.6–2,127.2 / 1,960.0–2,188.1 |
| Fresh guest | 1,758.0 | 1,676.0 | 1,726.8–1,945.1 / 1,657.5–1,811.1 |
| Copy context | 371.1 | 366.0 | 362.9–395.1 / 361.1–405.2 |
| Replace user in a child coroutine | 2,867.6 | 2,812.6 | 2,662.9–2,895.5 / 2,650.6–2,956.6 |

A separate guard state object brought the cached user read to 100 ns but raised the cost of copying context from 365 to 512 ns. Storing `false` instead of a user after logout took 92 ns but required special handling in the getters and `forgetUser()`. Outside a coroutine, releasing the local array before session initialization avoided copying the context. With 500 other entries, extra peak heap fell from 20,712 to 664 bytes.

### Password hash checks

With the guard change on both sides, `AuthenticateSession` avoids consecutive user lookups and a second session read for an existing hash. It still checks the active user after the request. The initial case removes the stored hash before each call.

| Middleware case | Before (µs) | After (µs) | Peak heap change (bytes) |
| --- | ---: | ---: | ---: |
| Existing hash | 13.99 | 10.43 | −1,048 |
| Initial hash | 21.24 | 15.73 | −1,144 |
| Passwordless user | 2.04 | 1.10 | 0 |
| Guest | 1.32 | 1.33 | 0 |

Whole-request ranges overlapped throughout. In the [HTTP harness](README.md), a web GET making 25 guard checks took 227.70 → 221.80 µs for an authenticated user and 235.74 → 230.02 µs for a guest. The separate middleware change took a protected GET from 248.26 to 242.52 µs for an authenticated user and 228.75 to 226.08 µs for a guest.

## Trusted proxies and forwarded headers

Resolving a URL checks proxy trust several times. The request now remembers the last address it checked and one result per forwarded header type. It reads the normalized headers together, distinguishes missing headers from empty ones and checks the scheme again when it supplied the port. Registering proxies copies their values so a caller’s references cannot change an existing decision.

Compared with `7a77c8a4c` on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache on and JIT off. Seven alternating pairs of fresh processes ran three 40 ms samples each on one CPU. Times are medians. Fresh reads include cloning the request to clear its parsed values.

| Operation | Before (µs) | After (µs) | Peak heap change (bytes) |
| --- | ---: | ---: | ---: |
| First trust check, one proxy | 1.64 | 1.71 | +216 |
| First scheme and host, one proxy | 9.52 | 5.12 | +512 |
| First scheme and host, private ranges, no match | 16.54 | 5.98 | +216 |
| Repeat scheme and host, one proxy | 5.84 | 1.85 | −104 |
| Repeat scheme and host, trusted proxy without forwarded headers | 5.42 | 1.76 | 0 |
| Repeat scheme and host, private ranges, no match | 14.23 | 1.10 | 0 |
| Repeat scheme and host, Forwarded with inferred port | 3.51 | 1.84 | −104 |
| CORS path match, one proxy | 8.30 | 3.33 | 0 |

The first trust check alone costs about 68 ns more. Keeping the address and result in separate properties saved 88 bytes on that check but added 128 bytes to a cloned request even with no proxy configured. With the last match already cached, reading normalized keys together instead of calling `HeaderBag::get()` brought a repeat scheme and host lookup from 2.49 to 1.84 µs.

A temporary [HTTP harness](README.md) route returned `getSchemeAndHttpHost()` with `X-Forwarded-Host` and `X-Forwarded-Proto` set. Each run checked that the route used the forwarded origin only for a trusted address. The standard cases ran separately without proxy configuration.

| Whole request | Before (µs) | After (µs) | Ranges before / after (µs) | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| One proxy, match | 94.86 | 74.59 | 89.71–111.49 / 72.87–78.67 | +728 |
| One proxy, no match | 76.12 | 70.09 | 73.41–79.12 / 68.31–75.36 | +432 |
| Private ranges, match | 101.05 | 76.30 | 97.99–107.12 / 75.59–81.05 | +512 |
| Private ranges, no match | 120.70 | 72.04 | 119.46–123.10 / 71.42–76.43 | +216 |
| Plain | 59.00 | 58.38 | 58.60–59.51 / 57.44–60.54 | 0 |
| Browser | 64.85 | 64.71 | 64.46–67.16 / 64.01–68.85 | 0 |
| CORS | 62.63 | 61.63 | 61.36–65.74 / 60.71–66.38 | 0 |
| Chirps page | 695.65 | 695.63 | 686.83–729.39 / 681.79–708.00 | 0 |

## Middleware path matching

Only patterns starting with `h` or `*` can match an HTTP or HTTPS URL. A complete scheme also settles the question immediately. Only the remaining patterns starting with `h` need a search for a wildcard inside the scheme. Path-only checks still validate the host and forwarded headers.

Compared with `b8ad15a15` on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache on and JIT off. Seven alternating pairs of fresh processes ran three 40 ms samples each on one CPU. Temporary cases timed CORS path matching and the maintenance middleware with an inactive driver. The two patterns were `api/*` and `sanctum/csrf-cookie`. The longer list mixed five literals and three wildcards, with the matching pattern last. Peak heap was unchanged.

| Operation | Before (µs) | After (µs) | Ranges before / after (µs) |
| --- | ---: | ---: | --- |
| CORS, two patterns, first hit | 2.00 | 1.93 | 1.96–2.06 / 1.92–1.94 |
| CORS, two patterns, miss | 2.23 | 2.12 | 2.19–2.54 / 2.09–2.18 |
| CORS, absolute URL | 2.70 | 2.62 | 2.64–2.85 / 2.58–2.79 |
| CORS, leading wildcard | 2.56 | 2.54 | 2.52–2.62 / 2.48–2.70 |
| CORS, eight patterns, last hit | 4.29 | 4.02 | 4.22–4.54 / 3.94–4.08 |
| CORS, eight patterns, miss | 4.27 | 3.95 | 4.22–4.36 / 3.88–4.02 |
| Maintenance, two exclusions, miss | 2.98 | 2.92 | 2.95–3.01 / 2.83–3.28 |
| Maintenance, eight exclusions, miss | 5.02 | 4.68 | 4.89–5.30 / 4.52–4.75 |

Swapping the worktrees kept the eight-pattern medians 6–7% lower. The CORS ranges overlapped in that run. [Whole-request](README.md) ranges overlapped throughout. A CORS GET took 62.69 → 62.20 µs, a plain GET 59.38 → 58.95 µs and a chirps page 698.96 → 693.55 µs.

### Fixed work around the route

Compared `df4d2d490` with the changes below. PHP 8.5.13, CLI OPcache on, file protection and JIT off. Medians and ranges from five alternating pairs of fresh processes on one pinned core, with the default seven 200 ms samples per case.

- The maintenance middleware asks the worker's cached maintenance state whether the application is known to be up, and passes the request on without matching the excluded paths when it is. The driver is never read for that answer, so an excluded path is still served on a worker that cannot reach it.
- `Kernel::terminateMiddleware()` keeps the parsed class name of a terminable middleware, so later requests do not parse its string again.
- `isJson()` reads the content type from the header bag. Both input-cleaning middleware and every input read call it.

| Scenario | Before, ns (range) | After, ns (range) |
| --- | ---: | ---: |
| `request-plain` | 59,112 (57,513–59,500) | 54,521 (53,891–55,076) |
| `request-json-post` | 67,265 (66,571–68,303) | 62,425 (61,605–62,838) |
| `request-cors` | 61,813 (60,978–62,729) | 57,300 (56,351–57,894) |
| `request-web` | 253,999 (252,976–259,571) | 245,051 (242,972–254,307) |
| `request-chirp` | 364,106 (359,710–369,583) | 359,005 (353,426–361,845) |
| `request-resources` | 722,859 (715,064–742,362) | 723,210 (719,371–734,990) |

Each step on its own:

| Step | Measure | Before | After |
| --- | --- | ---: | ---: |
| Maintenance state asked first | `request-plain`, five pairs | 57,892 ns (57,337–58,583) | 55,097 ns (54,852–55,812) |
| Terminable name kept | `terminateMiddleware()` timed in place over 50,000 requests, three runs | 3,820 / 3,817 / 3,877 ns | 3,261 / 3,290 / 3,254 ns |
| `isJson()` | direct timing, two runs | 239 / 242 ns | 166 / 168 ns |

Checked and dropped:

- Asking the maintenance driver's `active()` before the excluded paths saved less (58,321 → 56,597 ns) and reads the driver on a fresh worker and at every refresh, so a health check on an excluded path would fail while the maintenance store is unreachable.
- Working the scheme out once in `getSchemeAndHttpHost()`, which asks for it three times: about 200 ns of its 770 ns for two more overrides of Symfony methods.
- Reading the header bag inside `header()` as well: every `header()` call the framework made in the suite's 15 request scenarios was the one in `isJson()`.
- A list of terminable middleware per route: it would remove a 440 ns loop over names the kernel already skips, for new state per route.

`whenCounted()`, `whenAggregated()` and `whenExistsLoaded()` build their attribute name from the cached snake-case form of the relationship name without `Stringable` objects. Direct timing of the name alone: 456 → 141 ns for `comments`, 1,006 → 143 ns for `recentComments`, and 945 → 160 ns and 1,511 → 161 ns for the aggregate form.

## Request construction and response dispatch

The bridge uses a fixed set of common header names for both the server variables and the header bag. Other names still accept mixed case, underscores and numeric keys. Fresh requests skip resetting fields already at their defaults. JSON requests reuse the decoded input bag for POST data, avoiding a copy of every top-level value. Ordinary responses and HEAD requests share the header send.

Compared with `56def2d18` on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache on and JIT off. Seven alternating pairs of fresh processes ran three 40 ms samples each on one CPU. The [harness](README.md) used the same parsed inputs on both sides.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `request-plain` | 60,515.6 | 58,592.7 | 57,860.7–63,181.6 / 57,570.3–64,361.4 | 0 |
| `request-browser` | 65,488.5 | 62,945.0 | 63,753.3–68,525.1 / 60,733.0–65,991.2 | -512 |
| `request-json-post` | 68,077.4 | 67,329.4 | 66,674.6–70,570.9 / 65,029.3–68,925.7 | 0 |
| `request-json-list` | 117,748.3 | 112,652.4 | 115,377.7–127,926.4 / 109,047.9–117,185.1 | -144 |
| `request-custom` | 66,213.2 | 66,574.1 | 64,036.6–71,600.9 / 66,122.2–71,494.5 | 0 |
| `request-cors` | 63,384.4 | 61,963.7 | 61,256.9–67,156.2 / 60,394.9–66,392.0 | -40 |
| `request-chirps-page` | 705,990.2 | 708,908.5 | 694,844.5–724,663.8 / 696,253.1–771,634.9 | 0 |
| `request-chirp` | 367,050.3 | 368,215.7 | 364,396.5–407,236.9 / 359,756.9–376,414.2 | 0 |
| `bridge-plain` | 4,235.6 | 3,717.9 | 4,184.4–4,337.0 / 3,644.0–4,012.7 | 0 |
| `bridge-browser` | 8,935.5 | 6,295.6 | 8,743.0–9,631.0 / 6,129.1–6,883.3 | -512 |
| `bridge-json-post` | 6,992.7 | 6,355.6 | 6,781.6–7,110.5 / 5,946.4–6,843.3 | -336 |
| `bridge-json-list` | 19,037.1 | 11,215.5 | 18,808.7–19,263.7 / 10,791.0–12,155.5 | -2608 |
| `bridge-custom` | 10,472.7 | 10,345.3 | 10,158.8–10,898.6 / 10,014.5–10,683.4 | 0 |
| `response-0` | 694.6 | 646.0 | 689.0–753.7 / 628.5–655.6 | 0 |
| `response-20` | 2,740.2 | 2,659.5 | 2,656.0–2,839.0 / 2,621.8–2,763.4 | 0 |

Building a browser request took 30% less time. A 100-item JSON list took 41% less time and 2,608 fewer bytes at peak during construction. Sending a prepared JSON response with its default headers took 7% less time. Whole-request ranges overlapped in every case, including both chirps routes.

Building bags on first read saved 18% on plain request construction in a prototype. Reading all seven bags and accessing headers and server variables ten times each made that case 7% slower overall. The kernel and middleware already read those two bags about ten times each on a plain GET, so the bridge keeps eager initialization.

## Stateful Blade requests

Compared with `85675f5ef` on PHP 8.5.13 and Swoole 6.3.1. CLI OPcache was on with file update protection and JIT off. Each comparison used seven alternating pairs of fresh processes on one CPU, with three 40 ms samples per process. Both trees used the same [HTTP harness](README.md). Validation and first compilation ran before timing, with the compiled form cached by OPcache.

On a returning visitor’s GET, cookie decryption and encryption accounted for 21% of baseline CPU samples, Blade rendering for 17% and `Request::url()` for 7%. The request reads a saved session, renders a form and writes the session and both cookies. The array driver removes external storage waits.

| Request | Before (µs) | After (µs) | Ranges before / after (µs) | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| Web form | 270.3 | 256.8 | 266.1–298.2 / 248.8–264.9 | −720 |
| Web form, trees swapped | 279.7 | 252.0 | 269.6–305.0 / 245.0–264.1 | −720 |
| Plain | 59.3 | 59.7 | 57.5–60.4 / 56.9–63.1 | 0 |
| Browser | 62.2 | 63.4 | 60.7–64.5 / 61.4–66.1 | 0 |
| JSON POST | 66.1 | 68.1 | 65.0–67.5 / 65.9–72.2 | 0 |
| CORS | 61.5 | 61.8 | 59.9–66.8 / 59.8–65.5 | 0 |
| Chirps page | 697.1 | 681.0 | 691.5–745.0 / 673.1–743.4 | −256 |
| Single chirp | 370.6 | 370.3 | 363.1–378.0 / 358.5–399.1 | 0 |

The web form took 5–10% less time. All other request ranges overlapped in both orders.

Temporary `MicroBenchmark` cases used a two-parameter query, two encrypted cookies and a session handler without storage I/O. The first URL includes request construction with a transport-provided path. Repeated lookups use the same request.

| Operation | Before (ns) | After (ns) | Peak heap change (bytes) |
| --- | ---: | ---: | ---: |
| First URL | 8,346 | 3,570 | −768 |
| Repeated URL | 1,257 | 853 | −104 |
| Full URL | 1,620 | 990 | −104 |
| Full URL behind a trusted proxy | 3,133 | 2,403 | −64 |
| URL with a constant `getUri()` override | 137 | 153 | 0 |
| Base URL with a front controller, including construction | 4,138 | 4,299 | 0 |
| Host / port | 199 / 248 | 147 / 197 | −32 / 0 |
| Header by `Host` / `User_Agent` | 124 / 128 | 92 / 138 | 0 / 0 |
| Decrypt AES-256-CBC / AES-256-GCM | 5,117 / 3,466 | 4,684 / 3,020 | 0 / 0 |
| Decrypt with the second previous CBC key | 8,962 | 8,344 | 0 |
| Cookie middleware, no cookies | 644 | 286 | −328 |
| Cookie middleware, two in and two out | 39,247 | 34,428 | 0 |
| Age two empty flash lists | 950 | 337 | −784 |
| Start, set previous URL and route, save with 100 extra fields | 7,002 | 5,788 | −4,568 |
| Flash a value and age twice | 5,648 | 5,718 | 0 |

The subclass check costs about 16 ns on a trivial override. Header names with underscores still need translation after the underscore check. Reading both HTTP authentication fields together took 377 → 398 ns. Front-controller and active flash ranges overlapped. A property hook that copied cipher metadata to the encrypter left those fields uninitialized in subclasses with their own property initialization. Keeping IV lengths in the cipher table preserves live cipher and key selection.

## Telescope recording

Compared `c3c6769a8` with the Telescope changes on PHP 8.5.13 and Swoole 6.3.1. Both sides ran on CPU 2 with CLI OPcache enabled, file update protection at zero and JIT disabled. Each row gives the median of seven alternating fresh processes per side, with the range of process medians in parentheses. Each process took three 40 ms samples. See [Telescope recording](README.md#telescope-recording) for commands.

### Whole requests with default watchers

The requests include deferred SQLite storage on tmpfs. A separate fixed-count run verified matching totals for requests, models, queries and views. The page took 18% less time with Telescope on. The public chirps benchmark runs without Telescope.

| Scenario | Before (µs) | After (µs) | Peak heap before → after (bytes) |
| --- | ---: | ---: | ---: |
| request-plain | 521 (512–583.3) | 473.6 (456.3–484.4) | 37168 → 34104 |
| request-chirps-page | 2,352.6 (2,291.9–2,537.1) | 1,938.4 (1,810.4–2,000.9) | 236680 → 233928 |
| request-chirp | 1,250.7 (1,216.7–1,316.5) | 1,180.5 (1,130.7–1,195.8) | 73216 → 72328 |
| request-browser | 527.5 (523.2–535.2) | 493.2 (469.2–498.6) | 42904 → 39840 |
| request-web | 829.6 (822–964.2) | 805.1 (764.9–813.5) | 51000 → 50640 |
| request-json-post | 525.6 (517.1–563.1) | 491.2 (469.2–584) | 38328 → 35264 |

### Individual watcher and storage costs

The model watcher now recognizes the action before the class name and increments the entry owned by the current coroutine. Query and gate watchers resolve ignored paths and proxy sources once per trace. The write cases include creating entries and writing their tags to SQLite.

| Scenario | Before (ns) | After (ns) | Peak heap before → after (bytes) |
| --- | ---: | ---: | ---: |
| ignore-model | 218 (214–244) | 118 (115–140) | 0 → 0 |
| ignore-app | 326 (318–352) | 175 (169–195) | 0 → 0 |
| stack-short | 3,688 (3,513–4,032) | 1,474 (1,459–1,604) | 3504 → 2976 |
| stack-deep | 28,485 (27,986–31,819) | 6,917 (6,695–7,806) | 15528 → 15248 |
| method | 722 (710–738) | 66 (64–74) | 840 → 0 |
| headers | 3,734 (3,692–4,005) | 642 (639–717) | 1304 → 376 |
| session | 483 (476–517) | 67 (67–75) | 304 → 0 |
| empty | 594 (589–610) | 49 (48–53) | 216 → 0 |
| plain | 2,579 (2,520–2,616) | 338 (334–371) | 432 → 0 |
| nested | 843 (836–857) | 734 (725–794) | 1104 → 1144 |
| retrieved | 5,301 (5,136–5,891) | 730 (716–766) | 4344 → 2304 |
| write-0 | 107,049 (105,591–114,143) | 90,098 (87,233–103,742) | 6912 → 5936 |
| write-1 | 181,594 (173,300–222,425) | 172,387 (169,056–187,882) | 7248 → 7448 |
| write-100 | 1,782,940 (1,693,821–2,013,591) | 1,711,165 (1,666,756–1,754,131) | 368984 → 371504 |

The JSON POST and tagged write ranges overlap. Upserting tags preserves new tags when an update also contains an existing one. Building the insert rows and grouping tags in one pass recovered the extra time seen with the upsert alone. Tagged writes used slightly more peak heap.

## Sentry tracing and request conversion

Seven alternating processes per revision on PHP 8.5.13 with Swoole 6.3.1, CLI OPcache enabled and JIT off. The [HTTP harness](README.md#sentry) ran three 40 ms samples per scenario on CPU 2 with the database in shared memory. The tables show the median and range of process medians and the median peak heap added per operation. A fixed run of 30 iterations per request case including separate warmup and heap checks produced the same 173 transactions and 630 spans on both revisions when sampled, and no transactions in the other two Sentry modes.

Ordinary requests run without Sentry. With Sentry, default leaves tracing off, unsampled enables tracing at a zero sample rate and sampled records every request. The local transport excludes network delivery.

| Mode and request | Before µs | After µs | Peak bytes |
| --- | ---: | ---: | ---: |
| ordinary request-chirps-page | 703.2 (693.3–723.6) | 707.7 (701.7–734.7) | 172664 → 172664 |
| ordinary request-chirp | 381.3 (374.7–385.5) | 382.3 (378.5–404.6) | 42888 → 42888 |
| default request-plain | 125.9 (121.5–144.8) | 125.4 (120.9–133.8) | 20192 → 20192 |
| default request-chirps-page | 798.4 (792.7–807.3) | 806.2 (780.0–813.0) | 186448 → 186448 |
| default request-chirp | 476.3 (471.8–478.2) | 483.0 (474.3–542.1) | 48168 → 48168 |
| default request-browser | 129.4 (126.1–130.3) | 130.4 (125.3–140.6) | 24968 → 24968 |
| default request-json-post | 137.8 (135.5–143.6) | 140.4 (136.7–155.7) | 21408 → 21408 |
| unsampled request-plain | 179.6 (173.5–191.6) | 153.4 (150.2–161.5) | 21248 → 21248 |
| unsampled request-chirps-page | 871.8 (858.1–881.8) | 847.7 (836.4–862.4) | 188320 → 188320 |
| unsampled request-chirp | 539.0 (531.4–592.5) | 521.3 (513.7–562.8) | 50056 → 50056 |
| unsampled request-browser | 181.8 (175.6–225.7) | 160.5 (156.1–166.1) | 26024 → 26024 |
| unsampled request-json-post | 191.1 (187.8–195.0) | 171.2 (166.6–185.2) | 22464 → 22464 |
| sampled request-plain | 321.4 (312.4–444.1) | 299.3 (288.8–309.1) | 32968 → 33000 |
| sampled request-chirps-page | 1,080.0 (1,052.3–1,155.5) | 1,030.5 (1,011.1–1,052.0) | 193216 → 193216 |
| sampled request-chirp | 707.9 (693.8–844.1) | 686.3 (666.3–721.2) | 54584 → 54584 |
| sampled request-browser | 357.5 (340.5–375.0) | 328.9 (313.0–389.2) | 46648 → 46648 |
| sampled request-json-post | 362.5 (355.9–386.4) | 341.2 (330.7–353.0) | 36000 → 36000 |

The clearest request savings were on plain GETs and JSON POSTs with tracing enabled. Sentry can read the request's original start time without constructing a date. A request subclass still controls the time through `startedAt()`. With tracing off, the before and after ranges overlap. The default still continues incoming traces for propagation.

| Operation | Before ns | After ns | Peak bytes |
| --- | ---: | ---: | ---: |
| sentry-transaction | 42,355 (41,305–42,993) | 44,394 (43,440–45,012) | 5648 → 6024 |
| sentry-cache | 10,571 (10,406–10,614) | 8,662 (8,172–9,059) | 3392 → 3392 |
| sentry-fetch-plain | 9,348 (9,098–9,473) | 8,758 (8,618–10,837) | 3360 → 2888 |
| sentry-fetch-browser | 17,998 (17,745–18,472) | 17,434 (17,177–18,455) | 8464 → 8248 |
| sentry-fetch-json-post | 23,792 (23,363–24,042) | 23,164 (22,720–23,523) | 4912 → 4912 |

Cache tracing now shares one coroutine-local owner for integration state. The request fetcher skips PSR-7 copies for empty cookies, absent uploads and null bodies. Its individual timings overlap.

Matching spans to their original transaction added about 2 µs and 376 peak bytes to the sampled SQLite transaction. A separate stack for each outer transaction added 1,128 bytes, so each connection uses one stack. With Sentry off and empty query and transaction listeners, logging a query inside a transaction took 1.03 → 1.14 µs. The ranges for a full SQLite SELECT overlapped at 40.7 → 40.9 µs. Keeping the timing directly on each query event saved about 0.08 µs inside transactions but added 32 bytes to every query event, including those outside transactions. The connection's existing weak map keeps the bookkeeping specific to timed transactions.

## OpenTelemetry

Seven alternating processes per revision on PHP 8.5.13 and Swoole 6.3.1, CPU 2, CLI OPcache on, JIT off. The [HTTP harness](README.md#opentelemetry) used three 40 ms samples per case and a temporary database in shared memory. Times are medians of process medians with ranges. Heap is the median peak increase for one operation.

### Whole requests

| Mode and request | Before (µs) | After (µs) | Peak bytes |
|---|---:|---:|---:|
| No provider, plain | 59.1 (58.1–62.4) | 58.1 (57.5–59.2) | 15,520 → 15,520 |
| SDK disabled, plain | 58.7 (57.3–60.8) | 58.3 (57.5–59.2) | 15,520 → 15,520 |
| Metrics only, plain | 83.3 (80.1–93.0) | 82.6 (79.0–88.9) | 17,200 → 17,200 |
| Unsampled with metrics, plain | 112.6 (111.0–122.7) | 111.0 (109.4–116.6) | 18,640 → 18,640 |
| Sampled traces only, plain | 137.0 (133.0–145.8) | 122.4 (118.6–125.3) | 20,768 → 20,512 |
| Sampled with metrics, plain | 149.4 (145.2–153.0) | 132.9 (128.9–144.2) | 20,584 → 20,328 |
| Sampled with metrics, browser | 155.0 (151.5–159.0) | 139.7 (134.2–152.0) | 25,360 → 25,104 |
| Sampled with metrics, JSON POST | 158.0 (153.8–173.1) | 150.2 (145.8–163.1) | 22,080 → 21,864 |
| Sampled with metrics, chirps page | 967.4 (940.9–996.3) | 948.7 (921.8–1,053.5) | 181,024 → 180,480 |
| Sampled with metrics, one chirp | 572.9 (568.2–582.4) | 570.7 (559.1–575.1) | 50,624 → 50,248 |
| Sampled with metrics, Blade components | 761.0 (750.0–782.1) | 765.5 (722.3–800.0) | 87,736 → 87,664 |
| Unsampled with metrics, Blade components | 626.8 (612.5–669.9) | 623.6 (615.5–637.6) | 70,608 → 70,752 |

The plain request improved in both sampled modes. The other ranges overlap. In the baseline profile, starting and finishing server telemetry accounted for about 40% of sampled plain request CPU time including the SDK. Database telemetry accounted for 13% on the page. The public Chirper app runs without OpenTelemetry.

### Recording details

| Operation | Before (ns) | After (ns) | Peak bytes |
|---|---:|---:|---:|
| Default, no query | 1,495 (1,463–1,526) | 878 (864–926) | 1,192 → 632 |
| Default, 1 field plus ID | 4,087 (4,037–4,342) | 995 (965–1,005) | 1,648 → 624 |
| Default, 40 fields plus ID | 27,860 (27,268–28,059) | 993 (987–1,033) | 9,416 → 896 |
| Capture, 40 fields plus ID | 38,720 (38,209–39,375) | 38,246 (37,387–38,526) | 9,416 → 9,416 |
| Default, 8 response cookies | 5,912 (5,781–5,964) | 317 (316–324) | 1,872 → 376 |
| Capture, 8 response cookies | 6,397 (6,362–6,895) | 6,063 (5,958–6,389) | 2,040 → 2,040 |
| Database attributes, local | 914 (893–970) | 379 (374–417) | 1,152 → 376 |
| Database attributes, host and port | 986 (977–1,008) | 490 (481–493) | 1,152 → 376 |
| Short query text | 156 (154–166) | 117 (115–123) | 128 → 64 |
| Long query text | 1,671 (1,636–1,768) | 1,703 (1,683–1,734) | 2,560 → 2,560 |
| Malformed UTF-8 | 128 (127–136) | 191 (184–196) | 64 → 64 |
| Current context | 115 (115–122) | 70 (69–72) | 0 → 0 |
| Attach and detach | 648 (647–686) | 559 (550–596) | 160 → 160 |
| Log context disabled | 64 (64–65) | 25 (25–25) | 0 → 0 |
| Log context enabled | 1,187 (1,157–1,244) | 1,037 (1,030–1,054) | 944 → 944 |

Default capture skips query normalization and assembling header lists, including formatting response cookies. Short strings still need a UTF-8 check so malformed input gets the same replacement characters. That case pays for both validation and slicing. Combining completion and response attributes for a single SDK call added 376 peak bytes with no measurable time saving.

### Worker memory and export

Five alternating pairs per mode used local exporters that counted and discarded records. After 100 warmup requests per case, each process ran three blocks of 2,000 plain requests and three of 400 page requests. Each block ended with a flush and cycle collection. With sampling and metrics enabled, both revisions produced 11,332 spans and 280 metric records per process including preflight and shutdown. No cycles were collected in measured blocks. After flushing, the first and last page blocks differed by at most 1,032 bytes across all runs.

| Mode | Final live heap before → after (MiB) | Flush after 2,000 plain requests before → after (µs) |
|---|---:|---:|
| No provider | 10.68 → 10.67 | — |
| SDK disabled | 10.91 → 10.91 | 0.8 → 1.0 |
| Metrics only | 12.13 → 12.13 | 327 → 306 |
| Unsampled with metrics | 12.28 → 12.27 | 309 → 329 |
| Sampled traces only | 11.83 → 11.83 | 988 → 977 |
| Sampled with metrics | 12.37 → 12.37 | 1,273 → 1,308 |

With both signals on, 2,000 queued spans held about 3.24 MiB above the post-flush heap on both revisions. Flush times include SDK collection and local export. Network transport and collector latency are excluded.

## Debug exception queries

With `APP_DEBUG=true`, seven alternating processes per revision ran three 40 ms samples on CPU 2 with PHP 8.5.13, Swoole 6.3.1, CLI OPcache on and JIT off. The page (691 → 686 µs), single chirp (377 → 375 µs) and direct lookup (241 → 241 µs) ranges overlapped.

A temporary microbenchmark fed the exception listener a prepared query event with one integer binding, clearing the log between batches. One entry took 423 → 375 ns. Appending 100 took 48.5 → 28.0 µs and 42,832 → 40,248 peak bytes. A 1,955-byte query without bindings took 510 → 337 ns. A subclass forwarding `queries()` to its parent paid 38 ns more per entry over five calls. With five real SQLite selects the subclass ranges overlapped at 39.2 → 40.4 µs.

## Worker memory and connection cleanup

A temporary harness compared the same workloads before and after the mail and FTP cleanup changes on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache on and JIT off. Six HTTP cases covered plain JSON, Redis cache reads, Blade, components, a page of chirps and a single chirp. Redis jobs, sync jobs, commands, HTTP client calls, SMTP deliveries, Redis broadcasts and an empty control each ran in fresh and reused coroutines.

After warmup, each case ran three blocks of 1,000 operations with automatic cycle collection disabled. Forced collection after each block freed zero cycles on both revisions. All 20 cases ended with zero heap growth in their last block. Peak bytes above the starting heap in that block matched across revisions, including 15,520 for plain JSON, 172,664 for the page and 26,944 for SMTP in fresh coroutines. A one-time 64 KiB increase during baseline SMTP delivery did not recur in subsequent blocks.

Separate process checks caught failures after successful operations. SMTP, interactive sendmail and FTP exited with status 255 when cleanup performed I/O outside a coroutine. All three exited with status 0 after the change. No change to garbage collection was needed.
