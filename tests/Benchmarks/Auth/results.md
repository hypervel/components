# Authorization measurements

## Gate callbacks and policy methods

The base gate checks signed-in users against the registered callback directly after policy resolution. Guest eligibility comes from the target method or callback. A gate that customizes the guest parameter check evaluates it on each call.

Compared with `0894d691a` on PHP 8.5.13 with CLI OPcache on and JIT off. Medians over seven alternating pairs of fresh processes with three 40 ms samples each. The first twelve rows use the benchmark script. Separate probes covered guest overrides, unusual method names, the event lookup, changing names, middleware and building a query through `withCan()->toSql()`.

| Operation | Before (ns) | After (ns) | Ranges before / after | Peak heap change (bytes) |
| --- | ---: | ---: | --- | ---: |
| `class` | 1,502.2 | 1,034.1 | 1,441.4–1,596.0 / 1,027.8–1,100.5 | -56 |
| `closure` | 816.8 | 708.8 | 797.8–823.3 / 703.9–832.4 | 0 |
| `undefined` | 727.4 | 691.5 | 707.3–782.2 / 675.1–728.5 | 0 |
| `guest-class` | 1,613.5 | 1,672.1 | 1,547.0–1,730.3 / 1,660.1–1,717.8 | 0 |
| `guest-denied` | 1,302.4 | 1,239.7 | 1,278.2–1,380.1 / 1,203.9–1,278.5 | 0 |
| `guest-closure` | 885.3 | 889.7 | 867.6–953.8 / 871.0–949.5 | 0 |
| `policy` | 1,316.4 | 1,295.6 | 1,289.7–1,365.3 / 1,261.9–1,337.5 | 0 |
| `policy-dashed` | 1,392.8 | 1,411.4 | 1,361.2–1,458.1 / 1,389.1–1,457.4 | 0 |
| `guest-policy` | 1,419.1 | 1,453.0 | 1,389.9–1,453.1 / 1,409.3–1,506.1 | 0 |
| `listener` | 1,698.6 | 1,664.1 | 1,677.0–1,783.1 / 1,600.7–1,856.8 | 0 |
| `for-user` | 2,074.0 | 1,663.5 | 2,038.2–2,185.0 / 1,638.1–1,795.3 | -56 |
| `rotating` | 1,201.6 | 2,827.3 | 1,184.2–1,268.7 / 2,761.0–3,104.3 | +20536 |
| Guest, alternate method case | 1,536.0 | 2,245.3 | 1,499.1–1,599.5 / 2,195.0–2,295.4 | +376 |
| Guest, custom parameter check | 1,581.9 | 2,307.3 | 1,568.1–1,627.0 / 2,242.5–2,344.7 | +376 |
| Guest, missing method on magic policy | 1,448.4 | 1,659.0 | 1,431.6–1,547.5 / 1,616.0–1,718.9 | 0 |
| Dispatcher and listener lookup | 119.1 | 118.5 | 118.5–125.0 / 116.5–123.4 | 0 |
| New dashed name | 3,397.1 | 3,341.1 | 3,259.5–3,448.1 / 3,299.0–3,410.3 | +19496 |
| New plain name | 1,732.8 | 1,564.0 | 1,677.1–1,773.0 / 1,542.4–1,601.9 | 0 |
| Authorization middleware | 1,736.2 | 1,349.0 | 1,697.9–1,866.5 / 1,313.1–1,386.0 | 0 |
| Build `withCan` for `edit` | 51,151.5 | 50,150.9 | 49,906.9–58,654.3 / 49,947.3–53,125.8 | 0 |
| Build `withCan` for `edit-post` | 51,187.7 | 52,461.6 | 49,885.5–55,906.3 / 52,129.5–55,335.8 | 0 |
| Build `withCan` for `editPost` | 50,356.0 | 52,475.5 | 49,965.6–53,438.0 / 51,689.3–53,237.1 | 0 |
| Build `withCan` with explicit alias | 50,235.1 | 50,524.0 | 49,981.4–51,290.3 / 49,900.4–53,286.8 | 0 |

Signed-in class checks took 31% less time and authorization middleware took 22% less. Event lookup cost about 119 ns. Resolving the dispatcher on each check keeps event fakes, replacements and listener changes visible.

The gate stores up to 1,024 dashed names and drops the older half when full. Recomputing every dashed name instead took 2.89 µs for a repeated policy check. Cycling through 2,048 names defeats reuse and adds about 1.63 µs per check compared with keeping every name. The peak heap sample for this cycle includes eviction. Fresh dashed names cost about the same on both sides.

A separate retention probe checked a plain name and a dashed name against a magic policy as a guest, then derived a query alias for each new suffix. After 20,480 suffixes, retained heap grew by 18,677,624 bytes before and 124,744 bytes after. The latter stayed flat from 4,096 suffixes onward. The final tables held 1,024 conversions and one declared guest method. No query aliases entered the shared string cache.

Guest checks using an override or a different spelling of the method took about 0.7 µs longer. Reusing a custom answer across gates can change who is allowed. Caching every spelling or failed lookup retains dynamic input. The query cases with generated aliases now compute the alias each time. The repeated dashed and camel-case cases cost about 2 µs more on the reverse-order comparison.
