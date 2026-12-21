# Logging measurements

Compared `b8480f4a7` with the log context and stream changes on PHP 8.5.13, CLI OPcache on, JIT off, pinned to CPU 2. The [benchmark](README.md) ran in seven fresh processes per tree, alternating order. Times are the median and range of the process medians in microseconds. Heap is the additional peak in bytes for one operation.

| Operation | Before (µs) | After (µs) | Heap before → after (B) |
| --- | ---: | ---: | ---: |
| Default channel | 0.638 (0.623–0.680) | 0.517 (0.508–0.544) | 296 → 296 |
| Named channel | 0.242 (0.234–0.260) | 0.128 (0.127–0.130) | 0 → 0 |
| Filtered message | 2.17 (2.10–2.46) | 2.05 (1.98–2.12) | 816 → 816 |
| Wrapper with a null logger | 0.535 (0.533–0.551) | 0.466 (0.462–0.481) | 400 → 40 |
| UID lookup | 0.205 (0.199–0.213) | 0.168 (0.166–0.172) | 400 → 0 |
| Formatter | 2.87 (2.74–3.04) | 2.80 (2.78–2.83) | 1,768 → 1,768 |
| File handler | 19.09 (18.60–21.58) | 21.52 (21.10–22.46) | 1,928 → 1,928 |
| Resolved logger writing to file | 32.72 (31.77–35.25) | 36.29 (34.53–39.08) | 2,872 → 2,496 |
| Facade writing to file | 37.13 (36.29–42.64) | 40.47 (39.05–42.03) | 3,088 → 2,712 |
| HTTP request with one log message | 121.16 (119.19–133.87) | 126.19 (124.12–133.11) | 23,424 → 23,576 |
| 16 coroutines writing 20 messages each | 8,310 (7,925–8,557) | 9,276 (8,971–9,771) | 221,640 → 224,072 |

The default and named channel lookups skip a check for a test environment when a driver is known. The wrapper and UID processor reuse coroutine state without allocating a callback on each access.

## Retained memory

In a separate check, one coroutine created and discarded 5,000 objects of each kind after warming the same operation. The measurements below show heap growth after cycle collection. Each case previously left 5,000 new context entries. With weak keys each case left zero new entries, and a weak reference confirmed that the context payload was released.

| Objects discarded | Before (B) | After (B) |
| --- | ---: | ---: |
| On-demand channels | 1,304,704 | 0 |
| On-demand stacks | 1,313,248 | 0 |
| Logger wrappers | 680,000 | 0 |
| Buffering handlers | 1,466,368 | 0 |
| UID processors | 472,016 | 0 |

## File rotation

Checking the current file on every write costs about 3 µs per message in the concurrent case. The HTTP ranges overlap. With the context changes alone, the concurrent case took 8.13 → 8.04 ms and the HTTP request took 123.53 → 122.18 µs, both within the spread.

PHP can keep returning a cached inode after an external rename. With 16 concurrent writers the old code followed the first rotation, then sent all 480 messages after the second rotation to the archived file. The active file received no messages for the remaining six rounds. With fresh checks, the new file received 480 distinct messages in each of eight rounds. A periodic check would still misdirect records between checks. Reopening the file for every append took about 129 ms for 3,200 writes in a separate experiment, compared with about 73 ms reusing the open stream and checking its path.

## Level check

Compared with `687478855` using the same settings, seven alternating pairs. Before each call the wrapper asks whether any handler accepts the level. Monolog's `isHandling()` converts the level name and creates a date and a record on every call (1,042 ns in a tight loop). For a stock `Monolog\Logger` the wrapper now keeps one partial record per level and asks the handlers itself (91 ns). A Monolog subclass or another logger keeps the old call.

| Operation | Before (µs) | After (µs) |
| --- | ---: | ---: |
| Filtered message | 2.03 (2.00–2.07) | 0.751 (0.724–0.788) |
| Resolved logger writing to file | 35.85 (35.11–36.77) | 32.86 (32.20–33.82) |
| Facade writing to file | 40.80 (38.81–41.91) | 37.44 (37.17–37.68) |
| 16 coroutines writing 20 messages each | 9,483 (9,302–9,690) | 8,380 (8,243–8,771) |
| Wrapper with a null logger | 0.471 (0.458–0.476) | 0.488 (0.478–0.504) |
| Default channel | 0.511 (0.503–0.531) | 0.517 (0.510–0.523) |
| Named channel | 0.129 (0.129–0.130) | 0.132 (0.129–0.136) |
| HTTP request with one log message | 122.10 (117.11–125.62) | 119.18 (116.94–119.90) |

A written message saves about 3 µs although the check itself saves 1: it runs between the stat and the write, which both yield. A wrapper around a logger that is not a stock Monolog pays about 20 ns for the class check.
