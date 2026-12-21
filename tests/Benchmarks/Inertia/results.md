# Inertia response measurements

Compared with `c328857b0` on PHP 8.5.13 and Swoole 6.3.1 with CLI OPcache enabled and JIT off. Seven alternating pairs of fresh processes ran three 40 ms samples per case on one CPU. Times are medians in microseconds with the range of process medians. Heap is the peak added by one operation in bytes.

| Scenario | Before (µs) | After (µs) | Heap before | Heap after |
| --- | ---: | ---: | ---: | ---: |
| Visit | 520 (510–561) | 378 (373–396) | 87,216 | 87,216 |
| Reload | 322 (313–356) | 314 (301–338) | 38,608 | 38,608 |
| Props | 177 (174–185) | 61 (60–68) | 45,040 | 44,640 |
| Only | 206 (201–218) | 54 (54–63) | 43,176 | 43,064 |
| Except | 214 (206–227) | 146 (141–159) | 43,552 | 43,552 |
| Late closure | 166 (165–176) | 56 (54–60) | 43,712 | 43,600 |
| Broadcast | 110 (108–117) | 42 (41–44) | 41,992 | 41,880 |

The full visit sends 50 nested rows. The resolver can copy ordinary values as it walks them and skip path construction for unfiltered scalar fields. A partial reload requesting only the count already skipped the notifications callback. Its timing ranges overlap.

Temporary cases put a callback in every row (215 → 103 µs) or nested the array with a final callback under 12 more keys (172 → 57 µs). A separate recursive copy that restarted on the first object took 283 µs in the nested case because each ancestor scanned the same rows again. Resolver subclass ranges overlapped on both pages (155 → 157 µs) and broadcasts (108 → 107 µs).

The default URL took 4.28 → 2.22 µs with the same host validation and trailing slash handling. Custom URL resolvers still use container injection.
