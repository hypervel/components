#!/usr/bin/env bash

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

usage() {
    echo "Usage: $0 {--isolated redis|valkey|cluster | standalone|cluster} [suite-directory [--option=value ...]]" >&2
    exit 2
}

services=()
if [[ ${1:-} == --isolated ]]; then
    shift
    case "${1:-}" in
        redis|valkey)
            services=("$1")
            environment=(-e "REDIS_HOST=$1" -e REDIS_TEST_SECONDARY_DB=1)
            mode=standalone
            ;;
        cluster)
            services=(node1 node2 node3)
            environment=(-e REDIS_CLUSTER_HOSTS_AND_PORTS=node1:6379,node2:6379,node3:6379)
            mode=cluster
            ;;
        *) usage ;;
    esac
else
    mode=${1:-}
fi
case "$mode" in
    standalone)
        # Reserve database 1 for tests that switch databases.
        runner=(vendor/bin/paratest --max-processes=15)
        ;;
    cluster)
        # Cluster only supports database zero, so tests must run serially.
        runner=(vendor/bin/phpunit --no-progress)
        ;;
    *) usage ;;
esac
shift

arguments=("$@")
target=
if (( $# )); then
    target=${1#./}
    target=${target%/}
    [[ -n $target && $target != -* ]] || usage
    shift
    # Additional paths could bypass the Cluster file list.
    for option do
        [[ $option == -* ]] || usage
    done
fi

suites=()
add_suite() {
    if [[ -z $target || $target == "$1" ]]; then
        suites+=("$1")
    fi
}
for package in tests/Integration/*; do
    case "$package" in
        tests/Integration/Cache|tests/Integration/Horizon|tests/Integration/Queue) add_suite "$package" ;;
        *)
            if [[ -d $package/Redis ]]; then
                add_suite "$package/Redis"
            fi
            ;;
    esac
done
if [[ $mode == standalone ]]; then
    add_suite tests/Permission
fi
add_suite tests/Integration/Redis
if (( ${#suites[@]} == 0 )); then
    echo "Unknown Redis suite for $mode: $target" >&2
    exit 2
fi

if (( ${#services[@]} )); then
    compose=(docker compose --env-file /dev/null -p "hypervel-redis-$$-$RANDOM" -f tests/Integration/Fixtures/compose.yaml)
    trap '"${compose[@]}" down --volumes --timeout 10' EXIT
    "${compose[@]}" up -d --wait --wait-timeout 90 "${services[@]}"
    if [[ $mode == cluster ]]; then
        "${compose[@]}" exec -T node1 timeout 45 redis-cli --cluster create "${services[@]/%/:6379}" --cluster-yes
        "${compose[@]}" exec -T node1 timeout 30 sh -ec '
            for node do
                until redis-cli -h "$node" cluster info | grep -q "^cluster_state:ok"; do sleep 1; done
            done
        ' wait-for-cluster "${services[@]}"
    fi
    mounts=()
    if [[ -x vendor/bin/paratest ]]; then
        mounts=(-v "$PWD/vendor:/app/vendor:ro")
    fi
    "${compose[@]}" run --rm -T "${mounts[@]}" "${environment[@]}" tests bin/run-redis-tests.sh "$mode" "${arguments[@]}"
    exit
fi

runner+=("$@" --fail-on-empty-test-suite)
for suite in "${suites[@]}"; do
    printf 'Running %s\n' "$suite"
    if [[ $suite == tests/Integration/Cache || $suite == tests/Permission ]]; then
        CACHE_STORE=redis "${runner[@]}" "$suite"
    elif [[ $suite == tests/Integration/Queue ]]; then
        QUEUE_CONNECTION=redis "${runner[@]}" "$suite"
    elif [[ $suite == tests/Integration/Redis && $mode == cluster ]]; then
        "${runner[@]}" \
            "$suite/ConcurrencyLimiterIntegrationTest.php" \
            "$suite/DurationLimiterIntegrationTest.php" \
            "$suite/EvalWithShaCacheIntegrationTest.php" \
            "$suite/RedisClusterIntegrationTest.php" \
            "$suite/RedisConnectionTest.php" \
            "$suite/RedisEventsIntegrationTest.php" \
            "$suite/RedisPoolHeartbeatIntegrationTest.php" \
            "$suite/RedisPoolTeardownLifecycleTest.php" \
            "$suite/RedisSubscribeIntegrationTest.php" \
            "$suite/SafeScanIntegrationTest.php"
    else
        "${runner[@]}" "$suite"
    fi
done
