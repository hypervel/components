# Batch cache reads

Run from the components root on an idle machine. See [recorded measurements](results.md).

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Cache/benchmark.php
```

Each case calls `Repository::many()` for 1, 10 or 100 keys. The first untimed call fills the store with 100 strings with five-minute lifetimes. The harness checks the values and order after each sample. It uses coroutine-local and worker-local arrays, a temporary Swoole table and an in-memory SQLite database.

The `swoole` cases use a directly constructed store with `noeviction`. The `swoole-lru` cases use the default LRU policy and finalize the cache class policy with `serializable_classes` set to `false` before reading.

To include Redis, set `CACHE_BENCHMARK_REDIS_SOCKET` to the Unix socket of a disposable local Redis instance. The `redis` cases use the cache's PHP serialization and `native` uses PhpRedis's PHP serializer. Each process uses new key prefixes. Use `--scenarios=redis-100,native-100` to run just the larger Redis reads.
