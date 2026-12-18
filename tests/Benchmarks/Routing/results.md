# Route dispatch results

Compared with `02bc63ce9` on PHP 8.5.13 with CLI OPcache on, file update protection at zero and JIT off. The same script ran in two independently installed worktrees pinned to one CPU. Each column shows the median of seven fresh processes, alternating the order. Each process took five 65 ms samples.

## Action parameters and route context

The standard dispatchers prepare the positions that need work when they first reflect an action. Subclasses still see its whole signature. Each route reuses its context keys and keeps the values in the current coroutine.

Times are nanoseconds per dispatch. Heap columns show the additional peak bytes for one operation after warmup. The cold case includes clearing the controller parameter cache before dispatching the mixed action.

| Scenario | Before | After | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| controller-index | 673 | 627 | 96 | 96 |
| closure-index | 515 | 484 | 80 | 0 |
| controller-show | 1,636 | 862 | 976 | 600 |
| closure-show | 1,352 | 616 | 776 | 216 |
| controller-request | 3,692 | 2,596 | 912 | 600 |
| closure-request | 3,314 | 2,188 | 816 | 464 |
| controller-mixed | 3,338 | 2,014 | 1,832 | 1,456 |
| closure-mixed | 2,912 | 1,692 | 1,408 | 1,360 |
| controller-cold | 4,122 | 3,605 | 704 | 328 |
| controller-attribute | 3,227 | 2,537 | 1,832 | 1,456 |
| closure-attribute | 2,792 | 2,227 | 1,360 | 1,360 |
| controller-bound | 2,030 | 948 | 1,504 | 600 |
| closure-bound | 1,759 | 699 | 1,408 | 216 |
| bind-and-dispatch | 3,969 | 2,280 | 1,504 | 808 |

The ranges of process medians separated in all 14 cases. For example, the mixed controller action took 3,263–3,418 ns before and 1,970–2,113 ns after.

Separate checks of the mixed action through a dispatcher subclass and a direct array callable took 3,297 → 2,789 ns and 3,505 → 3,048 ns respectively. Creating a fresh scalar closure on each call took 2,062 → 1,578 ns. Setting and then removing one parameter took 1,135 → 640 ns.

The plan retains some extra metadata. Across 500 first-class callables the extra heap was 80 bytes per scalar action and 296 bytes per action with seven parameters including defaults. Once the callables were released and cycles collected, no controller remained alive through those entries.

## Whole requests

The [HTTP harness](../Http/README.md) includes routing, middleware and response handling. Times are microseconds per request, with the range of process medians in parentheses. All three ranges overlap.

| Scenario | Before | After |
| --- | ---: | ---: |
| Plain | 62.83 (61.41–66.60) | 62.02 (61.14–62.69) |
| One chirp | 380.97 (374.37–389.63) | 374.01 (364.44–378.42) |
| Chirps page | 740.17 (735.06–766.14) | 729.41 (715.73–742.39) |

## Route registration and matching

Compared with `c99681e4f` on PHP 8.5.13, using the same OPcache and CPU settings as above. Each side ran in seven fresh processes, alternating order, with three 40 ms samples per process. The table shows median microseconds per call and additional peak heap in bytes.

`matching.php` registers 500 parameter routes. In the mixed table, 50 routes belong to another host. The live matcher now scans the domain and ordinary routes separately. It can return the first matching route without building a combined list. A miss checks the other methods without copying their lists either.

| Table and operation | Before | After | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| Plain, live first | 11.06 | 2.58 | 32,824 | 1,360 |
| Plain, live middle | 111.17 | 103.41 | 32,824 | 1,360 |
| Plain, live last | 214.64 | 204.58 | 32,824 | 1,360 |
| Plain, live miss | 423.09 | 400.02 | 74,272 | 2,904 |
| Mixed, live first | 32.25 | 23.34 | 32,824 | 1,360 |
| Mixed, live middle | 124.18 | 115.94 | 32,824 | 1,360 |
| Mixed, live last | 220.72 | 207.24 | 32,824 | 1,360 |
| Mixed, live miss | 423.82 | 398.05 | 74,272 | 2,904 |
| Plain, compiled last | 3.94 | 3.88 | 1,672 | 1,672 |
| Mixed, compiled last | 4.17 | 4.15 | 1,672 | 1,672 |
| Plain, live GET list | 6.90 | 0.06 | 32,824 | 0 |
| Mixed, live GET list | 6.43 | 6.72 | 32,824 | 32,824 |
| Plain, compiled GET list | 114.33 | 101.43 | 53,416 | 32,824 |
| Mixed, compiled GET list | 118.42 | 107.38 | 56,608 | 36,016 |

