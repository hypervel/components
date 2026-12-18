# Collection measurements

`unique()` with a key or in strict mode no longer compares every item with every id it has kept. A collection of 1,000 items is 57% to 94% faster to deduplicate and one of 10,000 items 90% to 99% faster. Small collections gain too, because the loop no longer runs three closures per item. Floats and decimal strings compared loosely are the one case that costs what it did.

## What changed

- `Collection::unique()` and `LazyCollection::unique()` look ids up as array keys where PHP compares them exactly: every integer and string in strict mode, and integers, integer strings and strings that are not numeric in loose mode. Before, each id was searched for in the list of ids kept so far.
- In loose mode any other id (null, a bool, a float, a decimal string) can equal several different ids, so from the first such id the list is used as before.
- `Collection::unique()` builds its result in one loop. It went through `reject()`, `filter()` and `Arr::where()` before.
- Without a key each item is its own id, and the value retriever is not called.
- A collection class that overrides `filter()`, `reject()`, `useAsCallable()` or `valueRetriever()` keeps the path it had.

The items kept are the same. `unique()` without a key in loose mode on a `Collection` was already a single `array_unique()` call and is not changed.

## Method

Measured December 10, 2026, on an idle Linux x86-64 machine with six logical processors reporting Intel Core i7-7700 at 3.60 GHz.

- Before: components `233403761`.
- After: the same code with the changes above.
- Both worktrees had independent installs with equal dependency versions.

PHP 8.4.28, CLI OPcache enabled, JIT disabled, each process pinned to one core. Each figure is the median of seven processes per revision, alternating which revision ran first. Each process took seven 200 ms samples per scenario and reported their median. Ranges are the lowest and highest process medians.

No request-level run: the chirps workload does not call `unique()`.

## Results

Microseconds per call. Bytes are the peak heap one call adds. The ids repeat after half the items. The decimal rows were measured the same way in a run of their own.

### Collection

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `unique-strict-15` | 3.39 | 0.67 | −80.2% | 3.37–3.46 / 0.65–0.68 | 2,888 → 528 |
| `unique-strict-100` | 20.47 | 2.94 | −85.7% | 20.24–20.71 / 2.90–2.99 | 5,128 → 2,768 |
| `unique-strict-1000` | 459.1 | 25.9 | −94.4% | 450.4–466.3 / 25.7–26.2 | 27,144 → 24,784 |
| `unique-strict-10000` | 31,235 | 250.4 | −99.2% | 30,703–31,968 / 248.7–253.9 | 272,904 → 270,544 |
| `unique-strict-key-uuid-15` | 6.68 | 4.66 | −30.3% | 6.48–6.85 / 4.56–4.74 | 3,224 → 1,800 |
| `unique-strict-key-uuid-100` | 48.03 | 28.97 | −39.7% | 47.73–48.48 / 28.50–29.39 | 5,464 → 5,368 |
| `unique-strict-key-uuid-1000` | 1,316.8 | 281.9 | −78.6% | 1,294.0–1,337.2 / 276.0–289.3 | 27,480 → 41,848 |
| `unique-strict-key-uuid-10000` | 98,595 | 2,932 | −97.0% | 97,665–99,290 / 2,842–2,951 | 273,240 → 562,040 |
| `unique-key-15` | 6.33 | 4.37 | −31.1% | 6.27–6.45 / 4.32–4.62 | 3,224 → 1,640 |
| `unique-key-100` | 39.73 | 26.14 | −34.2% | 39.46–40.13 / 25.86–26.33 | 5,464 → 3,880 |
| `unique-key-1000` | 595.3 | 256.1 | −57.0% | 589.5–606.8 / 255.0–268.0 | 27,480 → 25,896 |
| `unique-key-10000` | 27,278 | 2,686 | −90.2% | 26,769–27,583 / 2,617–2,719 | 273,240 → 271,656 |
| `unique-key-string-15` | 6.59 | 4.66 | −29.3% | 6.55–6.76 / 4.60–4.79 | 3,224 → 1,800 |
| `unique-key-string-100` | 46.28 | 28.13 | −39.2% | 45.49–47.52 / 27.68–28.63 | 5,464 → 5,368 |
| `unique-key-string-1000` | 1,113.0 | 280.7 | −74.8% | 1,085.2–1,123.2 / 276.1–288.6 | 27,480 → 41,848 |
| `unique-key-string-10000` | 76,004 | 2,886 | −96.2% | 74,928–77,492 / 2,840–2,938 | 273,240 → 562,040 |
| `unique-key-integer-string-15` | 7.30 | 5.38 | −26.3% | 7.14–7.39 / 5.35–5.48 | 3,224 → 1,640 |
| `unique-key-integer-string-100` | 88.94 | 35.49 | −60.1% | 87.27–89.99 / 34.97–35.95 | 5,464 → 3,880 |
| `unique-key-integer-string-1000` | 5,760.7 | 353.6 | −93.9% | 5,697.3–5,833.7 / 348.8–357.9 | 27,480 → 25,896 |
| `unique-key-integer-string-10000` | 575,898 | 3,659 | −99.4% | 571,850–581,691 / 3,607–3,699 | 273,240 → 271,656 |
| `unique-key-decimal-15` | 8.86 | 7.09 | −19.9% | 8.81–8.93 / 7.01–7.22 | 3,224 → 1,640 |
| `unique-key-decimal-100` | 151.9 | 140.5 | −7.5% | 150.7–152.6 / 139.9–141.8 | 5,464 → 3,880 |
| `unique-key-decimal-1000` | 12,010.3 | 11,848.1 | −1.3% | 11,820.0–12,224.7 / 11,759.9–12,031.5 | 27,480 → 25,896 |

