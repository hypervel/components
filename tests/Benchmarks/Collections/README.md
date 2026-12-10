# Collection benchmarks

This developer-only harness times collection methods whose cost depends on how many items they are given. It is not an application command or part of the PHPUnit suite.

See [recorded measurements](results.md).

Run from the components root on an idle machine:

```shell
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Collections/benchmark.php
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Collections/benchmark.php --scenarios=unique-key-100,lazy-unique-key-1000 --json
```

Each scenario is a tight loop over one call. `--scenarios` accepts comma-separated names. `--samples` sets the number of timed samples (default 7) and `--sample-ms` their length (default 200); `--operations` fixes the loop count instead. The table shows nanoseconds per call (median, minimum and maximum of the samples) and the peak heap one call adds. `--json` prints the same figures as JSON.

## Coverage

Every scenario name ends in its item count. The ids repeat after half the items, so about half of the items are duplicates.

| Scenarios | Purpose |
|---|---|
| `unique-strict-15` to `unique-strict-10000` | `uniqueStrict()` on integers |
| `unique-strict-key-uuid-15` to `unique-strict-key-uuid-10000` | `uniqueStrict('id')` on rows with UUID-style ids |
| `unique-key-15` to `unique-key-10000` | `unique('id')` on rows with integer ids |
| `unique-key-string-15` to `unique-key-string-10000` | The same with ids that are not numbers, such as email addresses |
| `unique-key-integer-string-15` to `unique-key-integer-string-10000` | The same with integers held as strings |
| `unique-key-decimal-15` to `unique-key-decimal-1000` | The same with decimal strings such as `'7.50'`, which PHP compares as numbers and `unique()` therefore still checks against every id it has kept |
| `lazy-*-15`, `lazy-*-1000` | Each of the above on a lazy collection, read to the end |

## Comparing revisions

Run the same script in independently installed baseline and modified worktrees with the same PHP build and settings. Start a new process for each run, alternate which worktree goes first, and compare the medians of at least five runs each.
