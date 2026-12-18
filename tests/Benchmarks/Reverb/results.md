# Reverb broadcast measurements

Compared `2168ad1bd` with the local delivery and channel lookup changes on PHP 8.5.13 and Swoole 6.3.1. CLI OPcache was on, file update protection was zero and JIT was off. Each time is the median of five alternating fresh processes per side on CPU 2. Parentheses give the range of process medians. See [the benchmark instructions](README.md) for the scenarios and commands.

## Live WebSocket delivery

Sending one event to 100 loopback clients took **713 µs (699–816) before and 463 µs (458–484) after**. A single BASE worker broadcast 16 frames per client in each of 15 rounds. The first two rounds warmed up the worker. The sender timed the broadcast calls, then the clients drained and verified every frame outside the timed region. This measures server send time. Network latency to remote clients will vary.

## Framework cost with a counting server

The server accepts every push. The Redis cases start with an incoming JSON message and exclude network waits. Peak heap is the additional memory used during the sample in bytes.

| Scenario | Before µs | After µs | Peak heap before → after |
| --- | ---: | ---: | ---: |
| all-1 | 1.340 (1.326–1.378) | 0.756 (0.743–0.764) | 528 → 352 |
| except-1 | 0.785 (0.772–0.790) | 0.502 (0.497–0.506) | 352 → 352 |
| all-100 | 60.5 (58.7–62.6) | 29.8 (29.6–31.5) | 544 → 368 |
| except-100 | 72.0 (70.6–72.1) | 35.5 (35.0–37.3) | 544 → 368 |
| all-1000 | 603 (576–617) | 293 (289–308) | 544 → 368 |
| except-1000 | 719 (694–750) | 349 (346–372) | 544 → 368 |
| single | 2.27 (2.27–2.36) | 1.63 (1.58–1.65) | 1136 → 1040 |
| multi | 201 (196–209) | 99.5 (99.1–104) | 920 → 824 |
| remote | 349 (346–349) | 2.88 (2.85–2.93) | 2336 → 2240 |
| last | 388 (383–394) | 2.59 (2.55–2.77) | 2176 → 2256 |
| pruned | 539 (537–551) | 0.582 (0.580–0.594) | 0 → 816 |

### With a MessageSent listener

| Scenario | Before µs | After µs | Peak heap before → after |
| --- | ---: | ---: | ---: |
| all-1 | 2.65 (2.63–2.69) | 1.71 (1.69–1.83) | 1040 → 608 |
| all-100 | 175 (174–175) | 105 (103–105) | 1056 → 624 |
| all-1000 | 1733 (1726–1784) | 1021 (1010–1041) | 1056 → 624 |
| except-1000 | 1882 (1859–2015) | 1116 (1110–1183) | 1056 → 624 |
| multi | 328 (320–336) | 200 (194–213) | 1432 → 1080 |

### Pruning tradeoff

With a prune listener, the worker now looks up each subscription on the stale socket. This avoids scanning unrelated channels. If the socket belongs to every channel and none has user data, building the list of names and looking up each channel costs extra. A separate check with 1,000 such subscriptions measured 227 → 375 µs for that lookup and 0 → 41,456 bytes of additional peak heap. Looking up the names directly in the array returned by `all()` would assume every custom manager keys it by name.

In seven alternating runs with Swoole tables, the full cycle of subscribing, pruning and unsubscribing took 13.55 ms (13.03–13.85) before and 13.67 ms (13.35–13.94) after. The ranges overlap. With 20 subscriptions the same cycle took 303 → 304 µs, also within the spread.
