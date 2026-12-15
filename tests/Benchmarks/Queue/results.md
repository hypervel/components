# Queue measurements

## Retry delays

Scalar delays and dates go directly into the payload as strings. Schedules convert dates to seconds in one loop before joining the values. Jobs without a backoff keep the same path.

Compared with `4c2218f2b` plus the unrelated resource and validation changes on both sides. PHP 8.5.13 with CLI OPcache on and JIT off. Medians over seven alternating pairs of fresh processes with three 40 ms samples each.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `backoff-none` | 389.6 | 395.9 | 387.1–396.7 / 387.9–398.7 | 0 |
| `payload-none` | 8,369.4 | 8,417.7 | 8,156.4–8,642.8 / 8,320.5–8,927.9 | 0 |
| `backoff-scalar` | 1,194.7 | 289.3 | 1,186.2–1,216.2 / 283.0–298.2 | -1168 |
| `payload-scalar` | 10,362.0 | 8,527.6 | 10,170.1–10,879.2 / 8,242.9–9,043.6 | 0 |
| `backoff-date` | 1,934.9 | 823.4 | 1,890.9–1,978.9 / 807.9–859.8 | -1168 |
| `payload-date` | 13,203.2 | 10,548.0 | 12,992.9–13,424.7 / 10,278.9–11,228.1 | 0 |
| `backoff-schedule` | 1,260.3 | 414.3 | 1,226.8–1,289.0 / 406.0–439.5 | -728 |
| `payload-schedule` | 10,621.6 | 8,823.6 | 10,267.8–11,664.4 / 8,732.3–9,939.5 | 0 |
| `backoff-mixed` | 2,022.9 | 964.9 | 1,989.8–2,054.1 / 954.8–984.8 | -720 |
| `payload-mixed` | 13,633.8 | 11,145.6 | 13,316.2–14,326.8 / 10,923.3–11,262.6 | 0 |
| `backoff-collection` | 1,222.7 | 433.6 | 1,201.6–1,396.9 / 429.0–437.6 | -728 |
| `payload-collection` | 10,891.8 | 9,258.9 | 10,823.8–11,371.9 / 9,122.3–9,432.2 | 0 |

Formatting a three-delay schedule took 67% less time and saved 728 peak bytes. Building the whole payload took 17% less time. The results for jobs without a delay overlapped.
