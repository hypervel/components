# Pagination and translation measurements

Compared `60e4bb6a4` with the combined changes using the [pagination harness](README.md) and the [HTTP harness](../Http/README.md). PHP 8.5.13, CLI OPcache enabled, file update protection zero, JIT off. Independently installed worktrees used identical dependencies. Fresh processes alternated order on one CPU.

Times are medians of process medians. Each process took five samples. The pagination cases used seven process pairs and 52 ms samples. The two HTTP requests used five pairs and 86 ms samples. Peak heap is the change for one warm operation.

| Scenario | Before (µs) | After (µs) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | ---: | ---: |
| `page-small` | 12.048 | 8.033 | 11.910–12.371 / 7.867–8.486 | -1,152 |
| `page-middle` | 16.599 | 11.246 | 16.213–16.950 / 11.085–11.461 | -1,928 |
| `page-filtered` | 21.965 | 14.373 | 21.261–24.064 / 14.284–14.494 | -1,840 |
| `page-subclass` | 12.022 | 9.184 | 11.717–12.646 / 8.979–9.562 | -992 |
| `cursor-page` | 8.985 | 5.902 | 8.734–9.356 / 5.705–6.168 | -168 |
| `cursor-empty` | 0.664 | 0.681 | 0.660–0.668 / 0.675–0.689 | 0 |
| `cursor-subclass` | 8.894 | 9.066 | 8.736–9.051 / 8.855–9.613 | 0 |
| `url-plain` | 0.235 | 0.187 | 0.234–0.240 / 0.183–0.195 | -624 |
| `range-plain` | 2.619 | 0.718 | 2.588–2.715 / 0.706–0.737 | -648 |
| `url-filtered` | 0.479 | 0.473 | 0.472–0.487 / 0.466–0.483 | -16 |
| `range-filtered` | 5.016 | 1.125 | 4.962–5.094 / 1.088–1.291 | -384 |
| `cursor-url` | 0.640 | 0.651 | 0.637–0.648 / 0.641–0.673 | 0 |
| `links` | 12.948 | 8.810 | 12.774–13.225 / 8.458–9.051 | -1,832 |
| `translate-label` | 1.632 | 1.171 | 1.604–1.672 / 1.146–1.188 | -560 |
| `translate-required` | 1.617 | 1.169 | 1.604–1.679 / 1.154–1.205 | -560 |
| `translate-replacement` | 2.603 | 2.123 | 2.579–2.725 / 2.077–2.178 | 0 |
| `translate-fallback` | 2.052 | 1.481 | 1.983–2.111 / 1.473–1.524 | -560 |
| `translate-namespaced` | 1.966 | 1.363 | 1.873–1.981 / 1.351–1.422 | -512 |
| `translate-nested` | 1.992 | 1.727 | 1.950–2.070 / 1.707–1.751 | -440 |
| `translate-literal` | 1.683 | 1.278 | 1.663–1.761 / 1.266–1.320 | -480 |
| `translate-missing` | 2.025 | 1.522 | 1.972–2.056 / 1.509–1.536 | -560 |
| `request-chirps-page` | 767.944 | 759.655 | 761.720–777.159 / 754.668–809.502 | -160 |
| `request-chirp` | 392.649 | 394.932 | 384.398–394.155 / 384.038–412.574 | 0 |

The smaller cost of building links did not separate from run-to-run variation in the full requests.

## Isolated comparisons

Each comparison below used seven process pairs with five 40 ms samples per process unless noted. Each step starts from the preceding change in its group.