The live first, middle and miss ranges separated in both tables. For example, the mixed first match took 31.73–33.24 µs before and 22.69–25.19 µs after. Last matches overlapped. Building the mixed GET list initially took 17.76 µs when every read rebuilt domain keys. Preparing the keys at registration removed that cost. With the trees swapped and five 100 ms samples in each of seven processes, the mixed list took 6.53 → 6.52 µs.

A separate startup check registered the plain parameter routes plus three control routes, refreshed names and called `compileAndWarm()`. Registration includes a second port check after fluent configuration. The ranges for total startup overlapped. Warm heap was within 16 bytes after releasing the live collection.

| Resource routes | Registration, ms | Total through warmup, ms | Peak heap before, bytes | Peak heap after, bytes |
| ---: | ---: | ---: | ---: | ---: |
| 10 | 12.86 → 12.96 | 21.62 → 21.62 | 931,552 | 929,984 |
| 500 | 15.87 → 16.28 | 46.36 → 46.51 | 3,956,448 | 3,964,336 |
| 2,000 | 25.08 → 26.84 | 166.89 → 165.66 | 15,792,944 | 15,874,336 |

The server already compiles routes before serving requests. All compiled matching ranges overlapped, as did the in-process HTTP results below. Times are microseconds per request.

| Request | Before | After |
| --- | ---: | ---: |
| Plain | 59.34 (58.04–76.03) | 58.29 (57.52–58.90) |
| One chirp | 365.31 (358.68–373.64) | 362.36 (357.92–382.06) |
| Chirps page | 693.14 (671.37–747.21) | 685.90 (667.94–749.02) |

## Parameter binding

Compared with `04dcc2201` on PHP 8.5.13 with CLI OPcache on, file update protection at zero and JIT off. The two independently installed worktrees alternated on one CPU for seven pairs of fresh processes. Each process took three 40 ms samples.

The router calls the implicit resolver directly unless the application supplies a callback. It remembers the parameter names and classes for each action. Each request supplies the values, parent and model instances.

`bindings.php` starts with the values from a compiled match and binds them without a database. Times are median nanoseconds per call. Heap columns show additional peak bytes per call.

| Scenario | Before | After | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| No parameters | 890 | 665 | 800 | 376 |
| Scalar | 1,590 | 1,310 | 808 | 808 |
| One entry | 2,975 | 2,299 | 808 | 808 |
| One entry, cold | 5,032 | 5,164 | 800 | 96 |
| Parent and scoped child | 5,695 | 4,632 | 1,216 | 808 |
| String-backed enum | 2,414 | 1,817 | 904 | 808 |

All warm ranges separated. Binding one entry took 2,947–3,136 ns before and 2,272–2,526 ns after. Clearing the cache on every call gave overlapping ranges. A separate controller check with a custom callback also overlapped at 1,587 → 1,603 ns.

The name maps cost more space for actions with bindings. With 501 distinct closures still alive and the separate signature cache warm, clearing just the implicit binding cache freed 264,968 → 317,072 bytes for one `UrlRoutable` or enum parameter per action, 345,128 → 505,448 bytes for both and 184,808 → 128,696 bytes for scalar parameters. Requests with different values reuse the same entry for an action.

The [HTTP benchmark](../Http/README.md) compares the same record fetched in the controller or by implicit binding. Times are microseconds per request. All ranges overlapped.

| Request | Before | After |
| --- | ---: | ---: |
| Direct lookup | 233.45 (231.52–247.49) | 234.49 (227.72–249.99) |
| Implicit binding | 249.87 (248.47–254.52) | 246.55 (238.69–255.64) |
| One chirp with author | 364.63 (359.32–407.46) | 362.07 (351.99–374.30) |
| Chirps page | 677.98 (671.28–688.01) | 671.48 (659.04–724.28) |
| Web | 252.84 (250.92–256.59) | 252.15 (246.34–254.22) |
| Plain | 60.05 (57.41–66.79) | 58.02 (57.06–62.42) |

### Eloquent integer route keys

Compared with `4330cf154` using the same seven-pair setup. A temporary benchmark timed the key check and building the binding query without executing it. Eloquent now tries PHP's integer validator first and only retries if stripping leading zeros changed the string. Peak heap was unchanged in every case.

