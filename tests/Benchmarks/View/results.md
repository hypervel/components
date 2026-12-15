# Blade component measurements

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
