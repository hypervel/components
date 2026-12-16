# Permission measurements

## Checking multiple roles

Compared with `732afddc5` on PHP 8.5.13 with CLI OPcache enabled, file update protection set to zero and JIT disabled. Each number is the median of seven alternating runs per revision in fresh processes. The temporary probes used the permission test fixtures, SQLite and the array cache store. Each run took three 18 ms samples of each warmed check and verified the results and zero additional queries.

`hasAllRoles()` removes matched names from a local set and checks role models by key. `hasExactRoles()` also checks that each assignment matches only once. All timings below use inputs for which both versions returned the correct answer. The four-role and 36-role name lists contain every assigned role.

| Check | Roles | Before (µs) | After (µs) | Peak heap before / after (bytes) |
| --- | ---: | ---: | ---: | ---: |
| All names | 4 | 41.77 | 19.25 | 2,992 / 2,648 |
| All names, explicit guard | 4 | 32.32 | 16.19 | 2,272 / 2,648 |
| One role model in an array | 4 | 58.59 | 14.65 | 3,768 / 2,488 |
| A role model and another name | 4 | 60.13 | 35.38 | 3,984 / 2,864 |
| Missing name in an array | 4 | 41.29 | 18.90 | 2,992 / 2,648 |
| Exact names | 4 | 56.64 | 36.15 | 3,400 / 2,960 |
| Exact names, explicit guard | 4 | 48.93 | 32.33 | 2,680 / 2,960 |
| All names | 36 | 185.68 | 97.11 | 10,832 / 10,488 |
| All names, explicit guard | 36 | 135.76 | 89.38 | 8,320 / 10,488 |
| Exact names | 36 | 260.74 | 183.58 | 12,360 / 11,920 |
| Exact names, explicit guard | 36 | 208.47 | 183.06 | 9,848 / 11,920 |

The explicit guard checks use more peak memory as the requested name set grows. The ranges overlapped for the 36-role exact check with an explicit guard (208–241 µs before and 179–209 µs after). The other rows separated.

A temporary route in the HTTP benchmark loaded a user with four roles and checked two subsets, a missing name and the full list. One subset and the full list specified a guard. Each request ran through `Server::onRequest()` in its own coroutine. The harness verified the JSON response before timing three 40 ms samples per process.

| Request | Before (µs) | After (µs) | Ranges before / after (µs) | Peak heap before / after (bytes) |
| --- | ---: | ---: | --- | ---: |
| User and four checks | 1,431 | 1,346 | 1,406–1,577 / 1,322–1,391 | 62,136 / 62,512 |
| Plain GET | 57.96 | 57.97 | 56.68–60.29 / 57.52–63.23 | 15,520 / 15,520 |

## Catalog lookups

Compared with `4a6bf05c1` using the same PHP settings. The catalog indexes each record by position. Looking up several records sorts those positions without repeatedly calling `getKey()`. Guard and name occupy separate keys. A second record with the same guard and name promotes the position to a list, so the usual single match requires no list allocation.

The [lookup fixture](README.md) ran in seven alternating pairs of processes per catalog size. The first lookup after clearing the in-memory catalog includes hydration from the warm cache store. Its timing ranges overlapped at both sizes. Clearing the catalog released all measured catalog memory on both revisions.

| Permissions | Loaded heap before / after (bytes) | Hydration peak before / after (bytes) | Hydration and miss before / after (µs) |
| ---: | ---: | ---: | ---: |
| 305 | 561,920 / 469,960 | 574,232 / 494,472 | 661 / 658 |
| 3,005 | 5,283,712 / 4,421,608 | 5,353,368 / 4,573,096 | 5,685 / 5,667 |

| Warm lookup with 3,005 permissions | Before (µs) | After (µs) |
| --- | ---: | ---: |
| First by name | 3.28 | 1.77 |
| Last by ID | 3.49 | 1.88 |
| Last 20 names in rotation | 3.36 | 1.83 |
| Missing name, including exception | 8.14 | 6.47 |