Integer strings gained the most because PHP compares two of them as numbers, which made each of the old comparisons slow. `uniqueStrict()` on plain values gains more than the keyed calls at small sizes: with a key, most of what is left is the retriever reading the id from each row.

Decimal strings show what the list still costs. At 15 and 100 items they gain what the plain loop saves; at 1,000 the comparisons are nearly all of the call and it is level, with overlapping ranges.

With string ids the peak heap is higher from 1,000 items: 14 KB more at 1,000 and 289 KB more at 10,000. A lookup keyed by strings takes more room than the list of ids it replaces. It is freed when the call returns.

### Lazy collection

Each call reads the collection to the end.

| Scenario | Before | After | Change | Range before / after | Bytes before → after |
| --- | ---: | ---: | ---: | --- | --- |
| `lazy-unique-strict-15` | 3.13 | 2.00 | −36.0% | 3.09–3.18 / 1.99–2.02 | 3,352 → 2,672 |
| `lazy-unique-strict-1000` | 438.1 | 68.9 | −84.3% | 432.0–442.4 / 68.3–69.6 | 47,768 → 47,088 |
| `lazy-unique-strict-key-uuid-15` | 6.23 | 6.08 | −2.5% | 6.16–6.28 / 6.00–6.17 | 3,784 → 4,040 |
| `lazy-unique-strict-key-uuid-1000` | 1,282.4 | 336.7 | −73.7% | 1,262.6–1,344.7 / 334.3–344.1 | 48,200 → 64,248 |
| `lazy-unique-key-15` | 5.96 | 5.81 | −2.6% | 5.90–6.18 / 5.77–5.87 | 3,784 → 3,880 |
| `lazy-unique-key-1000` | 563.8 | 312.6 | −44.6% | 550.6–576.5 / 308.9–315.8 | 48,200 → 48,296 |
| `lazy-unique-key-string-15` | 6.28 | 6.05 | −3.6% | 6.17–6.33 / 5.99–6.18 | 3,784 → 4,040 |
| `lazy-unique-key-string-1000` | 1,077.5 | 337.2 | −68.7% | 1,065.1–1,103.1 / 329.4–340.2 | 48,200 → 64,248 |
| `lazy-unique-key-integer-string-15` | 6.89 | 6.89 | level | 6.78–7.00 / 6.83–6.94 | 3,784 → 3,880 |
| `lazy-unique-key-integer-string-1000` | 5,748.9 | 409.8 | −92.9% | 5,677.5–5,765.0 / 405.5–421.1 | 48,200 → 48,296 |
| `lazy-unique-key-decimal-15` | 8.46 | 8.55 | +1.0% | 8.37–8.56 / 8.50–8.74 | 3,784 → 3,880 |
| `lazy-unique-key-decimal-1000` | 11,950.4 | 11,893.1 | −0.5% | 11,723.5–12,145.5 / 11,775.3–12,009.7 | 48,200 → 48,296 |