| Operation | Before, ns | After, ns |
| --- | ---: | ---: |
| Check `150` as a string | 173 | 63 |
| Check `00150` | 243 | 230 |
| Check an oversized integer string | 186 | 122 |
| Check `12a` | 71 | 123 |
| Check an integer | 28 | 30 |
| Build the query on an existing builder for `150` | 1,823 | 1,591 |
| Build the query on the model for `150` | 4,675 | 4,426 |
| Build the query on the model for `12a` | 4,191 | 4,336 |

The ranges for `150` separated for validation (171–180 → 62–66 ns) and the builder (1,808–1,931 → 1,582–1,716 ns). Both model comparisons overlapped. Checking `is_numeric()` first rejected `12a` faster but added work for ordinary IDs and slowed padded IDs.

Whole HTTP requests overlapped too. Implicit binding took 250.15 (243.79–279.45) → 247.06 (242.56–258.84) µs. The chirps workload looks up the record directly and skips this check.

## URL generation

Compared with `ddc2856eb` using the same seven-pair setup. The URL generator assigns positional values in order and reserves enough for required parameters. It converts models and enums without an intermediate collection. It skips placeholder scans once a path has no braces left and keeps the original root when the scheme already matches.

`urls.php` checks each generated URL before timing. Times are median nanoseconds per call. Heap columns show additional peak bytes per call.

| Scenario | Before | After | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| Plain path | 1,505 | 1,086 | 272 | 216 |
| Already absolute | 108 | 106 | 0 | 0 |
| Asset | 1,341 | 895 | 224 | 64 |
| Switch scheme with extra segments | 2,159 | 1,660 | 728 | 728 |
| Static route | 5,482 | 2,320 | 1,640 | 528 |
| Positional ID | 8,367 | 4,060 | 2,848 | 1,616 |
| Named ID | 7,904 | 3,432 | 2,568 | 1,496 |
| Model key | 10,126 | 4,750 | 2,848 | 1,616 |
| Model slug | 10,425 | 4,824 | 2,888 | 1,616 |
| Omitted optional parameter | 12,478 | 6,072 | 3,528 | 2,104 |
| Relative URL | 9,234 | 4,215 | 2,568 | 1,816 |
| Query before a fragment | 7,300 | 3,183 | 2,512 | 1,144 |
| Domain and path defaults | 16,032 | 7,745 | 3,208 | 1,664 |
| Mixed parameters | 15,300 | 6,938 | 3,528 | 2,264 |
| Query string | 11,096 | 4,894 | 3,304 | 1,560 |
| Nested query with an enum | 8,704 | 4,898 | 2,512 | 2,072 |

Only the already absolute case overlapped. The positional ID took 8,217–8,667 ns before and 3,961–4,302 ns after. Checking for a colon before recognizing common schemes slowed absolute URLs, so the generator checks for a colon only before calling PHP's URL validator.

The [HTTP benchmark](../Http/README.md) generates 20 links to individual chirps without a database query. Times are microseconds per request. Only the links case separated. The chirps page uses the request URL and the paginator builds its own links.

| Request | Before | After | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| 20 links | 312.10 (308.54–347.38) | 193.68 (191.08–202.28) | 29,592 | 28,360 |
| Plain | 58.31 (57.78–61.01) | 58.00 (56.96–61.62) | 15,520 | 15,520 |
| Web | 265.17 (246.26–284.86) | 250.46 (244.45–263.06) | 47,456 | 47,456 |
| Chirps page | 678.57 (668.12–708.48) | 671.26 (658.85–705.16) | 172,664 | 172,664 |

Registration retained the same heap at 10, 500 and 2,000 resource routes. Using array union for empty binding maps had cost 56 bytes per route. With `array_merge`, the 2,000-route table retained 3,871,400 bytes on both sides. Total startup through warmup took 167.21 → 177.59 ms with overlapping ranges. Swapping the worktrees gave 165.36 → 165.15 ms.

### Request origin and optional parameter names

