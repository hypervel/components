# ClickHouse benchmarks

This developer-only CLI harness measures ClickHouse driver read, streaming, and ingestion workloads against raw HTTP baselines inside Swoole coroutines. It is not part of the PHPUnit or CI test suite.

See [recorded measurements](results.md).

## Query builder and compiler

Run [query.php](query.php) without a server to measure the PHP work separately. The buffered reads use a connection that returns one row immediately. Compiler cases cover positional, named and mixed parameters, including 100 IDs passed separately or in one array.

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/ClickHouse/query.php
```

Use `--scenarios=result,compile-tenant` to select cases and `--json` for a machine-readable report. Compare fresh processes on an idle machine, alternating the order of the two checkouts.

## Running the workloads

The [benchmark script](benchmark.php) creates and drops its own randomly named database and requires access to the local Docker socket for container CPU and memory readings. Run it only against a dedicated disposable service on an idle machine, with no tests or other benchmarks competing for that service. Run these commands from the Components repository root:

```sh
docker compose --project-name hypervel-clickhouse-benchmark --file tests/Integration/ClickHouse/Fixtures/compose.yml --profile single up --detach --wait --wait-timeout 120

export CLICKHOUSE_HOSTS=127.0.0.1 CLICKHOUSE_PORT=18123
export CLICKHOUSE_USERNAME=hypervel CLICKHOUSE_PASSWORD=password
export CLICKHOUSE_BENCHMARK_CONTAINER=$(docker compose --project-name hypervel-clickhouse-benchmark --file tests/Integration/ClickHouse/Fixtures/compose.yml --profile single ps --quiet clickhouse)

php tests/Benchmarks/ClickHouse/benchmark.php streamed complex 10000 4 20
php tests/Benchmarks/ClickHouse/benchmark.php raw-streamed complex 10000 4 20
php tests/Benchmarks/ClickHouse/benchmark.php sync complex 10000 4 20
php tests/Benchmarks/ClickHouse/benchmark.php raw-sync complex 10000 4 20
php tests/Benchmarks/ClickHouse/benchmark.php bound-buffered scalar 1 1 1000
php tests/Benchmarks/ClickHouse/benchmark.php raw-bound-buffered scalar 1 1 1000
php tests/Benchmarks/ClickHouse/benchmark.php sync unicode 1000 4 30
php tests/Benchmarks/ClickHouse/benchmark.php sync binary 1000 4 30
php tests/Benchmarks/ClickHouse/benchmark.php parquet scalar 10000 4 30
php tests/Benchmarks/ClickHouse/benchmark.php parquet-uncompressed scalar 10000 4 30

docker compose --project-name hypervel-clickhouse-benchmark --file tests/Integration/ClickHouse/Fixtures/compose.yml --profile single down --volumes
```

Arguments are `mode`, `shape`, `rows`, `concurrency`, and `operations`.

- **Modes:** `buffered`, `streamed`, `bound-buffered`, `bound-streamed`, `sync`, and `async`, each with a corresponding `raw-` baseline. Bound reads use query parameters; their raw baselines send matching `param_` multipart fields. `parquet` and `parquet-uncompressed` compare synchronous imports with automatic gzip enabled and disabled, generating a temporary Parquet file containing high-entropy text before timing.
- **Shapes:** `scalar` (tenant/id `UInt64` values and a 64-byte `String`), `complex` (also an `Array`, `Map`, and `Decimal`), `unicode`, and `binary`. Raw JSON modes reject binary input because native JSON encoding cannot preserve it. Parquet accepts only `scalar` and `complex` columns.

Test 1/100/1,000/10,000-row operations and concurrency 1/4/16; repeat a fixed case for longer runs. Cleanup removes only that project's test data volumes.

If the fixture's ports are occupied, set `CLICKHOUSE_TEST_HTTP_PORT` and/or `CLICKHOUSE_TEST_NATIVE_PORT` before starting Compose, and set `CLICKHOUSE_PORT` to the chosen HTTP port.

## Workload notes

The workload rotates through 100 tenants on a `MergeTree` sorted by `(tenant_id, id)`. Reads select one tenant. Insert batches are built before timing and reused by each worker, with deduplication disabled and the final row count verified. Startup and connection warmup are reported separately from measured operations. Debug mode is disabled before providers boot. Each worker retains a pooled connection, with `max_threads=2` and an explicit 100 ms async buffering window for stable comparisons, not as a production recommendation.

Raw HTTP cases use the same format, decoded row types, compression threshold, and acknowledgement settings. They deliberately omit the driver's full validation, events, retry, and stream-ownership guarantees, and raw inserts buffer the complete JSON body. They compare client costs, not interchangeable clients. These workloads do not measure TLS, Eloquent hydration, application processing, or full SaaS capacity.