Temporary probes measured reversed lists of 36 names or IDs and checked that results retained catalog order. The mixed case checked a role, a permission via the gate, a direct permission and a missing permission. It used equal numbers of roles and direct permissions and issued no queries after warmup. Each process took three 18 ms samples. Lookup rows use seven alternating pairs and mixed checks use five.

| Operation | Before (µs) | After (µs) | Peak heap before / after (bytes) |
| --- | ---: | ---: | ---: |
| Permissions by name and guard | 82.03 | 4.38 | 7,008 / 6,912 |
| First match by name and guard | 82.98 | 4.64 | 7,320 / 5,792 |
| Permissions by ID | 80.41 | 4.20 | 7,168 / 7,072 |
| Permissions by ID and guard | 96.74 | 12.53 | 7,384 / 7,072 |
| Roles by ID | 80.02 | 5.04 | 7,168 / 7,072 |
| Mixed checks, four roles | 261.32 | 205.85 | 4,048 / 4,048 |
| Mixed checks, 36 roles | 760.90 | 408.60 | 9,432 / 8,784 |

Hydrating 1,296 role assignments took 1,475 → 1,461 µs with overlapping ranges. Seven pairs of the same HTTP scenarios as above also overlapped. The role request took 1,335 → 1,312 µs (1,317–1,567 / 1,297–1,430 µs) and the plain GET took 58.02 → 58.16 µs. Both request peaks were unchanged.

## Invalidations during cache reads

An observer can change an assignment while a read is in progress. Restoring the whole map after the callback could bring back a revoked permission. Invalidating the same entry could also wait ten seconds for the read's own lock. The coordinator now uses the lock already held by the coroutine. The registrar checks for invalidation before adding the new entry to the current map.

Compared with `593622dbb` in seven alternating pairs of fresh processes using the same PHP settings. A temporary probe cleared the local permission maps before each batch and called `rememberModelDirectPermissions()` once per user. The callback returned the same collection to isolate the cost of filling the map. Times include the clear, divided across users. Peak heap is the extra space above an already populated map during a full clear and refill.

| Users | Before (µs/user) | After (µs/user) | Peak heap before / after (bytes) |
| ---: | ---: | ---: | ---: |
| 1 | 3.61 | 4.20 | 512 / 512 |
| 32 | 3.39 | 3.55 | 1,336 / 920 |
| 250 | 4.19 | 3.55 | 12,344 / 920 |
| 1,000 | 6.99 | 3.57 | 41,016 / 920 |
| 4,000 | 19.51 | 3.69 | 163,896 / 920 |

The checks add work on the first miss. From 250 users up, avoiding a copy of the growing map more than paid for it. The warmed four-role mixed check took 210.86 → 209.93 µs with no SQL. The HTTP request with four checks took 1,299 → 1,331 µs (1,281–1,416 / 1,299–1,499 µs), with a peak of 62,512 → 62,944 bytes. Timing ranges overlapped for both.

The shared coordinator probe used an array store and a constant callback. The cold case includes forgetting the key. The Passport probe called `ClientRepository::find()` after clearing the client's request memo each time. It verified one SQLite query with shared caching disabled or cold and none on a shared hit. The cold case includes clearing the array store.

| Operation | Before (µs) | After (µs) | Peak heap before / after (bytes) |
| --- | ---: | ---: | ---: |
| Model cache hit | 2.67 | 2.64 | 1,336 / 1,336 |
| Model cache fill | 69.62 | 71.17 | 6,424 / 6,728 |
| Passport, shared cache disabled | 117.49 | 117.88 | 5,624 / 5,624 |
| Passport, shared hit | 6.42 | 7.10 | 2,080 / 2,080 |
| Passport, shared cache cold | 236.27 | 245.73 | 7,376 / 7,728 |

These ranges also overlapped. With a constant callback and shared caching disabled, clearing and refilling the Passport request memo took 3.56 → 4.25 µs. The added check prevents a callback from populating a replacement request or restoring a client that changed during the read. A request memo hit skips the check and took 1.85 → 1.92 µs with overlapping ranges.
