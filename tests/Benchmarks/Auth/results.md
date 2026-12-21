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

## Sanctum middleware

Compared with `b9b52a28c` on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache on and JIT off. Seven alternating pairs of fresh processes ran three 40 ms samples per case. Session checks used a warm guard and an array session store. Signed-in users had a matching password hash. The 16 Sanctum configurations shared two session guards.

| Operation | Median µs before → after | Ranges before / after (µs) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Session, guest | 1.62 → 1.25 | 1.59–1.73 / 1.23–1.35 | 832 → 592 |
| Session, one user | 6.83 → 5.84 | 6.68–6.98 / 5.74–6.10 | 1,520 → 1,040 |
| Session, two guards | 12.62 → 10.53 | 12.43–13.15 / 10.47–11.35 | 1,520 → 1,040 |
| Session, 16 configurations | 17.59 → 11.57 | 17.13–17.86 / 11.55–11.79 | 2,192 → 1,040 |
| First of five domains | 3.37 → 0.96 | 3.30–3.49 / 0.95–1.01 | 1,864 → 352 |
| Last of five domains | 4.83 → 1.91 | 4.69–5.53 / 1.87–1.97 | 1,872 → 480 |
| No matching domain | 4.79 → 1.93 | 4.68–4.89 / 1.89–2.05 | 1,872 → 480 |
| Wildcard subdomain | 4.41 → 1.79 | 4.34–5.33 / 1.75–1.85 | 1,872 → 480 |
| Current host placeholder | 3.40 → 1.37 | 3.33–3.54 / 1.33–1.40 | 1,688 → 120 |
| Last of 50 domains from a resolver | 24.04 → 4.66 | 23.39–28.10 / 4.59–4.79 | 7,008 → 136 |
| Frontend middleware without Origin or Referer | 1.08 → 0.93 | 1.06–1.11 / 0.92–0.96 | 2,288 → 1,512 |

Sanctum collects distinct guard names by value and reads each stored hash once. It checks literal domains by prefix, validates UTF-8 on a match and keeps wildcard matching in `Str::is()`. When the list includes the current host, it validates that host before accepting any match.

Whole-request ranges overlapped. The in-process HTTP probes ran through the server with SQLite and model caching off. A request with an encrypted session cookie read the user once. A bearer request read the token and user once each and updated the token's last use. The plain control used five pairs.

| Request | Median µs before → after | Ranges before / after (µs) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Session | 437.21 → 428.44 | 429.13–555.10 / 421.29–452.96 | 48,696 → 47,920 |
| Bearer | 441.61 → 437.30 | 427.78–454.38 / 429.19–442.55 | 40,216 → 39,440 |
| Plain | 59.47 → 58.18 | 58.13–64.56 / 57.03–59.44 | 15,520 → 15,520 |

## Session guard and token lookup

Compared with `fed96970e` using the same settings and seven alternating pairs per case. Fresh guest checks included starting a coroutine and setting its request. The custom store supplied its own ID. The isolated token cases used a cache lookup that returned a prepared token or null, keeping ID validation and token verification in the timed call.

| Operation | Median ns before → after | Ranges before / after (ns) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Fresh guest | 6,356.6 → 4,135.1 | 6,245.9–6,471.0 / 4,036.1–4,230.7 | 10,984 → 10,808 |
| Fresh guest, encrypted store | 6,349.2 → 4,179.1 | 6,308.2–6,623.7 / 4,055.3–4,316.0 | 10,984 → 10,808 |
| Fresh guest, custom store | 4,118.2 → 4,280.1 | 3,945.4–4,383.1 / 4,033.7–4,592.4 | 10,808 → 10,808 |
| Repeat guest, no session | 323.6 → 274.3 | 317.4–343.7 / 254.0–295.1 | 0 → 0 |
| Repeat guest, started session | 323.2 → 293.3 | 316.7–344.3 / 284.4–309.5 | 0 → 216 |
| Already signed in | 113.2 → 111.6 | 110.1–116.7 / 108.7–118.2 | 0 → 0 |
| Token-only guard without a request, clear and check | 1,201.0 → 1,119.4 | 1,181.6–1,277.1 / 1,085.9–1,183.6 | 0 → 0 |
| Token-only guard without credentials, clear and check | 4,303.9 → 4,416.3 | 4,212.2–4,688.8 / 4,261.7–4,500.9 | 96 → 96 |
| Numeric ID, token found | 1,749.2 → 1,382.1 | 1,725.7–1,830.4 / 1,357.4–1,514.9 | 848 → 416 |
| Numeric ID, token missing | 987.9 → 712.4 | 966.5–1,009.3 / 689.8–739.5 | 848 → 416 |
| Invalid integer ID | 389.3 → 397.2 | 387.5–419.4 / 391.8–423.6 | 848 → 848 |

