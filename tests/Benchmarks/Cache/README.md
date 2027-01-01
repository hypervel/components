# Cache benchmarks

## Batch reads

Run from the components root on an idle machine. See [recorded measurements](results.md).

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Cache/benchmark.php
```

Each case calls `Repository::many()` for 1, 10 or 100 keys. The first untimed call fills the store with 100 strings with five-minute lifetimes. The harness checks the values and order after each sample. It uses coroutine-local and worker-local arrays, a temporary Swoole table and an in-memory SQLite database.

The `swoole` cases use a directly constructed store with `noeviction`. The `swoole-lru` cases use the default LRU policy and finalize the cache class policy with `serializable_classes` set to `false` before reading.

To include Redis, set `CACHE_BENCHMARK_REDIS_SOCKET` to the Unix socket of a disposable local Redis instance. The `redis` cases use the cache's PHP serialization and `native` uses PhpRedis's PHP serializer. Each process uses new key prefixes. Use `--scenarios=redis-100,native-100` to run just the larger Redis reads.

## Tag indexes

Use the same PHP flags with `tests/Benchmarks/Cache/tags.php`. With no endpoint it measures the worker array store. Set `CACHE_BENCHMARK_REDIS_SOCKET` for a disposable standalone Redis 8+ or Valkey 9+ instance, or `CACHE_BENCHMARK_CLUSTER_SEEDS` to comma-separated Cluster endpoints such as `127.0.0.1:7000,127.0.0.1:7001`. Use a dedicated server with no other workload. Each run clears its own random prefixes.

The Redis scenarios compare the plain store and the indexed store with 0, 1, 3 and 10 tags. Cluster also measures a single pinned slot. The number in each scenario name counts tags, including on entries read by key. Each batch contains 100 keys. Use `--scenarios=indexed-3-put,indexed-3-get` for selected operations.

Set `CACHE_BENCHMARK_INVALIDATE` to a positive entry count to time invalidation separately. Run once per size, for example 1, 1000 and 100000. Each of five samples fills fresh entries with one shared tag, times only `invalidateTags()`, then checks every key. Output columns are store, entry count, sample and elapsed milliseconds.
