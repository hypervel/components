#!/usr/bin/env bash

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

compose=(docker compose --env-file /dev/null -p "hypervel-servers-$$-$RANDOM" -f tests/Integration/Fixtures/compose.yaml)
options=()
suite=
if [[ -x vendor/bin/paratest ]]; then
    options+=(-v "$PWD/vendor:/app/vendor:ro")
fi

trap '"${compose[@]}" down --volumes --timeout 10 --rmi local' EXIT
case "${1:-}" in
    engine) ;;
    reverb)
        "${compose[@]}" up -d --wait --wait-timeout 90 redis
        # Reserve the servers' database so ParaTest workers never flush it.
        options+=(-e REDIS_HOST=redis -e REDIS_REVERB_DB=1 -e REDIS_TEST_SECONDARY_DB=1)
        ;;
    grpc)
        GO_VERSION=$(awk '/^go / { print $2 }' tests/Integration/Grpc/Fixtures/Interop/go.mod)
        export GO_VERSION
        compose+=(-f tests/Integration/Fixtures/compose.grpc.yaml)
        "${compose[@]}" build tests
        ;;
    meilisearch)
        suite=tests/Integration/Scout/Meilisearch
        options+=(-e MEILISEARCH_HOST=meilisearch -e MEILISEARCH_PORT=7700 -e MEILISEARCH_KEY=secret)
        ;;
    typesense)
        suite=tests/Integration/Scout/Typesense
        options+=(-e TYPESENSE_HOST=typesense -e TYPESENSE_PORT=8108 -e TYPESENSE_API_KEY=secret -e TYPESENSE_PROTOCOL=http)
        ;;
    mercure)
        suite=tests/Integration/Broadcasting
        options+=(-e MERCURE_URL=http://mercure/.well-known/mercure -e MERCURE_JWT_SECRET=hypervel-mercure-integration-signing-key
                  -e MERCURE_JWT_ISSUER=http://hypervel.test -e MERCURE_COOKIE_NAME=mercureAuthorization)
        ;;
    *) echo "Usage: $0 <engine|reverb|grpc|meilisearch|typesense|mercure> [ParaTest options]" >&2; exit 2 ;;
esac

if [[ -n $suite ]]; then
    "${compose[@]}" up -d --wait --wait-timeout 90 "$1"
    shift
    "${compose[@]}" run --rm -T "${options[@]}" tests vendor/bin/paratest "$suite" --fail-on-empty-test-suite "$@"
else
    "${compose[@]}" run --rm -T "${options[@]}" tests bin/start-test-servers.sh --run "$@"
fi
