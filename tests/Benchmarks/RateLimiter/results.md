# Rate limiter measurements

PHP 8.5.13 and Swoole 6.3.1. CLI OPcache was on, file update protection was zero and JIT was off. Every run was a fresh process pinned to CPU 2, alternating between the code before and after a change.

## Physical keys

`KeyResolver` built each key from hand-encoded, length-prefixed segments: eight method calls for a fixed-window limit. It now serializes one fixed-shape array with PHP's `serialize()`, which is also typed and length-prefixed, and keeps the part every key shares from the constructor. Building a policy also checked a constant multiplier on every construction.

`benchmark.php --stores=swoole --operations=20000 --concurrency=1 --warmup=500`, median of the p50 of five pairs, range in parentheses, µs per operation:

| Row | Before | After |
| --- | ---: | ---: |
| fixed-window allowed | 4.48 (4.29–4.55) | 3.75 (3.67–3.85) |
| fixed-window denied | 3.94 (3.83–3.99) | 3.14 (3.13–3.27) |
| sliding-window allowed | 4.92 (4.78–5.00) | 4.13 (4.05–4.25) |
| leaky-bucket allowed | 5.25 (5.16–5.33) | 4.47 (4.41–4.56) |
| two-key-group allowed | 9.94 (9.86–10.01) | 8.44 (8.07–8.56) |
| two-key-group denied | 8.83 (8.79–8.93) | 7.38 (7.04–7.41) |

Timed alone, `KeyResolver::resolve()` went from 1,265 ns to 574 ns for a fixed-window limit and `Limit::perMinute(60)` from 590 ns to 501 ns.

Hand-encoding the segment labels as string literals was as fast as `serialize()` and was dropped: about twenty length prefixes counted by hand, in the function whose job is an unambiguous encoding.

## Database store

On MySQL, MariaDB and PostgreSQL one `consume()` was five round trips: `BEGIN`, a locking read, a clock query, the `UPDATE` and `COMMIT`. A denied one was four and a key's first hit nine. The store now reads the row and the database clock in one statement without a lock, decides in PHP, and writes only if the row is still as it was read. That is two round trips when allowed, one when denied, two for a first hit, and N + 3 for an allowed group of N keys (2N + 3 before). When another request changes the row first, the write changes nothing and the decision runs again on the locked path from before.

`benchmark.php --stores=database --operations=1000 --concurrency=8 --warmup=50` against MySQL 9 and PostgreSQL 17 in Docker on the same machine. One pair per server. p50 for one client; operations a second for eight clients sharing one key.

| Row | MySQL before | MySQL after | PostgreSQL before | PostgreSQL after |
| --- | ---: | ---: | ---: | ---: |
| fixed-window denied, 1 client | 671 µs | 271 µs | 3,082 µs | 274 µs |
| fixed-window denied, 8 clients | 2,184/s | 12,192/s | 308/s | 11,477/s |
| two-key-group denied, 1 client | 893 µs | 285 µs | 3,355 µs | 310 µs |
| two-key-group denied, 8 clients | 1,439/s | 11,870/s | 264/s | 14,504/s |
| fixed-window allowed, 1 client | 8.95 ms | 8.43 ms | 3.32 ms | 3.10 ms |
| fixed-window allowed, 8 clients | 93/s | 116/s | 276/s | 280/s |

A denied request on PostgreSQL used to cost a disk flush, because the row lock it took is logged. Allowed rows on these servers are bound by the commit's flush, which varies by more than the round trips saved (the MySQL allowed rows of one run ranged from 26 to 113 operations a second before the change).

### The round trips alone

To take the flush out, the scratch PostgreSQL database ran with `synchronous_commit = off`. 3,000 operations a row, two pairs, both shown:

| Row | Before | After |
| --- | ---: | ---: |
| fixed-window allowed, 1 client | 909 µs, 920 µs | 701 µs, 691 µs |
| two-key-group allowed, 1 client | 1,370 µs, 1,396 µs | 1,277 µs, 1,314 µs |
| fixed-window denied, 1 client | 678 µs, 696 µs | 270 µs, 278 µs |
| fixed-window allowed, 8 clients on one key | 1,363/s, 1,373/s | 1,146/s, 1,134/s |
| two-key-group allowed, 8 clients sharing a pair of keys | 841/s, 871/s | 765/s, 737/s |

### Contention on shared keys

The last two rows are the cost. Eight clients in a closed loop on the same key or pair of keys keep the rows locked, so nearly every lock-free attempt loses and pays its read and write before taking the locked path: about a sixth less throughput at that ceiling when commits are cheap. With the flush on, throughput is unchanged (276/s and 280/s) and the median improves (24.9 → 9.8 ms), but the slowest requests wait longer (p99 53 → 237 ms), because a lock-free writer can get in ahead of requests already queued for the lock. Below the ceiling a request that loses pays two extra round trips and one that wins saves three.

### PostgreSQL's write

A plain `UPDATE … WHERE` that loses on PostgreSQL waits for the winner, then locks the new row version before finding that it no longer matches. That lock is logged and flushed: eight clients on one key fell to 154 operations a second. The store selects the row `FOR UPDATE SKIP LOCKED` in a subquery of the update, which neither waits nor logs. MySQL and MariaDB showed no such cost and use the plain form.

### The read

The read joins the table to a one-row derived table so that it returns the clock when the key is not stored. Built with the query builder it cost about 55 µs more per call in place than the same statement sent as a string (denied, one client, MySQL: 312 µs against 255 µs over two pairs); the statement itself is about 20 µs slower than a plain `WHERE` on both servers and saves a separate clock query (136 µs on MySQL) whenever the key is missing.

### Checked and dropped

- One atomic SQL statement per policy would be a single round trip with no second path. It would mean the shared calculator rewritten in three SQL dialects, and calendar windows need the clock in PHP before they can compute a window.
- Returning the clock from the locking read saves one round trip and keeps the flush on a denied PostgreSQL request.
