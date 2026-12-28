#!/usr/bin/env bash

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

compose=(docker compose --env-file /dev/null -p "hypervel-servers-$$-$RANDOM" -f tests/Integration/Fixtures/compose.yaml)
options=()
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
    *) echo "Usage: $0 <engine|reverb|grpc> [ParaTest options]" >&2; exit 2 ;;
esac

"${compose[@]}" run --rm -T "${options[@]}" tests bin/test-servers.sh --run "$@"
