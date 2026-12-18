# Route dispatch results

Compared with `02bc63ce9` on PHP 8.5.13 with CLI OPcache on, file update protection at zero and JIT off. The same script ran in two independently installed worktrees pinned to one CPU. Each column shows the median of seven fresh processes, alternating the order. Each process took five 65 ms samples.

## Action parameters and route context

The standard dispatchers prepare the positions that need work when they first reflect an action. Subclasses still see its whole signature. Each route reuses its context keys and keeps the values in the current coroutine.

Times are nanoseconds per dispatch. Heap columns show the additional peak bytes for one operation after warmup. The cold case includes clearing the controller parameter cache before dispatching the mixed action.

| Scenario | Before | After | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| controller-index | 673 | 627 | 96 | 96 |
| closure-index | 515 | 484 | 80 | 0 |
| controller-show | 1,636 | 862 | 976 | 600 |
| closure-show | 1,352 | 616 | 776 | 216 |
| controller-request | 3,692 | 2,596 | 912 | 600 |
| closure-request | 3,314 | 2,188 | 816 | 464 |
| controller-mixed | 3,338 | 2,014 | 1,832 | 1,456 |
| closure-mixed | 2,912 | 1,692 | 1,408 | 1,360 |
| controller-cold | 4,122 | 3,605 | 704 | 328 |
| controller-attribute | 3,227 | 2,537 | 1,832 | 1,456 |
| closure-attribute | 2,792 | 2,227 | 1,360 | 1,360 |
| controller-bound | 2,030 | 948 | 1,504 | 600 |
| closure-bound | 1,759 | 699 | 1,408 | 216 |
| bind-and-dispatch | 3,969 | 2,280 | 1,504 | 808 |

The ranges of process medians separated in all 14 cases. For example, the mixed controller action took 3,263–3,418 ns before and 1,970–2,113 ns after.

Separate checks of the mixed action through a dispatcher subclass and a direct array callable took 3,297 → 2,789 ns and 3,505 → 3,048 ns respectively. Creating a fresh scalar closure on each call took 2,062 → 1,578 ns. Setting and then removing one parameter took 1,135 → 640 ns.

The plan retains some extra metadata. Across 500 first-class callables the extra heap was 80 bytes per scalar action and 296 bytes per action with seven parameters including defaults. Once the callables were released and cycles collected, no controller remained alive through those entries.

## Whole requests

The [HTTP harness](../Http/README.md) includes routing, middleware and response handling. Times are microseconds per request, with the range of process medians in parentheses. All three ranges overlap.

| Scenario | Before | After |
| --- | ---: | ---: |
| Plain | 62.83 (61.41–66.60) | 62.02 (61.14–62.69) |
| One chirp | 380.97 (374.37–389.63) | 374.01 (364.44–378.42) |
| Chirps page | 740.17 (735.06–766.14) | 729.41 (715.73–742.39) |