Compared with `9b7f7eee4` over five alternating pairs of fresh processes with the same PHP settings. The generator keeps the request's scheme and root in the request-scoped value store, which is cleared when the request is replaced, instead of in two context entries it compared against the request on every call. These timings used per-generator keys. Generators now share two keys for the current request and read fallback requests directly. A route remembers its optional parameter names once a URL needs them, behind `optionalParameterNames()`, so `getOptionalParameterNames()` and route compilation are unchanged. Times are median nanoseconds per call.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | ---: |
| Plain path | 1,054 | 888 | 1,044–1,121 / 875–898 |
| Asset | 907 | 761 | 903–911 / 743–773 |
| Switch scheme with extra segments | 1,700 | 1,580 | 1,676–1,725 / 1,566–1,635 |
| Static route | 2,320 | 2,186 | 2,308–2,388 / 2,143–2,218 |
| Positional ID | 4,117 | 3,789 | 4,085–4,267 / 3,647–3,882 |
| Named ID | 3,504 | 3,308 | 3,392–3,613 / 3,194–3,355 |
| Model key | 4,813 | 4,446 | 4,635–5,044 / 4,339–4,710 |
| Model slug | 4,857 | 4,405 | 4,681–4,992 / 4,266–4,527 |
| Omitted optional parameter | 6,218 | 5,630 | 6,084–6,390 / 5,424–5,725 |
| Relative URL | 4,420 | 4,143 | 4,252–4,529 / 4,039–4,328 |
| Query before a fragment | 3,208 | 3,028 | 3,131–3,349 / 3,024–3,209 |
| Domain and path defaults | 7,903 | 7,334 | 7,678–8,059 / 7,314–7,590 |
| Mixed parameters | 7,136 | 6,350 | 6,761–7,277 / 6,300–6,604 |

The model key, relative URL and fragment cases overlapped. The optional names alone took the positional ID from 4,106 to 3,887 ns and left named and static routes level. Outside a request, a plain path took 1,064 → 889 ns. Skipping both origin lookups altogether would bring a plain path to about 570 ns; the 300 ns left is three context reads.

A temporary benchmark timed the implicit binding name lookup for an action parameter that is not itself a route parameter. Caching the snake-case form took `teamMember` from 494 to 63 ns. An all-lowercase name took 34 → 65 ns.

## Reusing compiled matchers

Compared with `b68d0c537` on PHP 8.5.13 and Swoole 6.3.1, CLI OPcache on, JIT off, CPU 2. Seven alternating fresh processes per side ran three 40 ms samples each. The [matching benchmark](README.md#matching) measures matching through parameter binding. Times are medians and ranges of process medians in microseconds. Heap is the peak increase for one operation.

| Case | Before (µs) | After (µs) | Peak bytes |
|---|---:|---:|---:|
| Plain, first of 500 | 3.75 (3.69–4.24) | 3.17 (3.12–3.56) | 1,672 → 1,168 |
| Plain, last of 500 | 3.87 (3.75–4.12) | 3.30 (3.24–3.43) | 1,672 → 1,168 |
| Plain, miss | 3.45 (3.38–3.65) | 2.95 (2.91–3.07) | 3,416 → 2,936 |
| Domains, last of 500 | 4.09 (3.96–4.29) | 4.04 (3.96–4.11) | 1,672 → 1,640 |
| Mixed, static GET | 1.00 (0.98–1.02) | 0.97 (0.94–1.06) | 376 → 376 |
| Mixed, GET with ID | 3.18 (3.13–3.36) | 2.58 (2.42–2.78) | 1,672 → 1,168 |
| Mixed, POST with ID | 3.51 (3.48–3.64) | 2.85 (2.74–2.99) | 1,896 → 1,448 |
| Mixed, PROPFIND | 3.81 (3.72–4.05) | 3.75 (3.66–3.85) | 1,896 → 1,896 |
| Ports, static GET | 1.40 (1.39–1.43) | 1.44 (1.40–1.49) | 408 → 408 |
| Ports, GET with ID | 3.78 (3.72–4.15) | 3.05 (2.97–3.14) | 1,672 → 1,168 |
| Ports, POST with ID | 3.84 (3.76–3.96) | 3.07 (2.94–3.12) | 1,672 → 1,168 |
| Mixed, construct | 1.12 (1.10–1.17) | 4.32 (4.24–4.46) | 920 → 5,040 |
| Ports, construct | 2.82 (2.72–2.99) | 9.74 (9.72–10.28) | 6,408 → 14,120 |

Preparing matchers for the eight standard methods costs about six parameterized GETs on the mixed table or ten on the two-port table. A separate construction check measured 3,744 extra retained bytes with one static route and either five or 500 parameterized routes. Ten parameterized routes split between two ports plus the shared default table added 7,464 bytes. Sharing method contexts across those tables saved 3,072 bytes compared with preparing separate contexts. Static-only tables saved 216 bytes. Tables with host constraints retained the same heap.

Binding a single compiled parameter took 657 → 557 ns and four took 823 → 669 ns. With an optional parameter supplied, binding took 671 → 606 ns. Binding and dispatching the controller took 2.08 → 1.95 µs. The in-process HTTP ranges overlapped on all five cases, including the plain route (58.2 → 57.4 µs), chirps page (690.3 → 689.6 µs) and single chirp (375.6 → 371.0 µs).
