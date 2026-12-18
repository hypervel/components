# Reverb broadcasts

Run on an idle machine with the same PHP, Swoole and dependencies in both worktrees. Copy this benchmark to the baseline before comparing. Alternate fresh processes between worktrees.

```sh
taskset -c 2 php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Reverb/benchmark.php --samples=3 --sample-ms=40 --json
REVERB_BENCHMARK_LISTENER=1 taskset -c 2 php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Reverb/benchmark.php --samples=3 --sample-ms=40 --scenarios=all-1,all-100,all-1000,except-1000,multi --json
```

The benchmark counts accepted frames in place of network writes. With the listener enabled, it also checks that every accepted frame produces one `MessageSent` event. Membership setup happens before timing.

- `all` and `except` broadcast to one channel with the given subscriber count. The latter excludes one local socket.
- `single` and `multi` dispatch to one or 100 channels with one subscriber each.
- `remote` and `last` feed a JSON broadcast to the Redis receiver. The excluded socket is absent or subscribed to the last of 5,003 channels.
- `pruned` looks up the existing subscription for a prune notification. The socket belongs to the last channel only.

See [measurements](results.md). For live delivery, use the server fixtures and tests in `tests/Integration/Reverb`.
