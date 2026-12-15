# String search results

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
