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
