# Validation measurements

Structured conditions use one query instead of 100, and Data class-rule collections are about 8% faster. Flat forms, flat database forms and float candidates are slightly slower; the old revision also failed three correctness fixtures.

Measured November 15, 2026 (UTC), on Linux x86-64 with an Intel Core i7-7700 at 3.60 GHz and six exposed logical CPUs. See [README.md](README.md) for the harness and reproduction procedure.

The reviewed implementation is `854568763`, compared with starting revision `5ccadc4ce`. Measurements used the performance working tree based on `f06ac821f`, before the final comment/PHPDoc cleanup and removal of the redundant per-run reset. Those review changes do not alter the fresh-validator workloads.

Both sides used PHP 8.4.26 / Swoole 6.3.0RC1, with CLI opcache enabled and JIT disabled. Dependencies and harness files matched. After an initial broad comparison, targeted checks used two alternating pairs: 1,000 scaled operations, 100 scaled warmups, and three samples per Validation process or one per Data process. These short-run medians are a reference, not throughput guarantees; small differences need proportionate investigation before drawing conclusions.

| Workload | Before | Native rules | Queries before → after |
|---|---:|---:|---:|
| Flat form | 0.052 ms | 0.054 ms | 0 → 0 |
| Conditional fields | 39.16 ms | 38.03 ms | 0 → 0 |
| Fluent membership, 500 items | 10.04 ms | 9.97 ms | 0 → 0 |
| Flat database form | 0.715 ms | 0.739 ms | 3 → 3 |
| Float database candidates, 100 items | 4.07 ms | 4.26 ms | 1 → 1 |
| Structured database conditions, 100 items | 34.53 ms | 5.01 ms | 100 → 1 |
| Data attributes, 1,000 items | 56.79 ms | 55.90 ms | 1 → 1 |
| Data class rules, 1,000 items | 99.89 ms | 91.54 ms | 1 → 1 |

Both revisions showed zero additional retained heap after cache saturation; the native implementation retained approximately 0.28 MB more at saturation.

The old revision failed the numeric precision, database float precision and literal/repeated-condition correctness fixtures. Those cases have no speed ratio. The native implementation passes them.

## Spread in the slower rows

These ranges cover the six sample-average timings per side, not individual request latency.

| Workload | Before min–max | Native rules min–max | Median difference |
|---|---:|---:|---:|
| Flat form | 0.05179–0.05343 ms | 0.05383–0.05480 ms | +1.7 µs |
| Flat database form | 0.6688–0.7493 ms | 0.6582–0.7594 ms | +24 µs |
| Float database candidates, 100 items | 3.7396–4.2012 ms | 4.0966–4.4124 ms | +0.191 ms |

The flat-form ranges do not overlap in this run; the database ranges overlap. Separate query-hook measurements found about 18 µs more PHP work outside the query pipeline for the flat database form and 62 µs more per 100 float candidates, with no consistent increase inside the pipeline. This is phase timing, not a per-function profile. These small remaining costs did not justify additional binding or declaration caches.

## Wildcard values

Gather values on the first match of each parent key. A null value counts as a match. Empty input skips pattern construction.

Compared with `4c2218f2b` with the same resource changes in both trees. PHP 8.5.13 with CLI OPcache on and JIT off. Medians over seven alternating pairs of fresh processes with three 40 ms samples each.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `gather-0` | 793.7 | 624.7 | 776.9–834.2 / 617.0–646.6 | 0 |
| `for-each-0` | 709.3 | 707.8 | 706.1–723.9 / 706.0–712.0 | 0 |
| `gather-1` | 3,150.3 | 2,716.6 | 3,030.7–3,357.4 / 2,654.8–2,754.6 | 0 |
| `for-each-1` | 13,446.1 | 13,196.4 | 13,174.0–13,978.6 / 12,833.4–13,345.9 | 0 |
| `gather-50` | 85,045.6 | 73,023.7 | 83,493.4–88,409.8 / 71,973.5–74,601.3 | 0 |
| `for-each-50` | 374,452.1 | 363,395.5 | 371,590.9–382,009.6 / 352,876.8–366,564.1 | 0 |
| `gather-250` | 414,926.7 | 360,437.4 | 410,599.6–419,658.9 / 353,111.1–366,554.2 | -90152 |
| `for-each-250` | 1,841,065.2 | 1,751,337.5 | 1,809,046.3–1,863,994.4 / 1,746,280.6–1,873,875.6 | 0 |

