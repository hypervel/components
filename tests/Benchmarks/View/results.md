# Blade rendering measurements

## Component variables and resolution

Compared with `ea46523ae` on PHP 8.5.13 and Swoole 6.3.1. Seven alternating pairs of fresh processes ran on one CPU with CLI OPcache enabled, file update protection set to zero and JIT off. Each process took three 40 ms samples. The tables show the median and range of process medians. The [component](README.md) and [HTTP](../Http/README.md) cases used warm compiled views. Compilation was outside the timed loops.

### Template data and rendering

The worker remembers which public methods take no arguments. It retains reflection objects only for components that override `createVariableFromMethod()`. Each render binds the callables to the current component. The cold data cases include clearing the component caches and discovering properties and methods again.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `data-0` | 621.7 | 400.2 | 608.3–641.8 / 397.7–417.6 | -312 |
| `render-0` | 8,776.4 | 8,358.9 | 8,492.7–8,882.2 / 8,104.0–8,966.0 | 0 |
| `cold-data-0` | 8,464.2 | 3,397.5 | 8,354.7–8,774.1 / 3,331.8–3,783.5 | -1128 |
| `data-5` | 2,908.7 | 1,535.8 | 2,861.7–3,026.5 / 1,511.6–1,552.5 | -1416 |
| `render-5` | 13,712.3 | 10,946.2 | 13,175.4–14,332.9 / 10,781.0–11,183.1 | -1208 |
| `cold-data-5` | 13,406.7 | 5,964.2 | 13,142.9–14,307.4 / 5,820.6–6,015.7 | -1512 |
| `data-20` | 8,716.6 | 4,294.1 | 8,508.4–8,997.2 / 4,268.1–4,323.4 | -4080 |
| `render-20` | 20,396.2 | 14,743.0 | 19,959.2–20,822.8 / 14,384.2–15,059.7 | -4080 |
| `cold-data-20` | 24,183.7 | 11,591.3 | 23,454.9–28,014.2 / 11,444.5–12,503.4 | -4080 |
| `data-custom` | 3,075.2 | 1,883.3 | 3,014.3–3,203.6 / 1,840.1–2,103.6 | -1416 |
| `render-custom` | 13,689.6 | 11,705.3 | 13,488.3–13,928.1 / 11,392.2–14,000.4 | -1208 |
| `cold-data-custom` | 13,543.1 | 6,385.3 | 13,466.2–13,858.9 / 6,194.4–6,620.3 | -3392 |
| `request-components` | 313,048.3 | 275,486.7 | 306,528.4–353,693.0 / 272,493.0–292,934.3 | -1208 |
| `request-plain` | 58,397.0 | 58,264.7 | 57,354.8–59,383.8 / 57,369.2–61,973.7 | 0 |

Warm renders with five and twenty helpers took 20% and 28% less time. Rendering ten badges in a request took 12% less time. The plain GET ranges overlapped. Skipping the final array merge for components without helper methods saved no peak heap and timing ranges overlapped, so the merge stays.

### Constructor arguments

A temporary benchmark timed `Component::resolve()` with no constructor, one argument and five arguments including an explicit null. The extra attribute case filters out an `id` key. Missing arguments still go through the container. The last three cases used the same five-argument component and measured `ignoredParameterNames()` after resolution, by itself after a cache clear, and with a warm cache.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| No constructor | 235.1 | 142.5 | 232.1–251.1 / 141.1–158.2 | -112 |
| One supplied argument | 343.6 | 228.3 | 340.4–367.3 / 226.9–247.7 | -968 |
| Five supplied arguments | 677.3 | 489.4 | 668.0–693.4 / 485.7–626.2 | -968 |
| Five arguments and an extra attribute | 687.7 | 617.2 | 679.4–691.8 / 608.2–761.1 | -408 |
| One supplied argument and four defaults | 1,478.3 | 1,354.9 | 1,458.8–1,583.8 / 1,330.0–1,392.0 | -344 |
| Cold resolution and attribute exclusions | 3,766.4 | 1,312.4 | 3,716.7–3,805.0 / 1,297.0–1,370.1 | -1136 |
| Cold attribute exclusions | 1,560.5 | 793.4 | 1,548.5–1,624.1 / 790.1–840.9 | -1136 |
| Warm attribute exclusions | 49.7 | 35.6 | 49.2–50.0 / 35.3–42.6 | 0 |

### Worker memory

A separate probe populated the caches for 100 loaded classes at each method count and measured heap growth after garbage collection. Weak references confirmed that the caches released the component instances. The numbers include PHP's class bookkeeping and are approximate bytes per class, separate from the peak heap per operation above.

| Public helpers | Before | After | After with custom reflection hook |
| ---: | ---: | ---: | ---: |
| 0 | 824 | 512 | 512 |
| 5 | 821 | 885 | 3,325 |
| 20 | 1,301 | 1,845 | 11,851 |

Keeping a list of reflection objects for every class used about 11,211 bytes per twenty-method class. Storing the argument check instead reduced that cost and also made variable creation faster. Components with a custom hook still receive the full method reflection on every render.

## Render state

