# Date measurements

Requiring the unreleased Carbon (`nesbot/carbon` master at `0f4856c`, after 3.15.2) makes the formatting Hypervel does not override much faster, and lets Hypervel drop its own `toISOString()` override at a cost of about 40 ns per call. The `rawCreateFromFormat()` override stays: stored timestamps still parse 13% faster through it.

## Method

Measured December 10, 2026, on an idle Linux x86-64 machine with six logical processors reporting Intel Core i7-7700 at 3.60 GHz. PHP 8.4.28, CLI OPcache enabled, JIT disabled. Processes were not CPU-pinned.

- Before: components `d54debb08` with Carbon 3.15.2 and both overrides in `DateHelpers`.
- After: the same code with Carbon master `0f4856c`, the `toISOString()` override removed and the `rawCreateFromFormat()` override kept.
- Both worktrees had independent installs with otherwise equal dependency versions.

Each figure is the median of seven processes per revision, alternating which revision ran first. Each process took seven 200 ms samples per scenario and reported their median. Ranges are the lowest and highest process medians.

## Results

Nanoseconds per call.

| Scenario | Before | After | Change | Range before / after |
| --- | ---: | ---: | ---: | --- |
| `json-utc` | 662.7 | 707.6 | +6.8% | 653.9–669.5 / 692.8–725.1 |
| `json-offset` | 1,851.7 | 1,905.3 | +2.9% | 1,803.3–1,881.9 / 1,866.5–1,950.3 |
| `json-mutable-utc` | 662.0 | 700.1 | +5.8% | 653.4–677.4 / 694.9–709.4 |
| `json-keep-offset` | 14,955.7 | 975.9 | −93.5% | 14,867.9–15,272.6 / 967.8–990.9 |
| `iso-format` | 43,136.8 | 32,425.0 | −24.8% | 42,044.5–43,660.4 / 32,081.9–32,669.8 |
| `to-string` | 20,458.0 | 457.5 | −97.8% | 19,756.9–20,846.1 / 451.6–461.2 |
| `parse-sql` | 1,397.3 | 1,396.1 | −0.1% | 1,358.5–1,414.4 / 1,353.4–1,412.5 |
| `parse-sql-microseconds` | 1,460.6 | 1,472.9 | +0.8% | 1,438.0–1,486.6 / 1,434.3–1,511.5 |
| `parse-sql-mutable` | 1,349.6 | 1,352.7 | +0.2% | 1,328.4–1,377.7 / 1,342.9–1,372.3 |
| `parse-sql-timezone` | 2,409.0 | 2,241.5 | −7.0% | 2,359.5–2,463.4 / 2,220.7–2,318.1 |
| `parse-date` | 1,605.0 | 1,482.1 | −7.7% | 1,566.1–1,660.4 / 1,469.2–1,498.9 |

## The two overrides on Carbon master

Each override was removed on its own with Carbon master installed. Five processes per state, same settings.

| Scenario | With override | Without | Without, relative |
| --- | ---: | ---: | ---: |
| `json-utc` | 660.7 | 698.6 | +5.7% |
| `json-offset` | 1,827.2 | 1,861.6 | +1.9% |
| `json-mutable-utc` | 662.9 | 697.9 | +5.3% |
| `parse-sql` | 1,379.1 | 1,572.6 | +14.0% |
| `parse-sql-microseconds` | 1,460.5 | 1,651.2 | +13.1% |
| `parse-sql-mutable` | 1,348.8 | 1,523.8 | +13.0% |

Carbon's `toISOString()` now formats the date the same way the override did. The remaining difference is its per-class check that no formatting method is overridden. That is not worth a second copy of Carbon's year-range and subclass rules, so the override was removed.

Carbon's `createFromFormat()` no longer runs two regular expressions for these formats, but handing a stored timestamp straight to PHP's parser is still about 190 ns faster, and every date attribute read parses one. That override was kept.
