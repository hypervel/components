# Pipeline measurements

Compared with `912ee05af` on PHP 8.5.13 and Swoole 6.3.1. CLI OPcache was enabled, file update protection was zero and JIT was off. Both worktrees used the same scripts and dependencies. Each fresh process ran five 65 ms samples per case, pinned to the same core. The tables show medians and ranges across alternating pairs of processes.

## Middleware calls

Seven pairs, in nanoseconds per invocation. Each stack has five pipes unless stated otherwise. The last column shows the change in peak heap for one invocation.

| Reusable pipeline | Before | After | Before / after ranges | Bytes |
| --- | ---: | ---: | --- | ---: |
| Empty | 72 | 39 | 72–73 / 39–42 | 0 |
| One class | 434 | 271 | 428–447 / 266–284 | −216 |
| Class names | 1,852 | 1,191 | 1,835–1,897 / 1,168–1,224 | −1,080 |
| Route descriptors | 1,298 | 1,194 | 1,293–1,324 / 1,168–1,233 | 0 |
| Class names with arguments | 3,224 | 2,820 | 3,198–3,380 / 2,750–2,891 | 0 |
| Route descriptors with arguments | 1,806 | 1,327 | 1,796–1,866 / 1,296–1,336 | −1,080 |
| Objects | 1,205 | 848 | 1,177–1,246 / 838–862 | −1,080 |
| Invokable objects | 574 | 351 | 569–691 / 350–357 | 0 |
| Closures | 539 | 325 | 529–544 / 324–328 | 0 |
| Mixed | 1,635 | 1,271 | 1,612–1,676 / 1,266–1,368 | −432 |

| Build and run with `then()` | Before | After | Before / after ranges | Bytes |
| --- | ---: | ---: | --- | ---: |
| Empty | 531 | 388 | 520–537 / 382–401 | −304 |
| One class | 1,159 | 1,017 | 1,131–1,187 / 1,006–1,030 | −488 |
| Class names | 3,412 | 3,247 | 3,364–3,434 / 3,182–3,315 | −1,864 |
| Route descriptors | 3,031 | 2,948 | 2,993–3,103 / 2,858–3,130 | −784 |
| Class names with arguments | 4,942 | 4,695 | 4,869–4,998 / 4,657–4,873 | −1,512 |
| Route descriptors with arguments | 3,642 | 3,085 | 3,566–3,707 / 3,000–3,141 | −1,864 |
| Objects | 2,619 | 2,559 | 2,588–2,901 / 2,551–2,642 | −1,864 |
| Invokable objects | 1,922 | 1,749 | 1,887–1,933 / 1,731–1,765 | −1,304 |
| Closures | 1,891 | 1,698 | 1,852–1,939 / 1,673–1,716 | −1,304 |
| Mixed | 3,182 | 3,037 | 3,145–3,355 / 2,991–3,518 | −1,832 |

With the worktrees swapped, building and running five class pipes took 3,347 → 3,239 ns. The ranges for one-shot descriptors and supplied objects overlapped in both orders. A separate heap check held 1,000 compiled pipelines with the same five descriptors and destination. The added heap per pipeline fell from 6,917 to 5,405 bytes.

Preparing plain service names avoids repeated callable checks. A separate closure for known classes saved about 30 ns across five calls in prototypes but duplicated the method dispatch and exception handling. Skipping argument unpacking for an empty list made no clear difference. Resolving five shared classes and checking their methods took about 290 ns in total, before accounting for any work to keep cached instances current.

Parsing every string at build time ran custom parsers and autoloaders even after a short circuit and could bypass exception handling and cleanup. Route descriptors still save repeated parsing for middleware with arguments.

## HTTP requests

Five pairs per order with the [in-process HTTP benchmark](../Http/README.md). Times are in microseconds. Both orders show the original code first.

| Request | Before | After | Before / after ranges | Swapped before → after |
| --- | ---: | ---: | --- | ---: |
| Plain | 64.38 | 62.51 | 63.88–64.81 / 61.59–63.09 | 64.57 → 62.02 |
| Browser | 70.88 | 68.66 | 69.21–74.19 / 67.11–70.04 | 70.85 → 68.28 |
| JSON POST | 76.02 | 73.39 | 74.77–79.80 / 71.96–76.85 | 75.52 → 72.91 |
| CORS | 67.23 | 66.35 | 66.81–68.94 / 65.70–67.07 | 67.06 → 64.82 |
| Chirps page | 733.31 | 742.71 | 723.35–760.68 / 741.64–745.38 | 732.70 → 728.02 |
| Single chirp | 380.33 | 372.33 | 373.97–390.62 / 369.02–382.04 | 379.28 → 377.31 |

The plain request improved in both orders with separate ranges. The chirps page ranges overlapped and the direction changed when the worktrees were swapped.