A lazy collection never went through `reject()`, so with a key 15 items are level to 4% faster. The one row that reads slower is `lazy-unique-key-decimal-15`, by 0.09 µs with overlapping ranges: decimal strings gain nothing from the lookups and pay for the loop's checks of which mode it is in. Without a key a lazy collection gains from not calling the retriever.

## Checked and not built

Measured on prototypes with 100 items before the change was built, in microseconds:

| | One loop in each class | The test in a shared object | The loop in a shared generator |
| --- | ---: | ---: | ---: |
| `uniqueStrict()` on integers | 7.64 | 10.12 | 9.55 |
| `uniqueStrict('id')` on UUIDs | 28.8 | 31.0 | 30.5 |
| `unique('id')` on integers | 26.4 | 28.6 | 29.5 |

Those readings still called the retriever for a null key. A shared object also made a lazy collection of 15 items slower than it was. Keeping `reject()` and changing only the comparison inside its closure took 16.6 µs for the first row.

## `duplicates()` and `shift()`

Both removed items from the front of an array one at a time. PHP renumbers the rest of the array on each removal, so the cost grew with the square of the item count: `duplicates()` on 10,000 integers took 62 ms and `shift(5000)` on 10,000 items 53 ms. They now take 1.4 ms and 66 µs.

### What changed

- `Collection::duplicates()` walks the unique items by position. Before, it compared each item with the first unique item and shifted that one off.
- Without a key it uses the collection itself, where it built an identical mapped copy through one closure call per item.
- `Collection::shift()` with a count removes the items with one `array_splice()`.
- A collection class that overrides a method one of these steps does without keeps the path it had: `first()`, `isEmpty()`, `isNotEmpty()` or `shift()` for the walk, and `__construct()`, `getArrayableItems()`, `map()`, `newInstance()`, `useAsCallable()` or `valueRetriever()` for the call without a key.

The results are the same: 400,000 random `duplicates()` calls and 200,000 random `shift()` calls gave what the old code gave. `LazyCollection::duplicates()` runs `Collection::duplicates()` and gains with it.

### Method

Measured December 11, 2026, on the same machine and with the same method as above.

- Before: components `97422e20a`.
- After: the same code with the changes above.

### Results

One item in ten repeats an earlier one, except in the few-distinct rows, which hold ten values. Median microseconds per call, lowest and highest of the seven runs in parentheses:

| Scenario | Before | After | Change |
| --- | ---: | ---: | ---: |
| `duplicates-100` | 41.86 (41.61-42.42) | 12.19 (12.02-12.32) | -70.9% |
| `duplicates-1000` | 926.0 (916.6-952.5) | 127.0 (126.5-128.2) | -86.3% |
| `duplicates-10000` | 61,571 (60,819-62,201) | 1,447 (1,439-1,457) | -97.6% |
| `duplicates-strict-100` | 42.49 (42.05-42.77) | 12.35 (12.29-12.88) | -70.9% |
| `duplicates-strict-1000` | 919.7 (907.5-923.7) | 111.7 (110.4-115.2) | -87.8% |
| `duplicates-strict-10000` | 60,766 (60,550-61,965) | 1,106 (1,086-1,133) | -98.2% |
| `duplicates-key-100` | 68.42 (67.99-70.89) | 45.39 (45.02-45.66) | -33.7% |
| `duplicates-key-1000` | 1,240 (1,235-1,277) | 498.7 (493.2-505.2) | -59.8% |
| `duplicates-key-10000` | 65,016 (64,522-65,365) | 5,479 (5,412-5,648) | -91.6% |
| `duplicates-few-distinct-100` | 28.72 (28.35-29.56) | 16.26 (16.05-16.43) | -43.4% |
| `duplicates-few-distinct-1000` | 268.8 (267.0-271.2) | 167.2 (165.2-168.5) | -37.8% |
| `duplicates-few-distinct-10000` | 2,841 (2,809-2,905) | 1,860 (1,845-1,906) | -34.5% |
| `lazy-duplicates-1000` | 944.8 (928.3-962.7) | 132.5 (131.5-137.0) | -86.0% |
| `lazy-duplicates-strict-1000` | 924.4 (913.2-966.6) | 117.5 (115.3-121.0) | -87.3% |
| `lazy-duplicates-key-1000` | 1,260 (1,245-1,278) | 509.8 (502.1-513.9) | -59.5% |
| `lazy-duplicates-few-distinct-1000` | 303.3 (302.0-312.4) | 201.7 (199.0-204.4) | -33.5% |
| `shift-half-100` | 8.18 (8.01-8.73) | 1.00 (0.98-1.01) | -87.8% |
| `shift-half-1000` | 547.3 (541.0-560.3) | 6.88 (6.75-6.96) | -98.7% |
| `shift-half-10000` | 53,128 (52,188-53,927) | 65.84 (65.45-67.35) | -99.9% |