Gathering 250 rows took 13% less time and saved 90,152 peak bytes. Expanding the complete `Rule::forEach()` declaration took 3% less time for 50 rows. The ranges for the other full expansions overlapped.

## Form requests

Compared two trees based on `6891ea33c`, both with the same fixes for rule compilation, wildcard matching and parser isolation. PHP 8.5.13, CLI OPcache enabled, file update protection and JIT off, pinned to CPU 2. Times are medians of seven process medians per tree, alternating order. Parentheses give the ranges. The [form benchmark](README.md#form-requests) used three 40 ms samples per process.

| HTTP form | Before (µs) | After (µs) | Peak heap added (bytes) |
| --- | ---: | ---: | ---: |
| Three fields, string rules | 187 (184–214) | 174 (170–191) | 29,744 → 29,184 |
| Three fields, array rules | 189 (186–221) | 173 (171–187) | 29,424 → 29,208 |
| Conditional rule | 201 (191–218) | 180 (178–190) | 30,344 → 30,072 |
| Wildcards over 50 rows | 1,423 (1,394–1,521) | 1,004 (991–1,171) | 165,736 → 157,888 |
| Missing and nullable fields | 160 (157–163) | 156 (155–182) | 29,056 → 29,008 |
| Escaped keys | 197 (190–220) | 184 (179–199) | 30,056 → 29,464 |

The wildcard request took 29% less time and the conditional request took 10% less. The other HTTP ranges overlapped. Most of the wildcard gain came from executing the checks. The validator still reads each value just before checking it, but only looks up the path again to distinguish missing keys from non-nullable nulls. Integer sizes with integer bounds use native comparisons. Ordinary keys skip placeholder replacement, and the validator adopts the first parsed rule map directly.

| Validation operation | Three fields before → after (µs) | 50 rows before → after (µs) |
| --- | ---: | ---: |
| Factory setup including expansion | 3.54 → 2.28 | 100.24 → 66.52 |
| Expansion alone | 0.80 → 0.80 | 53.69 → 53.99 |
| Compile with warm caches | 1.72 → 1.71 | 10.85 → 10.83 |
| Execute prepared checks | 10.32 → 6.46 | 737.88 → 424.41 |
| Extract validated fields | 1.83 → 1.32 | 224.35 → 189.00 |
| Create validator and return validated data | 27.20 → 17.84 | 1,138.15 → 755.71 |

The existing caches kept compilation near 11 µs for 50 rows. Caching evaluated declarations would risk sharing request data. A separate shortcut for merging an empty wildcard map did not improve form setup. The `wildcards.php` controls had overlapping ranges at every size. The 50-row `forEach` median rose from 354 to 380 µs, then measured 355 to 358 µs with the worktree locations swapped.

### Validation and Data controls

The existing harnesses used three samples with 1,000 operations and 100 warmups for Validation, and 200 operations and 20 warmups for Data, before workload scaling.

| Workload | Before (ms) | After (ms) |
| --- | ---: | ---: |
| Simple rules on 500 items | 36.38 (35.59–37.16) | 25.89 (25.57–26.32) |
| Nested orders | 118.45 (115.67–125.94) | 75.35 (74.70–76.05) |
| Conditional exclusions | 32.56 (32.25–33.12) | 28.79 (28.20–30.50) |
| Numeric strings | 9.48 (9.19–9.75) | 7.13 (6.84–7.27) |
| Numeric floats | 9.60 (9.52–9.90) | 7.52 (7.13–8.65) |
| Data, 1,000 items with attributes | 37.86 (37.41–39.27) | 34.27 (33.93–34.99) |
| Data, 1,000 items with class rules | 69.14 (66.52–70.22) | 67.02 (65.90–68.57) |
| Data, 5,000 nested items | 341.82 (339.04–352.32) | 309.01 (306.37–321.64) |

The two Data rule collections still issued one query each. The flat database workload stayed at three queries and the mixed workload at two. The retention check measured zero additional bytes in the second block of 4,096 changing declarations on both sides.

## Inline required check

Compared with `9b3dce341`. PHP 8.5.13, CLI OPcache enabled, file update protection and JIT off, pinned to CPU 2. `required` runs as an inline check unless the field also has `sometimes`. Before, every `required` took the general path through `validateAttribute()`, about 1.4 µs per field. Inline checks share a read until a callback changes the data or a delegated check runs. A passing inline check skips the stopping rules, and `validated()` stops walking a key's parents at the first one it has already recorded.

The [form benchmark](README.md#form-requests) ran seven alternating pairs with three 40 ms samples per process. Times are medians in microseconds with the range of process medians.

| Case | Before (µs) | After (µs) |
| --- | ---: | ---: |
| `request-flat` | 168 (164–174) | 159 (156–163) |
| `request-list` | 172 (165–181) | 160 (157–161) |
| `request-conditional` | 178 (173–208) | 164 (163–186) |
| `request-wildcard` | 998 (985–1,015) | 705 (696–728) |
| `request-missing` | 152 (149–162) | 150 (148–158) |
| `request-escaped` | 178 (175–187) | 169 (164–176) |
| `execute-flat` | 6.28 (6.15–7.45) | 2.87 (2.84–3.05) |
| `execute-wildcard` | 418 (412–431) | 183 (180–201) |
| `validated-flat` | 1.36 (1.33–1.43) | 1.37 (1.35–1.39) |
| `validated-wildcard` | 191 (189–201) | 156 (155–164) |
| `complete-flat` | 17.7 (17.3–18.2) | 12.1 (11.6–13.8) |
| `complete-wildcard` | 733 (723–766) | 455 (447–460) |
| `setup-flat` | 2.36 (2.30–2.49) | 2.30 (2.27–2.44) |
| `setup-wildcard` | 67.0 (66.1–73.5) | 67.7 (65.5–84.8) |

Executing the prepared checks took 54% less time for three fields and 56% less for 50 rows. Creating a validator and reading the validated data took 32% and 38% less. The request with 50 rows took 29% less. The missing-field request has no `required` rule and its ranges overlapped, as did setup and the flat `validated()`.

The existing harnesses ran three pairs with 1,000 operations and 100 warmups for Validation, and two pairs with 200 operations and 20 warmups for Data, before workload scaling. Query counts were the same on both sides.

| Workload | Before (ms) | After (ms) |
| --- | ---: | ---: |
| Simple rules on 500 items | 25.29 (25.18–26.17) | 19.65 (18.83–21.38) |
| Nested orders | 73.22 (72.66–74.14) | 47.16 (46.05–47.86) |
| Conditional exclusions | 28.26 (27.77–28.45) | 24.13 (23.71–26.69) |
| Flat form | 0.042 (0.042–0.043) | 0.037 (0.037–0.037) |
| Fluent membership, 500 items | 5.65 (5.62–5.83) | 3.37 (3.31–3.38) |
| Numeric strings | 7.20 (6.92–7.29) | 6.42 (6.21–6.54) |
| Numeric floats | 7.32 (7.25–7.43) | 6.90 (6.49–8.85) |
| Flat database form | 0.370 (0.368–0.372) | 0.371 (0.363–0.377) |
| Database hits | 2.94 (2.92–3.08) | 2.83 (2.83–2.88) |
| Data, 1,000 items with attributes | 33.5, 34.6 | 30.9, 32.0 |
| Data, 1,000 items with class rules | 68.2, 66.9 | 68.1, 70.2 |
| Data, 5,000 nested items | 313.3, 306.7 | 276.0, 282.6 |
| Data, flat | 0.139, 0.142 | 0.131, 0.132 |
| Data, nested request | 0.165, 0.161 | 0.144, 0.152 |
