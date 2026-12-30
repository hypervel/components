# ClickHouse integration tests

These instructions are for developing and testing the ClickHouse package itself. Application tests should use Hypervel's native database testing traits.

## Run the suites in Docker

From the repository root, choose a suite. Each run uses its own network and storage, publishes no ports and removes its project on exit. The container mounts installed dependencies read-only or installs them inside the container if absent.

```sh
bin/run-clickhouse-tests.sh single
bin/run-clickhouse-tests.sh cluster
```

Append ParaTest options to target a test, e.g. `bin/run-clickhouse-tests.sh cluster --filter=RoutingTest`. Running `single` without options also checks that the native client tests run without skips.

The single-node suite uses the server's matching native client. The cluster suite runs serially with two nodes, Keeper and Redpanda. It mounts the host Docker socket so tests can stop and restart nodes. Only run it from a trusted checkout.

## Single-node tests from the host

To run individual tests against a disposable local service, enable loopback ports:

```sh
export COMPOSE_PROJECT_NAME=hypervel-clickhouse-$$
export COMPOSE_FILE=tests/Integration/ClickHouse/Fixtures/compose.yml:tests/Integration/ClickHouse/Fixtures/compose.host.yml
docker compose --profile single up --detach --wait --wait-timeout 120

CLICKHOUSE_HOSTS=127.0.0.1 CLICKHOUSE_PORT=18123 \
CLICKHOUSE_USERNAME=hypervel CLICKHOUSE_PASSWORD=password \
CLICKHOUSE_TEST_CLI_HOST=127.0.0.1 CLICKHOUSE_TEST_CLI_PORT=19000 \
vendor/bin/paratest --exclude-group clickhouse-cluster tests/Integration/ClickHouse

docker compose --profile single down --volumes
```

To run a single test file, use `vendor/bin/phpunit --no-progress path/to/Test.php` with the same environment variables.

The integration suite opts in when `CLICKHOUSE_URL` or `CLICKHOUSE_HOSTS` is set, prepares isolated worker databases, and fails if an opted-in service is unreachable or misconfigured. Without either variable, integration tests skip.

The test-only `InteractsWithClickHouse` concern handles service preparation; it is not a shipped application reset trait. `CLICKHOUSE_TEST_DATABASE` defaults to `hypervel_test`; `CLICKHOUSE_DATABASE` selects the existing bootstrap database and defaults to `default`, unless the URL overrides it. The account must be able to create isolated databases and the objects under test. Named-collection and dump tests also require their native management and secret-display privileges and server setting.

Install `clickhouse-client` to run the native CLI tests. `CLICKHOUSE_TEST_CLI_COMMAND`, `CLICKHOUSE_TEST_CLI_HOST`, `CLICKHOUSE_TEST_CLI_PORT`, and `CLICKHOUSE_TEST_CLI_SECURE` override its executable and native endpoint when they differ from the defaults; HTTP and native ports are independent.

## Cluster and Kafka tests from the host

From the Components repository root, start the disposable two-node topology with Keeper and Redpanda:

```sh
export COMPOSE_PROJECT_NAME=hypervel-clickhouse-$$
export COMPOSE_FILE=tests/Integration/ClickHouse/Fixtures/compose.yml:tests/Integration/ClickHouse/Fixtures/compose.host.yml
docker compose --profile cluster up --detach --wait --wait-timeout 120

CLICKHOUSE_HOSTS=127.0.0.1 CLICKHOUSE_PORT=18123 \
CLICKHOUSE_USERNAME=hypervel CLICKHOUSE_PASSWORD=password \
CLICKHOUSE_TEST_CLUSTER_SECONDARY_PORT=28123 \
CLICKHOUSE_TEST_COMPOSE_PROJECT="$COMPOSE_PROJECT_NAME" \
vendor/bin/paratest --group clickhouse-cluster --processes=1 tests/Integration/ClickHouse

docker compose --profile cluster down --volumes
```

`CLICKHOUSE_TEST_COMPOSE_PROJECT` explicitly allows tests to stop and restart services in that project. Use only the disposable fixture, never a development or production service. Without this variable, control-dependent cases skip; other topology tests can use separately provisioned servers. Keep the group serial, and use the same project name for startup and testing. Cleanup removes the fixture's data volumes. Kafka coverage verifies delivery and offset progression, not crash durability.

If the default ports (`18123`, `19000`, `28123`) are occupied, override them with `CLICKHOUSE_TEST_HTTP_PORT`, `CLICKHOUSE_TEST_NATIVE_PORT`, and `CLICKHOUSE_TEST_SECONDARY_HTTP_PORT` before starting Compose, and set `CLICKHOUSE_PORT`, `CLICKHOUSE_TEST_CLI_PORT`, and `CLICKHOUSE_TEST_CLUSTER_SECONDARY_PORT` to the chosen ports.

## Benchmarks

For performance workloads and historical measurements, see [ClickHouse benchmarks](../../../Benchmarks/ClickHouse/README.md).