With a key most of what is left is reading the key from each row.

### Memory

Without a key the peak heap of a call is lower than before, by the mapped copy it no longer builds: 82 KB to 73 KB at 1,000 integers and 934 KB to 861 KB at 10,000.

With a key it is higher, by a list of the unique values that lives for the call: 12 KB more at 1,000 rows (82 KB to 94 KB) and 194 KB more at 10,000 (934 KB to 1,128 KB), which is 16 bytes per distinct value. When no value repeats, PHP returns the unique items as that list without copying them.

### Checked and not built

Measured on prototypes with 1,000 integers, while a call without a key still built its mapped copy, in microseconds:

| | Time | Extra peak heap |
| --- | ---: | ---: |
| Position in a list of the unique values (built) | 187 | 12 KB |
| A generator over the unique items | 223 | none |
| Moving the unique collection's own array pointer | 243 | none |

Gathering the result in a plain array and reading the items without their iterator took another 18% to 35% off, and writing the comparison inline 10%. Both need a second copy of the loop, for a collection class that overrides `offsetSet()`, `getIterator()` or `duplicateComparator()`.

## Skipping override lookups on the base collection

The base collection can use the existing loops without looking up which methods it inherits. Subclasses still check the methods they override. The cost is per call, so it matters most on small collections.

Compared with `39bf7472a` on PHP 8.5.13 with CLI OPcache on and JIT off. A temporary benchmark called each method on the same two integers. Each column shows the median in ns across seven alternating pairs, with three 40 ms samples per process. The second run swapped the worktrees.

| Case | Before | After | Before, swapped | After, swapped |
| --- | ---: | ---: | ---: | ---: |
| `uniqueStrict()` | 369 | 343 | 370 | 343 |
| `duplicatesStrict()` | 1,208 | 1,119 | 1,191 | 1,134 |
| Subclass, `uniqueStrict()` | 374 | 376 | 368 | 369 |
| Subclass, `duplicatesStrict()` | 1,194 | 1,235 | 1,195 | 1,233 |
| Subclass overriding `filter()` and `first()`, `uniqueStrict()` | 1,342 | 1,384 | 1,328 | 1,357 |
| Same overrides, `duplicatesStrict()` | 2,672 | 2,793 | 2,698 | 2,764 |

On the regular suite, `unique-strict-15` took 668 → 656 ns and `duplicates-strict-100` took 12.20 → 12.17 µs. Both ranges overlapped. Peak heap was unchanged.

## Path lookup, flattening and filtering

Measured on PHP 8.5.13 with CLI OPcache on and JIT off. Each table isolates one change on top of the preceding ones, starting from `99868b492` with the single-value string searches applied. Median nanoseconds over seven alternating pairs of fresh processes with three 40 ms samples per process. Named benchmark scenarios are in backticks. The additional probes vary input shape and type.

### Reading a path

`data_get()` handles plain keys directly. A dotted path is split once and only a wildcard needs a copy of the remaining segments. The 100-row cases read nested names, collect ids or filter on a boolean field.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `data-get-array-1` | 189.3 | 52.5 | 187.4–195.2 / 52.2–54.4 | -432 |
| `data-get-object-1` | 176.8 | 70.5 | 175.3–186.9 / 69.4–73.1 | -432 |
| `data-get-array-access-1` | 262.8 | 155.8 | 258.7–272.6 / 155.1–163.4 | -432 |
| `data-get-nested-1` | 343.6 | 238.8 | 338.7–378.3 / 236.2–246.4 | -216 |
| `data-get-wildcard-100` | 28,847.1 | 15,910.6 | 28,253.1–28,969.2 / 14,866.2–17,205.5 | -216 |
| `pluck-100` | 17,785.4 | 10,030.9 | 17,245.6–18,753.8 / 9,924.6–11,500.3 | -216 |
| `where-100` | 74,285.5 | 58,525.8 | 72,841.1–77,279.7 / 58,109.0–71,700.5 | 0 |
| Integer key | 209.3 | 40.3 | 207.1–251.4 / 39.9–41.6 | -432 |
| Missing key | 206.4 | 70.7 | 203.9–239.9 / 70.3–71.8 | -432 |
| Nested object path | 353.8 | 258.2 | 337.5–410.0 / 253.1–277.4 | -216 |
| Integer offset on ArrayObject | 287.6 | 153.1 | 279.7–318.5 / 151.3–161.4 | -432 |
| Escaped wildcard | 195.9 | 146.7 | 193.8–204.2 / 145.3–161.1 | -216 |
| `request-plain` | 59,740.6 | 59,899.6 | 57,447.3–67,115.5 / 57,978.6–65,937.9 | 0 |
| `request-chirps-page` | 716,599.1 | 707,679.1 | 697,076.2–799,391.6 / 695,903.5–756,145.6 | 0 |