The built-in stores read the ID and started flag together. A fresh guest no longer creates session state or generates an ID. An existing session uses a temporary pair so a failed lookup can detect a changed ID even after the session has been saved. Custom stores keep both getter calls.

Valid integer IDs skip constructing a model to check its key type. Other IDs still use the model's declared type. Timings overlapped for the real storage and HTTP cases below.

| Operation | Median µs before → after | Ranges before / after (µs) | Peak heap added (bytes) |
| --- | ---: | --- | ---: |
| Token found, SQLite | 53.00 → 52.60 | 51.57–62.31 / 51.25–55.58 | 5,480 → 5,480 |
| Token found, file cache | 105.45 → 103.12 | 102.09–109.58 / 102.38–106.91 | 37,304 → 37,304 |
| String key, SQLite | 53.63 → 54.76 | 51.86–55.73 / 52.17–57.46 | 5,736 → 5,736 |
| String key, file cache | 105.58 → 108.63 | 102.76–113.80 / 103.21–117.27 | 37,544 → 37,544 |
| Session request | 422.69 → 424.67 | 413.34–439.91 / 419.04–463.52 | 47,920 → 47,920 |
| Bearer request | 438.32 → 429.06 | 431.95–522.36 / 419.72–449.55 | 39,440 → 39,264 |

## Guards and the current request

Compared with `18eca99f6` using the same settings and five alternating pairs per case. A temporary probe timed a warm guard in a booted application with a request in the coroutine context. The repeated cases call `user()` again on a request whose answer is already kept.

| Operation | Median µs before → after | Ranges before / after (µs) |
| --- | ---: | --- |
| JWT guard, repeated `user()` | 3.03 → 1.64 | 2.98–3.10 / 1.63–1.73 |
| Sanctum guard, repeated guest `user()` | 2.07 → 0.85 | 2.06–2.09 / 0.84–0.87 |
| Passport guard, repeated guest `user()` | 3.64 → 2.26 | 3.58–3.78 / 2.22–2.33 |

Previously these guards returned early if the coroutine had no request. Otherwise they resolved `'request'` through the container, which read the same context again. They now read the context once. Middleware, the route dispatchers and the URL generator already read it there, so a container extension that swaps the request was never applied consistently. The session, token and request guards still resolve through the container: outside a request they rely on the binding's fallback request.

## JWT claim validation

Same comparison, with HS256 tokens carrying `iat`, `nbf`, `exp`, `sub` and `jti`, the blacklist on an array cache store and a user provider that returns a prepared user. The refresh case ran with the blacklist off so one token could be refreshed repeatedly.

| Operation | Median µs before → after | Ranges before / after (µs) |
| --- | ---: | --- |
| First `user()` of a request | 99.66 → 53.29 | 97.05–100.04 / 51.69–54.59 |
| `JwtManager::decode()` | 67.78 → 29.73 | 67.15–68.13 / 28.45–30.19 |
| `JwtManager::refresh()` | 112.49 → 63.10 | 109.71–114.55 / 62.50–64.96 |

The expiry, issued-at and not-before validations and the refresh window each built a Carbon date from the claim and shifted it by the leeway before comparing it with the current time. They now add the leeway to the integer and compare `Date::now()` with a native date, which gives the same answer to the microsecond and still follows a test clock or custom date factory. Of the 30 µs left in a decode, 12 µs is parsing and verifying the token and 12 µs the blacklist read, which is one `GET` on Redis.