Compared with `db7573d3e` using the same PHP, Swoole, OPcache and sampling settings as above. Each view was compiled and checked before timing. The [view cases](README.md) measure a complete render. The [HTTP cases](../Http/README.md) include middleware and routing.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `single` | 6,251.5 | 5,342.0 | 6,142.1–6,398.9 / 5,161.1–5,511.0 | +320 |
| `loop-500` | 556,558.0 | 469,108.3 | 546,205.8–578,892.9 / 459,952.5–487,431.7 | +184 |
| `includes-50` | 299,006.6 | 288,935.4 | 288,084.2–326,787.7 / 284,804.1–305,606.2 | +640 |
| `components-50` | 743,093.5 | 706,827.3 | 738,692.9–790,834.4 / 676,901.2–750,533.6 | +672 |
| `once-500` | 4,363,080.4 | 3,940,001.2 | 4,291,566.6–4,747,258.4 / 3,826,314.9–4,028,297.0 | -12928 |
| `render-5` | 11,196.0 | 9,997.3 | 10,923.3–13,936.0 / 9,658.1–11,084.7 | +320 |
| `request-plain` | 57,947.0 | 58,255.1 | 56,714.5–62,279.3 / 57,265.5–64,058.4 | 0 |
| `request-components` | 269,831.0 | 266,211.8 | 266,030.8–288,993.4 / 261,080.0–320,156.9 | +352 |
| `append-1` | 1,110.0 | 893.4 | 1,101.2–1,120.7 / 886.3–999.6 | +288 |
| `append-500` | 786,528.2 | 267,522.0 | 780,503.4–866,068.4 / 262,866.3–281,165.1 | -49432 |

The factory updates one coroutine-local object. A nested render saves the caller's stacks so an exception can be caught without losing the outer loop or sections. This costs a few hundred extra bytes on most cases. Saving only the number of `@once` IDs avoids copying the growing set on every include and saves about 13 KB at 500 IDs.

The temporary `append-*` cases buffered 128 bytes at a time with `startSection()` and `appendSection()`, checked the final length and cleared the sections. Appending in place cut the time for 500 chunks by 66%.

A single view took 14.5% less time and the 500-row loop took 15.7% less. The ranges overlapped for includes, component renders and whole requests. Giving the compiler's path stack a separate object also produced overlapping ranges, so the compiler keeps its array.

## Compiled paths

Compared with `9b3dce341` using the same settings as above. The compiler remembers the compiled path of each source file. Before, every render, include and component tag trimmed the base path, swapped the prefix and hashed the result again.

| Operation | Before (ns) | After (ns) | Ranges before / after |
| --- | ---: | ---: | --- |
| `single` | 5,353.3 | 4,689.7 | 5,156–5,583 / 4,661–4,838 |
| `includes-50` | 289,610.3 | 260,455.1 | 281,614–300,734 / 252,856–263,009 |
| `components-50` | 693,391.6 | 654,468.9 | 682,943–713,904 / 641,271–678,474 |
| `render-5` | 10,048.9 | 9,515.5 | 9,809–10,313 / 9,292–9,594 |
| `once-500` | 3,877,627.5 | 3,551,821.2 | 3,779,470–4,034,763 / 3,503,013–3,654,419 |
| `mail-render` | 22,207.3 | 20,783.5 | 21,602–22,965 / 20,303–21,443 |
| `loop-500` | 468,556.2 | 464,712.4 | 461,613–474,086 / 461,091–472,503 |

A single view took 12% less time and 50 includes took 10% less. The loop renders one view, so its ranges overlapped. A deletable `Blade::render()` uses a new file name on every call and forgets its path afterwards, so the list only holds files that can be rendered again.

A rewrite with no remembered state (byte functions for the prefix) took 650 → 471 ns in a tight loop and showed nothing on these cases. Temporary cases with 50 and 500 includes that each push to a stack cost 9.0 and 8.7 µs per include, so the pushed string the saved parent state shares is not copied at a visible cost.

## Mail rendering

Each mailable class keeps a list of the public properties it contributes to the view. Each message supplies the values, including values from property hooks. Seven alternating pairs of fresh PHP 8.5.13 processes ran three 40 ms samples each with CLI OPcache on and JIT off.

| Scenario | Median ns before → after | Ranges before / after | Peak bytes before → after |
| --- | ---: | ---: | ---: |
| `mail-data` | 3,208 → 391 | 3,172–3,423 / 381–405 | 4,808 → 1,576 |
| `cold-mail-data` | 3,263 → 2,061 | 3,232–3,466 / 2,031–2,331 | 4,808 → 2,376 |
| `mail-render` | 25,942 → 22,499 | 25,627–27,699 / 21,871–23,045 | 21,512 → 21,512 |

The first render, including compilation and mailer resolution, took 20.71 → 20.61 ms in a separate receipt probe. The ranges overlapped. Once the template was warm, rendering took 13% less time.

After loading 128 receipt subclasses, preparing their view data retained 238,648 extra bytes. Ten more passes added no memory. Weak references confirmed the messages were released. Indexing properties by name used more memory without a consistent speedup.
