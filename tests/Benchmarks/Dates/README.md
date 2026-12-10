# Date benchmarks

This developer-only harness times the Carbon calls Hypervel makes most: JSON serialization, ISO formatting and parsing stored timestamps. It shows whether a Carbon release changes those paths, and whether Hypervel's own date overrides in `Hypervel\Support\Traits\DateHelpers` still save time. It is not an application command or part of the PHPUnit suite.

See [recorded measurements](results.md).

Run from the components root on an idle machine:

```shell
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Dates/benchmark.php
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Dates/benchmark.php --scenarios=parse-sql,json-utc --json
```

Each scenario is a tight loop over one call. `--scenarios` accepts comma-separated names. `--samples` sets the number of timed samples (default 7) and `--sample-ms` their length (default 200); `--operations` fixes the loop count instead. The table shows nanoseconds per call (median, minimum and maximum of the samples) and the peak heap one call adds. `--json` prints the same figures as JSON.

## Coverage

| Scenarios | Purpose |
|---|---|
| `json-utc`, `json-offset`, `json-mutable-utc` | `toJSON()`, as model serialization calls it, for a UTC date, a date that has to be converted to UTC, and the mutable class |
| `json-keep-offset`, `iso-format`, `to-string` | Carbon formatting Hypervel does not override |
| `parse-sql`, `parse-sql-microseconds`, `parse-sql-mutable` | `createFromFormat()` for stored timestamps, which `rawCreateFromFormat()` in `DateHelpers` hands to PHP's parser |
| `parse-sql-timezone`, `parse-date` | `createFromFormat()` calls that stay on Carbon's own parser |

## Comparing revisions

Run the same script in independently installed baseline and modified worktrees with the same PHP build and settings. Start a new process for each run, alternate which worktree goes first, and compare the medians of at least five runs each. To decide whether an override still pays for itself, remove it in the modified worktree and compare its scenarios.
