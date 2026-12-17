# AOP benchmarks against 0.4

A call with three arguments took **30.3% less time** in a strictly typed target and **20.4% less** in a weakly typed target. The largest reduction came from calling `func_get_args()` with eight positional variadic arguments. In the strict target, time fell by **46.1%** and additional peak heap fell by **48.6%**.

The baseline is `0.4` (`6ff378878`) with the [benchmark harness](README.md) added in `de72ad498`. The optimized version is `0cfe1e667`. Both versions ran the same fixtures with the same dependencies.

## Intercepted calls

Times are median nanoseconds per call after warmup. Each reduction is relative to the corresponding `0.4` column, calculated before rounding. Strict and weak refer to the file that declares the intercepted method. All scenarios use one pass-through aspect except `three-aspects`, which uses three.

| Scenario | Strict 0.4 | Strict optimized | Time saved | Weak 0.4 | Weak optimized | Time saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `no-arguments` | 674.5 | 634.6 | 5.9% | 681.7 | 631.0 | 7.4% |
| `three-arguments` | 1,116.0 | 777.7 | 30.3% | 1,116.7 | 889.2 | 20.4% |
| `object-and-array` | 1,019.2 | 756.6 | 25.8% | 1,015.6 | 749.9 | 26.2% |
| `variadic` | 1,196.2 | 811.6 | 32.2% | 1,198.9 | 949.0 | 20.8% |
| `variadic-references` | 1,026.4 | 831.4 | 19.0% | 1,040.4 | 912.8 | 12.3% |
| `variadic-arguments` | 1,968.4 | 1,060.5 | 46.1% | 1,969.5 | 1,232.5 | 37.4% |
| `by-reference` | 1,067.8 | 809.7 | 24.2% | 1,058.1 | 921.0 | 13.0% |
| `static` | 1,005.0 | 737.4 | 26.6% | 994.9 | 852.5 | 14.3% |
| `argument-count` | 1,048.4 | 783.2 | 25.3% | 1,041.3 | 907.5 | 12.9% |
| `argument-value` | 1,388.1 | 925.4 | 33.3% | 1,380.5 | 1,050.0 | 23.9% |
| `void` | 891.2 | 717.1 | 19.5% | 890.7 | 835.5 | 6.2% |
| `three-aspects` | 1,284.6 | 1,141.3 | 11.2% | 1,275.2 | 1,227.3 | 3.8% |

Generated proxies read arguments by name from the join point. In weakly typed files, a separate strict caller checks parameters that could otherwise coerce scalar values supplied by an aspect. The `object-and-array` target can call the original body directly in both modes.

All 24 intercepted cases had lower medians. The ranges of the five process medians overlapped only for strict `no-arguments`. A separate five-round check with 80 ms samples measured 670.3 ns on 0.4 and 636.6 ns on the optimized version, a 5.0% reduction. Medians for the native controls without aspects varied by −1.8% to +2.7% across versions.

## Additional peak heap

Values are bytes added at the peak of one warmed call. Both typing modes had the same baseline. These figures describe temporary heap usage during a call and do not measure retained worker memory.

| Scenario | 0.4 | Strict optimized | Bytes saved (%) | Weak optimized | Bytes saved (%) |
| --- | ---: | ---: | ---: | ---: | ---: |
| `no-arguments` | 560 | 560 | 0.0% | 560 | 0.0% |
| `three-arguments` | 2,376 | 1,312 | 44.8% | 1,928 | 18.9% |
| `object-and-array` | 2,344 | 1,312 | 44.0% | 1,312 | 44.0% |
| `variadic` | 3,272 | 1,744 | 46.7% | 2,768 | 15.4% |
| `variadic-references` | 2,992 | 1,840 | 38.5% | 2,240 | 25.1% |
| `variadic-arguments` | 4,544 | 2,336 | 48.6% | 3,360 | 26.1% |
| `by-reference` | 2,560 | 1,592 | 37.8% | 2,208 | 13.8% |
| `static` | 2,344 | 1,312 | 44.0% | 1,928 | 17.7% |
| `argument-count` | 2,720 | 1,688 | 37.9% | 2,304 | 15.3% |
| `argument-value` | 3,184 | 1,904 | 40.2% | 2,520 | 20.9% |
| `void` | 2,312 | 1,312 | 43.3% | 1,928 | 16.6% |
| `three-aspects` | 2,312 | 1,312 | 43.3% | 1,928 | 16.6% |

## Proxy generation

Generating the proxy for `Hypervel\Support\Collection` intercepted 114 methods in each run. Both cases used one exact rule for the class. The second added 40 wildcard rules that matched other classes.

| Rules | 0.4 (ms) | Optimized (ms) | Time saved |
| ---: | ---: | ---: | ---: |
| 1 | 25.45 | 23.30 | 8.4% |
| 41 | 25.83 | 23.36 | 9.6% |

Each process ran `Ast::proxy()` three times to warm up and then timed 15 generations from the same source in memory. The table reports the median of five process medians per revision. Each generation includes parsing, rewriting and printing the PHP source. File I/O and application startup are outside the timed region.

## Measurement method

Measured on December 17, 2026 on macOS arm64 with PHP 8.4.27, Swoole 6.3.0, CLI OPcache enabled and JIT disabled. The harness verified that OPcache cached the generated proxy. Both versions passed checks for return values and reference writes before timing.

Run the following command from the components root in each revision. For the weak run, change only `declare(strict_types=1)` to `declare(strict_types=0)` in `tests/Benchmarks/Aop/Fixtures/Target.php` in both benchmark copies.

```shell
php -d opcache.enable_cli=1 -d opcache.jit=disable -d opcache.file_update_protection=0 \
    tests/Benchmarks/Aop/benchmark.php --samples=7 --sample-ms=40 --json
```

Each of five rounds used one fresh process per revision, alternating which ran first. Each process reported the median of seven samples per scenario. The tables use the median of those five process medians. These measurements cover intercepted calls and proxy generation. Application throughput depends on how often the application uses those paths.
