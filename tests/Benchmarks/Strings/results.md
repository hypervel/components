# String results

## Studly and camel case

ASCII names use native word capitalization after translating separators to spaces. Unicode names split on all separators in one pass. Subclasses keep their existing word conversion hooks.

Compared with `d57bcfd05` on PHP 8.5.13 with CLI OPcache on and JIT off. Medians over seven alternating pairs of fresh processes with three 40 ms samples each. Gate checks use `policy-dashed` and `rotating` from the [authorization benchmark](../Auth/README.md). Separate probes covered subclasses, fluent calls, long names and a model guarding `is_admin` with a setter, checked as `is_admin` and `is-admin`.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `studly-plain` | 631.3 | 205.8 | 602.3–676.1 / 201.3–211.6 | -936 |
| `camel-plain` | 807.7 | 238.5 | 789.4–995.5 / 235.2–241.1 | -896 |
| `studly-ascii` | 1,160.6 | 256.0 | 1,136.7–1,361.6 / 252.7–271.7 | -1008 |
| `camel-ascii` | 1,345.1 | 287.1 | 1,316.8–1,420.9 / 285.1–304.3 | -1008 |
| `studly-unicode` | 1,079.4 | 998.4 | 1,035.6–1,192.2 / 989.2–1,081.6 | -16 |
| `camel-unicode` | 1,323.0 | 1,212.0 | 1,262.5–1,459.9 / 1,189.3–1,319.0 | -16 |
| `studly-normalize` | 1,851.1 | 1,044.6 | 1,815.3–2,127.6 / 1,005.0–1,115.7 | -352 |
| Subclass overriding `ucfirst` | 866.5 | 855.5 | 858.3–937.9 / 830.2–879.7 | -16 |
| `Str::of(…)->camel()` | 1,345.7 | 477.1 | 1,291.7–1,413.6 / 469.5–491.7 | -952 |
| Camel, 128 words | 34,295.4 | 2,741.2 | 33,324.6–35,918.7 / 2,688.8–2,831.1 | -12912 |
| Gate, repeated dashed name | 1,448.6 | 1,423.3 | 1,418.9–1,512.0 / 1,408.5–1,484.2 | 0 |
| Gate, rotating dashed names | 2,856.1 | 1,680.8 | 2,776.2–3,040.2 / 1,618.0–1,755.7 | 0 |
| Guarded key, exact spelling | 1,595.9 | 846.7 | 1,584.4–1,630.4 / 836.1–861.9 | -960 |
| Guarded key, alternate spelling | 4,145.1 | 1,955.7 | 3,981.3–4,204.3 / 1,923.6–2,033.7 | -528 |
| `request-plain` | 59,338.2 | 58,741.3 | 58,018.7–60,324.6 / 57,682.8–61,886.6 | 0 |
| `request-chirps-page` | 697,206.0 | 689,893.0 | 685,181.4–734,927.6 / 683,878.8–707,973.8 | 0 |

Converting `order_line_items` took 78–79% less time. Guarded key checks took 47–53% less. Cycling through 2,048 dashed ability names took 41% less time because each name needs conversion again after eviction. The ranges overlapped for repeated policy checks, Unicode names, the subclass and both HTTP requests.

## Single search values

A single substring, prefix, suffix or regex can go straight to the native operation. This avoids allocating an array for the loop. Iterable inputs retain their order and stop at the first match.

Compared with `99868b492` on PHP 8.5.13, CLI OPcache on, JIT off. Median nanoseconds over seven alternating pairs of fresh processes with three 40 ms samples per process. Separate probes covered misses, a `Stringable` prefix, a fluent suffix check and an iterator of patterns.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `contains-single` | 84.8 | 50.2 | 84.1–86.5 / 49.6–62.2 | -216 |
| `contains-list` | 78.4 | 71.9 | 76.6–79.4 / 67.6–83.3 | 0 |
| `starts-single` | 89.2 | 56.8 | 88.5–93.7 / 56.6–69.8 | -216 |
| `starts-list` | 82.3 | 82.4 | 81.0–86.5 / 81.0–96.4 | 0 |
| `ends-single` | 88.4 | 58.8 | 87.3–91.1 / 57.2–62.0 | -216 |
| `ends-list` | 86.1 | 85.8 | 85.1–94.6 / 84.9–87.0 | 0 |
| `match-single` | 126.7 | 66.0 | 125.5–135.5 / 64.3–73.0 | -216 |
| `match-list` | 157.7 | 141.1 | 154.1–172.9 / 139.4–161.3 | 0 |
| `contains-ignore-case` | 247.8 | 204.2 | 245.7–258.6 / 202.9–235.8 | -216 |
| `parse-callback` | 265.2 | 193.5 | 261.1–267.4 / 190.9–233.2 | 0 |
| Substring miss | 85.0 | 48.1 | 83.8–89.0 / 47.1–59.0 | -216 |
| Stringable prefix | 184.6 | 147.4 | 182.0–189.2 / 144.5–176.9 | -216 |
| Fluent suffix | 113.5 | 80.1 | 111.7–115.5 / 78.4–92.7 | -216 |
| Regex miss | 127.7 | 60.9 | 122.6–142.1 / 60.1–63.3 | -216 |
| Regex iterator | 252.6 | 260.9 | 247.1–304.8 / 230.8–290.2 | 0 |
| `request-plain` | 60,073.8 | 58,433.7 | 59,416.8–67,230.3 / 58,292.8–58,961.9 | 0 |
| `request-chirps-page` | 714,532.9 | 703,584.4 | 706,138.8–798,093.6 / 692,433.7–715,783.8 | 0 |

The four single-value searches took 34–48% less time and saved 216 peak bytes each. Parsing a class callback, which checks for an anonymous class and a method separator, took 27% less time. The plain HTTP request appeared faster in the first comparison. Swapping the trees gave 59.22 → 59.46 µs, with both HTTP medians within 0.5% of baseline.
