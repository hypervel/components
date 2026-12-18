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

## Role checks and assignment reads

Compared with `3124863b7` using the same PHP settings as above. The main comparison used seven alternating pairs of fresh processes and reports the medians. The temporary probes ran three 15 ms samples per operation, or 18 ms for the denial and wildcard cases. They used SQLite and the array cache store.

A single role check now stops at the first matching name or key. Arrays and pipe-separated names still call the public `hasRole()` method for each candidate. Strict missing-attribute mode keeps the behavior of a collection lookup on roles loaded with only some columns.

| Warm check | Roles | Before (µs) | After (µs) | Peak heap before / after (bytes) |
| --- | ---: | ---: | ---: | ---: |
| First name, explicit guard | 4 | 19.30 | 9.44 | 1,984 / 1,624 |
| Last name, explicit guard | 4 | 19.64 | 11.65 | 2,016 / 1,656 |
| Missing name, explicit guard, strict mode | 4 | 21.87 | 16.17 | 1,984 / 1,624 |
| First role by ID, explicit guard | 4 | 14.56 | 9.59 | 1,984 / 1,624 |
| Missing name followed by a match | 4 | 47.49 | 28.61 | 2,296 / 1,936 |
| First name, explicit guard | 36 | 60.94 | 13.73 | 7,224 / 7,224 |
| Missing name, explicit guard | 36 | 63.58 | 33.58 | 7,224 / 7,224 |
| Direct grant | 4 | 41.54 | 30.29 | 2,800 / 2,368 |
| Grant via role | 4 | 61.26 | 50.93 | 2,800 / 2,368 |
| Role denial overriding a direct grant | 4 | 53.03 | 50.51 | 2,800 / 2,368 |
| Wildcard match | 4 | 15.92 | 15.08 | 1,104 / 848 |

The last two timing ranges overlapped. Checking an ordinary permission name for a UUID or ULID now takes 93 → 39 ns. Looking up a named memoized cache store and reading its name took 343 → 206 ns on a hit and 1,530 → 1,278 ns including clearing the memo. Peak heap fell from 832 to 56 bytes and from 1,928 to 1,152 bytes respectively.

For 500 users with three assignments each, five checks took 78.82 → 56.29 µs per user. Both versions retained 100,536 bytes above the warm catalog and store. In five pairs, a prototype that also kept each user's hydrated roles took 48.20 µs but retained 357,072 bytes. It took 25.20 µs for a single check per user against 20.43 µs with just the raw assignment map. Replacing that map would repeat queries in transactions and reuse matches after a custom key accessor changed.

### Whole requests

The temporary HTTP routes loaded a user and checked a direct grant, a role on a user with no assignments, or two role names and two permissions (one direct and one inherited). Each request ran in a fresh coroutine with a cold array store. The harness verified the responses before timing three 40 ms samples per process.

| Request | Before (µs) | After (µs) | Ranges before / after (µs) | Peak heap before / after (bytes) |
| --- | ---: | ---: | --- | ---: |
| Direct grant | 2,094 | 1,555 | 2,005–2,257 / 1,544–1,589 | 93,216 / 81,424 |
| User without roles | 1,444 | 573 | 1,406–1,579 / 568–585 | 68,800 / 47,496 |
| Mixed checks | 2,203 | 2,125 | 2,145–2,367 / 2,098–2,333 | 85,824 / 85,824 |
| Plain GET | 57.71 | 57.90 | 57.51–59.04 / 56.66–58.47 | 15,520 / 15,520 |
| Chirps page | 678 | 680 | 670–701 / 665–738 | 172,664 / 172,664 |

Excluding the user lookup, a direct grant with no role denials went from five queries to four. Checking a role on a user without assignments went from four queries to one because the empty result needs no catalog. The mixed request still needs both sets of assignments. Its timing ranges overlapped, as did both controls.

## Catalog models on demand

Compared with `9cc5a23ff` using the same PHP settings. The catalog keeps the cached rows and hydrates a role or permission when a lookup returns it. Its indexes are built from the cached attributes on the first lookup of each side. A model's permissions through roles come from a map of each role's permissions. A full lookup still hydrates everything, in cached order. The package's own `Role` and `Permission` prototypes are kept for the worker. A custom model's prototype is built per catalog, since its constructor can read the request.

Temporary probes used the permission test fixtures, SQLite and the array cache store, with two role links per permission and a user holding two roles and one direct permission. Each run cleared the registrar's in-memory state before the timed call and took the median of 15 calls. Numbers are medians of five alternating pairs of fresh processes, in µs.

| Operation | 50 permissions, 13 roles | 305, 23 roles | 3,005, 53 roles |
| --- | ---: | ---: | ---: |
| First lookup by name | 345 → 76 | 1,386 → 118 | 15,158 → 583 |
| First check, granted through a role | 476 → 226 | 1,553 → 274 | 15,648 → 753 |
| First check, direct grant | 431 → 172 | 1,509 → 220 | 15,688 → 699 |
| First `hasRole()` | 372 → 70 | 1,447 → 73 | 15,386 → 89 |
| Two permission checks and a role check | 530 → 281 | 1,618 → 337 | 15,687 → 820 |
| Every permission | 336 → 269 | 1,445 → 1,348 | 15,684 → 14,791 |
| `getAllPermissions()`, user with two of the roles | 688 → 384 | 2,750 → 760 | 28,972 → 3,080 |
| Heap held after one check (bytes) | 322,240 → 33,376 | 2,007,216 → 63,424 | 19,614,064 → 265,888 |

With one role holding all 305 permissions, `getAllPermissions()` took 3,904 → 3,197 µs. Part of that is the role listing no longer building two collections per permission. A warm check was unchanged: 52.97 → 52.60 µs through a role, 32.32 → 32.63 µs for a direct grant and 9.56 → 9.23 µs for `hasRole()`, with overlapping ranges.

Each permission's roles are cloned from a role that no lookup returns. Building them from the cached attributes per link made a full lookup 5–17% slower. Cloning the looked-up role would carry a caller's unsaved change into permissions hydrated later.

### Cache reads per request

A warm check read the store four times in a row: the catalog, the assignment token, the model's permissions and the model's roles. The shared fill now takes the keys a caller reads next and fetches them in the same read, so the token arrives with the catalog and the model's two entries arrive together. It does this only through a memoized store that does not hold the key yet, and not for the array, Swoole table and file stores, which read each key of a batch on its own.

On the local Redis, with each request in a fresh coroutine and a five-permission catalog, seven alternating pairs: the first check took 919 → 583 µs and three checks 1,005 → 645 µs. A plain read through the repository took 127 µs there. On the array store the first check took 252 → 254 µs with overlapping ranges. Without the store check it took 249 → 269 µs there, because three two-key reads cost 13.7 µs against 5.6 µs for single reads.