- Building a plain page URL directly took 240 → 173 ns. Sharing the path and separator helper with the range builder added 13 ns. Encoding filters once per ten-link range took 4.87 → 1.08 µs. A supplied page key keeps its original position by going through `url()` for each link.
- Building numbered links in one pass and reusing the previous and next URLs brought a filtered page from 18.64 to 15.94 µs. The public `linkCollection()` call for the middle window took 11.10 → 10.27 µs.
- Encoding each cursor once took a populated page from 8.87 to 5.90 µs. Subclasses keep their cursor and URL calls. An empty page cost 17 ns more in the combined comparison and again with the worktrees swapped. Its peak heap was unchanged. A separate probe of Hypervel Data on a page of arrays took 4.37 → 2.70 µs for cursor metadata (42 ms samples).
- Building the ordinary locale list directly reduced `translate-label` from 1.63 to 1.36 µs. Simpler key parsing took it from 1.35 to 1.28 µs, and direct item lookup from 1.28 to 1.16 µs. Looking up literal dotted keys before walking nested arrays took 1.40 → 1.27 µs compared with checking only undotted keys directly. With the worktrees swapped it took 1.41 → 1.24 µs (44 ms samples).

## Translation files

Compared with `9b7f7eee4` over five alternating process pairs with the default samples. The file loader reads each language directory once per worker, so a missing group or JSON file no longer costs a disk check per language path in every request. Each `files-` operation runs in a new coroutine. These timings predate the change to wait for child completion and propagate failures. Times are median nanoseconds.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | ---: |
| `files-coroutine` | 1,367 | 1,346 | 1,329–1,448 / 1,332–1,372 |
| `files-first` | 6,796 | 4,478 | 6,712–7,207 / 4,448–4,744 |
| `files-untranslated` | 87,061 | 51,318 | 85,412–91,226 / 50,521–51,745 |
| `translate-label` | 1,103 | 1,112 | 1,098–1,109 / 1,094–1,127 |
| `translate-literal` | 1,223 | 1,221 | 1,212–1,245 / 1,213–1,233 |

Native string checks in place of `Str::contains()` in the loader's input validation gave overlapping ranges and were left out.

In the same comparison, checking for a missing-key callback before reading the coroutine context took `translate-missing` from 1,430 to 1,260 ns (1,422–1,442 / 1,242–1,320).

## Cursor boundaries fixed at construction

Compared with `c6cf4b703d` over five alternating process pairs with the default samples. A cursor page reads its previous and next cursors when it is built, so converting or editing its items later cannot move them. The `cursor-page-` cases are in the [Eloquent harness](../Eloquent/README.md) and include the query. Times are in microseconds.

| Scenario | Before | After | Ranges before / after |
| --- | ---: | ---: | ---: |
| `cursor-build-15` | 0.82 | 19.41 | 0.81–0.84 / 19.11–20.57 |
| `cursor-build-read-15` | 22.11 | 19.84 | 21.60–22.21 / 19.62–20.50 |
| `cursor-page-15` | 109.66 | 129.25 | 105.12–110.35 / 127.37–130.19 |
| `cursor-page-read-15` | 128.61 | 130.12 | 125.80–130.36 / 127.18–131.69 |
| `cursor-page-pivot-15` | 249.29 | 276.86 | 248.02–253.74 / 271.23–279.11 |
| `cursor-page-pivot-read-15` | 270.38 | 278.18 | 266.90–272.54 / 272.57–281.54 |

The `-read-` cases call `nextCursor()` and `previousCursor()`, which `toArray()`, JSON and the link views do. A plain page that reads them is 1.5 µs slower, with overlapping ranges. A many-to-many page that reads them is 7.8 µs slower (2.9%): it hydrates its pivots in an after-query callback on a copy of the query, so they exist when the page is built. A page whose cursors are never read now pays for them: 19.6 µs (17.9%) plain and 27.6 µs (11.1%) through the relation. Peak heap per page rose from 31.5 to 34.6 KB, and from 64.4 to 73.3 KB through the relation.

`cursor-build-through-15` cannot run before the change, because a converted item no longer holds the cursor keys. Against the earlier version that fixed the cursors on the first conversion, it took 29.27 → 25.95 µs (28.02–29.83 / 25.27–26.63).
