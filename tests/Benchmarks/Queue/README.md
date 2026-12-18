# Queue benchmarks

Run from the components root on an idle machine. See [recorded measurements](results.md).

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Queue/benchmark.php
```

The `backoff-*` cases format the retry delay for an object job. The `payload-*` cases build the complete JSON payload for the same job without sending it to a queue. Each set covers an absent delay, a single delay in seconds, a deadline, a schedule of seconds, a schedule with a deadline and a collection. Use `--scenarios=backoff-schedule,payload-schedule` to run just the integer schedule.

The `serialize-job`, `restore-job` and `payload-job` cases use a job with the framework's `Queueable` trait, a queue name, a delay and three constructor properties. They measure serialization, restoration and building the full JSON payload separately.

## Dispatch

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Queue/dispatch.php
```

The `queue-*` cases call `CallQueuedHandler::call()` with a serialized command and a fresh fake job. They cover no middleware, a `middleware()` method, a pipe attached at dispatch and both sources together.

The `bus-*` cases call `dispatchNow()` with a self-handling command or a separate handler. `bus-pipe` and `bus-three` reuse a dispatcher with one or three forwarding pipes. `bus-first` creates a dispatcher and installs one pipe on every operation.

## Redis polling and Horizon

Set `QUEUE_BENCHMARK_REDIS_SOCKET` to the Unix socket of a disposable Redis instance. For a disposable Redis Cluster, set `QUEUE_BENCHMARK_REDIS_CLUSTER` to a comma-separated list of `host:port` seeds instead. Each process uses fresh queue names. Keep the total ready polls below 4,096 per case, including the warmup and memory probe.

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Queue/redis.php --operations=500 --samples=3
```

Each polling operation calls `pop()`. The ready cases reserve a different job each time. The empty cases poll without blocking. `no-retry` polls an empty queue with retries disabled. `expired` reserves the same job again with a zero retry delay. The Horizon polls include its migration listener and Redis job repository.

The `horizon-status` case records a push and completion for the same job ID and checks the final status and pending count after each sample. The `horizon-metrics` case starts a timer and runs Horizon's metrics listener for a successful job. It checks both job and queue counts after each sample.