### Flattening

Iterate nested values directly at depth one. Only convert items that are enumerables. Flattening 100 associative rows one level took 41% less time. Passing a single result array by reference through a second recursive method helped deep lists but made a three-item flat input 67% slower than the depth-one improvement alone.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `flatten-one-level-100` | 9,785.9 | 5,812.7 | 9,642.3–11,371.5 / 5,667.8–5,956.2 | -432 |
| `flatten-all-100` | 26,796.2 | 24,852.7 | 26,451.9–32,615.3 / 24,089.9–30,239.7 | -216 |
| Three flat items | 105.2 | 85.0 | 96.2–147.1 / 83.9–99.3 | 0 |
| 100 lists at depth one | 7,332.1 | 5,861.3 | 7,163.7–8,300.4 / 5,770.6–6,585.0 | 0 |
| 100 nested lists | 34,600.4 | 31,130.9 | 33,520.6–41,705.7 / 31,005.4–37,535.7 | -216 |
| 100 nested collections | 20,881.6 | 18,862.3 | 19,861.8–24,279.8 / 18,574.6–22,442.1 | -216 |
| `request-plain` | 59,547.2 | 59,832.4 | 58,921.2–65,145.3 / 57,355.9–68,262.1 | 0 |
| `request-chirps-page` | 711,085.0 | 702,257.6 | 701,865.8–772,835.5 / 688,663.4–778,032.7 | 0 |

### Comparing values

`where()` normalizes its comparison value once. The predicate unwraps enums directly and checks object and string types without allocating two arrays and a closure per row. Both revisions in this table include the faster path lookup. The probes filter 100 rows unless specified.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `where-100` | 58,879.3 | 17,037.8 | 58,101.3–70,003.8 / 16,433.9–19,466.1 | +56 |
| Object rows | 48,952.0 | 18,955.4 | 48,074.3–55,600.4 / 17,687.8–21,280.1 | +56 |
| Backed enums | 46,837.3 | 17,816.3 | 45,898.1–55,486.7 / 16,840.2–19,888.4 | +56 |
| Stringable values | 59,058.6 | 21,129.5 | 51,717.7–63,768.6 / 20,622.7–24,345.6 | -680 |
| Integer equality | 58,305.3 | 13,312.6 | 54,824.6–65,653.6 / 13,090.0–16,681.4 | -520 |
| Nested field | 69,749.7 | 35,892.0 | 67,738.2–86,254.5 / 35,114.0–42,356.8 | +56 |
| Missing field against null | 64,729.5 | 16,953.6 | 61,267.6–76,834.2 / 16,529.0–20,034.3 | -520 |
| One row | 1,177.1 | 744.7 | 1,121.8–1,342.4 / 731.1–889.6 | -360 |
| Lazy collection | 54,015.3 | 22,031.3 | 52,999.0–54,353.7 / 21,535.9–27,783.1 | +56 |
| `request-plain` | 58,700.7 | 58,300.6 | 58,022.1–60,761.3 / 57,548.7–61,019.2 | 0 |
| `request-chirps-page` | 698,924.2 | 686,967.6 | 686,953.7–732,838.1 / 681,644.2–702,308.4 | 0 |

Filtering 100 rows by a boolean took 71% less time. Peak heap rose by 56 bytes in that case and fell by 520 bytes for integer equality. The HTTP ranges overlapped in all three comparisons.
