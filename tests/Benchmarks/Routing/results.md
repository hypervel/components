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
